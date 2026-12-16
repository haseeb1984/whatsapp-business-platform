<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\WhatsAppConnection;
use App\Models\WhatsAppTemplate;
use App\Jobs\ProcessMetaWebhookEvent;
use App\Services\Meta\MetaWhatsAppGraphApi;
use App\Services\Meta\MetaEmbeddedSignupService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WhatsAppConnectionController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Business/WhatsApp/Index', [
            'templates' => WhatsAppTemplate::query()->orderBy('name')->orderBy('language')->get()->map(
                fn (WhatsAppTemplate $template): array => [
                    'id' => $template->id,
                    'provider_template_id' => $template->provider_template_id,
                    'name' => $template->name,
                    'language' => $template->language,
                    'category' => $template->category,
                    'status' => $template->status,
                    'synced_at' => $template->synced_at?->toIso8601String(),
                ],
            )->all(),
            'embeddedSignup' => [
                'available' => filled(config('services.meta.app_id')) && filled(config('services.meta.embedded_signup_config_id')) && filled(config('services.meta.app_secret')) && preg_match('/^v\\d+\\.\\d+$/', (string) config('services.meta.graph_api_version')) === 1,
                'appId' => config('services.meta.app_id'),
                'configId' => config('services.meta.embedded_signup_config_id'),
                'graphVersion' => config('services.meta.graph_api_version'),
            ],
            'connections' => WhatsAppConnection::query()->orderBy('created_at')->get()->map(
                fn (WhatsAppConnection $connection): array => [
                    'id' => $connection->id,
                    'phone_number_id' => $connection->phone_number_id,
                    'waba_id' => $connection->waba_id,
                    'display_phone_number' => $connection->display_phone_number,
                    'verified_name' => $connection->verified_name,
                    'status' => $connection->status,
                    'verified_at' => $connection->verified_at?->toIso8601String(),
                    'access_token_expires_at' => $connection->access_token_expires_at?->toIso8601String(),
                    'token_refresh_failed_at' => $connection->token_refresh_failed_at?->toIso8601String(),
                    'meta_account_event' => $connection->meta_account_event,
                    'meta_account_event_at' => $connection->meta_account_event_at?->toIso8601String(),
                    'meta_account_attention' => (bool) $connection->meta_account_attention,
                ],
            )->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validated($request, null, true);
        $validated['status'] = 'pending';
        DB::transaction(function () use ($validated): void {
            $tenant = Tenant::query()->whereKey(app(\App\Support\Tenancy\TenantContext::class)->id())->lockForUpdate()->firstOrFail();
            $this->assertWhatsAppConnectionCapacity($tenant);
            WhatsAppConnection::query()->create($validated);
        });

        return back()->with('success', 'WhatsApp connection details saved securely. Provider verification is still pending.');
    }

    public function update(Request $request, WhatsAppConnection $connection): RedirectResponse
    {
        $validated = $this->validated($request, $connection);
        $tokenChanged = isset($validated['access_token']) && $validated['access_token'] !== '';
        if (! $tokenChanged) {
            unset($validated['access_token']);
        }

        $identityChanged = $validated['phone_number_id'] !== $connection->phone_number_id
            || $validated['waba_id'] !== $connection->waba_id;
        $requestedStatus = $validated['status'] ?? null;
        $connection->fill($validated);

        if ($requestedStatus === 'disabled') {
            $connection->status = 'disabled';
            $connection->verified_at = null;
        } elseif ($tokenChanged || $identityChanged || $requestedStatus === 'pending') {
            $connection->status = 'pending';
            $connection->verified_at = null;
        }

        $connection->save();

        return back()->with('success', 'WhatsApp connection updated. Verify it with Meta before using it.');
    }

    public function embeddedSignup(
        Request $request,
        MetaEmbeddedSignupService $signup,
        MetaWhatsAppGraphApi $graphApi,
    ): RedirectResponse {
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:20', 'max:4096'],
            'phone_number_id' => ['required', 'string', 'max:64', 'regex:/^\\d+$/', Rule::unique('whatsapp_connections', 'phone_number_id')],
            'waba_id' => ['required', 'string', 'max:64', 'regex:/^\\d+$/'],
            'pin' => ['required', 'string', 'regex:/^\\d{6}$/'],
        ]);

        $token = $signup->exchangeCode($validated['code']);
        $connection = new WhatsAppConnection([
            'phone_number_id' => $validated['phone_number_id'],
            'waba_id' => $validated['waba_id'],
            'access_token' => $token['access_token'],
            'status' => 'pending',
        ]);

        $verified = $graphApi->verifyPhoneNumber($connection);
        $graphApi->registerPhoneNumber($connection, $validated['pin']);

        $connection->forceFill([
            'display_phone_number' => $verified['display_phone_number'] ?? null,
            'verified_name' => $verified['verified_name'] ?? null,
            'status' => 'active',
            'verified_at' => now(),
            'access_token_expires_at' => $token['expires_at'],
            'token_refresh_failed_at' => null,
        ]);

        try {
            DB::transaction(function () use ($connection): void {
                $tenant = Tenant::query()->whereKey($connection->tenant_id)->lockForUpdate()->firstOrFail();
                $this->assertWhatsAppConnectionCapacity($tenant);
                $connection->save();
            });
            $pendingWebhookIds = DB::transaction(function () use ($connection): array {
                $tenantIds = DB::table('whatsapp_connections')
                    ->where('waba_id', $connection->waba_id)
                    ->distinct()
                    ->pluck('tenant_id');

                if ($tenantIds->count() !== 1 || $tenantIds->first() !== $connection->tenant_id) {
                    return [];
                }

                DB::table('webhook_events')
                    ->where('provider', 'meta_whatsapp')
                    ->where('waba_id', $connection->waba_id)
                    ->where('status', 'unmatched')
                    ->update(['tenant_id' => $connection->tenant_id, 'status' => 'pending', 'updated_at' => now()]);

                return DB::table('webhook_events')
                    ->where('tenant_id', $connection->tenant_id)
                    ->where('waba_id', $connection->waba_id)
                    ->where('status', 'pending')
                    ->pluck('id')->all();
            });
            foreach ($pendingWebhookIds as $webhookId) {
                ProcessMetaWebhookEvent::dispatch($webhookId);
            }
        } catch (QueryException $exception) {
            if (DB::table('whatsapp_connections')->where('phone_number_id', $validated['phone_number_id'])->exists()) {
                throw ValidationException::withMessages([
                    'phone_number_id' => 'This WhatsApp phone number is already connected to another workspace.',
                ]);
            }
            throw $exception;
        }

        return back()->with('success', 'Meta Embedded Signup completed. Your WhatsApp phone number is registered and connected.');
    }

    public function verify(WhatsAppConnection $connection, MetaWhatsAppGraphApi $graphApi): RedirectResponse
    {
        abort_if($connection->status === 'disabled', 403);

        $data = $graphApi->verifyPhoneNumber($connection);
        $connection->forceFill([
            'display_phone_number' => $data['display_phone_number'] ?? $connection->display_phone_number,
            'verified_name' => $data['verified_name'] ?? $connection->verified_name,
            'status' => 'active',
            'verified_at' => now(),
            'meta_account_event' => null,
            'meta_account_event_at' => null,
            'meta_account_attention' => false,
        ])->save();

        return back()->with('success', 'Meta verified this WhatsApp phone number. The connection is active.');
    }

    public function syncTemplates(WhatsAppConnection $connection, MetaWhatsAppGraphApi $graphApi): RedirectResponse
    {
        abort_unless($connection->status === 'active', 403);

        $templates = $graphApi->listMessageTemplates($connection);
        $syncedAt = now();

        foreach ($templates as $template) {
            WhatsAppTemplate::query()->updateOrCreate(
                ['provider_template_id' => $template['id']],
                [
                    'whatsapp_connection_id' => $connection->id,
                    'name' => $template['name'],
                    'language' => $template['language'],
                    'category' => is_string($template['category'] ?? null) ? $template['category'] : null,
                    'status' => $template['status'],
                    'components' => is_array($template['components'] ?? null) ? $template['components'] : [],
                    'synced_at' => $syncedAt,
                ],
            );
        }

        return back()->with('success', 'Meta template catalog synchronized: '.count($templates).' templates received.');
    }

    public function destroy(WhatsAppConnection $connection): RedirectResponse
    {
        $connection->delete();

        return back()->with('success', 'WhatsApp connection removed.');
    }

    /**
     * A zero or omitted limit means unlimited. The tenant row is locked by the
     * caller's transaction so concurrent connection creations cannot overrun
     * a configured subscription ceiling.
     */
    private function assertWhatsAppConnectionCapacity(Tenant $tenant): void
    {
        if (! $tenant->isBillableCustomer()) {
            return;
        }

        $subscription = TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['active', 'past_due', 'cancelled'])
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->latest('created_at')
            ->first(['plan_snapshot']);

        $limits = $subscription?->plan_snapshot['limits'] ?? [];
        $limit = is_array($limits) && is_numeric($limits['whatsapp_connections'] ?? null)
            ? max(0, (int) $limits['whatsapp_connections'])
            : 0;

        if ($limit === 0) {
            return;
        }

        $current = WhatsAppConnection::query()->count();
        if ($current >= $limit) {
            throw ValidationException::withMessages([
                'phone_number_id' => "Your subscription allows up to {$limit} WhatsApp connection(s). Remove an existing connection or upgrade your plan.",
            ]);
        }
    }

    private function validated(Request $request, ?WhatsAppConnection $connection, bool $creating = false): array
    {
        $uniquePhoneId = Rule::unique('whatsapp_connections', 'phone_number_id');
        if ($connection !== null) {
            $uniquePhoneId->ignore($connection->id);
        }

        return $request->validate([
            'phone_number_id' => ['required', 'string', 'max:64', 'regex:/^\d+$/', $uniquePhoneId],
            'waba_id' => ['required', 'string', 'max:64', 'regex:/^\d+$/'],
            'display_phone_number' => ['nullable', 'string', 'max:32'],
            'verified_name' => ['nullable', 'string', 'max:160'],
            'access_token' => [$creating ? 'required' : 'nullable', 'string', 'min:20', 'max:5000'],
            'status' => ['sometimes', Rule::in(['pending', 'disabled'])],
        ]);
    }
}
