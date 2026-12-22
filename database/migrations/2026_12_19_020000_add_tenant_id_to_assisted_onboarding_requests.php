<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('assisted_onboarding_requests', function (Blueprint $table): void {
            $table->foreignUuid('tenant_id')->nullable()->index()->constrained('tenants')->nullOnDelete();
        });

        $requestTenants = [];
        DB::table('billing_invoices')
            ->whereNotNull('tenant_id')
            ->orderBy('id')
            ->chunkById(100, function ($invoices) use (&$requestTenants): void {
                foreach ($invoices as $invoice) {
                    $items = json_decode((string) $invoice->line_items, true);
                    if (! is_array($items)) {
                        continue;
                    }

                    foreach ($items as $item) {
                        if (($item['type'] ?? null) !== 'onboarding' || ! is_string($item['onboarding_request_id'] ?? null)) {
                            continue;
                        }

                        $requestId = $item['onboarding_request_id'];
                        $tenantId = (string) $invoice->tenant_id;
                        if (! array_key_exists($requestId, $requestTenants)) {
                            $requestTenants[$requestId] = $tenantId;
                        } elseif ($requestTenants[$requestId] !== $tenantId) {
                            $requestTenants[$requestId] = false;
                        }
                    }
                }
            });

        foreach ($requestTenants as $requestId => $tenantId) {
            if ($tenantId === false) {
                continue;
            }

            DB::table('assisted_onboarding_requests')
                ->where('id', $requestId)
                ->whereNull('tenant_id')
                ->update(['tenant_id' => $tenantId]);
        }
    }

    public function down(): void
    {
        Schema::table('assisted_onboarding_requests', function (Blueprint $table): void {
            $table->dropForeign(['tenant_id']);
            $table->dropIndex(['tenant_id']);
            $table->dropColumn('tenant_id');
        });
    }
};
