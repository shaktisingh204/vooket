<?php

namespace Tests\Feature;

use App\Events\OrderReady;
use App\Models\DeliveryPartner;
use App\Models\DispatchLog;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Services\DeliveryService;
use App\Services\Dispatch\OrderDispatchService;
use App\Services\Integration\WebhookNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Order / dispatch state integrity: who may be offered an order, how a
 * partner takes it, when it may be collected, and how an admin recovers it.
 */
class DispatchStateIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();

        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $this->vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Integrity Kitchen',
            'owner_name' => 'Owner',
            'phone' => '9898989111',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);

        Restaurant::create([
            'vendor_id' => $this->vendor->id,
            'name' => 'Integrity Kitchen',
            'slug' => 'integrity-kitchen',
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);
    }

    // -----------------------------------------------------------------
    // Dispatch eligibility
    // -----------------------------------------------------------------

    public function test_requeue_never_offers_an_order_the_vendor_has_not_accepted(): void
    {
        $this->makePartner();
        $pending = $this->makeOrder('PENDING');
        $placed = $this->makeOrder('PLACED');

        $this->artisan('dispatch:requeue')->assertSuccessful();

        $this->assertSame(0, DispatchLog::whereIn('order_id', [$pending->id, $placed->id])->count());
    }

    public function test_requeue_never_offers_an_unpaid_online_order(): void
    {
        $this->makePartner();
        $unpaid = $this->makeOrder('READY', ['payment_method' => 'online', 'payment_status' => 'pending']);

        $this->artisan('dispatch:requeue')->assertSuccessful();

        $this->assertSame(0, DispatchLog::where('order_id', $unpaid->id)->count());
        $this->assertSame('awaiting_payment', app(OrderDispatchService::class)->dispatchForOrder($unpaid)['status']);
    }

    #[DataProvider('dispatchableOrders')]
    public function test_requeue_offers_vendor_accepted_paid_or_cod_orders(string $status, string $method, string $paymentStatus): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder($status, ['payment_method' => $method, 'payment_status' => $paymentStatus]);

        $this->artisan('dispatch:requeue')->assertSuccessful();

        $offer = DispatchLog::where('order_id', $order->id)->first();
        $this->assertNotNull($offer);
        $this->assertSame($partner->id, (int) $offer->candidate_id);
        $this->assertSame(DispatchLog::STATUS_PENDING, $offer->status);
    }

    public static function dispatchableOrders(): array
    {
        return [
            'accepted cod' => ['ACCEPTED', 'cash_on_delivery', 'pending'],
            'preparing cod' => ['PREPARING', 'cash_on_delivery', 'pending'],
            'ready paid online' => ['READY', 'online', 'paid'],
        ];
    }

    public function test_dispatch_reports_why_an_order_is_held_back(): void
    {
        $dispatch = app(OrderDispatchService::class);

        $this->assertSame('awaiting_vendor_acceptance', $dispatch->dispatchForOrder($this->makeOrder('PLACED'))['status']);
        $this->assertSame('not_dispatcheable', $dispatch->dispatchForOrder($this->makeOrder('CANCELLED'))['status']);
        $this->assertSame('awaiting_payment', $dispatch->dispatchForOrder(
            $this->makeOrder('PREPARING', ['payment_method' => 'online', 'payment_status' => 'partial_paid'])
        )['status']);
        $this->assertSame(0, DispatchLog::count());
    }

    public function test_ready_event_does_not_dispatch_an_unpaid_online_order(): void
    {
        $this->makePartner();
        $order = $this->makeOrder('READY', ['payment_method' => 'online', 'payment_status' => 'pending']);

        OrderReady::dispatch($order);

        $this->assertSame(0, DispatchLog::where('order_id', $order->id)->count());

        $order->update(['payment_status' => 'paid']);
        OrderReady::dispatch($order->fresh());

        $this->assertSame(1, DispatchLog::where('order_id', $order->id)->count());
    }

    public function test_area_dispatch_skips_orders_not_yet_accepted(): void
    {
        $partner = $this->makePartner();
        $pending = $this->makeOrder('PENDING');
        $accepted = $this->makeOrder('ACCEPTED');

        app(OrderDispatchService::class)->dispatchForArea($partner);

        $this->assertSame(0, DispatchLog::where('order_id', $pending->id)->count());
        $this->assertSame(1, DispatchLog::where('order_id', $accepted->id)->count());
    }

    public function test_admin_cannot_target_a_partner_for_an_unpaid_online_order(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('READY', ['payment_method' => 'online', 'payment_status' => 'pending']);

        $this->actingAs($this->makeAdmin())
            ->postJson("/api/v1/admin/orders/{$order->id}/assign-delivery-partner", ['delivery_partner_id' => $partner->id])
            ->assertStatus(422);

        $this->assertSame(0, DispatchLog::where('order_id', $order->id)->count());
    }

    // -----------------------------------------------------------------
    // Partner accept
    // -----------------------------------------------------------------

    public function test_partner_accepts_a_preparing_order_through_the_state_machine(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('PREPARING');
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertOk();

        $fresh = $order->fresh();
        $this->assertSame('PARTNER_ASSIGNED', $fresh->status);
        $this->assertSame($partner->id, (int) $fresh->delivery_partner_id);
        $this->assertTrue((bool) $partner->fresh()->is_busy);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'old_status' => 'PREPARING',
            'new_status' => 'PARTNER_ASSIGNED',
            'changed_by' => $partner->user_id,
            'changed_by_type' => 'delivery_partner',
        ]);
    }

    public function test_partner_cannot_accept_an_order_the_vendor_has_not_accepted(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('PENDING');
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertStatus(409);

        $this->assertSame('PENDING', $order->fresh()->status);
        $this->assertNull($order->fresh()->delivery_partner_id);
        $this->assertFalse((bool) $partner->fresh()->is_busy);
        $this->assertSame(DispatchLog::STATUS_EXPIRED, $offer->fresh()->status);
    }

    public function test_partner_cannot_accept_an_unpaid_online_order(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('READY', ['payment_method' => 'online', 'payment_status' => 'pending']);
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertStatus(409);

        $this->assertNull($order->fresh()->delivery_partner_id);
    }

    public function test_two_partners_racing_for_one_order_only_one_wins(): void
    {
        $first = $this->makePartner();
        $second = $this->makePartner();
        $order = $this->makeOrder('READY');
        $firstOffer = $this->makeOffer($order, $first);
        $secondOffer = $this->makeOffer($order, $second);

        Sanctum::actingAs($first->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$firstOffer->id}/accept")->assertOk();

        Sanctum::actingAs($second->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$secondOffer->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This delivery has already been accepted by another partner');

        $this->assertSame($first->id, (int) $order->fresh()->delivery_partner_id);
        $this->assertFalse((bool) $second->fresh()->is_busy);
        $this->assertSame(1, OrderStatusHistory::where('order_id', $order->id)->where('new_status', 'PARTNER_ASSIGNED')->count());
    }

    public function test_a_stale_pending_offer_read_before_the_winner_committed_still_loses(): void
    {
        $first = $this->makePartner();
        $second = $this->makePartner();
        $order = $this->makeOrder('READY');
        $firstOffer = $this->makeOffer($order, $first);
        $secondOffer = $this->makeOffer($order, $second);

        $this->assertSame('assigned', app(DeliveryService::class)->acceptOffer($firstOffer->id, $first)['outcome']);

        // The loser's request saw its offer still pending (it read before the
        // winner committed); the order row lock must still turn it away.
        DispatchLog::whereKey($secondOffer->id)->update(['status' => DispatchLog::STATUS_PENDING]);

        $this->assertSame('taken', app(DeliveryService::class)->acceptOffer($secondOffer->id, $second)['outcome']);
        $this->assertSame($first->id, (int) $order->fresh()->delivery_partner_id);
        $this->assertFalse((bool) $second->fresh()->is_busy);
        $this->assertSame(DispatchLog::STATUS_EXPIRED, $secondOffer->fresh()->status);
    }

    public function test_accepting_the_same_offer_twice_is_idempotent(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertOk();
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertOk();

        $this->assertSame(1, OrderStatusHistory::where('order_id', $order->id)->where('new_status', 'PARTNER_ASSIGNED')->count());
    }

    public function test_expired_offer_is_rejected_and_the_next_candidate_is_promoted(): void
    {
        $partner = $this->makePartner();
        $next = $this->makePartner();
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $partner, ['expires_at' => now()->subSecond()]);
        $queued = $this->makeOffer($order, $next, ['status' => DispatchLog::STATUS_SENT, 'expires_at' => null]);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertStatus(410);

        $this->assertNull($order->fresh()->delivery_partner_id);
        $this->assertSame(DispatchLog::STATUS_EXPIRED, $offer->fresh()->status);
        $this->assertSame(DispatchLog::STATUS_PENDING, $queued->fresh()->status);
    }

    public function test_accept_is_refused_for_a_cancelled_order(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('CANCELLED');
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This order has been cancelled');

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertNull($order->fresh()->delivery_partner_id);
    }

    public function test_retrying_accept_after_an_admin_cancel_is_refused(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $partner);
        $admin = $this->makeAdmin();

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertOk();

        $this->actingAs($admin)
            ->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled'])
            ->assertOk();

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This order has been cancelled');

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertFalse((bool) $partner->fresh()->is_busy);
    }

    public function test_retrying_accept_on_a_delivered_order_is_refused(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $partner);
        app(DeliveryService::class)->acceptOffer($offer->id, $partner);
        Order::whereKey($order->id)->update(['status' => 'DELIVERED', 'delivered_at' => now()]);

        $this->assertSame('unavailable', app(DeliveryService::class)->acceptOffer($offer->id, $partner)['outcome']);
    }

    public function test_accept_is_refused_for_an_offline_partner(): void
    {
        $partner = $this->makePartner(['is_online' => false]);
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('message', 'You must be online to accept deliveries');

        $this->assertNull($order->fresh()->delivery_partner_id);
    }

    public function test_accept_is_refused_for_a_busy_partner(): void
    {
        $partner = $this->makePartner(['is_busy' => true]);
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('message', 'You already have an active delivery');

        $this->assertNull($order->fresh()->delivery_partner_id);
    }

    public function test_partner_cannot_accept_another_partners_offer(): void
    {
        $owner = $this->makePartner();
        $intruder = $this->makePartner();
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $owner);

        Sanctum::actingAs($intruder->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertNotFound();

        $this->assertNull($order->fresh()->delivery_partner_id);
        $this->assertSame(DispatchLog::STATUS_PENDING, $offer->fresh()->status);
    }

    // -----------------------------------------------------------------
    // Pickup gate
    // -----------------------------------------------------------------

    public function test_partner_cannot_pick_up_before_the_vendor_marks_the_order_ready(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('PREPARING');
        $offer = $this->makeOffer($order, $partner);
        $admin = $this->makeAdmin();

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertOk();
        $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => 'picked_up'])
            ->assertStatus(422);
        $this->assertSame('PARTNER_ASSIGNED', $order->fresh()->status);

        // The vendor's READY step is recorded but the partner keeps the job.
        $this->actingAs($admin)
            ->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'ready'])
            ->assertOk();
        $this->assertSame('PARTNER_ASSIGNED', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->ready_at);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => 'picked_up'])
            ->assertOk();
        $this->assertSame('PICKED_UP', $order->fresh()->status);
    }

    public function test_admin_status_update_from_a_stale_read_cannot_overwrite_a_partner_assignment(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('PREPARING', ['preparing_at' => now()]);
        $offer = $this->makeOffer($order, $partner);
        $admin = $this->makeAdmin();

        // The partner's accept commits right after the admin request first
        // loads the order (still PREPARING): the admin save must not act on
        // that stale read.
        $accepted = null;
        Order::retrieved(function (Order $loaded) use ($order, $offer, $partner, &$accepted) {
            if ($accepted === null && $loaded->id === $order->id && $loaded->status === 'PREPARING') {
                $accepted = 'pending';
                $accepted = app(DeliveryService::class)->acceptOffer($offer->id, $partner)['outcome'];
            }
        });

        $this->actingAs($admin)
            ->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'ready'])
            ->assertOk()
            ->assertJsonPath('data.status', 'PARTNER_ASSIGNED');

        $this->assertSame('assigned', $accepted);
        $fresh = $order->fresh();
        $this->assertSame('PARTNER_ASSIGNED', $fresh->status);
        $this->assertSame($partner->id, (int) $fresh->delivery_partner_id);
        $this->assertNotNull($fresh->ready_at);
        $this->assertTrue((bool) $partner->fresh()->is_busy);

        // The audit row records the stage, not a transition that never happened.
        $row = OrderStatusHistory::where('order_id', $order->id)->where('changed_by_type', 'admin')->sole();
        $this->assertSame('READY', $row->status);
        $this->assertSame('PARTNER_ASSIGNED', $row->old_status);
        $this->assertSame('PARTNER_ASSIGNED', $row->new_status);
        $this->assertSame($admin->id, (int) $row->changed_by);
        // A MySQL JSON column does not keep key order: compare by key.
        $meta = (array) $row->meta;
        ksort($meta);
        $this->assertSame(['actor' => 'admin', 'partner_held' => true, 'vendor_stage' => 'READY'], $meta);
        $this->assertSame(0, OrderStatusHistory::where('order_id', $order->id)->where('new_status', 'READY')->count());
    }

    public function test_admin_status_update_still_rejects_an_illegal_jump_on_a_partner_held_order(): void
    {
        $partner = $this->makePartner(['is_busy' => true]);
        $order = $this->makeOrder('PARTNER_ASSIGNED', ['delivery_partner_id' => $partner->id]);

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'out_for_delivery'])
            ->assertStatus(422);

        $this->assertSame('PARTNER_ASSIGNED', $order->fresh()->status);
        $this->assertNull($order->fresh()->out_for_delivery_at);
    }

    #[DataProvider('partnerOwnedStatuses')]
    public function test_admin_cannot_move_an_order_without_a_partner_onto_the_delivery_leg(string $from, string $target): void
    {
        $order = $this->makeOrder($from);

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => $target])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Assign a delivery partner to this order before moving it to '.str_replace('_', ' ', $target).'.');

        $fresh = $order->fresh();
        $this->assertSame($from, $fresh->status);
        $this->assertNull($fresh->delivered_at);
    }

    public static function partnerOwnedStatuses(): array
    {
        return [
            'ready to out for delivery' => ['READY', 'out_for_delivery'],
            'out for delivery to arrived' => ['OUT_FOR_DELIVERY', 'arrived'],
            'out for delivery to delivered' => ['OUT_FOR_DELIVERY', 'delivered'],
        ];
    }

    public function test_active_job_tells_the_partner_when_the_order_is_ready_for_pickup(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('PREPARING');
        $offer = $this->makeOffer($order, $partner);
        app(DeliveryService::class)->acceptOffer($offer->id, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->getJson('/api/v1/delivery-partner/active-job')
            ->assertOk()
            ->assertJsonPath('data.status', 'PARTNER_ASSIGNED')
            ->assertJsonPath('data.ready_at', null)
            ->assertJsonPath('data.ready_for_pickup', false);

        Order::whereKey($order->id)->update(['ready_at' => now()]);

        $this->getJson('/api/v1/delivery-partner/active-job')
            ->assertOk()
            ->assertJsonPath('data.status', 'PARTNER_ASSIGNED')
            ->assertJsonPath('data.ready_for_pickup', true);
    }

    public function test_grocery_order_taken_once_packed_can_be_picked_up(): void
    {
        $partner = $this->makePartner(['service_type' => 'grocery']);
        $order = $this->makeOrder('PACKED', ['order_type' => 'grocery']);
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertOk();
        $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => 'picked_up'])
            ->assertOk();

        $this->assertSame('PICKED_UP', $order->fresh()->status);
    }

    public function test_grocery_order_still_picking_cannot_be_picked_up(): void
    {
        $partner = $this->makePartner(['service_type' => 'grocery']);
        $order = $this->makeOrder('PICKING', ['order_type' => 'grocery']);
        $offer = $this->makeOffer($order, $partner);

        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson("/api/v1/delivery-partner/orders/{$offer->id}/accept")->assertOk();
        $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => 'picked_up'])
            ->assertStatus(422);

        $this->assertSame('PARTNER_ASSIGNED', $order->fresh()->status);
    }

    // -----------------------------------------------------------------
    // Admin recovery
    // -----------------------------------------------------------------

    #[DataProvider('adminCancelableStatuses')]
    public function test_admin_can_cancel_an_order_held_by_a_partner(string $status): void
    {
        $partner = $this->makePartner(['is_busy' => true]);
        $order = $this->makeOrder($status, ['delivery_partner_id' => $partner->id, 'ready_at' => now()]);

        $this->actingAs($this->makeAdmin())
            ->putJson("/api/v1/admin/orders/{$order->id}/status", ['status' => 'cancelled', 'note' => 'Customer unreachable'])
            ->assertOk();

        $this->assertSame('CANCELLED', $order->fresh()->status);
        $this->assertSame('admin', $order->fresh()->cancelled_by_type);
        $this->assertFalse((bool) $partner->fresh()->is_busy);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'old_status' => $status,
            'new_status' => 'CANCELLED',
            'changed_by_type' => 'admin',
        ]);
    }

    public static function adminCancelableStatuses(): array
    {
        return [
            'partner assigned' => ['PARTNER_ASSIGNED'],
            'picked up' => ['PICKED_UP'],
        ];
    }

    public function test_customer_still_cannot_cancel_once_a_partner_is_assigned(): void
    {
        $partner = $this->makePartner(['is_busy' => true]);
        $order = $this->makeOrder('PARTNER_ASSIGNED', ['delivery_partner_id' => $partner->id]);

        Sanctum::actingAs($order->user, ['*']);
        $this->postJson("/api/v1/orders/{$order->id}/cancel", ['reason' => 'Changed my mind'])
            ->assertStatus(400);

        $this->assertSame('PARTNER_ASSIGNED', $order->fresh()->status);
        $this->assertTrue((bool) $partner->fresh()->is_busy);
    }

    public function test_admin_unassigns_a_partner_and_the_order_is_redispatched_to_someone_else(): void
    {
        $removed = $this->makePartner();
        $replacement = $this->makePartner();
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $removed);
        $this->assertSame('assigned', app(DeliveryService::class)->acceptOffer($offer->id, $removed)['outcome']);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/orders/{$order->id}/unassign-partner", ['note' => 'Partner not moving'])
            ->assertOk()
            ->assertJsonPath('data.status', 'READY');

        $fresh = $order->fresh();
        $this->assertNull($fresh->delivery_partner_id);
        $this->assertSame('READY', $fresh->status);
        $this->assertFalse((bool) $removed->fresh()->is_busy);
        $this->assertSame(DispatchLog::STATUS_REJECTED, $offer->fresh()->status);
        $this->assertDatabaseHas('order_status_histories', [
            'order_id' => $order->id,
            'old_status' => 'PARTNER_ASSIGNED',
            'new_status' => 'READY',
            'changed_by' => $admin->id,
            'changed_by_type' => 'admin',
        ]);

        $live = DispatchLog::where('order_id', $order->id)->where('status', DispatchLog::STATUS_PENDING)->get();
        $this->assertCount(1, $live);
        $this->assertSame($replacement->id, (int) $live->first()->candidate_id);
    }

    public function test_unassign_restores_the_preparation_status_when_the_order_is_not_ready(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('PREPARING', ['preparing_at' => now()]);
        $offer = $this->makeOffer($order, $partner);
        app(DeliveryService::class)->acceptOffer($offer->id, $partner);

        $this->actingAs($this->makeAdmin())
            ->postJson("/api/v1/admin/orders/{$order->id}/unassign-partner", ['redispatch' => false])
            ->assertOk();

        $this->assertSame('PREPARING', $order->fresh()->status);
        $this->assertSame(0, DispatchLog::where('order_id', $order->id)->where('status', DispatchLog::STATUS_PENDING)->count());
    }

    public function test_admin_cannot_unassign_after_the_partner_picked_the_order_up(): void
    {
        $partner = $this->makePartner(['is_busy' => true]);
        $order = $this->makeOrder('PICKED_UP', ['delivery_partner_id' => $partner->id]);

        $this->actingAs($this->makeAdmin())
            ->postJson("/api/v1/admin/orders/{$order->id}/unassign-partner")
            ->assertStatus(422);

        $this->assertSame($partner->id, (int) $order->fresh()->delivery_partner_id);
        $this->assertSame('PICKED_UP', $order->fresh()->status);
    }

    public function test_admin_reassigns_an_order_to_another_partner(): void
    {
        $first = $this->makePartner();
        $second = $this->makePartner();
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $first);
        app(DeliveryService::class)->acceptOffer($offer->id, $first);

        $this->actingAs($this->makeAdmin())
            ->postJson("/api/v1/admin/orders/{$order->id}/reassign-partner", ['partner_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'PARTNER_ASSIGNED');

        $this->assertSame($second->id, (int) $order->fresh()->delivery_partner_id);
        $this->assertFalse((bool) $first->fresh()->is_busy);
        $this->assertTrue((bool) $second->fresh()->is_busy);
    }

    public function test_reassign_to_an_ineligible_partner_keeps_the_original_assignment(): void
    {
        $first = $this->makePartner();
        $offline = $this->makePartner(['is_online' => false]);
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $first);
        app(DeliveryService::class)->acceptOffer($offer->id, $first);

        $this->actingAs($this->makeAdmin())
            ->postJson("/api/v1/admin/orders/{$order->id}/reassign-partner", ['partner_id' => $offline->id])
            ->assertStatus(409);

        $fresh = $order->fresh();
        $this->assertSame($first->id, (int) $fresh->delivery_partner_id);
        $this->assertSame('PARTNER_ASSIGNED', $fresh->status);
        $this->assertTrue((bool) $first->fresh()->is_busy);
    }

    public function test_a_rolled_back_reassign_never_announces_the_unassignment(): void
    {
        $first = $this->makePartner();
        $offline = $this->makePartner(['is_online' => false]);
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $first);
        app(DeliveryService::class)->acceptOffer($offer->id, $first);
        $admin = $this->makeAdmin();

        $notifier = $this->spy(WebhookNotifier::class);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/orders/{$order->id}/reassign-partner", ['partner_id' => $offline->id])
            ->assertStatus(409);

        $notifier->shouldNotHaveReceived('orderUpdated');
        $this->assertSame($first->id, (int) $order->fresh()->delivery_partner_id);
    }

    public function test_a_committed_unassign_still_sends_the_order_updated_webhook(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('READY');
        $offer = $this->makeOffer($order, $partner);
        app(DeliveryService::class)->acceptOffer($offer->id, $partner);
        $admin = $this->makeAdmin();

        $notifier = $this->spy(WebhookNotifier::class);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/orders/{$order->id}/unassign-partner", ['redispatch' => false])
            ->assertOk();

        $notifier->shouldHaveReceived('orderUpdated')
            ->withArgs(fn (Order $sent) => $sent->id === $order->id && $sent->delivery_partner_id === null);
    }

    public function test_non_admin_cannot_unassign_or_reassign(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('PARTNER_ASSIGNED', ['delivery_partner_id' => $partner->id]);

        Sanctum::actingAs($this->vendor->user, ['*']);
        $this->postJson("/api/v1/admin/orders/{$order->id}/unassign-partner")->assertForbidden();
        $this->postJson("/api/v1/admin/orders/{$order->id}/reassign-partner", ['partner_id' => $partner->id])->assertForbidden();

        $this->assertSame($partner->id, (int) $order->fresh()->delivery_partner_id);
    }

    // -----------------------------------------------------------------
    // Offer expiry
    // -----------------------------------------------------------------

    public function test_scheduled_sweep_expires_lapsed_offers_and_promotes_the_next_candidate(): void
    {
        $first = $this->makePartner();
        $next = $this->makePartner();
        $order = $this->makeOrder('READY');
        $lapsed = $this->makeOffer($order, $first, ['expires_at' => now()->subMinute()]);
        $queued = $this->makeOffer($order, $next, ['status' => DispatchLog::STATUS_SENT, 'expires_at' => null]);

        $this->artisan('dispatch:requeue')->assertSuccessful();

        $this->assertSame(DispatchLog::STATUS_EXPIRED, $lapsed->fresh()->status);
        $this->assertSame(DispatchLog::STATUS_PENDING, $queued->fresh()->status);
        $this->assertNotNull($queued->fresh()->expires_at);
    }

    public function test_sweep_withdraws_live_offers_of_an_order_that_was_taken_or_cancelled(): void
    {
        $partner = $this->makePartner();
        $cancelled = $this->makeOrder('CANCELLED');
        $offer = $this->makeOffer($cancelled, $partner);
        $queued = $this->makeOffer($cancelled, $this->makePartner(), ['status' => DispatchLog::STATUS_SENT, 'expires_at' => null]);

        $this->artisan('dispatch:requeue')->assertSuccessful();

        $this->assertSame(DispatchLog::STATUS_EXPIRED, $offer->fresh()->status);
        $this->assertSame(DispatchLog::STATUS_EXPIRED, $queued->fresh()->status);
    }

    public function test_partner_poll_uses_the_same_expiry_and_hides_lapsed_offers(): void
    {
        $partner = $this->makePartner();
        $order = $this->makeOrder('READY');
        $this->makeOffer($order, $partner, ['expires_at' => now()->subSecond()]);

        Sanctum::actingAs($partner->user, ['*']);
        $this->getJson('/api/v1/delivery-partner/incoming-orders')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->assertSame(0, DispatchLog::where('order_id', $order->id)->where('status', DispatchLog::STATUS_PENDING)->count());
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(string $status, array $overrides = []): Order
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        return Order::create(array_merge([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $this->vendor->id,
            'restaurant_id' => Restaurant::where('vendor_id', $this->vendor->id)->value('id'),
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePartner(array $overrides = []): DeliveryPartner
    {
        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create(array_merge([
            'user_id' => $partnerUser->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => 12.9717,
            'longitude' => 77.5947,
            'last_location_at' => now(),
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOffer(Order $order, DeliveryPartner $partner, array $overrides = []): DispatchLog
    {
        return DispatchLog::create(array_merge([
            'dispatch_type' => 'delivery',
            'order_id' => $order->id,
            'candidate_id' => $partner->id,
            'candidate_type' => DispatchLog::CANDIDATE_TYPE_DELIVERY_PARTNER,
            'distance_km' => 0.2,
            'status' => DispatchLog::STATUS_PENDING,
            'expires_at' => now()->addMinute(),
        ], $overrides));
    }

    private function makeAdmin(): User
    {
        $adminRole = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::create([
            'name' => 'Integrity Admin',
            'email' => 'integrity-admin@example.com',
            'phone' => '9000000177',
            'password' => Hash::make('secret'),
            'user_type' => 'super_admin',
            'is_active' => true,
        ]);
        $admin->roles()->sync([$adminRole->id]);

        return $admin;
    }
}
