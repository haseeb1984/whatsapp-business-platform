<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('commerce_order_session_items', function (Blueprint $table): void {
            $table->string('configuration_key', 64)->default('');
        });

        DB::table('commerce_order_session_items')
            ->orderBy('id')
            ->chunk(500, function ($items): void {
                foreach ($items as $item) {
                    $modifiers = is_array($item->selected_modifiers ?? null)
                        ? $item->selected_modifiers
                        : (json_decode((string) ($item->selected_modifiers ?? '[]'), true) ?: []);
                    $variant = is_array($item->selected_variant ?? null)
                        ? $item->selected_variant
                        : (json_decode((string) ($item->selected_variant ?? '[]'), true) ?: []);
                    $key = hash('sha256', json_encode([
                        'modifiers' => $modifiers,
                        'variant' => $variant,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

                    DB::table('commerce_order_session_items')
                        ->where('id', $item->id)
                        ->update(['configuration_key' => $key]);
                }
            });

        Schema::table('commerce_order_session_items', function (Blueprint $table): void {
            $table->dropUnique('commerce_session_items_product_unique');
            $table->unique(
                ['tenant_id', 'session_id', 'product_id', 'configuration_key'],
                'commerce_session_items_configuration_unique',
            );
        });
    }

    public function down(): void
    {
        $hasMultipleConfigurations = DB::table('commerce_order_session_items')
            ->select('tenant_id', 'session_id', 'product_id')
            ->groupBy('tenant_id', 'session_id', 'product_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasMultipleConfigurations) {
            throw new RuntimeException(
                'Cannot roll back multiple cart configurations without first reconciling duplicate product lines.',
            );
        }

        Schema::table('commerce_order_session_items', function (Blueprint $table): void {
            $table->dropUnique('commerce_session_items_configuration_unique');
            $table->dropColumn('configuration_key');
            $table->unique(['tenant_id', 'session_id', 'product_id'], 'commerce_session_items_product_unique');
        });
    }
};
