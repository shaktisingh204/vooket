<?php

namespace Tests\Feature;

use App\Models\CanonicalDish;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderRerouteAttempt;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Services\OrderRerouteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R4-7: auto-reroute end-to-end — when a vendor rejects an order, a
 * neighbouring vendor in the same zone carrying the same canonical dish
 * is picked and recorded; an admin confirms the transfer; a stale order
 * produces a timeout attempt via the scheduled command.
 */
class OrderRerouteOnRejectTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendor_reject_records_candidate_attempt_for_neighbour(): void
    {
        [$vendorA, $vendorB, $dish] = $this->zoneWithSharedDish();
        $order = $this->orderFor($vendorA, $dish);

        app(OrderRerouteService::class)->attemptReroute($order, OrderRerouteAttempt::REASON_REJECTED);

        $this->assertDatabaseHas('order_reroute_attempts', [
            'order_id' => $order->id,
            'from_vendor_id' => $vendorA->id,
            'to_vendor_id' => $vendorB->id,
            'reason' => OrderRerouteAttempt::REASON_REJECTED,
            'result' => OrderRerouteAttempt::RESULT_CANDIDATE_FOUND,
        ]);
    }

    public function test_confirm_transfer_flips_order_vendor_and_marks_attempt(): void
    {
        [$vendorA, $vendorB, $dish] = $this->zoneWithSharedDish();
        $order = $this->orderFor($vendorA, $dish);

        $service = app(OrderRerouteService::class);
        $service->attemptReroute($order, OrderRerouteAttempt::REASON_REJECTED);

        /** @var OrderRerouteAttempt $attempt */
        $attempt = OrderRerouteAttempt::query()->where('order_id', $order->id)->firstOrFail();

        $service->confirmTransfer($attempt);

        $this->assertSame($vendorB->id, (int) $order->fresh()->vendor_id);
        $this->assertSame(OrderRerouteAttempt::RESULT_TRANSFERRED, $attempt->fresh()->result);
        $this->assertArrayHasKey('confirmed_at', $attempt->fresh()->meta ?? []);
    }

    public function test_stale_orders_command_records_timeout_attempt(): void
    {
        [$vendorA, $vendorB, $dish] = $this->zoneWithSharedDish();
        $order = $this->orderFor($vendorA, $dish);

        // Push the order's placement timestamp well past the acceptance window.
        DB::table('orders')
            ->where('id', $order->id)
            ->update(['created_at' => now()->subMinutes(10)]);

        Artisan::call('vooket:reroute-stale-orders');

        $this->assertDatabaseHas('order_reroute_attempts', [
            'order_id' => $order->id,
            'reason' => OrderRerouteAttempt::REASON_TIMEOUT,
        ]);
    }

    /**
     * @return array{0:Vendor,1:Vendor,2:CanonicalDish}
     */
    private function zoneWithSharedDish(): array
    {
        $zoneId = DB::table('zones')->insertGetId([
            'name' => 'Zone R4-7 '.uniqid(),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $vendorA = $this->makeVendor($zoneId);
        $vendorB = $this->makeVendor($zoneId);

        $dish = CanonicalDish::create([
            'name' => 'Chicken Biryani '.uniqid(),
            'veg_type' => CanonicalDish::NON_VEG,
        ]);

        $this->makeProduct($vendorA, $dish);
        $this->makeProduct($vendorB, $dish);

        return [$vendorA->fresh(), $vendorB->fresh(), $dish];
    }

    private function makeVendor(int $zoneId): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor']);

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Biryani House '.uniqid(),
            'owner_name' => 'Owner',
            'phone' => '910000'.rand(1000, 9999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'zone_id' => $zoneId,
        ]);
    }

    private function makeProduct(Vendor $vendor, CanonicalDish $dish): Product
    {
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => $dish->name,
            'slug' => 'dish-'.uniqid(),
            'price' => 200,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ]);

        // canonical_dish_id is not mass assignable; set it directly.
        DB::table('products')->where('id', $product->id)->update(['canonical_dish_id' => $dish->id]);

        return $product->fresh();
    }

    private function orderFor(Vendor $vendor, CanonicalDish $dish): Order
    {
        $customer = User::factory()->create();

        $order = Order::create([
            'order_number' => 'TEST-'.uniqid(),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => 'PLACED',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'total_amount' => 200,
        ]);

        $product = Product::where('vendor_id', $vendor->id)->firstOrFail();

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $dish->name,
            'unit_price' => 200,
            'price_snapshot' => 200,
            'quantity' => 1,
            'line_total' => 200,
        ]);

        return $order->fresh();
    }
}
