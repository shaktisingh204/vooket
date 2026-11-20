<?php

use App\Services\Pricing\PlatformMarkupService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Client rule: the 20% markup is automatic for the WHOLE catalogue.
 *
 * 2026_11_24_090000 only backfilled vendor_price = price, so products that
 * existed before it kept selling at their old price. This applies the current
 * markup configuration to every existing product once, on deploy:
 *
 *  - vendor products: customer price = vendor price x (1 + markup), rounded
 *    to a whole rupee with the client rule (> ₹0.50 up, <= ₹0.50 down),
 *    capped at the whole rupee under a grocery item's MRP;
 *  - dark-store products (platform-priced, never marked up): their price is
 *    only brought to a whole rupee, so no customer ever sees paise.
 *
 * It is idempotent (prices are always derived from the stored vendor price),
 * and `markup_cap_at_mrp` is seeded so the MRP cap can be switched in Admin.
 *
 * A failure here is logged and does not block the deploy: the same
 * re-pricing can be run from Admin -> Pricing markup or with
 * `php artisan pricing:apply-markup`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        if (! DB::table('app_settings')->where('group', PlatformMarkupService::GROUP)->where('key', 'markup_cap_at_mrp')->exists()) {
            DB::table('app_settings')->insertOrIgnore([
                'group' => PlatformMarkupService::GROUP,
                'key' => 'markup_cap_at_mrp',
                'label' => 'Cap grocery prices at MRP',
                'help_text' => 'On (recommended, Legal Metrology): a grocery customer price never exceeds the whole rupee under the MRP, so the markup on that item is reduced. Off: the full markup applies even above the MRP.',
                'value' => '1',
                'type' => 'boolean',
                'is_public' => false,
                'options' => null,
                'sort_order' => 6,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        try {
            $summary = app(PlatformMarkupService::class)->applyToCatalogue('deploy_migration', null, null, 0);

            Log::info('pricing.markup.applied_on_deploy', ['scanned' => $summary['scanned'], 'changed' => $summary['changed']]);
        } catch (Throwable $e) {
            Log::error('pricing.markup.apply_on_deploy_failed', ['error' => $e->getMessage()]);

            if (app()->runningInConsole()) {
                fwrite(STDERR, 'Platform markup was not applied to the catalogue: '.$e->getMessage()
                    .'. Run `php artisan pricing:apply-markup` after the deploy.'.PHP_EOL);
            }
        }
    }

    public function down(): void
    {
        // Customer prices are not rolled back: the vendor prices are intact and
        // the markup can be switched off in Admin, which re-prices at once.
        DB::table('app_settings')->where('group', PlatformMarkupService::GROUP)->where('key', 'markup_cap_at_mrp')->delete();
    }
};
