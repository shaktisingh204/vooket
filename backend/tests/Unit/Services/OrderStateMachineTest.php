<?php

namespace Tests\Unit\Services;

use App\Exceptions\InvalidOrderTransitionException;
use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\OrderStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OrderStateMachineTest extends TestCase
{
    use RefreshDatabase;

    public function test_food_order_moves_through_the_full_chain(): void
    {
        $order = $this->makeOrder('food', 'PENDING');

        foreach (['PLACED', 'ACCEPTED', 'PREPARING', 'READY', 'PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'ARRIVED', 'DELIVERED'] as $target) {
            OrderStateMachine::assertCanTransition($order, $target);
            $order->update(['status' => $target]);
        }

        $this->assertSame('DELIVERED', $order->fresh()->status);
    }

    public function test_grocery_order_moves_through_picking_and_packed_chain(): void
    {
        $order = $this->makeOrder('grocery', 'PENDING');

        foreach (['PLACED', 'CONFIRMED', 'PICKING', 'PACKED', 'READY', 'PARTNER_ASSIGNED', 'PICKED_UP', 'OUT_FOR_DELIVERY', 'DELIVERED'] as $target) {
            OrderStateMachine::assertCanTransition($order, $target);
            $order->update(['status' => $target]);
        }

        $this->assertSame('DELIVERED', $order->fresh()->status);
    }

    public function test_grocery_allows_processing_then_packed_step(): void
    {
        $order = $this->makeOrder('grocery', 'PENDING');

        foreach (['PLACED', 'PROCESSING', 'PACKED', 'READY'] as $target) {
            OrderStateMachine::assertCanTransition($order, $target);
            $order->update(['status' => $target]);
        }

        $this->assertSame('READY', $order->fresh()->status);
    }

    public function test_returns_false_for_illegal_food_jump_from_preparing_to_delivered(): void
    {
        $order = $this->makeOrder('food', 'PREPARING');

        $this->assertFalse(OrderStateMachine::canTransition($order, 'DELIVERED'));
    }

    public function test_returns_false_for_grocery_only_status_on_food_order(): void
    {
        $order = $this->makeOrder('food', 'CONFIRMED');

        $this->assertFalse(OrderStateMachine::canTransition($order, 'PICKING'));
        $this->assertFalse(OrderStateMachine::canTransition($order, 'PACKED'));
    }

    public function test_assert_can_transition_rejects_illegal_move_and_reports_statuses(): void
    {
        $order = $this->makeOrder('food', 'PREPARING');

        try {
            OrderStateMachine::assertCanTransition($order, 'DELIVERED');
            $this->fail('Expected InvalidOrderTransitionException');
        } catch (InvalidOrderTransitionException $e) {
            $this->assertSame('PREPARING', $e->currentStatus);
            $this->assertSame('DELIVERED', $e->targetStatus);
            $this->assertSame($order->id, $e->orderId);
            $this->assertStringContainsString($order->order_number, $e->getMessage());
        }
    }

    public function test_delivered_and_cancelled_are_terminal(): void
    {
        $delivered = $this->makeOrder('food', 'DELIVERED');
        $cancelled = $this->makeOrder('food', 'CANCELLED');

        $this->assertFalse(OrderStateMachine::canTransition($delivered, 'CANCELLED'));
        $this->assertFalse(OrderStateMachine::canTransition($delivered, 'ARRIVED'));
        $this->assertFalse(OrderStateMachine::canTransition($cancelled, 'PLACED'));
        $this->assertFalse(OrderStateMachine::canTransition($cancelled, 'DELIVERED'));
    }

    #[DataProvider('preDeliveryFoodStatuses')]
    public function test_cancel_is_legal_from_each_pre_delivery_food_status(string $status): void
    {
        $order = $this->makeOrder('food', $status);

        $this->assertTrue(OrderStateMachine::canTransition($order, 'CANCELLED'));
    }

    #[DataProvider('preDeliveryGroceryStatuses')]
    public function test_cancel_is_legal_from_each_pre_delivery_grocery_status(string $status): void
    {
        $order = $this->makeOrder('grocery', $status);

        $this->assertTrue(OrderStateMachine::canTransition($order, 'CANCELLED'));
    }

    #[DataProvider('dispatchStatuses')]
    public function test_cancel_is_rejected_once_dispatch_has_started(string $status): void
    {
        $order = $this->makeOrder('food', $status);

        $this->assertFalse(OrderStateMachine::canTransition($order, 'CANCELLED'));
    }

    #[DataProvider('notYetAcceptedStatuses')]
    public function test_partner_cannot_be_assigned_before_the_vendor_accepts(string $status): void
    {
        $this->assertFalse(OrderStateMachine::canTransition($this->makeOrder('food', $status), 'PARTNER_ASSIGNED'));
        $this->assertFalse(OrderStateMachine::canTransition($this->makeOrder('grocery', $status), 'PARTNER_ASSIGNED'));
    }

    public static function notYetAcceptedStatuses(): array
    {
        return [
            'pending' => ['PENDING'],
            'placed' => ['PLACED'],
            'scheduled' => ['SCHEDULED'],
        ];
    }

    public function test_partner_can_be_assigned_from_each_vendor_accepted_status(): void
    {
        foreach (['ACCEPTED', 'CONFIRMED', 'PREPARING', 'READY'] as $status) {
            $this->assertTrue(OrderStateMachine::canTransition($this->makeOrder('food', $status), 'PARTNER_ASSIGNED'), $status);
        }

        foreach (['PICKING', 'PROCESSING', 'PACKED'] as $status) {
            $this->assertTrue(OrderStateMachine::canTransition($this->makeOrder('grocery', $status), 'PARTNER_ASSIGNED'), $status);
        }
    }

    #[DataProvider('dispatchStatuses')]
    public function test_only_admin_may_cancel_after_dispatch_and_only_before_out_for_delivery(string $status): void
    {
        $order = $this->makeOrder('food', $status);

        $this->assertSame(
            in_array($status, ['PARTNER_ASSIGNED', 'PICKED_UP'], true),
            OrderStateMachine::canTransition($order, 'CANCELLED', OrderStateMachine::ACTOR_ADMIN)
        );
    }

    public function test_payment_clearance_for_dispatch(): void
    {
        $cod = $this->makeOrder('food', 'READY');
        $unpaidOnline = $this->makeOrder('food', 'READY');
        $unpaidOnline->forceFill(['payment_method' => 'online', 'payment_status' => 'pending']);
        $paidOnline = $this->makeOrder('food', 'READY');
        $paidOnline->forceFill(['payment_method' => 'online', 'payment_status' => 'paid']);
        $walletCovered = $this->makeOrder('food', 'READY');
        $walletCovered->forceFill(['payment_method' => 'wallet', 'payment_status' => 'partial_paid', 'wallet_used' => 120]);

        $this->assertTrue(OrderStateMachine::isPaymentClearedForDispatch($cod));
        $this->assertFalse(OrderStateMachine::isPaymentClearedForDispatch($unpaidOnline));
        $this->assertTrue(OrderStateMachine::isPaymentClearedForDispatch($paidOnline));
        $this->assertTrue(OrderStateMachine::isPaymentClearedForDispatch($walletCovered));

        // A wallet order the balance only partly covered is prepaid, not cash:
        // dispatch must agree with vendor visibility and hold it back.
        $walletShort = $this->makeOrder('food', 'READY');
        $walletShort->forceFill(['payment_method' => 'wallet', 'payment_status' => 'partial_paid', 'wallet_used' => 50]);
        $this->assertFalse(OrderStateMachine::isPaymentClearedForDispatch($walletShort));
        $this->assertTrue($walletShort->isAwaitingOnlinePayment());
    }

    public static function preDeliveryFoodStatuses(): array
    {
        return [
            'pending' => ['PENDING'],
            'placed' => ['PLACED'],
            'accepted' => ['ACCEPTED'],
            'confirmed' => ['CONFIRMED'],
            'preparing' => ['PREPARING'],
            'ready' => ['READY'],
        ];
    }

    public static function preDeliveryGroceryStatuses(): array
    {
        return [
            'pending' => ['PENDING'],
            'placed' => ['PLACED'],
            'accepted' => ['ACCEPTED'],
            'confirmed' => ['CONFIRMED'],
            'picking' => ['PICKING'],
            'processing' => ['PROCESSING'],
            'packed' => ['PACKED'],
            'ready' => ['READY'],
        ];
    }

    public static function dispatchStatuses(): array
    {
        return [
            'partner_assigned' => ['PARTNER_ASSIGNED'],
            'picked_up' => ['PICKED_UP'],
            'out_for_delivery' => ['OUT_FOR_DELIVERY'],
            'arrived' => ['ARRIVED'],
        ];
    }

    private function makeOrder(string $orderType, string $status): Order
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'State Machine Kitchen',
            'owner_name' => 'S M',
            'phone' => '9876543210',
            'vendor_type' => $orderType === 'grocery' ? 'grocery' : 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => $orderType,
            'status' => $status,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 100,
            'delivery_fee' => 20,
            'total_amount' => 120,
        ]);
    }
}
