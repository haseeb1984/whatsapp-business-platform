<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PlatformMfaController;
use App\Http\Middleware\EnsurePlatformMfa;
use App\Http\Middleware\EnforceSessionVersion;
use App\Http\Controllers\BusinessProfileController;
use App\Http\Controllers\BusinessDataExportController;
use App\Http\Controllers\BusinessDataGovernanceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Platform\DashboardController as PlatformDashboardController;
use App\Http\Controllers\Platform\InternalWorkspaceController;
use App\Http\Controllers\Platform\OnboardingPackageController;
use App\Http\Controllers\Platform\AssistedOnboardingAdminController;
use App\Http\Controllers\SupportAccessController;
use App\Http\Controllers\AssistedOnboardingController;
use App\Http\Controllers\BusinessHoursController;
use App\Http\Controllers\BusinessHolidayController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\RestaurantTableController;
use App\Http\Controllers\RestaurantReservationController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\TenantInvitationController;
use App\Http\Controllers\TenantMembershipController;
use App\Http\Controllers\StaffWorkingHoursController;
use App\Http\Controllers\FaqController;
use App\Http\Controllers\WhatsAppConnectionController;
use App\Http\Controllers\ConversationController;
use App\Http\Controllers\WhatsAppMediaController;
use App\Http\Controllers\ProfessionalServiceLeadController;
use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\BookingPolicyController;
use App\Http\Controllers\StaffAvailabilityExceptionController;
use App\Http\Controllers\GoogleCalendarConnectionController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\NotificationPreferencesController;
use App\Http\Controllers\NotificationInboxController;
use App\Http\Controllers\AiProviderSettingsController;
use App\Http\Controllers\SmtpSettingsController;
use App\Models\OnboardingPackage;
use App\Models\SubscriptionPlan;
use App\Http\Controllers\Platform\SubscriptionPlanController;
use App\Http\Controllers\Platform\BillingController;
use App\Http\Controllers\BillingPortalController;
use App\Http\Controllers\AssistedOnboardingPurchaseController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

Route::get('/about', fn () => Inertia::render('Public/Marketing', ['page' => 'about']))->name('public.about');
Route::get('/pricing', fn () => Inertia::render('Public/Marketing', ['page' => 'pricing', 'featureCatalogue' => config('subscription_features.catalogue', []), 'plans' => Schema::hasTable('subscription_plans') ? SubscriptionPlan::query()->where('is_active', true)->where('is_public', true)->orderBy('sort_order')->get(['id', 'name', 'description', 'currency', 'monthly_price', 'yearly_price', 'features', 'feature_entitlements', 'is_contact_sales']) : []]))->name('public.pricing');
Route::get('/contact', fn () => Inertia::render('Public/Marketing', ['page' => 'contact']))->name('public.contact');
Route::get('/terms', fn () => Inertia::render('Public/Marketing', ['page' => 'terms']))->name('public.terms');
Route::get('/privacy', fn () => Inertia::render('Public/Marketing', ['page' => 'privacy']))->name('public.privacy');

Route::get('/onboarding-pricing', function () { return Inertia::render('Public/OnboardingPricing', ['packages' => OnboardingPackage::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'name', 'description', 'price', 'currency', 'features', 'feature_scope', 'feature_entitlements']), 'featureCatalogue' => config('subscription_features.onboarding_catalogue', []), 'productFeatureCatalogue' => config('subscription_features.catalogue', [])]); })->name('public.onboarding-pricing');
Route::get('/assisted-onboarding', [AssistedOnboardingController::class, 'create'])->name('public.assisted-onboarding.create');
Route::post('/assisted-onboarding', [AssistedOnboardingController::class, 'store'])->middleware('throttle:5,60')->name('public.assisted-onboarding.store');

Route::get('/health/ready', ReadinessController::class)->middleware('throttle:30,1')->name('health.ready');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'sendResetLink'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'showResetPassword'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1')->name('password.update');
});

Route::get('/', function (Request $request) {
    if (! $request->user()) {
        return Inertia::render('Public/Marketing', ['page' => 'home']);
    }

    $tenantId = $request->session()->get('current_tenant_id');
    $hasActiveMembership = is_string($tenantId) && $request->user()->tenants()
        ->wherePivot('status', 'active')
        ->where('tenants.status', 'active')
        ->where('tenants.id', $tenantId)
        ->exists();

    if ($hasActiveMembership) {
        return redirect()->route('dashboard');
    }

    $request->session()->forget('current_tenant_id');

    return redirect()->route('workspaces.index');
})->middleware(EnsurePlatformMfa::class);

Route::middleware(['auth', 'auth.session', EnforceSessionVersion::class, EnsurePlatformMfa::class])->group(function (): void {
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:10,1'])
        ->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::get('/platform/mfa/setup', [PlatformMfaController::class, 'setup'])->name('platform.mfa.setup');
    Route::post('/platform/mfa/setup', [PlatformMfaController::class, 'confirmSetup'])->middleware('throttle:5,1')->name('platform.mfa.setup.confirm');
    Route::get('/platform/mfa/challenge', [PlatformMfaController::class, 'challenge'])->name('platform.mfa.challenge');
    Route::post('/platform/mfa/challenge', [PlatformMfaController::class, 'verifyChallenge'])->middleware('throttle:5,1')->name('platform.mfa.challenge.verify');
    Route::get('/platform/mfa/recovery-codes', [PlatformMfaController::class, 'recovery'])->name('platform.mfa.recovery');

    Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::post('/workspaces/switch', [WorkspaceController::class, 'switch'])->middleware('throttle:20,1')->name('workspaces.switch');
    Route::middleware(['verified', 'platform.admin', 'audit'])->group(function (): void {
        Route::get('/platform', [PlatformDashboardController::class, 'index'])->name('platform.dashboard');
        Route::get('/platform/internal-workspace', [InternalWorkspaceController::class, 'index'])->name('platform.internal-workspace.index');
        Route::post('/platform/internal-workspace', [InternalWorkspaceController::class, 'store'])->middleware('throttle:3,60')->name('platform.internal-workspace.store');
        Route::get('/platform/onboarding-packages', [OnboardingPackageController::class, 'index'])->name('platform.onboarding-packages.index');
        Route::post('/platform/onboarding-packages', [OnboardingPackageController::class, 'store'])->middleware('throttle:20,1')->name('platform.onboarding-packages.store');
        Route::get('/platform/subscription-plans', [SubscriptionPlanController::class, 'index'])->name('platform.subscription-plans.index');
        Route::get('/platform/billing', [BillingController::class, 'index'])->name('platform.billing.index');
        Route::post('/platform/billing/invoices', [BillingController::class, 'createInvoice'])->middleware('throttle:20,1')->name('platform.billing.invoices.store');
        Route::post('/platform/billing/payment-methods', [BillingController::class, 'storeMethod'])->middleware('throttle:20,1')->name('platform.billing.methods.store');
        Route::put('/platform/billing/payment-methods/{method}', [BillingController::class, 'updateMethod'])->middleware('throttle:20,1')->name('platform.billing.methods.update');
        Route::post('/platform/billing/payments/{payment}/review', [BillingController::class, 'reviewPayment'])->middleware('throttle:30,1')->name('platform.billing.payments.review');
        Route::get('/platform/billing/payments/{payment}/receipt', [BillingController::class, 'downloadReceipt'])->name('platform.billing.payments.receipt');
        Route::post('/platform/subscription-plans', [SubscriptionPlanController::class, 'store'])->middleware('throttle:20,1')->name('platform.subscription-plans.store');
        Route::put('/platform/subscription-plans/{plan}', [SubscriptionPlanController::class, 'update'])->middleware('throttle:20,1')->name('platform.subscription-plans.update');
        Route::put('/platform/onboarding-packages/{package}', [OnboardingPackageController::class, 'update'])->middleware('throttle:20,1')->name('platform.onboarding-packages.update');
        Route::get('/platform/assisted-onboarding', [AssistedOnboardingAdminController::class, 'index'])->name('platform.assisted-onboarding.index');
        Route::get('/platform/support-access', [SupportAccessController::class, 'platformIndex'])->name('platform.support-access.index');
        Route::get('/platform/support-access/{grant}/diagnostics', [SupportAccessController::class, 'diagnostics'])->middleware('throttle:20,1')->name('platform.support-access.diagnostics');
        Route::post('/platform/support-access/{grant}/approve', [SupportAccessController::class, 'approve'])->middleware('throttle:10,1')->name('platform.support-access.approve');
        Route::post('/platform/support-access/{grant}/reject', [SupportAccessController::class, 'reject'])->middleware('throttle:10,1')->name('platform.support-access.reject');
        Route::post('/platform/support-access/{grant}/revoke', [SupportAccessController::class, 'platformRevoke'])->middleware('throttle:10,1')->name('platform.support-access.revoke');
        Route::put('/platform/assisted-onboarding/{onboardingRequest}', [AssistedOnboardingAdminController::class, 'update'])->middleware('throttle:20,1')->name('platform.assisted-onboarding.update');
        Route::post('/platform/tenants/{tenant}/suspend', [PlatformDashboardController::class, 'suspendTenant'])->middleware('throttle:10,1')->name('platform.tenants.suspend');
        Route::post('/platform/tenants/{tenant}/reactivate', [PlatformDashboardController::class, 'reactivateTenant'])->middleware('throttle:10,1')->name('platform.tenants.reactivate');
        Route::get('/platform/tenants/export', [PlatformDashboardController::class, 'exportTenants'])->name('platform.tenants.export');
    });
});

Route::middleware(['auth', 'auth.session', EnforceSessionVersion::class, EnsurePlatformMfa::class, 'verified'])->group(function (): void {
    Route::get('/invitations/{token}', [TenantInvitationController::class, 'show'])->middleware('throttle:20,1')->name('invitations.show');
    Route::post('/invitations/{token}/accept', [TenantInvitationController::class, 'accept'])->middleware('throttle:10,1')->name('invitations.accept');
});

Route::middleware(['auth', 'auth.session', EnforceSessionVersion::class, EnsurePlatformMfa::class, 'verified', 'tenant', 'subscription.access'])->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::middleware(['tenant.role:business_admin', 'audit'])->group(function (): void {
        Route::get('/business/billing', [AssistedOnboardingPurchaseController::class, 'index'])->name('business.billing.index');
        Route::post('/business/billing/assisted-onboarding', [AssistedOnboardingPurchaseController::class, 'purchase'])->middleware('throttle:5,60')->name('business.billing.assisted-onboarding.purchase');
        Route::post('/business/billing/subscriptions', [AssistedOnboardingPurchaseController::class, 'purchaseSubscription'])->middleware('throttle:5,60')->name('business.billing.subscriptions.purchase');
        Route::post('/business/billing/subscriptions/cancel', [AssistedOnboardingPurchaseController::class, 'cancelSubscription'])->middleware('throttle:3,60')->name('business.billing.subscriptions.cancel');
        Route::post('/business/billing/invoices/{invoice}/payments', [BillingPortalController::class, 'submitPayment'])->middleware('throttle:10,60')->name('business.billing.payments.store');
        Route::get('/business/support-access', [SupportAccessController::class, 'tenantIndex'])->name('business.support-access.index');
        Route::post('/business/support-access', [SupportAccessController::class, 'requestAccess'])->middleware('throttle:5,60')->name('business.support-access.request');
        Route::post('/business/support-access/{grant}/revoke', [SupportAccessController::class, 'tenantRevoke'])->middleware('throttle:10,1')->name('business.support-access.revoke');
        Route::get('/business/profile', [BusinessProfileController::class, 'edit'])->name('business.profile.edit');
        Route::get('/business/data-export', BusinessDataExportController::class)->middleware('throttle:3,60')->name('business.data-export');
        Route::get('/business/data-governance', [BusinessDataGovernanceController::class, 'index'])->name('business.data-governance.index');
        Route::post('/business/data-governance/holds', [BusinessDataGovernanceController::class, 'storeHold'])->middleware('throttle:20,1')->name('business.data-governance.holds.store');
        Route::delete('/business/data-governance/holds/{holdId}', [BusinessDataGovernanceController::class, 'releaseHold'])->middleware('throttle:20,1')->name('business.data-governance.holds.release');
        Route::post('/business/data-governance/deletion-requests', [BusinessDataGovernanceController::class, 'storeDeletionRequest'])->middleware('throttle:10,60')->name('business.data-governance.deletions.store');
        Route::delete('/business/data-governance/deletion-requests/{requestId}', [BusinessDataGovernanceController::class, 'cancelDeletionRequest'])->middleware('throttle:10,60')->name('business.data-governance.deletions.cancel');
        Route::put('/business/profile', [BusinessProfileController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.profile.update');
        Route::get('/business/hours', [BusinessHoursController::class, 'edit'])->name('business.hours.edit');
        Route::put('/business/hours', [BusinessHoursController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.hours.update');
        Route::get('/business/holidays', [BusinessHolidayController::class, 'index'])->name('business.holidays.index');
        Route::post('/business/holidays', [BusinessHolidayController::class, 'store'])->middleware('throttle:tenant-admin-write')->name('business.holidays.store');
        Route::put('/business/holidays/{holiday}', [BusinessHolidayController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.holidays.update');
        Route::delete('/business/holidays/{holiday}', [BusinessHolidayController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.holidays.destroy');
        Route::middleware('business.type:salon_beauty,professional_services,clinic')->group(function (): void {
            Route::get('/business/services', [ServiceController::class, 'index'])->name('business.services.index');
            Route::post('/business/services', [ServiceController::class, 'store'])->middleware('throttle:tenant-admin-write')->name('business.services.store');
            Route::put('/business/services/{service}', [ServiceController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.services.update');
            Route::delete('/business/services/{service}', [ServiceController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.services.destroy');
        });
        Route::middleware('business.type:restaurant')->group(function (): void {
            Route::get('/business/restaurant-reservations', [RestaurantReservationController::class, 'index'])->name('business.restaurant-reservations.index');
            Route::get('/business/kitchen', [OrderController::class, 'kitchenQueue'])->name('business.kitchen.index');
            Route::post('/business/restaurant-reservations/{reservationId}/confirm', [RestaurantReservationController::class, 'confirm'])->middleware('throttle:20,1')->name('business.restaurant-reservations.confirm');
            Route::post('/business/restaurant-reservations/{reservationId}/cancel', [RestaurantReservationController::class, 'cancel'])->middleware('throttle:20,1')->name('business.restaurant-reservations.cancel');
            Route::get('/business/restaurant-tables', [RestaurantTableController::class, 'index'])->name('business.restaurant-tables.index');
            Route::post('/business/restaurant-tables', [RestaurantTableController::class, 'store'])->middleware('throttle:tenant-admin-write')->name('business.restaurant-tables.store');
            Route::put('/business/restaurant-tables/{restaurantTable}', [RestaurantTableController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.restaurant-tables.update');
            Route::delete('/business/restaurant-tables/{restaurantTable}', [RestaurantTableController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.restaurant-tables.destroy');
        });
        Route::middleware('business.type:retail,restaurant')->group(function (): void {
            Route::get('/business/products', [ProductController::class, 'index'])->name('business.products.index');
            Route::post('/business/products', [ProductController::class, 'store'])->middleware('throttle:tenant-admin-write')->name('business.products.store');
            Route::put('/business/products/{product}', [ProductController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.products.update');
            Route::delete('/business/products/{product}', [ProductController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.products.destroy');
            Route::post('/business/products/{product}/inventory-adjustments', [InventoryController::class, 'adjust'])->middleware('throttle:30,1')->name('business.products.inventory-adjustments.store');
            Route::post('/business/orders/{order}/items/{item}/returns', [InventoryController::class, 'returnItem'])->middleware('throttle:20,1')->name('business.orders.items.returns.store');
            Route::get('/business/orders', [OrderController::class, 'index'])->name('business.orders.index');
            Route::patch('/business/orders/{order}/status', [OrderController::class, 'updateStatus'])->middleware('throttle:tenant-admin-write')->name('business.orders.status');
            Route::patch('/business/orders/{order}/items', [OrderController::class, 'updateItems'])->middleware('throttle:20,1')->name('business.orders.items.update');
            Route::patch('/business/orders/{order}/items/{item}/kitchen-status', [OrderController::class, 'updateKitchenItemStatus'])->middleware('throttle:30,1')->name('business.orders.items.kitchen-status');
            Route::patch('/business/orders/{order}/delivery-fee', [OrderController::class, 'updateDeliveryFee'])->middleware('throttle:tenant-admin-write')->name('business.orders.delivery-fee');
        });
        Route::middleware('business.type:salon_beauty,professional_services,clinic')->group(function (): void {
            Route::get('/business/staff', [StaffController::class, 'index'])->name('business.staff.index');
        });
        Route::post('/business/invitations', [TenantInvitationController::class, 'store'])->middleware('throttle:10,1')->name('business.invitations.store');
        Route::delete('/business/invitations/{invitation}', [TenantInvitationController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.invitations.destroy');
        Route::patch('/business/members/{user}/role', [TenantMembershipController::class, 'updateRole'])->middleware('throttle:tenant-admin-write')->name('business.members.role');
        Route::post('/business/members/{user}/suspend', [TenantMembershipController::class, 'suspend'])->middleware('throttle:tenant-admin-write')->name('business.members.suspend');
        Route::post('/business/members/{user}/reactivate', [TenantMembershipController::class, 'reactivate'])->middleware('throttle:tenant-admin-write')->name('business.members.reactivate');
        Route::delete('/business/members/{user}', [TenantMembershipController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.members.destroy');
        Route::middleware('business.type:salon_beauty,professional_services,clinic')->group(function (): void {
            Route::post('/business/staff', [StaffController::class, 'store'])->middleware('throttle:tenant-admin-write')->name('business.staff.store');
            Route::put('/business/staff/{staff}', [StaffController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.staff.update');
            Route::delete('/business/staff/{staff}', [StaffController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.staff.destroy');
            Route::get('/business/staff/{staff}/hours', [StaffWorkingHoursController::class, 'edit'])->name('business.staff.hours.edit');
            Route::put('/business/staff/{staff}/hours', [StaffWorkingHoursController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.staff.hours.update');
        });
        Route::get('/business/faqs', [FaqController::class, 'index'])->name('business.faqs.index');
        Route::post('/business/faqs', [FaqController::class, 'store'])->middleware('throttle:tenant-admin-write')->name('business.faqs.store');
        Route::put('/business/faqs/{faq}', [FaqController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.faqs.update');
        Route::delete('/business/faqs/{faq}', [FaqController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.faqs.destroy');
        Route::get('/business/integrations/email', [SmtpSettingsController::class, 'index'])->name('business.integrations.email.index');
        Route::put('/business/integrations/email/smtp', [SmtpSettingsController::class, 'update'])->middleware('throttle:10,1')->name('business.integrations.email.smtp.update');
        Route::post('/business/integrations/email/smtp/test', [SmtpSettingsController::class, 'test'])->middleware('throttle:3,1')->name('business.integrations.email.smtp.test');
        Route::delete('/business/integrations/email/smtp', [SmtpSettingsController::class, 'destroy'])->middleware('throttle:5,1')->name('business.integrations.email.smtp.destroy');
        Route::get('/business/integrations/ai', [AiProviderSettingsController::class, 'index'])->name('business.integrations.ai.index');
        Route::put('/business/integrations/ai/groq', [AiProviderSettingsController::class, 'update'])->middleware('throttle:10,1')->name('business.integrations.ai.groq.update');
        Route::post('/business/integrations/ai/groq/test', [AiProviderSettingsController::class, 'test'])->middleware('throttle:5,1')->name('business.integrations.ai.groq.test');
        Route::delete('/business/integrations/ai/groq', [AiProviderSettingsController::class, 'destroy'])->middleware('throttle:5,1')->name('business.integrations.ai.groq.destroy');
        Route::middleware('business.type:salon_beauty,professional_services,clinic')->group(function (): void {
            Route::get('/business/calendar', [GoogleCalendarConnectionController::class, 'index'])->name('business.calendar.index');
            Route::get('/business/calendar/calendars', [GoogleCalendarConnectionController::class, 'calendars'])->name('business.calendar.calendars');
            Route::put('/business/calendar/default', [GoogleCalendarConnectionController::class, 'updateDefaultCalendar'])->middleware('throttle:20,1')->name('business.calendar.default.update');
            Route::put('/business/calendar/staff/{staff}', [GoogleCalendarConnectionController::class, 'updateStaffCalendar'])->middleware('throttle:20,1')->name('business.calendar.staff.update');
            Route::get('/business/calendar/connect', [GoogleCalendarConnectionController::class, 'connect'])->middleware('throttle:5,1')->name('business.calendar.connect');
            Route::get('/business/calendar/callback', [GoogleCalendarConnectionController::class, 'callback'])->middleware('throttle:10,1')->name('business.calendar.callback');
            Route::delete('/business/calendar', [GoogleCalendarConnectionController::class, 'disconnect'])->middleware('throttle:5,1')->name('business.calendar.disconnect');
        });
        Route::get('/business/whatsapp', [WhatsAppConnectionController::class, 'index'])->name('business.whatsapp.index');
        Route::post('/business/whatsapp', [WhatsAppConnectionController::class, 'store'])->middleware('throttle:10,1')->name('business.whatsapp.store');
        Route::post('/business/whatsapp/embedded-signup', [WhatsAppConnectionController::class, 'embeddedSignup'])->middleware('throttle:3,1')->name('business.whatsapp.embedded-signup');
        Route::put('/business/whatsapp/{connection}', [WhatsAppConnectionController::class, 'update'])->middleware('throttle:10,1')->name('business.whatsapp.update');
        Route::post('/business/whatsapp/{connection}/verify', [WhatsAppConnectionController::class, 'verify'])->middleware('throttle:5,1')->name('business.whatsapp.verify');
        Route::post('/business/whatsapp/{connection}/templates/sync', [WhatsAppConnectionController::class, 'syncTemplates'])->middleware('throttle:5,1')->name('business.whatsapp.templates.sync');
        Route::delete('/business/whatsapp/{connection}', [WhatsAppConnectionController::class, 'destroy'])->middleware('throttle:5,1')->name('business.whatsapp.destroy');
    });
    Route::middleware(['tenant.role:business_admin,manager,staff', 'audit'])->group(function (): void {
        Route::get('/business/notifications', [NotificationPreferencesController::class, 'edit'])->name('business.notifications.edit');
        Route::put('/business/notifications', [NotificationPreferencesController::class, 'update'])->middleware('throttle:20,1')->name('business.notifications.update');
        Route::get('/business/notifications/inbox', [NotificationInboxController::class, 'index'])->name('business.notifications.inbox');
        Route::post('/business/notifications/read-all', [NotificationInboxController::class, 'markAllRead'])->middleware('throttle:20,1')->name('business.notifications.read-all');
        Route::post('/business/notifications/{notification}/read', [NotificationInboxController::class, 'markRead'])->middleware('throttle:30,1')->name('business.notifications.read');
        Route::get('/conversations', [ConversationController::class, 'index'])->name('conversations.index');
        Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])->name('conversations.show');
        Route::get('/conversations/{conversation}/messages/{message}/media', [WhatsAppMediaController::class, 'show'])->middleware('throttle:60,1')->name('conversations.messages.media');
        Route::put('/conversations/{conversation}/labels', [ConversationController::class, 'updateLabels'])->middleware('throttle:tenant-admin-write')->name('conversations.labels.update');
        Route::post('/conversations/{conversation}/take', [ConversationController::class, 'take'])->middleware('throttle:tenant-admin-write')->name('conversations.take');
        Route::post('/conversations/{conversation}/release', [ConversationController::class, 'release'])->middleware('throttle:tenant-admin-write')->name('conversations.release');
        Route::post('/conversations/{conversation}/handover', [ConversationController::class, 'requestHandover'])->middleware('throttle:tenant-admin-write')->name('conversations.handover');
        Route::post('/conversations/{conversation}/reply', [ConversationController::class, 'reply'])->middleware('throttle:60,1')->name('conversations.reply');
        Route::post('/conversations/{conversation}/notes', [ConversationController::class, 'addNote'])->middleware('throttle:30,1')->name('conversations.notes.store');
        Route::middleware('tenant.role:business_admin,manager')->group(function (): void {
            Route::post('/conversations/{conversation}/messages/{message}/delivery-review', [ConversationController::class, 'reconcileUnknownDelivery'])->middleware('throttle:tenant-admin-write')->name('conversations.messages.delivery-review');
        });
        Route::middleware('business.type:professional_services')->group(function (): void {
            Route::get('/business/leads', [ProfessionalServiceLeadController::class, 'index'])->name('business.leads.index');
            Route::post('/business/leads/{lead}/assignment', [ProfessionalServiceLeadController::class, 'assign'])->middleware('throttle:tenant-admin-write')->name('business.leads.assign');
            Route::post('/business/leads/{lead}/status', [ProfessionalServiceLeadController::class, 'updateStatus'])->middleware('throttle:tenant-admin-write')->name('business.leads.status');
            Route::post('/business/leads/{lead}/proposals', [ProfessionalServiceLeadController::class, 'createProposal'])->middleware('throttle:tenant-admin-write')->name('business.leads.proposals.create');
            Route::post('/business/proposals/{proposal}/approve', [ProfessionalServiceLeadController::class, 'approveProposal'])->middleware('throttle:tenant-admin-write')->name('business.proposals.approve');
            Route::post('/business/proposals/{proposal}/send', [ProfessionalServiceLeadController::class, 'sendProposal'])->middleware('throttle:tenant-admin-write')->name('business.proposals.send');
            Route::post('/business/proposals/{proposal}/reconcile', [ProfessionalServiceLeadController::class, 'reconcileProposalDelivery'])->middleware('throttle:tenant-admin-write')->name('business.proposals.reconcile');
        });
        Route::middleware('business.type:salon_beauty,professional_services,clinic')->group(function (): void {
            Route::get('/business/appointments', [AppointmentController::class, 'index'])->name('business.appointments.index');
            Route::get('/business/appointments/availability', [AppointmentController::class, 'availability'])->name('business.appointments.availability');
            Route::post('/business/appointments/holds', [AppointmentController::class, 'createHold'])->middleware('throttle:30,1')->name('business.appointments.holds.store');
            Route::post('/business/appointments/{appointment}/cancel-hold', [AppointmentController::class, 'cancelHold'])->middleware('throttle:30,1')->name('business.appointments.holds.cancel');
        });
        Route::middleware(['tenant.role:business_admin', 'business.type:salon_beauty,professional_services,clinic,restaurant'])->group(function (): void {
            Route::get('/business/appointments/policy', [BookingPolicyController::class, 'edit'])->name('business.appointments.policy.edit');
            Route::put('/business/appointments/policy', [BookingPolicyController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.appointments.policy.update');
        });
    Route::middleware(['tenant.role:business_admin', 'business.type:salon_beauty,professional_services,clinic'])->group(function (): void {
            Route::post('/business/appointments/{appointment}/confirm-calendar', [AppointmentController::class, 'confirmCalendar'])->middleware('throttle:10,1')->name('business.appointments.confirm-calendar');
            Route::post('/business/appointments/{appointment}/cancel', [AppointmentController::class, 'cancelConfirmed'])->middleware('throttle:10,1')->name('business.appointments.cancel');
            Route::post('/business/appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule'])->middleware('throttle:10,1')->name('business.appointments.reschedule');
            Route::get('/business/staff/{staff}/exceptions', [StaffAvailabilityExceptionController::class, 'index'])->name('business.staff.exceptions.index');
            Route::post('/business/staff/{staff}/exceptions', [StaffAvailabilityExceptionController::class, 'store'])->middleware('throttle:tenant-admin-write')->name('business.staff.exceptions.store');
            Route::put('/business/staff/{staff}/exceptions/{exception}', [StaffAvailabilityExceptionController::class, 'update'])->middleware('throttle:tenant-admin-write')->name('business.staff.exceptions.update');
            Route::delete('/business/staff/{staff}/exceptions/{exception}', [StaffAvailabilityExceptionController::class, 'destroy'])->middleware('throttle:tenant-admin-write')->name('business.staff.exceptions.destroy');
        });
        Route::middleware('tenant.role:business_admin')->group(function (): void {
            Route::put('/conversations/{conversation}/assign', [ConversationController::class, 'assign'])->middleware('throttle:tenant-admin-write')->name('conversations.assign');
            Route::post('/conversations/{conversation}/close', [ConversationController::class, 'close'])->middleware('throttle:tenant-admin-write')->name('conversations.close');
            Route::post('/conversations/{conversation}/reopen', [ConversationController::class, 'reopen'])->middleware('throttle:tenant-admin-write')->name('conversations.reopen');
        });
    });
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
});
