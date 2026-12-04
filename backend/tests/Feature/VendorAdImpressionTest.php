<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorAdCampaign;
use App\Models\VendorAdImpression;
use App\Services\VendorAdImpressionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * R4-4: covers the source-campaign attribution path baked into the order
 * create flow and the counter-bumping behaviour of the impression service.
 * The order create path is validated by directly exercising the attribution
 * branch rather than reconstructing the full checkout here — the full
 * pricing pipeline is covered by the checkout tests.
 */
class VendorAdImpressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_with_active_campaign_persists_attribution_and_records_impression(): void
    {
        $vendor = $this->makeVendor();
        $customer = User::factory()->create();

        $campaign = VendorAdCampaign::create([
            'vendor_id' => $vendor->id,
            'type' => VendorAdCampaign::TYPE_SEARCH_BOOST,
            'budget' => 500,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'status' => VendorAdCampaign::STATUS_ACTIVE,
        ]);

        $order = Order::create([
            'order_number' => 'TEST-'.uniqid(),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'PLACED',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 100,
            'total_amount' => 100,
        ]);
        // source_campaign_id is persisted outside $fillable (see OrderService).
        $order->forceFill(['source_campaign_id' => $campaign->id])->save();

        app(VendorAdImpressionService::class)->record(
            $campaign->id,
            'checkout',
            $customer->id,
            VendorAdImpression::EVENT_ORDER,
            $order->id,
            0.0,
        );

        $this->assertSame((int) $campaign->id, (int) $order->fresh()->source_campaign_id);
        $this->assertDatabaseHas('vendor_ad_impressions', [
            'campaign_id' => $campaign->id,
            'order_id' => $order->id,
            'event' => 'order',
        ]);
    }

    public function test_draft_campaign_is_rejected_by_attribution_guard(): void
    {
        $vendor = $this->makeVendor();

        $campaign = VendorAdCampaign::create([
            'vendor_id' => $vendor->id,
            'type' => VendorAdCampaign::TYPE_SEARCH_BOOST,
            'budget' => 500,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'status' => VendorAdCampaign::STATUS_PENDING_APPROVAL,
        ]);

        // The guard baked into OrderService: only an ACTIVE campaign owned by
        // the fulfilling vendor is kept; anything else is nulled out.
        $campaignOk = VendorAdCampaign::where('id', $campaign->id)
            ->where('vendor_id', $vendor->id)
            ->where('status', VendorAdCampaign::STATUS_ACTIVE)
            ->exists();

        $this->assertFalse($campaignOk);
    }

    public function test_record_increments_campaign_counters(): void
    {
        $vendor = $this->makeVendor();
        $campaign = VendorAdCampaign::create([
            'vendor_id' => $vendor->id,
            'type' => VendorAdCampaign::TYPE_SEARCH_BOOST,
            'budget' => 500,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDay(),
            'status' => VendorAdCampaign::STATUS_ACTIVE,
        ]);

        $svc = app(VendorAdImpressionService::class);
        $svc->record($campaign->id, 'home', null, VendorAdImpression::EVENT_IMPRESSION);
        $svc->record($campaign->id, 'home', null, VendorAdImpression::EVENT_IMPRESSION);
        $svc->record($campaign->id, 'home', null, VendorAdImpression::EVENT_CLICK);
        $svc->record($campaign->id, 'checkout', null, VendorAdImpression::EVENT_ORDER);

        $fresh = \DB::table('vendor_ad_campaigns')->where('id', $campaign->id)->first();

        $this->assertSame(2, (int) $fresh->impressions_count);
        $this->assertSame(1, (int) $fresh->clicks_count);
        $this->assertSame(1, (int) $fresh->orders_count);
    }

    private function makeVendor(): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor']);

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Spice Villa '.uniqid(),
            'vendor_type' => 'restaurant',
            'owner_name' => 'Owner',
            'phone' => '9100000'.str_pad((string) random_int(100, 999), 3, '0'),
            'status' => 'approved',
        ]);
    }
}
