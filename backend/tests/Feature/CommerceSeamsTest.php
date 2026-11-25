<?php

namespace Tests\Feature;

use App\Events\Realtime\OrderStatusUpdated;
use App\Events\Realtime\UserNotificationCreated;
use App\Events\Realtime\VendorOrderEvent;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\UserActivityEvent;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\OrderRulesService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ApprovesVendorChanges;
use Tests\TestCase;

/**
 * Cross-agent seams: vendor weekly hours vs. the customer order rules and
 * listings, grocery stock fields, realtime/notification de-duplication,
 * vendor order visibility and the AI event payload the app sends.
 */
class CommerceSeamsTest extends TestCase
{
    use ApprovesVendorChanges, RefreshDatabase;

    private const LAT = 26.9124;

    private const LNG = 75.7873;

    protected function setUp(): void
    {
        parent::setUp();

        config(['delivery_slots.timezone' => 'UTC']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ------------------------------------------------------------ fixtures

    private function groceryVendor(): array
    {
        $zone = Zone::create([
            'name' => 'Seam Zone',
            'code' => 'SEAM-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => self::LAT,
            'center_longitude' => self::LNG,
            'radius_km' => 20,
            'is_active' => true,
        ]);

        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Seam Mart',
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'grocery',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'zone_id' => $zone->id,
        ]);

        $store = Store::create([
            'vendor_id' => $vendor->id,
            'name' => 'Seam Mart',
            'slug' => 'seam-mart-'.Str::lower(Str::random(6)),
            'store_type' => 'supermarket',
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
            'order_type' => 'both',
        ]);

        return [$vendor, $store];
    }

    private function product(Store $store, string $name = 'Milk'): Product
    {
        return Product::create([
            'vendor_id' => $store->vendor_id,
            'store_id' => $store->id,
            'category_id' => Category::factory()->create(['type' => 'grocery'])->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'price' => 50,
            'type' => 'grocery',
            'is_active' => true,
            'is_available' => true,
        ]);
    }

    private function customer(): User
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($customer, ['*']);

        return $customer;
    }

    private function order(Vendor $vendor, array $overrides = []): Order
    {
        return Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer'])->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'grocery',
            'status' => 'PLACED',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ], $overrides));
    }

    // ------------------------------------------------------ operating hours

    public function test_vendor_weekly_hours_drive_grocery_cart_rules_and_listing_open_flag(): void
    {
        [$vendor, $store] = $this->groceryVendor();
        $product = $this->product($store);

        // Every day 08:00-20:00, Wednesday (day 3) closed.
        Sanctum::actingAs($vendor->user, ['*']);
        $hours = array_map(fn (int $day) => $day === 3
            ? ['day' => 3, 'closed' => true]
            : ['day' => $day, 'open' => '08:00', 'close' => '20:00'], range(0, 6));
        $this->putJson('/api/v1/vendor/hours', ['hours' => $hours])->assertOk();
        $this->approvePendingVendorChange($vendor);

        // A MySQL JSON column does not keep key order: compare by key.
        $closedDay = $store->fresh()->opening_hours[3];
        ksort($closedDay);
        $this->assertSame(['close' => null, 'closed' => true, 'day' => 3, 'open' => null, 'slots' => []], $closedDay);

        // 2026-11-18 is a Wednesday: closed all day.
        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00', 'UTC'));
        $this->customer();

        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'outside_hours');
        $this->getJson("/api/v1/grocery/stores/{$store->id}?latitude=".self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->assertJsonPath('data.is_open_now', false);

        // Thursday noon: open, the same product goes into the cart.
        Carbon::setTestNow(Carbon::parse('2026-11-19 12:00:00', 'UTC'));
        $this->getJson("/api/v1/grocery/stores/{$store->id}?latitude=".self::LAT.'&longitude='.self::LNG)
            ->assertOk()
            ->assertJsonPath('data.is_open_now', true);
        $this->postJson('/api/v1/cart/items', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
    }

    public function test_overnight_window_spills_into_next_day_for_rules_and_open_flag(): void
    {
        [, $store] = $this->groceryVendor();
        // Tuesday 22:00-02:00 only.
        $store->update(['opening_hours' => [['day' => 2, 'open' => '22:00', 'close' => '02:00', 'closed' => false]]]);
        $rules = app(OrderRulesService::class);

        // Wednesday 01:00 is still Tuesday's shift; Wednesday 03:00 is not.
        $inShift = Carbon::parse('2026-11-18 01:00:00', 'UTC');
        $afterShift = Carbon::parse('2026-11-18 03:00:00', 'UTC');

        $this->assertTrue($rules->isWithinOperatingHours($store, $inShift));
        $this->assertFalse($rules->isWithinOperatingHours($store, $afterShift));

        Carbon::setTestNow($inShift);
        $this->assertTrue($store->fresh()->is_open_now);
        Carbon::setTestNow($afterShift);
        $this->assertFalse($store->fresh()->is_open_now);
    }

    public function test_wrapped_hours_payload_is_read_the_same_way(): void
    {
        [, $store] = $this->groceryVendor();
        $store->update(['opening_hours' => ['hours' => [['day' => 3, 'open' => '09:00', 'close' => '10:00', 'closed' => false]]]]);

        $rules = app(OrderRulesService::class);
        $this->assertTrue($rules->isWithinOperatingHours($store, Carbon::parse('2026-11-18 09:30:00', 'UTC')));
        $this->assertFalse($rules->isWithinOperatingHours($store, Carbon::parse('2026-11-18 11:00:00', 'UTC')));
    }

    // ---------------------------------------------------------------- stock

    public function test_grocery_products_expose_available_quantity_and_in_stock(): void
    {
        [, $store] = $this->groceryVendor();
        $tracked = $this->product($store, 'Bread');
        $untracked = $this->product($store, 'Eggs');
        Inventory::create([
            'vendor_id' => $store->vendor_id,
            'product_id' => $tracked->id,
            'quantity' => 5,
            'reserved_quantity' => 2,
            'low_stock_threshold' => 3,
            'track_inventory' => true,
        ]);

        $query = '?latitude='.self::LAT.'&longitude='.self::LNG;
        foreach (["/api/v1/grocery/stores/{$store->id}/products{$query}", "/api/v1/grocery/products{$query}"] as $url) {
            $rows = collect($this->getJson($url)->assertOk()->json('data.data'))->keyBy('id');

            $this->assertSame(3, $rows[$tracked->id]['available_quantity']);
            $this->assertSame(3, $rows[$tracked->id]['low_stock_threshold']);
            $this->assertTrue($rows[$tracked->id]['in_stock']);
            $this->assertArrayNotHasKey('inventory', $rows[$tracked->id]);

            $this->assertNull($rows[$untracked->id]['available_quantity']);
            $this->assertTrue($rows[$untracked->id]['in_stock']);
        }
    }

    // ------------------------------------------------- realtime and visibility

    public function test_each_status_change_emits_exactly_one_order_status_and_one_notification_per_inbox_row(): void
    {
        [$vendor] = $this->groceryVendor();
        Event::fake([OrderStatusUpdated::class, UserNotificationCreated::class]);

        $order = $this->order($vendor);
        $order->update(['status' => 'ACCEPTED']);
        $order->update(['status' => 'PACKED']);

        Event::assertDispatchedTimes(OrderStatusUpdated::class, 2);
        Event::assertDispatched(OrderStatusUpdated::class, function (OrderStatusUpdated $e) use ($order) {
            $channels = array_map(fn ($c) => $c->name, $e->broadcastOn());

            return $e->broadcastAs() === 'order.status'
                && count($channels) === count(array_unique($channels))
                && in_array('private-order.'.$order->id, $channels, true);
        });

        // One realtime 'notification' per inbox row, never two.
        $this->assertGreaterThan(0, Notification::count());
        Event::assertDispatchedTimes(UserNotificationCreated::class, Notification::count());
    }

    public function test_online_order_reaches_vendor_only_on_payment_success(): void
    {
        [$vendor] = $this->groceryVendor();
        Event::fake([VendorOrderEvent::class]);

        $order = $this->order($vendor, ['payment_method' => 'online', 'payment_status' => 'pending', 'status' => 'PENDING']);

        Event::assertNotDispatched(VendorOrderEvent::class);
        $this->assertSame(0, $this->vendorNewOrderNotifications($vendor));

        // Unrelated updates while unpaid still do not leak the order.
        $order->update(['delivery_fee' => 35]);
        Event::assertNotDispatched(VendorOrderEvent::class);

        $order->update(['payment_status' => 'paid']);
        Event::assertDispatchedTimes(VendorOrderEvent::class, 1);
        Event::assertDispatched(VendorOrderEvent::class, fn (VendorOrderEvent $e) => $e->broadcastAs() === 'order.new'
            && $e->vendorId === $vendor->id);
        $this->assertSame(1, $this->vendorNewOrderNotifications($vendor));

        // A later payment-status change (refund) does not re-announce it.
        $order->update(['payment_status' => 'REFUNDED']);
        Event::assertDispatchedTimes(VendorOrderEvent::class, 1);
    }

    public function test_cod_order_reaches_vendor_at_placement_and_failed_payment_never_does(): void
    {
        [$vendor] = $this->groceryVendor();
        Event::fake([VendorOrderEvent::class]);

        $this->order($vendor);
        Event::assertDispatchedTimes(VendorOrderEvent::class, 1);
        $this->assertSame(1, $this->vendorNewOrderNotifications($vendor));

        $wallet = $this->order($vendor, ['payment_method' => 'wallet', 'payment_status' => 'partial_paid']);
        $wallet->update(['payment_status' => 'failed']);
        Event::assertDispatchedTimes(VendorOrderEvent::class, 1);
        $this->assertSame(1, $this->vendorNewOrderNotifications($vendor));
    }

    private function vendorNewOrderNotifications(Vendor $vendor): int
    {
        return Notification::where('user_id', $vendor->user_id)->get()
            ->filter(fn ($n) => ($n->data['event'] ?? null) === 'vendor.order_new')
            ->count();
    }

    // ------------------------------------------------------------------ AI

    public function test_ai_events_accept_the_app_search_payload(): void
    {
        $user = $this->customer();

        $this->postJson('/api/v1/ai/events', [
            'type' => 'search',
            'entity_type' => 'search',
            'entity_id' => null,
            'meta' => ['query' => 'paneer tikka', 'source' => 'assistant', 'vertical' => 'food'],
        ])->assertCreated();

        $event = UserActivityEvent::where('user_id', $user->id)->sole();
        $this->assertSame('query', $event->entity_type);
        $this->assertSame('food', $event->vertical);
        $this->assertSame('paneer tikka', $event->meta['query']);
    }

    public function test_ai_events_still_reject_bad_payloads(): void
    {
        $this->customer();

        $this->postJson('/api/v1/ai/events', ['type' => 'view', 'entity_type' => 'product', 'entity_id' => null])
            ->assertStatus(422);
        $this->postJson('/api/v1/ai/events', ['type' => 'search', 'entity_type' => 'search', 'meta' => ['query' => str_repeat('x', 300)]])
            ->assertStatus(422);
        $this->postJson('/api/v1/ai/events', ['type' => 'search', 'entity_type' => 'shop'])
            ->assertStatus(422);
        $this->assertSame(0, UserActivityEvent::count());
    }
}
