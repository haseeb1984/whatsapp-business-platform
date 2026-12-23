<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\SubscriptionPlan;
use App\Models\TenantSubscription;
use App\Services\Billing\FeatureEntitlement;
use App\Models\AuditEvent;
use App\Models\AssistedOnboardingRequest;
use App\Models\BillingInvoice;
use App\Models\OnboardingPackage;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function showLogin(): Response { return Inertia::render('Auth/Login'); }
    public function showRegister(Request $request): Response
    {
        $subscriptionPlans = SubscriptionPlan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'description', 'currency', 'monthly_price', 'yearly_price', 'features', 'feature_entitlements', 'is_contact_sales']);

        $requestedPlanId = $request->query('plan');
        $selectedPlanId = is_string($requestedPlanId) && Str::isUuid($requestedPlanId)
            ? $subscriptionPlans->first(fn (SubscriptionPlan $plan): bool => $plan->id === $requestedPlanId && ! $plan->is_contact_sales)?->id
            : null;

        return Inertia::render('Auth/Register', [
            'onboardingPackages' => OnboardingPackage::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'price', 'currency', 'feature_entitlements']),
            'subscriptionPlans' => $subscriptionPlans,
            'selectedPlanId' => $selectedPlanId,
            'productFeatureCatalogue' => config('subscription_features.catalogue', []),
        ]);
    }
    public function showForgotPassword(): Response { return Inertia::render('Auth/ForgotPassword', ['status' => session('status')]); }
    public function showResetPassword(Request $request): Response
    {
        return Inertia::render('Auth/ResetPassword', [
            'token' => $request->route('token'),
            'email' => $request->query('email', ''),
        ]);
    }

    public function sendResetLink(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email']]);
        $status = Password::sendResetLink($request->only('email'));

        // Keep the response identical for existing and unknown email addresses.
        return back()->with('status', 'If an account matches that email address, a password reset link has been sent.');
    }

    public function resetPassword(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()],
        ]);

        $status = Password::reset($validated, function (User $user, string $password): void {
            $user->forceFill([
                'password' => $password,
                'remember_token' => Str::random(60),
                'auth_session_version' => ((int) $user->auth_session_version) + 1,
            ])->save();

            event(new PasswordReset($user));
        });

        return $status === Password::PASSWORD_RESET
            ? redirect()->route('login')->with('status', __($status))
            : back()->withErrors(['email' => [__($status)]]);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()->withErrors(['email' => 'The supplied credentials are incorrect.'])->onlyInput('email');
        }

        $request->session()->regenerate();
        $request->session()->put('auth_session_version', (int) $request->user()->auth_session_version);

        $email = mb_strtolower((string) $request->user()->email);
        if (in_array($email, config('platform.admin_emails', []), true)) {
            $request->session()->forget('current_tenant_id');
            if (! $request->user()->hasVerifiedEmail()) {
                return redirect()->route('verification.notice');
            }

            return $request->user()->platform_mfa_enabled_at
                ? redirect()->route('platform.mfa.challenge')
                : redirect()->route('platform.mfa.setup');
        }

        $memberships = $request->user()->tenants()->wherePivot('status', 'active')->where('tenants.status', 'active')->get();

        if ($memberships->count() === 1) {
            $request->session()->put('current_tenant_id', (string) $memberships->first()->getKey());
            return redirect()->intended(route('dashboard'));
        }

        $request->session()->forget('current_tenant_id');
        return redirect()->route('workspaces.index');
    }

    public function register(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'business_name' => ['required', 'string', 'max:160'],
            'business_type' => ['required', Rule::in(['retail', 'salon_beauty', 'restaurant', 'professional_services'])],
            'timezone' => ['required', 'timezone'],
            'onboarding_package_id' => ['nullable', 'uuid', Rule::exists('onboarding_packages', 'id')->where('is_active', true)],
            'subscription_plan_id' => ['nullable', 'uuid', Rule::exists('subscription_plans', 'id')->where('is_active', true)->where('is_public', true)],
            'billing_cycle' => ['required_with:subscription_plan_id', 'nullable', Rule::in(['monthly', 'yearly'])],
            'password' => ['required', 'confirmed', PasswordRule::min(12)->mixedCase()->numbers()],
        ]);

        if (! empty($validated['onboarding_package_id'])) {
            $contact = $request->validate([
                'phone' => ['required', 'string', 'max:40'],
                'consent_to_contact' => ['accepted'],
            ]);
            $validated['phone'] = $contact['phone'];
        }

        [$user, $tenant] = DB::transaction(function () use ($validated, $request): array {
            $user = User::query()->create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
            ]);

            $baseSlug = Str::slug($validated['business_name']) ?: 'business';
            $slug = $baseSlug;
            $suffix = 2;
            while (Tenant::query()->where('slug', $slug)->exists()) {
                $slug = $baseSlug.'-'.$suffix++;
            }

            $tenant = Tenant::query()->create([
                'name' => $validated['business_name'],
                'business_type' => $validated['business_type'],
                'slug' => $slug,
                'timezone' => $validated['timezone'],
                'status' => 'active',
            ]);

            $tenant->users()->attach($user->id, ['role' => 'business_admin', 'status' => 'active']);

            $lineItems = [];
            $invoiceCurrency = null;
            $subscription = null;
            $onboardingRequest = null;
            $package = null;

            if (! empty($validated['subscription_plan_id'])) {
                $plan = SubscriptionPlan::query()
                    ->whereKey($validated['subscription_plan_id'])
                    ->where('is_active', true)
                    ->where('is_public', true)
                    ->lockForUpdate()
                    ->firstOrFail();
                abort_if($plan->is_contact_sales, 422, 'This plan requires contacting sales.');
                $cycle = $validated['billing_cycle'];
                $price = $cycle === 'yearly' ? $plan->yearly_price : $plan->monthly_price;
                abort_if($price === null, 422, 'The selected plan is not available for this billing cycle.');

                $invoiceCurrency = strtoupper($plan->currency);
                $subscription = TenantSubscription::query()->create([
                    'tenant_id' => $tenant->id,
                    'subscription_plan_id' => $plan->id,
                    'billing_cycle' => $cycle,
                    'status' => 'pending',
                    'currency' => $invoiceCurrency,
                    'unit_price' => $price,
                    'plan_snapshot' => app(FeatureEntitlement::class)->snapshotForPlan($plan) + ['name' => $plan->name, 'features' => $plan->features],
                ]);
                $lineItems[] = [
                    'type' => 'subscription',
                    'plan_id' => $plan->id,
                    'plan_name_snapshot' => $plan->name,
                    'description' => $plan->name.' subscription ('.$cycle.')',
                    'billing_cycle' => $cycle,
                    'quantity' => 1,
                    'unit_price' => (float) $price,
                    'total' => (float) $price,
                ];
            }

            if (! empty($validated['onboarding_package_id'])) {
                $package = OnboardingPackage::query()->whereKey($validated['onboarding_package_id'])->where('is_active', true)->lockForUpdate()->firstOrFail();
                $packageCurrency = strtoupper($package->currency);
                abort_if($invoiceCurrency !== null && $invoiceCurrency !== $packageCurrency, 422, 'The subscription and onboarding package must use the same currency. Please choose a matching package.');
                $invoiceCurrency ??= $packageCurrency;

                $onboardingRequest = AssistedOnboardingRequest::query()->create([
                    'tenant_id' => $tenant->id,
                    'onboarding_package_id' => $package->id,
                    'package_name_snapshot' => $package->name,
                    'setup_fee_snapshot' => $package->price,
                    'currency_snapshot' => $packageCurrency,
                    'feature_scope_snapshot' => $package->feature_scope ?? [],
                    'feature_entitlements_snapshot' => $package->feature_entitlements ?? [],
                    'contact_name' => $user->name,
                    'business_name' => $tenant->name,
                    'email' => $user->email,
                    'phone' => $validated['phone'],
                    'business_type' => $tenant->business_type,
                    'requirements' => 'Created during workspace registration. Customer requested assisted onboarding.',
                    'consent_to_contact' => true,
                    'status' => 'requested',
                    'payment_status' => 'pending',
                ]);
                $price = (float) $package->price;
                $lineItems[] = [
                    'type' => 'onboarding',
                    'package_id' => $package->id,
                    'onboarding_request_id' => $onboardingRequest->id,
                    'package_name_snapshot' => $package->name,
                    'feature_scope_snapshot' => $package->feature_scope ?? [],
                    'feature_entitlements_snapshot' => $package->feature_entitlements ?? [],
                    'description' => $package->name.' · Assisted onboarding (one-time)',
                    'quantity' => 1,
                    'unit_price' => $price,
                    'total' => $price,
                ];
            }

            if (count($lineItems) > 0) {
                $subtotal = array_sum(array_column($lineItems, 'total'));
                $invoice = BillingInvoice::query()->create([
                    'tenant_id' => $tenant->id,
                    'tenant_subscription_id' => $subscription?->id,
                    'invoice_number' => 'JWA-'.now()->format('Ym').'-'.Str::upper(Str::random(6)),
                    'status' => 'unpaid',
                    'currency' => $invoiceCurrency,
                    'subtotal' => $subtotal,
                    'discount_total' => 0,
                    'total' => $subtotal,
                    'line_items' => $lineItems,
                    'issued_at' => today(),
                    'due_at' => today()->addDays(7),
                    'notes' => $subscription && $onboardingRequest
                        ? 'Initial subscription plus optional one-time assisted onboarding. The onboarding fee will not recur on subscription renewal.'
                        : ($subscription ? 'Initial subscription invoice. Access activates after manual payment verification.' : 'One-time assisted onboarding selected during registration. Separate from subscription billing.'),
                ]);

                if ($onboardingRequest) {
                    AuditEvent::query()->create([
                        'tenant_id' => $tenant->id,
                        'actor_user_id' => $user->id,
                        'event' => 'tenant.assisted_onboarding.invoice_created',
                        'subject_type' => 'billing_invoice',
                        'subject_id' => $invoice->id,
                        'ip_address' => $request->ip(),
                        'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                        'metadata' => ['package_id' => $package->id, 'onboarding_request_id' => $onboardingRequest->id, 'package_name' => $package->name, 'amount' => (float) $package->price, 'currency' => $invoiceCurrency, 'source' => 'registration'],
                        'created_at' => now(),
                    ]);
                }

                if ($subscription) {
                    AuditEvent::query()->create([
                        'tenant_id' => $tenant->id,
                        'actor_user_id' => $user->id,
                        'event' => 'tenant.subscription.invoice_created',
                        'subject_type' => 'billing_invoice',
                        'subject_id' => $invoice->id,
                        'ip_address' => $request->ip(),
                        'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                        'metadata' => ['subscription_id' => $subscription->id, 'plan_id' => $subscription->subscription_plan_id, 'billing_cycle' => $subscription->billing_cycle, 'amount' => (float) $invoice->total, 'currency' => $invoiceCurrency, 'includes_one_time_onboarding' => (bool) $onboardingRequest],
                        'created_at' => now(),
                    ]);
                }
            }
            return [$user, $tenant];
        });

        // Database defaults are not guaranteed to be hydrated on the newly inserted model.
        // Refresh before seeding the session token so registration starts at the persisted version.
        $user->refresh();
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put('auth_session_version', (int) $user->auth_session_version);
        $user->sendEmailVerificationNotification();
        $request->session()->put('current_tenant_id', (string) $tenant->getKey());

        return redirect()->route('verification.notice');
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect()->route('login');
    }
}
