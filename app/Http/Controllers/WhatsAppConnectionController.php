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

        if ($tokenChanged) {
            // A manually supplied replacement token has no trustworthy expiry
            // metadata from the previous Embedded Signup credential. Clear the
            // old expiry and failure marker so the scheduler cannot refresh the
            // new token using stale credentials/lifetime information.
            $connection->forceFill([
                'access_token_expires_at' => null,
                'token_refresh_failed_at' => null,
            ]);
        }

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

        // Exchange the short-lived signup code first, but reserve the tenant's
        // connection slot and globally unique phone number before any Graph API
        // verification, WABA subscription or phone registration side effects.
        $token = $signup->exchangeCode($validated['code']);
        $connection = new WhatsAppConnection([
            'phone_number_id' => $validated['phone_number_id'],
            'waba_id' => $validated['waba_id'],
            'access_token' => $token['access_token'],
            'status' => 'pending',
        ]);
        $connection->forceFill([
            'access_token_expires_at' => $token['expires_at'],
            'token_refresh_failed_at' => null,
        ]);

        try {
            DB::transaction(function () use ($connection): void {
                $tenant = Tenant::query()
                    ->whereKey(app(\App\Support\Tenancy\TenantContext::class)->id())
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->assertWhatsAppConnectionCapacity($tenant);
                $connection->save();
            });
        } catch (QueryException $exception) {
            if (DB::table('whatsapp_connections')->where('phone_number_id', $validated['phone_number_id'])->exists()) {
                throw ValidationException::withMessages([
                    'phone_number_id' => 'This WhatsApp phone number is already connected to another workspace.',
                ]);
            }

            throw $exception;
        }

        // A failed Meta call deliberately leaves a pending, tenant-owned
        // connection with its encrypted token so an operator can diagnose or
        // retry verification. It must never be shown as active prematurely.
        $verified = $graphApi->verifyPhoneNumber($connection);
        $graphApi->registerPhoneNumber($connection, $validated['pin']);

        $connection->forceFill([
            'display_phone_number' => $verified['display_phone_number'] ?? null,
            'verified_name' => $verified['verified_name'] ?? null,
            'status' => 'active',
            'verified_at' => now(),
        ])->save();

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

        return back()->with('success', 'Meta Embedded Signup completed. Your WhatsApp phone number is registered and connected.');
    }

    public function verify(WhatsAppConnection $connection, MetaWhatsAppGraphApi $graphApi): RedirectResponse
    {
        abort_if($connection->status === 'disabled', 403);

        $data = $graphApi->verifyPhoneNumber($connection);
        if (($data['status'] ?? null) !== 'CONNECTED') {
            throw ValidationException::withMessages([
                'connection' => 'Meta has not registered this phone number for WhatsApp Cloud API yet. Complete phone registration before activating the connection.',
            ]);
        }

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

        return back()->with('success', count($templates).' WhatsApp message templates synchronized.');
    }

    public function destroy(WhatsAppConnection $connection): RedirectResponse
    {
        $connection->delete();

        return back()->with('success', 'WhatsApp connection removed.');
    }

    private function assertWhatsAppConnectionCapacity(Tenant $tenant): void
    {
        if (! $tenant->isBillableCustomer()) {
            return;
        }

        $subscription = TenantSubscription::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['active', 'past_due', 'cancelled'])
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->latest('created_at')
            ->first();

        $limit = (int) data_get($subscription?->plan_snapshot, 'limits.whatsapp_connections', 0);
        if ($limit > 0 && WhatsAppConnection::query()->where('tenant_id', $tenant->id)->count() >= $limit) {
            throw ValidationException::withMessages([
                'connection' => 'Your subscription has reached its WhatsApp connection limit. Upgrade your plan to add another number.',
            ]);
        }
    }

    private function validated(Request $request, ?WhatsAppConnection $connection, bool $creating = false): array
    {
        $tenantId = app(\App\Support\Tenancy\TenantContext::class)->id();
        $validated = $request->validate([
            'phone_number_id' => ['required', 'string', 'max:64', 'regex:/^\\d+$/', Rule::unique('whatsapp_connections', 'phone_number_id')->ignore($connection?->id)],
            'waba_id' => ['required', 'string', 'max:64', 'regex:/^\\d+$/'],
            'display_phone_number' => ['nullable', 'string', 'max:40'],
            'verified_name' => ['nullable', 'string', 'max:255'],
            'access_token' => [$creating ? 'required' : 'nullable', 'string', 'max:4096'],
            'status' => ['sometimes', Rule::in(['pending', 'disabled'])],
        ]);

        if (array_key_exists('access_token', $validated) && $validated['access_token'] === '') {
            unset($validated['access_token']);
        }

        return $validated;
    }
}
