<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\OrderStateMachine;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ScheduledFoodOrderTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Kolkata';

    private User $vendorUser;

    private Restaurant $restaurant;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        config(['delivery_slots.timezone' => self::TZ]);

        $this->vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $this->vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor'])->id);
        $vendor = Vendor::create([
            'user_id' => $this->vendorUser->id,
            'business_name' => 'Basanti Fast Food',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);

        // Every day 16:30-23:00, 20 minutes average preparation.
        $this->restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Basanti Fast Food',
            'slug' => 'basanti-'.Str::random(6),
            'is_open' => true,
            'avg_prep_time_min' => 20,
            'opening_hours' => array_map(fn (int $day) => ['day' => $day, 'open' => '16:30', 'close' => '23:00', 'closed' => false], range(0, 6)),
        ]);

        $this->product = Product::create([
            'vendor_id' => $vendor->id,
            'restaurant_id' => $this->restaurant->id,
            'name' => 'Veg Momos',
            'slug' => 'veg-momos-'.Str::random(6),
            'sku' => 'SKU_'.Str::random(8),
            'price' => 120,
            'type' => 'food',
            'is_active' => true,
            'is_available' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function at(string $localDateTime): void
    {
        $this->travelTo(Carbon::parse($localDateTime, self::TZ));
    }

    private function slot(string $localDateTime): string
    {
        return Carbon::parse($localDateTime, self::TZ)->toIso8601String();
    }

    private function customer(): User
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        Sanctum::actingAs($customer, ['*']);

        return $customer;
    }

    private function cartFor(User $customer): Cart
    {
        $cart = Cart::create([
            'user_id' => $customer->id,
            'cart_type' => 'food',
            'vendor_id' => $this->restaurant->vendor_id,
            'subtotal' => 240,
            'discount' => 0,
            'tax' => 0,
            'delivery_fee' => 0,
            'total' => 240,
            'items_count' => 2,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $this->product->id,
            'unit_price' => 120,
            'quantity' => 2,
            'line_total' => 240,
        ]);

        return $cart;
    }

    private function vendorNotifications(string $event): int
    {
        return Notification::where('user_id', $this->vendorUser->id)->get()
            ->filter(fn (Notification $n) => ($n->data['event'] ?? null) === $event)
            ->count();
    }

    public function test_schedule_slots_are_half_hourly_inside_hours_and_after_the_lead_time(): void
    {
        $this->at('2026-11-19 21:51');

        $response = $this->getJson("/api/v1/food/restaurants/{$this->restaurant->id}/schedule-slots")
            ->assertOk()
            ->assertJsonPath('data.supports_scheduling', true)
            ->assertJsonPath('data.is_open_now', true);

        $slots = $response->json('data.schedule_slots');

        // Today only 23:00 is far enough ahead (21:51 + 45 min); tomorrow runs
        // from 17:30 (release 16:40 is after opening) to closing at 23:00.
        $this->assertSame($this->slot('2026-11-19 23:00'), $slots[0]['value']);
        $this->assertSame('Today, 11:00 PM', $slots[0]['label']);
        $this->assertSame('Tomorrow, 5:30 PM', $slots[1]['label']);
        $this->assertSame('Tomorrow', $slots[1]['day_label']);
        $this->assertSame('2026-11-20', $slots[1]['date']);
        $this->assertSame('Tomorrow, 11:00 PM', end($slots)['label']);
        $this->assertCount(13, $slots);
    }

    public function test_restaurant_that_does_not_take_scheduled_orders_offers_no_slots(): void
    {
        $this->at('2026-11-19 10:00');
        $this->restaurant->update(['supports_scheduling' => false]);

        $this->getJson("/api/v1/food/restaurants/{$this->restaurant->id}/schedule-slots")
            ->assertOk()
            ->assertJsonPath('data.supports_scheduling', false)
            ->assertJsonPath('data.schedule_slots', []);
    }

    public function test_closed_restaurant_takes_a_scheduled_cod_order_hidden_from_the_vendor_until_release(): void
    {
        $this->at('2026-11-19 10:00');
        $this->customer();

        // Ordering now is refused while closed, but a booked slot is accepted.
        $this->postJson('/api/v1/cart/items', ['product_id' => $this->product->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'outside_hours');

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $this->product->id,
            'quantity' => 2,
            'scheduled_for' => $this->slot('2026-11-19 17:30'),
        ])->assertOk()
            ->assertJsonPath('data.scheduled_for_label', 'Today, 5:30 PM');

        $orderId = $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'SCHEDULED')
            ->assertJsonPath('data.timing_type', 'scheduled')
            ->assertJsonPath('data.meta.food_schedule.label', 'Today, 5:30 PM')
            ->json('data.id');

        $order = Order::findOrFail($orderId);
        // 17:30 slot minus 20 min preparation minus 30 min buffer.
        $this->assertTrue($order->scheduled_release_at->equalTo(Carbon::parse('2026-11-19 16:40', self::TZ)));
        $this->assertTrue($order->scheduled_at->equalTo(Carbon::parse('2026-11-19 17:30', self::TZ)));
        $this->assertSame(0, $this->vendorNotifications('vendor.order_new'));

        Sanctum::actingAs($this->vendorUser, ['*']);
        $this->getJson('/api/v1/vendor/orders')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'accepted'])->assertNotFound();

        // Not due yet.
        $this->at('2026-11-19 16:39');
        $this->artisan('food:release-scheduled-orders')->assertSuccessful();
        $this->assertSame('SCHEDULED', $order->fresh()->status);

        $this->at('2026-11-19 16:41');
        $this->artisan('food:release-scheduled-orders')->assertSuccessful();
        $this->artisan('food:release-scheduled-orders')->assertSuccessful();

        $this->assertSame('PENDING', $order->fresh()->status);
        $this->assertSame(1, OrderStatusHistory::where('order_id', $orderId)->where('old_status', 'SCHEDULED')->count());
        $this->assertSame(1, $this->vendorNotifications('vendor.order_new'));

        // Released into the normal flow: the vendor sees and accepts it.
        $this->getJson('/api/v1/vendor/orders')->assertOk()->assertJsonPath('data.0.id', $orderId);
        $this->putJson("/api/v1/vendor/orders/{$orderId}/status", ['status' => 'accepted'])->assertOk();
        $this->assertSame('ACCEPTED', $order->fresh()->status);
    }

    public function test_scheduled_for_sent_with_the_order_is_validated_against_the_slots(): void
    {
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $this->cartFor($customer);

        $cases = [
            '2026-11-19 17:15' => 'invalid_schedule_slot', // not a 30-minute boundary
            '2026-11-19 16:30' => 'invalid_schedule_slot', // release before opening
            '2026-11-20 02:00' => 'invalid_schedule_slot', // outside hours
            '2026-11-22 18:00' => 'invalid_schedule_slot', // beyond the booking window
        ];

        foreach ($cases as $slot => $reason) {
            $this->postJson('/api/v1/orders', [
                'order_type' => 'food',
                'payment_method' => 'cash_on_delivery',
                'scheduled_for' => $this->slot($slot),
            ])->assertStatus(422)
                ->assertJsonPath('errors.reason.0', $reason);
        }

        $this->assertSame(0, Order::count());

        // Too close: at 16:50 the earliest bookable slot is 18:00.
        $this->at('2026-11-19 16:50');
        $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'scheduled_for' => $this->slot('2026-11-19 17:30'),
        ])->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'invalid_schedule_slot')
            ->assertJsonPath('errors.schedule_slots.0.label', 'Today, 6:00 PM');

        $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'scheduled_for' => $this->slot('2026-11-19 18:00'),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'SCHEDULED');
    }

    public function test_scheduling_is_refused_when_the_restaurant_does_not_support_it_or_for_grocery(): void
    {
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $this->cartFor($customer);
        $this->restaurant->update(['supports_scheduling' => false]);

        $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'scheduled_for' => $this->slot('2026-11-19 18:00'),
        ])->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'scheduling_not_supported');

        $this->postJson('/api/v1/orders', [
            'order_type' => 'grocery',
            'scheduled_for' => $this->slot('2026-11-19 18:00'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['scheduled_for'], 'errors');

        $this->assertSame(0, Order::count());
    }

    public function test_customer_cancels_a_scheduled_wallet_order_for_free_before_release(): void
    {
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $this->cartFor($customer);
        app(WalletService::class)->credit($customer, 'customer', 1000, 'CREDIT', null, null, 'Test credit');
        $before = (float) app(WalletService::class)->getAvailableBalance($customer, 'customer')->major();

        $orderId = $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'wallet',
            'scheduled_for' => $this->slot('2026-11-20 19:00'),
        ])->assertCreated()
            ->assertJsonPath('data.status', 'SCHEDULED')
            ->assertJsonPath('data.payment_status', 'paid')
            ->json('data.id');

        $this->assertLessThan($before, (float) app(WalletService::class)->getAvailableBalance($customer, 'customer')->major());

        $this->postJson("/api/v1/orders/{$orderId}/cancel", ['reason' => 'Plans changed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'CANCELLED');

        $this->assertSame($before, (float) app(WalletService::class)->getAvailableBalance($customer, 'customer')->major());
        $this->assertSame(0, $this->vendorNotifications('vendor.order_new'));
        $this->assertSame(0, $this->vendorNotifications('vendor.order_cancelled'));

        // A cancelled order is never released.
        $this->at('2026-11-20 19:00');
        $this->artisan('food:release-scheduled-orders')->assertSuccessful();
        $this->assertSame('CANCELLED', Order::findOrFail($orderId)->status);
    }

    public function test_online_scheduled_order_is_placed_on_payment_and_reaches_the_vendor_only_on_release(): void
    {
        config(['integrations.mode' => 'mock']);
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $this->cartFor($customer);

        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $this->restaurant->vendor_id,
            'restaurant_id' => $this->restaurant->id,
            'order_type' => 'food',
            'status' => 'SCHEDULED',
            'payment_status' => 'pending',
            'payment_method' => 'online',
            'subtotal' => 240,
            'total_amount' => 240,
            'scheduled_at' => Carbon::parse('2026-11-19 18:00', self::TZ)->utc(),
            'scheduled_release_at' => Carbon::parse('2026-11-19 17:10', self::TZ)->utc(),
            'timing_type' => 'scheduled',
        ]);

        $order->update(['payment_status' => 'paid']);

        $customerPlaced = Notification::where('user_id', $customer->id)->get()
            ->filter(fn (Notification $n) => ($n->data['event'] ?? null) === 'order.placed')->count();
        $this->assertSame(1, $customerPlaced);
        $this->assertSame(0, $this->vendorNotifications('vendor.order_new'));

        $this->at('2026-11-19 17:10');
        $this->artisan('food:release-scheduled-orders')->assertSuccessful();

        $this->assertSame('PENDING', $order->fresh()->status);
        $this->assertSame(1, $this->vendorNotifications('vendor.order_new'));
    }

    public function test_cart_echoes_and_clears_the_scheduled_slot(): void
    {
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $this->cartFor($customer);

        $this->postJson('/api/v1/cart/schedule', ['scheduled_for' => $this->slot('2026-11-19 17:00')])
            ->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'invalid_schedule_slot');

        $this->postJson('/api/v1/cart/schedule', ['scheduled_for' => $this->slot('2026-11-20 20:30')])
            ->assertOk()
            ->assertJsonPath('data.scheduled_for_label', 'Tomorrow, 8:30 PM');

        $this->getJson('/api/v1/cart?type=food')
            ->assertOk()
            ->assertJsonPath('data.cart.scheduled_for_label', 'Tomorrow, 8:30 PM');
        $this->assertTrue(Cart::first()->scheduled_for->equalTo(Carbon::parse('2026-11-20 20:30', self::TZ)));

        // Order placement picks the slot up from the cart.
        $this->postJson('/api/v1/orders', ['order_type' => 'food', 'payment_method' => 'cash_on_delivery'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'SCHEDULED');

        $this->cartFor($customer);
        $this->postJson('/api/v1/cart/schedule', ['scheduled_for' => $this->slot('2026-11-20 20:30')])->assertOk();
        $this->postJson('/api/v1/cart/schedule', ['scheduled_for' => null])
            ->assertOk()
            ->assertJsonPath('data.scheduled_for', null);
    }

    public function test_past_or_emptied_cart_slot_falls_back_to_order_now(): void
    {
        $this->at('2026-11-19 10:00');
        $customer = $this->customer();
        $cart = $this->cartFor($customer);

        $this->postJson('/api/v1/cart/schedule', ['scheduled_for' => $this->slot('2026-11-19 18:00')])->assertOk();

        // The slot has passed: the cart no longer claims it.
        $this->at('2026-11-19 18:05');
        $this->getJson('/api/v1/cart?type=food')
            ->assertOk()
            ->assertJsonPath('data.cart.scheduled_for', null)
            ->assertJsonPath('data.cart.scheduled_for_label', null);

        // Removing the last line resets a booked slot as well.
        $this->postJson('/api/v1/cart/schedule', ['scheduled_for' => $this->slot('2026-11-20 20:00')])->assertOk();
        $this->deleteJson('/api/v1/cart/items/'.$cart->items()->first()->id)->assertOk();
        $this->assertNull($cart->fresh()->scheduled_for);
    }

    public function test_adding_an_item_for_an_unbookable_slot_returns_the_valid_slots(): void
    {
        $this->at('2026-11-19 10:00');
        $this->customer();

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $this->product->id,
            'quantity' => 1,
            'scheduled_for' => $this->slot('2026-11-19 12:00'),
        ])->assertStatus(422)
            ->assertJsonPath('errors.reason.0', 'invalid_schedule_slot')
            ->assertJsonPath('errors.schedule_slots.0.label', 'Today, 5:30 PM');

        $this->assertSame(0, CartItem::count());
    }

    public function test_scheduled_food_order_can_only_move_to_pending_or_cancelled(): void
    {
        $order = new Order(['order_type' => 'food', 'status' => 'SCHEDULED']);

        $this->assertTrue(OrderStateMachine::canTransition($order, 'PENDING'));
        $this->assertTrue(OrderStateMachine::canTransition($order, 'CANCELLED'));
        $this->assertFalse(OrderStateMachine::canTransition($order, 'ACCEPTED'));
        $this->assertFalse(OrderStateMachine::canTransition($order, 'PREPARING'));
        $this->assertFalse(OrderStateMachine::canTransition($order, 'PARTNER_ASSIGNED'));

        // Scheduled grocery orders keep their early-accept path.
        $grocery = new Order(['order_type' => 'grocery', 'status' => 'SCHEDULED']);
        $this->assertTrue(OrderStateMachine::canTransition($grocery, 'ACCEPTED'));
    }
}
