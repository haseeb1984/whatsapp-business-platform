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

        DB::table('billing_invoices')
            ->whereNotNull('tenant_id')
            ->orderBy('id')
            ->chunkById(100, function ($invoices): void {
                foreach ($invoices as $invoice) {
                    $items = json_decode((string) $invoice->line_items, true);
                    if (! is_array($items)) {
                        continue;
                    }

                    foreach ($items as $item) {
                        if (($item['type'] ?? null) !== 'onboarding' || ! is_string($item['onboarding_request_id'] ?? null)) {
                            continue;
                        }

                        DB::table('assisted_onboarding_requests')
                            ->where('id', $item['onboarding_request_id'])
                            ->whereNull('tenant_id')
                            ->update(['tenant_id' => $invoice->tenant_id]);
                    }
                }
            });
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
