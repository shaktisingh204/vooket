<?php

namespace App\Services;

use App\Models\VendorAdImpression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R4-4: records sponsored surface events (impression | click | order) and
 * — when the campaign table carries counter columns — atomically bumps the
 * matching aggregate so the admin review panel and the vendor Grow
 * dashboard can read campaign performance without re-aggregating the
 * impression log on every request.
 */
class VendorAdImpressionService
{
    public function record(
        int $campaignId,
        string $surface,
        ?int $userId,
        string $event,
        ?int $orderId = null,
        float $cost = 0.0,
    ): VendorAdImpression {
        $impression = VendorAdImpression::create([
            'campaign_id' => $campaignId,
            'surface' => $surface,
            'user_id' => $userId,
            'event' => $event,
            'order_id' => $orderId,
            'cost' => $cost,
            'occurred_at' => now(),
        ]);

        $column = match ($event) {
            VendorAdImpression::EVENT_IMPRESSION => 'impressions_count',
            VendorAdImpression::EVENT_CLICK => 'clicks_count',
            VendorAdImpression::EVENT_ORDER => 'orders_count',
            default => null,
        };

        if ($column !== null && Schema::hasColumn('vendor_ad_campaigns', $column)) {
            DB::table('vendor_ad_campaigns')
                ->where('id', $campaignId)
                ->increment($column);
        }

        return $impression;
    }
}
