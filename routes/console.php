<?php

use App\Jobs\ProcessMetaWebhookEvent;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\DB;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\BillingInvoice;
use Illuminate\Support\Str;
use App\Services\Booking\AppointmentLifecycleService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;


Artisan::command('platform:preflight {--strict}', function (): int {
    $databaseConnected = false;
    $migrationTableExists = false;
    $migrationsCurrent = false;
    $pendingMigrationNames = [];

    try {
        $connection = DB::connection('pgsql');
        $connection->select('SELECT 1');
        $databaseConnected = true;

        $migrationTable = (string) config('database.migrations.table', 'migrations');
        $migrationTableExists = $connection->getSchemaBuilder()->hasTable($migrationTable);

        if ($migrationTableExists) {
            $appliedMigrations = $connection->table($migrationTable)->pluck('migration')->all();
            $availableMigrations = array_keys(app('migrator')->getMigrationFiles([database_path('migrations')]));
            $pendingMigrationNames = array_values(array_diff($availableMigrations, $appliedMigrations));
            $migrationsCurrent = $pendingMigrationNames === [];
        }
    } catch (\Throwable) {
        // Keep diagnostics secret-safe; never print connection strings or provider exceptions.
    }

    $checks = [
        'Live PostgreSQL connection succeeds' => $databaseConnected,
        'Database migrations table exists' => $migrationTableExists,
        'All release migrations are applied' => $migrationsCurrent,
        'PHP 8.3 or newer' => PHP_VERSION_ID >= 80300,
        'PDO PostgreSQL extension loaded' => extension_loaded('pdo_pgsql'),
        'cURL extension loaded' => extension_loaded('curl'),
        'OpenSSL extension loaded' => extension_loaded('openssl'),
        'Production environment selected' => config('app.env') === 'production',
        'APP_DEBUG disabled' => config('app.debug') === false,
        'APP_KEY configured' => is_string(config('app.key')) && trim((string) config('app.key')) !== '',
        'HTTPS application URL' => str_starts_with((string) config('app.url'), 'https://'),
        'PostgreSQL selected' => config('database.default') === 'pgsql',
        'PostgreSQL TLS required' => in_array(config('database.connections.pgsql.sslmode'), ['require', 'verify-ca', 'verify-full'], true),
        'Database queue selected' => config('queue.default') === 'database',
        'Queue dispatch after commit' => config('queue.connections.database.after_commit') === true,
        'Queue retry window exceeds delivery job timeout' => (int) config('queue.connections.database.retry_after', 0) > 30,
        'Failed-job storage configured' => config('queue.failed.driver') === 'database-uuids',
        'Session driver is persistent' => config('session.driver') !== 'array',
        'Cache driver supports scheduler locks' => config('cache.default') !== 'array',
        'Secure session cookies' => config('session.secure') === true,
        'Meta Graph API version configured' => is_string(config('services.meta.graph_api_version'))
            && preg_match('/^v\d+\.\d+$/', (string) config('services.meta.graph_api_version')) === 1,
        'Meta app and webhook credentials configured' => collect([
            config('services.meta.app_id'),
            config('services.meta.app_secret'),
            config('services.meta.webhook_verify_token'),
        ])->every(fn ($value): bool => is_string($value) && trim($value) !== ''),
        'Meta Embedded Signup configuration and token lifetime configured' => is_string(config('services.meta.embedded_signup_config_id'))
            && trim((string) config('services.meta.embedded_signup_config_id')) !== ''
            && (int) config('services.meta.embedded_signup_token_lifetime_days') >= 1
            && (int) config('services.meta.embedded_signup_token_lifetime_days') <= 60,
        'SMTP mail transport configured' => config('mail.default') === 'smtp'
            && is_string(config('mail.mailers.smtp.host'))
            && trim((string) config('mail.mailers.smtp.host')) !== ''
            && filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false,
        'Groq API key configured' => is_string(config('services.groq.api_key')) && trim((string) config('services.groq.api_key')) !== '',
        'Google Calendar OAuth configured' => collect([
            config('services.google.client_id'),
            config('services.google.client_secret'),
            config('services.google.redirect_uri'),
        ])->every(fn ($value): bool => is_string($value) && trim($value) !== ''),
        'Storage and bootstrap cache writable' => is_writable(storage_path()) && is_writable(base_path('bootstrap/cache')),
    ];

    $failed = 0;
    foreach ($checks as $label => $passed) {
        $this->line(($passed ? '<fg=green>PASS</>' : '<fg=yellow>WARN</>').' '.$label);
        if (! $passed) {
            $failed++;
        }
    }

    if ($pendingMigrationNames !== []) {
        $this->newLine();
        $this->warn(count($pendingMigrationNames).' pending migration(s) detected. No schema changes were applied:');
        foreach ($pendingMigrationNames as $migration) {
            $this->line(' - '.$migration);
        }
    }

    $this->newLine();
    $this->info(count($checks).' checks completed; '.$failed.' warning(s).');

    if ($failed > 0 && $this->option('strict')) {
        $this->error('Production preflight failed. Resolve every warning before deployment.');

        return self::FAILURE;
    }

    return self::SUCCESS;
})->purpose('Check production runtime configuration before deployment without exposing secrets');

Artisan::command('platform:about', function (): void {
    $this->info(config('app.name').' — WhatsApp Business Platform');
    $this->line('Environment: '.app()->environment());
    $this->line('Queue: '.config('queue.default'));
})->purpose('Display platform runtime configuration');

Artisan::command('appointments:expire-holds {--tenant=}', function (): int {
    $lifecycle = app(AppointmentLifecycleService::class);
    $tenantId = $this->option('tenant');
    $expired = 0;

    if (is_string($tenantId) && $tenantId !== '') {
        $expired = $lifecycle->expireHoldsForTenant($tenantId, 100);
    } else {
        Tenant::query()
            ->where('status', 'active')
            ->orderBy('id')
            ->chunkById(100, function ($tenants) use ($lifecycle, &$expired): void {
                foreach ($tenants as $tenant) {
                    $expired += $lifecycle->expireHoldsForTenant($tenant->id, 100);
                }
            });
    }

    $this->info("Expired {$expired} appointment hold(s).");

    return self::SUCCESS;
})->purpose('Expire overdue appointment holds in bounded tenant-scoped batches');


Artisan::command('appointments:dispatch-reminders {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $dispatched = 0;

    $dispatchForTenant = function (string $id) use (&$dispatched): void {
        \App\Support\Tenancy\TenantContext::runForTenant($id, function () use ($id, &$dispatched): void {
            if (! app(\App\Services\Billing\SubscriptionEntitlement::class)
                ->hasPaidAccess(app(\App\Support\Tenancy\TenantContext::class)->tenant())) {
                return;
            }

            $candidates = \App\Models\AppointmentReminder::query()
                ->where('scheduled_at', '<=', now())
                ->where(function ($query): void {
                    $query->where('status', 'pending')
                        ->orWhere(function ($queued): void {
                            $queued->where('status', 'queued')
                                ->where(function ($age): void {
                                    $age->whereNull('queued_at')->orWhere('queued_at', '<=', now()->subMinutes(10));
                                });
                        })
                        ->orWhere(function ($processing): void {
                            $processing->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(10));
                        })
                        ->orWhere(function ($failed): void {
                            // A queue-exhausted reminder is retryable only if no outbox
                            // message exists; an existing outbox row owns delivery and
                            // must never be duplicated by this recovery path.
                            $failed->where('status', 'failed')
                                ->where('last_error', 'queue_attempts_exhausted')
                                ->where('attempts', '<', 10)
                                ->whereNotExists(function ($messages): void {
                                    $messages->selectRaw('1')
                                        ->from('messages')
                                        ->whereColumn('messages.reminder_id', 'appointment_reminders.id');
                                });
                        });
                })
                ->orderBy('scheduled_at')
                ->limit(100)
                ->get(['id']);

            foreach ($candidates as $candidate) {
                $shouldDispatch = \Illuminate\Support\Facades\DB::transaction(function () use ($candidate): bool {
                    $reminder = \App\Models\AppointmentReminder::query()->lockForUpdate()->find($candidate->id);
                    if (! $reminder || $reminder->scheduled_at->isFuture()) {
                        return false;
                    }

                    $staleQueued = $reminder->status === 'queued'
                        && (! $reminder->queued_at || $reminder->queued_at->lessThanOrEqualTo(now()->subMinutes(10)));
                    $staleProcessing = $reminder->status === 'processing'
                        && $reminder->updated_at?->lessThanOrEqualTo(now()->subMinutes(10));
                    $safeFailedRetry = $reminder->status === 'failed'
                        && $reminder->last_error === 'queue_attempts_exhausted'
                        && $reminder->attempts < 10
                        && ! \\App\\Models\\Message::query()->where('reminder_id', $reminder->id)->exists();

                    if ($reminder->status === 'pending' || $staleQueued || $staleProcessing || $safeFailedRetry) {
                        $reminder->forceFill([
                            'status' => 'queued',
                            'queued_at' => now(),
                        ])->save();

                        return true;
                    }

                    return false;
                });

                if ($shouldDispatch) {
                    \App\Jobs\ProcessAppointmentReminder::dispatch($id, $candidate->id)->afterCommit();
                    $dispatched++;
                }
            }
        });
    };

    if (is_string($tenantId) && $tenantId !== '') {
        $dispatchForTenant($tenantId);
    } else {
        Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($dispatchForTenant): void {
            foreach ($tenants as $tenant) {
                $dispatchForTenant($tenant->id);
            }
        });
    }

    $this->info("Dispatched {$dispatched} appointment reminder job(s).");

    return self::SUCCESS;
})->purpose('Queue due appointment reminders in bounded tenant-scoped batches');


Artisan::command('messages:dispatch-pending {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $dispatched = 0;

    $dispatchForTenant = function (string $id) use (&$dispatched): void {
        \App\Support\Tenancy\TenantContext::runForTenant($id, function () use ($id, &$dispatched): void {
            $candidates = \App\Models\Message::query()
                ->where('direction', 'outbound')
                ->where('delivery_status', 'pending')
                ->where('updated_at', '<=', now()->subMinutes(5))
                ->orderBy('id')
                ->limit(100)
                ->get(['id']);

            foreach ($candidates as $candidate) {
                $shouldDispatch = \Illuminate\Support\Facades\DB::transaction(function () use ($candidate): bool {
                    $message = \App\Models\Message::query()->lockForUpdate()->find($candidate->id);
                    if (! $message || $message->direction !== 'outbound'
                        || $message->delivery_status !== 'pending'
                        || $message->updated_at?->greaterThan(now()->subMinutes(5))) {
                        return false;
                    }

                    // Refresh updated_at as a bounded dispatch lease. Duplicate queue
                    // deliveries remain safe because the worker atomically claims
                    // pending -> sending before it contacts Meta.
                    $message->touch();

                    return true;
                });

                if ($shouldDispatch) {
                    \App\Jobs\DeliverWhatsAppMessage::dispatch($id, $candidate->id)->afterCommit();
                    $dispatched++;
                }
            }
        });
    };

    if (is_string($tenantId) && $tenantId !== '') {
        $dispatchForTenant($tenantId);
    } else {
        \App\Models\Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($dispatchForTenant): void {
            foreach ($tenants as $tenant) {
                $dispatchForTenant($tenant->id);
            }
        });
    }

    $this->info("Dispatched {$dispatched} pending outbound message(s).");

    return self::SUCCESS;
})->purpose('Recover durable outbound messages whose queue dispatch may have been interrupted');

Artisan::command('messages:reconcile-stale-outbound {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $reconciled = 0;

    $reconcileForTenant = function (string $id) use (&$reconciled): void {
        \App\Support\Tenancy\TenantContext::runForTenant($id, function () use (&$reconciled): void {
            $candidates = \App\Models\Message::query()
                ->where('direction', 'outbound')
                ->where('delivery_status', 'sending')
                ->where('updated_at', '<=', now()->subMinutes(10))
                ->orderBy('id')
                ->limit(100)
                ->get(['id']);

            foreach ($candidates as $candidate) {
                \Illuminate\Support\Facades\DB::transaction(function () use ($candidate, &$reconciled): void {
                    $message = \App\Models\Message::query()->lockForUpdate()->find($candidate->id);
                    if (! $message || $message->delivery_status !== 'sending'
                        || $message->updated_at?->greaterThan(now()->subMinutes(10))) {
                        return;
                    }

                    $metadata = $message->metadata ?? [];
                    $message->forceFill([
                        'delivery_status' => 'unknown',
                        'metadata' => array_merge($metadata, [
                            'delivery_error' => 'worker_terminated_after_delivery_started; automatic_resend_blocked',
                        ]),
                    ])->save();

                    if ($message->reminder_id !== null) {
                        \App\Models\AppointmentReminder::query()
                            ->whereKey($message->reminder_id)
                            ->where('status', 'processing')
                            ->update([
                                'status' => 'unknown',
                                'last_error' => 'delivery_worker_terminated; automatic_resend_blocked',
                            ]);
                    }

                    $reconciled++;
                });
            }
        });
    };

    if (is_string($tenantId) && $tenantId !== '') {
        $reconcileForTenant($tenantId);
    } else {
        \App\Models\Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($reconcileForTenant): void {
            foreach ($tenants as $tenant) {
                $reconcileForTenant($tenant->id);
            }
        });
    }

    $this->info("Marked {$reconciled} stale outbound message(s) as unknown; none were resent.");

    return self::SUCCESS;
})->purpose('Reconcile crashed outbound delivery workers without risking duplicate WhatsApp sends');

Artisan::command('appointments:reconcile-calendar-pending {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $dispatched = 0;

    $dispatchForTenant = function (string $id) use (&$dispatched): void {
        \App\Support\Tenancy\TenantContext::runForTenant($id, function () use ($id, &$dispatched): void {
            $candidates = \App\Models\Appointment::query()
                ->where('status', 'calendar_pending')
                ->whereIn('calendar_sync_status', ['pending', 'unknown'])
                ->where('updated_at', '<=', now()->subMinutes(10))
                ->orderBy('updated_at')
                ->limit(100)
                ->get(['id']);

            foreach ($candidates as $candidate) {
                $shouldDispatch = \Illuminate\Support\Facades\DB::transaction(function () use ($candidate): bool {
                    $appointment = \App\Models\Appointment::query()->lockForUpdate()->find($candidate->id);
                    if (! $appointment
                        || $appointment->status !== 'calendar_pending'
                        || ! in_array($appointment->calendar_sync_status, ['pending', 'unknown'], true)
                        || $appointment->updated_at?->greaterThan(now()->subMinutes(10))) {
                        return false;
                    }

                    // A ten-minute lease prevents every scheduler tick from flooding
                    // the queue. The worker reconciles by deterministic Google event ID.
                    $appointment->touch();

                    return true;
                });

                if ($shouldDispatch) {
                    \App\Jobs\SyncAppointmentCalendarEvent::dispatch($id, $candidate->id)->afterCommit();
                    $dispatched++;
                }
            }
        });
    };

    if (is_string($tenantId) && $tenantId !== '') {
        $dispatchForTenant($tenantId);
    } else {
        Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($dispatchForTenant): void {
            foreach ($tenants as $tenant) {
                $dispatchForTenant($tenant->id);
            }
        });
    }

    $this->info("Dispatched {$dispatched} stale Calendar synchronization job(s).");

    return self::SUCCESS;
})->purpose('Recover stale calendar-pending appointments through deterministic provider reconciliation');

Artisan::command('appointments:reconcile-calendar-deletions {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $dispatched = 0;

    $dispatchForTenant = function (string $id) use (&$dispatched): void {
        \\App\\Support\\Tenancy\\TenantContext::runForTenant($id, function () use ($id, &$dispatched): void {
            $candidates = \\App\\Models\\Appointment::query()
                ->where('status', 'confirmed')
                ->whereIn('calendar_sync_status', ['pending', 'unknown'])
                ->whereNotNull('external_event_id')
                ->where('updated_at', '<=', now()->subMinutes(10))
                ->whereHas('events', fn ($events) => $events->whereIn('event_type', [
                    'calendar_deletion_started',
                    'calendar_deletion_retried',
                    'calendar_deletion_unknown',
                ]))
                ->orderBy('updated_at')
                ->limit(100)
                ->get(['id']);

            foreach ($candidates as $candidate) {
                $shouldDispatch = \\Illuminate\\Support\\Facades\\DB::transaction(function () use ($candidate): bool {
                    $appointment = \\App\\Models\\Appointment::query()->lockForUpdate()->find($candidate->id);
                    if (! $appointment
                        || $appointment->status !== 'confirmed'
                        || ! in_array($appointment->calendar_sync_status, ['pending', 'unknown'], true)
                        || ! $appointment->external_event_id
                        || $appointment->updated_at?->greaterThan(now()->subMinutes(10))
                        || ! $appointment->events()->whereIn('event_type', [
                            'calendar_deletion_started',
                            'calendar_deletion_retried',
                            'calendar_deletion_unknown',
                        ])->exists()) {
                        return false;
                    }

                    // Lease the cancellation intent. The worker checks the provider
                    // event by its deterministic ID and treats an already-deleted
                    // event as success, so ambiguous deletes are safe to reconcile.
                    $appointment->touch();

                    return true;
                });

                if ($shouldDispatch) {
                    \\App\\Jobs\\ReconcileAppointmentCalendarDeletion::dispatch($id, $candidate->id)->afterCommit();
                    $dispatched++;
                }
            }
        });
    };

    if (is_string($tenantId) && $tenantId !== '') {
        $dispatchForTenant($tenantId);
    } else {
        Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($dispatchForTenant): void {
            foreach ($tenants as $tenant) {
                $dispatchForTenant($tenant->id);
            }
        });
    }

    $this->info("Dispatched {$dispatched} stale Calendar cancellation job(s).");

    return self::SUCCESS;
})->purpose('Recover ambiguous confirmed-appointment Calendar deletions without releasing the booking prematurely');

Artisan::command('appointments:reconcile-stale-reschedules {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $dispatched = 0;

    $dispatchForTenant = function (string $id) use (&$dispatched): void {
        \App\Support\Tenancy\TenantContext::runForTenant($id, function () use ($id, &$dispatched): void {
            $candidates = \App\Models\AppointmentReschedule::query()
                ->whereIn('status', ['pending', 'unknown'])
                ->where('updated_at', '<=', now()->subMinutes(10))
                ->orderBy('updated_at')
                ->limit(100)
                ->get(['id']);

            foreach ($candidates as $candidate) {
                $shouldDispatch = \Illuminate\Support\Facades\DB::transaction(function () use ($candidate): bool {
                    $snapshot = \App\Models\AppointmentReschedule::query()->find($candidate->id);
                    if (! $snapshot) {
                        return false;
                    }

                    // Match the appointment-before-reschedule lock order used by the
                    // reconciliation service to avoid lock inversion with workers.
                    $appointment = \App\Models\Appointment::query()
                        ->lockForUpdate()
                        ->find($snapshot->appointment_id);
                    if (! $appointment
                        || $appointment->status !== 'confirmed'
                        || ! in_array($appointment->calendar_sync_status, ['pending', 'unknown'], true)
                        || ! $appointment->external_event_id) {
                        return false;
                    }

                    $request = \App\Models\AppointmentReschedule::query()->lockForUpdate()->find($candidate->id);
                    if (! $request
                        || ! in_array($request->status, ['pending', 'unknown'], true)
                        || $request->updated_at?->greaterThan(now()->subMinutes(10))) {
                        return false;
                    }

                    // Lease the durable request so scheduler ticks do not flood the queue.
                    $request->touch();

                    return true;
                });

                if ($shouldDispatch) {
                    \App\Jobs\SyncAppointmentReschedule::dispatch($id, $candidate->id)->afterCommit();
                    $dispatched++;
                }
            }
        });
    };

    if (is_string($tenantId) && $tenantId !== '') {
        $dispatchForTenant($tenantId);
    } else {
        Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($dispatchForTenant): void {
            foreach ($tenants as $tenant) {
                $dispatchForTenant($tenant->id);
            }
        });
    }

    $this->info("Dispatched {$dispatched} stale appointment reschedule reconciliation job(s).");

    return self::SUCCESS;
})->purpose('Recover stale Google Calendar appointment reschedules without duplicate scheduler dispatches');

Artisan::command('ai-usage:prune {--days=}', function (): int {
    $configuredDays = (int) config('services.groq.usage_retention_days', 90);
    $requestedDays = $this->option('days');
    $retentionDays = max(30, min(365, is_numeric($requestedDays) ? (int) $requestedDays : $configuredDays));
    $cutoff = now()->subDays($retentionDays);
    $deleted = 0;

    do {
        $ids = DB::table('ai_usage_events')
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->limit(1000)
            ->pluck('id');

        if ($ids->isEmpty()) {
            break;
        }

        $deleted += DB::table('ai_usage_events')->whereIn('id', $ids)->delete();
    } while (true);

    $dailyDeleted = 0;
    $dailyCutoff = now()->subDays(400)->toDateString();
    do {
        $dailyIds = DB::table('ai_usage_daily')
            ->where('usage_date', '<', $dailyCutoff)
            ->orderBy('id')
            ->limit(1000)
            ->pluck('id');

        if ($dailyIds->isEmpty()) {
            break;
        }

        $dailyDeleted += DB::table('ai_usage_daily')->whereIn('id', $dailyIds)->delete();
    } while (true);

    $this->info("Pruned {$deleted} AI usage event(s) older than {$retentionDays} day(s) and {$dailyDeleted} daily counter(s) older than 400 days.");

    return self::SUCCESS;
})->purpose('Prune old metadata-only AI usage events in bounded batches');

Artisan::command('whatsapp:refresh-expiring-tokens {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $query = DB::table('whatsapp_connections')
        ->join('tenants', 'tenants.id', '=', 'whatsapp_connections.tenant_id')
        ->where('tenants.status', 'active')
        ->where('whatsapp_connections.status', 'active')
        ->whereNotNull('whatsapp_connections.access_token_expires_at')
        ->where('whatsapp_connections.access_token_expires_at', '<=', now()->addDays(7))
        ->orderBy('whatsapp_connections.id');

    if (is_string($tenantId) && $tenantId !== '') {
        $query->where('whatsapp_connections.tenant_id', $tenantId);
    }

    $refreshed = 0;
    $failed = 0;

    // Process every eligible connection in bounded keyset batches. A fixed
    // first-page limit can permanently starve later tenants when early tokens
    // repeatedly fail and remain the oldest expiring candidates.
    $query->select([
        'whatsapp_connections.id as connection_id',
        'whatsapp_connections.tenant_id',
    ])->chunkById(100, function ($candidates) use (&$refreshed, &$failed): void {
        foreach ($candidates as $candidate) {
            try {
                $wasRefreshed = \App\Support\Tenancy\TenantContext::runForTenant($candidate->tenant_id, function () use ($candidate): bool {
                    $connection = \App\Models\WhatsAppConnection::query()->find($candidate->connection_id);
                    if (! $connection || $connection->status !== 'active'
                        || ! $connection->access_token_expires_at
                        || $connection->access_token_expires_at->greaterThan(now()->addDays(7))) {
                        return false;
                    }

                    $rotated = app(\App\Services\Meta\MetaEmbeddedSignupService::class)
                        ->refreshSystemUserToken($connection);

                    $connection->forceFill([
                        'access_token' => $rotated['access_token'],
                        'access_token_expires_at' => $rotated['expires_at'],
                        'token_refresh_failed_at' => null,
                    ])->save();

                    return true;
                });

                if ($wasRefreshed) {
                    $refreshed++;
                }
            } catch (\Throwable) {
                // A tenant may be suspended after candidate selection. Record the
                // failure by both tenant and connection ID without reopening its
                // tenant context or touching another workspace's connection.
                DB::table('whatsapp_connections')
                    ->where('tenant_id', $candidate->tenant_id)
                    ->where('id', $candidate->connection_id)
                    ->update([
                        'token_refresh_failed_at' => now(),
                        'updated_at' => now(),
                    ]);
                $failed++;
            }
        }
    }, 'whatsapp_connections.id', 'connection_id');

    $this->info("Refreshed {$refreshed} WhatsApp business token(s); {$failed} refresh attempt(s) failed.");

    return $failed > 0 ? self::FAILURE : self::SUCCESS;
})->purpose('Refresh expiring tenant-owned WhatsApp business tokens before Meta invalidates them');
Schedule::command('whatsapp:refresh-expiring-tokens')
    ->dailyAt('02:45')
    ->withoutOverlapping();

Schedule::command('appointments:reconcile-calendar-pending')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('appointments:reconcile-calendar-deletions')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('appointments:reconcile-stale-reschedules')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('appointments:expire-holds')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('appointments:dispatch-reminders')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('messages:reconcile-stale-outbound')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('messages:dispatch-pending')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('webhooks:dispatch-pending {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $dispatched = 0;

    $query = DB::table('webhook_events')
        ->join('tenants', 'tenants.id', '=', 'webhook_events.tenant_id')
        ->where('tenants.status', 'active')
        ->where('webhook_events.status', 'pending')
        ->where('webhook_events.updated_at', '<=', now()->subMinute())
        ->orderBy('webhook_events.received_at')
        ->limit(100);

    if (is_string($tenantId) && $tenantId !== '') {
        $query->where('webhook_events.tenant_id', $tenantId);
    }

    $candidates = $query->get(['webhook_events.id']);

    foreach ($candidates as $candidate) {
        $eventId = (string) $candidate->id;
        $shouldDispatch = DB::transaction(function () use ($eventId): bool {
            $event = DB::table('webhook_events')->where('id', $eventId)->lockForUpdate()->first();

            if (! $event
                || $event->status !== 'pending'
                || ! $event->tenant_id
                || \Carbon\CarbonImmutable::parse($event->updated_at)->greaterThan(now()->subMinute())
                || ! Tenant::query()->whereKey($event->tenant_id)->where('status', 'active')->exists()) {
                return false;
            }

            // A one-minute lease recovers queue-dispatch failures without
            // re-enqueuing every pending event on every scheduler tick.
            DB::table('webhook_events')->where('id', $eventId)->update([
                'updated_at' => now(),
            ]);

            return true;
        });

        if ($shouldDispatch) {
            ProcessMetaWebhookEvent::dispatch($eventId)->afterCommit();
            $dispatched++;
        }
    }

    $this->info("Dispatched {$dispatched} pending webhook event(s).");

    return self::SUCCESS;
})->purpose('Recover pending Meta webhook events whose initial queue dispatch was interrupted');

Schedule::command('webhooks:dispatch-pending')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('webhooks:reconcile-stale-processing {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $dispatched = 0;

    $query = \Illuminate\Support\Facades\DB::table('webhook_events')
        ->join('tenants', 'tenants.id', '=', 'webhook_events.tenant_id')
        ->where('tenants.status', 'active')
        ->where('webhook_events.status', 'processing')
        ->where('webhook_events.updated_at', '<=', now()->subMinutes(10))
        ->orderBy('webhook_events.updated_at')
        ->limit(100);

    if (is_string($tenantId) && $tenantId !== '') {
        $query->where('webhook_events.tenant_id', $tenantId);
    }

    $candidates = $query->get(['webhook_events.id']);

    foreach ($candidates as $candidate) {
        $eventId = (string) $candidate->id;
        $shouldDispatch = \Illuminate\Support\Facades\DB::transaction(function () use ($eventId): bool {
            $event = \Illuminate\Support\Facades\DB::table('webhook_events')
                ->where('id', $eventId)
                ->lockForUpdate()
                ->first();

            if (! $event
                || $event->status !== 'processing'
                || \Carbon\CarbonImmutable::parse($event->updated_at)->greaterThan(now()->subMinutes(10))
                || ! $event->tenant_id
                || ! Tenant::query()->whereKey($event->tenant_id)->where('status', 'active')->exists()) {
                return false;
            }

            // The worker commits its attempt counter and processing lease before
            // opening the business-event transaction. A terminated worker can
            // therefore leave a durable processing row; reclaim it only after the
            // ten-minute lease expires, under this row lock, before redispatching.
            \Illuminate\Support\Facades\DB::table('webhook_events')
                ->where('id', $eventId)
                ->update([
                    'status' => 'pending',
                    'error_summary' => 'Recovered after a stale processing lease; queued for retry.',
                    'updated_at' => now(),
                ]);

            return true;
        });

        if ($shouldDispatch) {
            \App\Jobs\ProcessMetaWebhookEvent::dispatch($eventId)->afterCommit();
            $dispatched++;
        }
    }

    $this->info("Requeued {$dispatched} stale webhook event(s).");

    return self::SUCCESS;
})->purpose('Recover Meta webhook events stranded by terminated workers without duplicating active processing');


Artisan::command('webhooks:replay-failed {event}', function (string $event): int {
    $replayable = DB::transaction(function () use ($event): bool {
        $webhook = WebhookEvent::query()
            ->whereKey($event)
            ->where('status', 'failed')
            ->whereNotNull('tenant_id')
            ->lockForUpdate()
            ->first();

        if (! $webhook || ! Tenant::query()->whereKey($webhook->tenant_id)->where('status', 'active')->exists()) {
            return false;
        }

        $webhook->forceFill([
            'status' => 'pending',
            'attempts' => 0,
            'processed_at' => null,
            'error_summary' => 'Manually replayed by an operator; queued for processing.',
        ])->save();

        return true;
    });

    if (! $replayable) {
        $this->error('No failed webhook event with an active tenant was found; no replay was queued.');

        return self::FAILURE;
    }

    ProcessMetaWebhookEvent::dispatch($event)->afterCommit();
    $this->info('Failed webhook event queued for replay.');

    return self::SUCCESS;
})->purpose('Manually replay one failed Meta webhook event by ID after operator review');


Artisan::command('billing:process-subscriptions', function (): int {
    $created = 0;
    $markedPastDue = 0;
    $markedOverdue = 0;

    $markedOverdue = BillingInvoice::query()
        ->where('status', 'unpaid')
        ->whereNotNull('due_at')
        ->whereDate('due_at', '<', today())
        ->update(['status' => 'overdue', 'updated_at' => now()]);

    TenantSubscription::query()
        ->whereIn('status', ['active', 'past_due'])
        ->whereNotNull('ends_at')
        ->where('ends_at', '<=', now()->addDays(7))
        ->orderBy('ends_at')
        ->chunkById(100, function ($subscriptions) use (&$created, &$markedPastDue): void {
            foreach ($subscriptions as $candidate) {
                DB::transaction(function () use ($candidate, &$created, &$markedPastDue): void {
                    $subscription = TenantSubscription::query()->whereKey($candidate->id)->lockForUpdate()->first();
                    if (! $subscription || ! in_array($subscription->status, ['active', 'past_due'], true)
                        || ! $subscription->ends_at || $subscription->ends_at->greaterThan(now()->addDays(7))) {
                        return;
                    }

                    $periodHasEnded = $subscription->ends_at->lessThanOrEqualTo(now());

                    if ($subscription->cancel_at_period_end) {
                        if ($periodHasEnded) {
                            $subscription->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_at_period_end' => false]);
                        }

                        return;
                    }

                    if ($periodHasEnded && $subscription->status !== 'past_due') {
                        $subscription->update(['status' => 'past_due']);
                        $markedPastDue++;
                    }

                    $openInvoice = BillingInvoice::query()
                        ->where('tenant_subscription_id', $subscription->id)
                        ->whereIn('status', ['unpaid', 'overdue'])
                        ->lockForUpdate()
                        ->first();
                    if ($openInvoice) {
                        return;
                    }

                    $planName = $subscription->plan_snapshot['name'] ?? 'Junction WA subscription';
                    $amount = (float) $subscription->unit_price;
                    $cycle = $subscription->billing_cycle;
                    $invoice = BillingInvoice::query()->create([
                        'tenant_id' => $subscription->tenant_id,
                        'tenant_subscription_id' => $subscription->id,
                        'invoice_number' => 'JWA-'.now()->format('Ym').'-'.Str::upper(Str::random(6)),
                        'status' => $periodHasEnded ? 'overdue' : 'unpaid',
                        'currency' => strtoupper($subscription->currency),
                        'subtotal' => $amount,
                        'discount_total' => 0,
                        'total' => $amount,
                        'line_items' => [[
                            'type' => 'subscription_renewal',
                            'subscription_id' => $subscription->id,
                            'plan_name_snapshot' => $planName,
                            'description' => $planName.' subscription renewal ('.$cycle.')',
                            'billing_cycle' => $cycle,
                            'period_start' => $subscription->ends_at->toIso8601String(),
                            'quantity' => 1,
                            'unit_price' => $amount,
                            'total' => $amount,
                        ]],
                        'issued_at' => today(),
                        'due_at' => $subscription->ends_at->toDateString(),
                        'notes' => 'Manual renewal payment is due by the end of the current paid period. The subscription anniversary is preserved after approval.',
                    ]);
                    $created++;
                });
            }
        });

    $this->info("Created {$created} renewal invoice(s), marked {$markedPastDue} subscription(s) past due, and marked {$markedOverdue} invoice(s) overdue.");

    return self::SUCCESS;
})->purpose('Create idempotent manual renewal invoices and reconcile expired subscription periods');

Schedule::command('billing:process-subscriptions')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('webhooks:reconcile-stale-processing')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('ai-usage:prune')
    ->dailyAt('02:15')
    ->withoutOverlapping();


Artisan::command('orders:dispatch-status-notifications {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $dispatched = 0;

    $dispatchForTenant = function (string $id) use (&$dispatched): void {
        \App\Support\Tenancy\TenantContext::runForTenant($id, function () use ($id, &$dispatched): void {
            if (! app(\App\Services\Billing\SubscriptionEntitlement::class)
                ->hasPaidAccess(app(\App\Support\Tenancy\TenantContext::class)->tenant())) {
                return;
            }

            $candidates = \App\Models\OrderStatusNotification::query()
                ->where('status', 'pending')
                ->where('updated_at', '<=', now()->subMinutes(1))
                ->orderBy('created_at')
                ->limit(100)
                ->get(['id']);

            foreach ($candidates as $candidate) {
                $shouldDispatch = DB::transaction(function () use ($candidate): bool {
                    $record = \App\Models\OrderStatusNotification::query()->lockForUpdate()->find($candidate->id);
                    if (! $record || $record->status !== 'pending'
                        || $record->updated_at?->greaterThan(now()->subMinutes(1))) {
                        return false;
                    }

                    $record->touch();

                    return true;
                });

                if ($shouldDispatch) {
                    \App\Jobs\SendOrderStatusNotification::dispatch($id, $candidate->id)->afterCommit();
                    $dispatched++;
                }
            }
        });
    };

    if (is_string($tenantId) && $tenantId !== '') {
        $dispatchForTenant($tenantId);
    } else {
        Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($dispatchForTenant): void {
            foreach ($tenants as $tenant) {
                $dispatchForTenant($tenant->id);
            }
        });
    }

    $this->info("Dispatched {$dispatched} pending order status notification(s).");

    return self::SUCCESS;
})->purpose('Dispatch durable customer order status notifications in tenant-scoped batches');

Artisan::command('orders:reconcile-stale-status-notifications {--tenant=}', function (): int {
    $tenantId = $this->option('tenant');
    $reconciled = 0;

    $reconcileForTenant = function (string $id) use (&$reconciled): void {
        \App\Support\Tenancy\TenantContext::runForTenant($id, function () use (&$reconciled): void {
            $reconciled += \App\Models\OrderStatusNotification::query()
                ->where('status', 'processing')
                ->where('updated_at', '<=', now()->subMinutes(10))
                ->update([
                    'status' => 'needs_staff_action',
                    'failure_reason' => 'worker_terminated_delivery_state_unknown; automatic_resend_blocked',
                    'updated_at' => now(),
                ]);
        });
    };

    if (is_string($tenantId) && $tenantId !== '') {
        $reconcileForTenant($tenantId);
    } else {
        Tenant::query()->where('status', 'active')->orderBy('id')->chunkById(100, function ($tenants) use ($reconcileForTenant): void {
            foreach ($tenants as $tenant) {
                $reconcileForTenant($tenant->id);
            }
        });
    }

    $this->info("Marked {$reconciled} stale order notification(s) for staff review; none were resent.");

    return self::SUCCESS;
})->purpose('Flag interrupted order notification attempts without risking duplicate WhatsApp sends');

Schedule::command('orders:dispatch-status-notifications')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('orders:reconcile-stale-status-notifications')
    ->everyMinute()
    ->withoutOverlapping();


Artisan::command('platform:send-operational-alerts', function (): int {
    $service = app(\App\Services\Platform\PlatformOperationalAlertService::class);
    $alerts = $service->evaluate();
    $queued = $service->dispatchEmails($alerts);

    $this->info('Evaluated '.count($alerts).' active operational alert(s); queued '.$queued.' email notification(s).');

    return self::SUCCESS;
})->purpose('Evaluate platform health thresholds and queue deduplicated operational alert emails');

Schedule::command('platform:send-operational-alerts')
    ->everyMinute()
    ->withoutOverlapping();

