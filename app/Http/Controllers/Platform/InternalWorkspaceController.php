<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AuditEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InternalWorkspaceController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Platform/InternalWorkspace', [
            'defaultOwnerEmail' => mb_strtolower((string) $request->user()?->email),
            'workspace' => Tenant::query()->where('is_internal', true)->first(['id', 'name', 'slug', 'status', 'created_at']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'business_name' => ['required', 'string', 'max:160'],
            'owner_email' => [
                'required',
                'email',
                'max:255',
                Rule::exists('users', 'email')->where(fn ($query) => $query->whereRaw('LOWER(email) = ?', [mb_strtolower((string) $request->input('owner_email'))])->whereNotNull('email_verified_at')),
            ],
            'timezone' => ['required', 'timezone'],
        ]);

        try {
            DB::transaction(function () use ($validated, $request): void {
                $workspace = Tenant::query()->where('internal_key', 'junction-systems')->lockForUpdate()->first();
                abort_if($workspace, 409, 'The first-party workspace has already been provisioned.');

                $owner = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($validated['owner_email'])])->lockForUpdate()->firstOrFail();
                $baseSlug = Str::slug($validated['business_name']) ?: 'junction-systems';
                $slug = $baseSlug;
                $suffix = 2;
                while (Tenant::query()->where('slug', $slug)->exists()) {
                    $slug = $baseSlug.'-'.$suffix++;
                }

                $workspace = new Tenant([
                    'name' => $validated['business_name'],
                    'business_type' => 'professional_services',
                    'slug' => $slug,
                    'status' => 'active',
                    'timezone' => $validated['timezone'],
                    'locale' => 'en',
                    'settings' => [],
                ]);
                $workspace->is_internal = true;
                $workspace->internal_key = 'junction-systems';
                $workspace->save();

                $workspace->users()->syncWithoutDetaching([
                    $owner->id => ['role' => 'business_admin', 'status' => 'active'],
                ]);

                AuditEvent::query()->create([
                    'tenant_id' => null,
                    'actor_user_id' => $request->user()?->getAuthIdentifier(),
                    'event' => 'platform.internal_workspace.provisioned',
                    'subject_type' => Tenant::class,
                    'subject_id' => $workspace->id,
                    'ip_address' => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                    'metadata' => [
                        'business_type' => $workspace->business_type,
                        'timezone' => $workspace->timezone,
                        'owner_user_id' => $owner->id,
                    ],
                    'created_at' => now(),
                ]);
            });
        } catch (QueryException $exception) {
            // The unique internal_key index is the final guard against two
            // concurrent first-time provisioning requests.
            if (Tenant::query()->where('internal_key', 'junction-systems')->exists()) {
                abort(409, 'The first-party workspace has already been provisioned.');
            }

            throw $exception;
        }

        return redirect()->route('platform.internal-workspace.index')->with('success', 'Junction Systems internal workspace provisioned.');
    }
}
