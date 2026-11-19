<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Refund;
use App\Models\Ride;
use App\Models\Role;
use App\Models\SosIncident;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Must-haves #3 and #4: admin support ticket handling (status controls,
 * full thread, linked ride, pagination/filters) and ride complaints
 * (refunds from ride tickets and for completed rides, ride detail lists
 * SOS incidents and tickets).
 */
class AdminSupportRideComplaintTest extends TestCase
{
    use RefreshDatabase;

    // ---------------------------------------------------------------
    // Support tickets: list, filters, pagination, linked reference
    // ---------------------------------------------------------------

    public function test_ticket_list_is_paginated_filtered_and_labels_linked_ride_and_order(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'wallet', Ride::PAYMENT_STATUS_PAID);
        $order = $this->makeOrder($customer);

        $rideTicket = $this->makeTicket($customer, 'ride', $ride->id, 'open');
        $orderTicket = $this->makeTicket($customer, 'order', $order->id, 'in_progress');
        $this->makeTicket($customer, null, null, 'closed');

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $page = $this->getJson('/api/v1/admin/support-tickets?per_page=2')->assertOk();
        $this->assertSame(3, $page->json('data.total'));
        $this->assertSame(2, $page->json('data.last_page'));
        $this->assertCount(2, $page->json('data.data'));

        $this->getJson('/api/v1/admin/support-tickets?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.data');

        // per_page is clamped (no unbounded dumps).
        $this->assertSame(100, $this->getJson('/api/v1/admin/support-tickets?per_page=5000')->json('data.per_page'));

        $rides = $this->getJson('/api/v1/admin/support-tickets?reference_type=ride')->assertOk()->json('data.data');
        $this->assertSame([$rideTicket->id], array_column($rides, 'id'));
        $this->assertSame('ride', $rides[0]['reference']['type']);
        $this->assertSame($ride->ride_number, $rides[0]['reference']['number']);

        $orders = $this->getJson('/api/v1/admin/support-tickets?reference_type=order')->json('data.data');
        $this->assertSame($order->order_number, $orders[0]['reference']['number']);

        $active = $this->getJson('/api/v1/admin/support-tickets?status=open,in_progress')->json('data.data');
        $this->assertEqualsCanonicalizing([$rideTicket->id, $orderTicket->id], array_column($active, 'id'));

        // Search by the linked ride number.
        $found = $this->getJson('/api/v1/admin/support-tickets?search='.$ride->ride_number)->json('data.data');
        $this->assertSame([$rideTicket->id], array_column($found, 'id'));
    }

    public function test_ticket_detail_shows_full_thread_in_order_and_the_linked_ride_with_sos(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'wallet', Ride::PAYMENT_STATUS_PAID);
        $ticket = $this->makeTicket($customer, 'ride', $ride->id, 'open');
        SosIncident::create(['ride_id' => $ride->id, 'user_id' => $customer->id, 'status' => 'resolved', 'ride_status' => 'IN_PROGRESS', 'message' => 'Driver rash']);

        $admin = $this->makeSuperAdmin();

        Sanctum::actingAs($customer, ['*']);
        $this->postJson("/api/v1/support-tickets/{$ticket->id}/messages", ['message' => 'Customer first'])->assertSuccessful();

        Sanctum::actingAs($admin, ['*']);
        $this->putJson("/api/v1/admin/support-tickets/{$ticket->id}", ['reply' => 'Admin second'])->assertOk();

        Sanctum::actingAs($customer, ['*']);
        $this->postJson("/api/v1/support-tickets/{$ticket->id}/messages", ['message' => 'Customer third'])->assertSuccessful();

        Sanctum::actingAs($admin, ['*']);
        $show = $this->getJson("/api/v1/admin/support-tickets/{$ticket->id}")->assertOk();

        $this->assertSame(['Customer first', 'Admin second', 'Customer third'], array_column($show->json('data.messages'), 'message'));
        $this->assertSame([true, false, true], array_column($show->json('data.messages'), 'is_from_customer'));
        $this->assertSame($ride->ride_number, $show->json('data.ride.ride_number'));
        $this->assertSame($customer->id, $show->json('data.ride.user.id'));
        $this->assertCount(1, $show->json('data.ride.sos_incidents'));
        $this->assertSame('Driver rash', $show->json('data.ride.sos_incidents.0.message'));
        $this->assertEquals(150, $show->json('data.refund_summary.remaining_refundable_amount'));
        $this->assertTrue($show->json('data.refund_summary.can_approve_refund'));
        $this->assertSame(['wallet'], $show->json('data.refund_summary.allowed_destinations'));
    }

    public function test_admin_resolves_closes_and_reopens_a_ticket(): void
    {
        $customer = $this->makeCustomer();
        $ticket = $this->makeTicket($customer, null, null, 'open');
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->putJson("/api/v1/admin/support-tickets/{$ticket->id}", ['status' => 'resolved'])->assertOk();
        $this->assertNotNull($ticket->fresh()->resolved_at);

        $this->putJson("/api/v1/admin/support-tickets/{$ticket->id}", ['status' => 'closed'])->assertOk();
        $this->assertNotNull($ticket->fresh()->closed_at);

        // closed -> resolved is not a valid transition.
        $this->putJson("/api/v1/admin/support-tickets/{$ticket->id}", ['status' => 'resolved'])->assertStatus(422);

        $this->putJson("/api/v1/admin/support-tickets/{$ticket->id}", ['status' => 'open'])->assertOk();
        $fresh = $ticket->fresh();
        $this->assertSame('open', $fresh->status);
        $this->assertNull($fresh->resolved_at);
        $this->assertNull($fresh->closed_at);

        // Unknown status is rejected.
        $this->putJson("/api/v1/admin/support-tickets/{$ticket->id}", ['status' => 'deleted'])->assertStatus(422);
    }

    // ---------------------------------------------------------------
    // Ride complaints: refund from a ride ticket
    // ---------------------------------------------------------------

    public function test_ride_ticket_refund_credits_wallet_once_and_resolves_ticket(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'wallet', Ride::PAYMENT_STATUS_PAID);
        $ticket = $this->makeTicket($customer, 'ride', $ride->id, 'open');
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        // Over the fare.
        $this->postJson("/api/v1/admin/support-tickets/{$ticket->id}/refund", ['amount' => 151, 'reason' => 'Overcharged'])
            ->assertStatus(422);

        $this->postJson("/api/v1/admin/support-tickets/{$ticket->id}/refund", [
            'amount' => 50,
            'reason' => 'Driver took a much longer route than needed, partial refund approved',
        ])->assertCreated()->assertJsonPath('data.status', 'COMPLETED');

        $this->assertEquals(50, app(WalletService::class)->available($customer, 'customer')->major());
        $fresh = $ticket->fresh();
        $this->assertSame('resolved', $fresh->status);
        $this->assertNotEmpty($fresh->meta['refund_id']);
        $this->assertSame('PARTIALLY_REFUNDED', $ride->fresh()->payment_status);

        $refund = Refund::findOrFail($fresh->meta['refund_id']);
        $this->assertSame(Ride::class, $refund->refundable_type);
        $this->assertSame($ride->id, (int) $refund->refundable_id);
        $this->assertSame($ticket->id, $refund->meta['ticket_id']);

        // A second approval on the same ticket is refused.
        $this->postJson("/api/v1/admin/support-tickets/{$ticket->id}/refund", ['amount' => 10, 'reason' => 'Again'])
            ->assertStatus(409);
        $this->assertSame(1, Refund::where('refundable_type', Ride::class)->where('refundable_id', $ride->id)->count());

        $show = $this->getJson("/api/v1/admin/support-tickets/{$ticket->id}")->assertOk();
        $this->assertFalse($show->json('data.refund_summary.can_approve_refund'));
        $this->assertEquals(100, $show->json('data.refund_summary.remaining_refundable_amount'));
    }

    public function test_driver_ticket_about_a_ride_cannot_refund_anyone(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'wallet', Ride::PAYMENT_STATUS_PAID);
        $driverUser = User::factory()->create(['user_type' => 'driver']);
        $ticket = $this->makeTicket($driverUser, 'ride', $ride->id, 'open');
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->getJson("/api/v1/admin/support-tickets/{$ticket->id}")
            ->assertOk()
            ->assertJsonPath('data.refund_summary.can_approve_refund', false);

        $this->postJson("/api/v1/admin/support-tickets/{$ticket->id}/refund", ['amount' => 20, 'reason' => 'Goodwill'])
            ->assertStatus(422);

        $this->assertSame(0, Refund::count());
        $this->assertEquals(0, app(WalletService::class)->available($driverUser, 'customer')->major());
        $this->assertEquals(0, app(WalletService::class)->available($customer, 'customer')->major());
    }

    public function test_unpaid_or_active_ride_ticket_cannot_be_refunded(): void
    {
        $customer = $this->makeCustomer();
        $active = $this->makeRide($customer, Ride::STATUS_IN_PROGRESS, 'cash', Ride::PAYMENT_STATUS_PENDING);
        $unpaid = $this->makeRide($customer, Ride::STATUS_CANCELLED, 'cash', Ride::PAYMENT_STATUS_PENDING);
        $activeTicket = $this->makeTicket($customer, 'ride', $active->id, 'open');
        $unpaidTicket = $this->makeTicket($customer, 'ride', $unpaid->id, 'open');
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->postJson("/api/v1/admin/support-tickets/{$activeTicket->id}/refund", ['amount' => 20, 'reason' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Only a completed or cancelled ride can be refunded');
        $this->postJson("/api/v1/admin/support-tickets/{$unpaidTicket->id}/refund", ['amount' => 20, 'reason' => 'x'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This ride has no settled payment to refund');

        // Validation: amount must be positive.
        $this->postJson("/api/v1/admin/support-tickets/{$unpaidTicket->id}/refund", ['amount' => -5, 'reason' => 'x'])
            ->assertStatus(422);

        $this->assertSame(0, Refund::count());
    }

    public function test_order_ticket_refund_accepts_a_long_admin_reason(): void
    {
        $customer = $this->makeCustomer();
        $order = $this->makeOrder($customer);
        Payment::create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'payable_type' => Order::class,
            'payable_id' => $order->id,
            'amount' => 125,
            'amount_paise' => 12500,
            'currency' => 'INR',
            'method' => 'wallet',
            'gateway' => 'wallet',
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_'.Str::random(10),
        ]);
        $ticket = $this->makeTicket($customer, 'order', $order->id, 'open');
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $reason = str_repeat('Long admin explanation. ', 10);
        $this->postJson("/api/v1/admin/support-tickets/{$ticket->id}/refund", ['amount' => 25, 'reason' => $reason])
            ->assertCreated();

        $refund = Refund::sole();
        $this->assertSame('support_ticket', $refund->reason);
        $this->assertStringContainsString('Long admin explanation.', $refund->notes);
    }

    // ---------------------------------------------------------------
    // Ride complaints: refund a completed ride from the ride page
    // ---------------------------------------------------------------

    public function test_admin_refunds_completed_online_ride_partially_and_never_beyond_the_fare(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'online', Ride::PAYMENT_STATUS_PAID);
        $this->makeRidePayment($customer, $ride, 150);

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('refund')->once()->andReturn(['id' => 'rfnd_ride_1', 'status' => 'processed', 'amount' => 5000]);
        });

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 100, 'reason' => 'Overcharged'])
            ->assertCreated()
            ->assertJsonPath('data.refund.status', 'COMPLETED')
            ->assertJsonPath('data.ride.refund_summary.remaining_refundable_amount', 50);

        $this->assertEquals(100, app(WalletService::class)->available($customer, 'customer')->major());

        // 100 + 60 > 150 fare: refused.
        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 60, 'reason' => 'More'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Refund amount exceeds the refundable balance');

        // To the original payment method through the gateway.
        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 50, 'reason' => 'Rest', 'destination' => 'original_payment'])
            ->assertCreated();

        $this->assertSame('REFUNDED', $ride->fresh()->payment_status);
        $this->assertSame(2, Refund::where('refundable_type', Ride::class)->where('refundable_id', $ride->id)->count());

        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 1, 'reason' => 'Extra'])
            ->assertStatus(422);
    }

    public function test_idempotency_key_replay_returns_the_same_ride_refund(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'cash', Ride::PAYMENT_STATUS_PAID);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $headers = ['Idempotency-Key' => 'ride-refund-abc-123'];
        $first = $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 30, 'reason' => 'Rude driver'], $headers)
            ->assertCreated()->json('data.refund.id');
        $second = $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 30, 'reason' => 'Rude driver'], $headers)
            ->assertCreated()->json('data.refund.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, Refund::count());
        $this->assertEquals(30, app(WalletService::class)->available($customer, 'customer')->major());
        $this->assertSame('wallet', Refund::sole()->meta['destination']);
    }

    public function test_ride_refund_rejects_bad_input_and_unknown_rides(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'wallet', Ride::PAYMENT_STATUS_PAID);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 10])->assertStatus(422);
        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 0, 'reason' => 'Zero'])->assertStatus(422);
        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 10, 'reason' => 'Bad dest', 'destination' => 'bank'])->assertStatus(422);
        $this->postJson('/api/v1/admin/rides/999999/refund', ['amount' => 10, 'reason' => 'Ghost'])->assertStatus(404);
        $this->assertSame(0, Refund::count());
    }

    public function test_ride_refund_requires_rides_refund_permission(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'wallet', Ride::PAYMENT_STATUS_PAID);
        $ticket = $this->makeTicket($customer, 'ride', $ride->id, 'open');

        Sanctum::actingAs($customer, ['*']);
        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 10, 'reason' => 'Self refund'])->assertStatus(403);
        $this->postJson("/api/v1/admin/support-tickets/{$ticket->id}/refund", ['amount' => 10, 'reason' => 'Self refund'])->assertStatus(403);

        // A support agent who can view rides and update tickets, but holds no refund permission.
        Sanctum::actingAs($this->makeScopedAdmin(['rides.view', 'support.view', 'support.update']), ['*']);
        $this->getJson("/api/v1/admin/rides/{$ride->id}")->assertOk();
        $this->putJson("/api/v1/admin/support-tickets/{$ticket->id}", ['status' => 'in_progress'])->assertOk();
        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 10, 'reason' => 'Goodwill'])->assertStatus(403);
        $this->postJson("/api/v1/admin/support-tickets/{$ticket->id}/refund", ['amount' => 10, 'reason' => 'Goodwill'])->assertStatus(403);

        $this->assertSame(0, Refund::count());

        Sanctum::actingAs($this->makeScopedAdmin(['rides.view', 'rides.refund'], 'ops_refunder'), ['*']);
        $this->postJson("/api/v1/admin/rides/{$ride->id}/refund", ['amount' => 10, 'reason' => 'Goodwill'])->assertCreated();
    }

    // ---------------------------------------------------------------
    // Ride detail lists SOS incidents, tickets and refunds
    // ---------------------------------------------------------------

    public function test_ride_detail_lists_sos_incidents_tickets_and_refunds(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'wallet', Ride::PAYMENT_STATUS_PAID);
        $otherRide = $this->makeRide($customer, Ride::STATUS_COMPLETED, 'wallet', Ride::PAYMENT_STATUS_PAID);

        SosIncident::create(['ride_id' => $ride->id, 'user_id' => $customer->id, 'status' => 'open', 'ride_status' => 'IN_PROGRESS', 'message' => 'Help']);
        SosIncident::create(['ride_id' => $otherRide->id, 'user_id' => $customer->id, 'status' => 'open', 'ride_status' => 'IN_PROGRESS']);
        $ticket = $this->makeTicket($customer, 'ride', $ride->id, 'open');
        $this->makeTicket($customer, 'ride', $otherRide->id, 'open');

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $this->postJson("/api/v1/admin/support-tickets/{$ticket->id}/refund", ['amount' => 20, 'reason' => 'Complaint'])->assertCreated();

        $show = $this->getJson("/api/v1/admin/rides/{$ride->id}")->assertOk();
        $this->assertCount(1, $show->json('data.sos_incidents'));
        $this->assertSame('Help', $show->json('data.sos_incidents.0.message'));
        $this->assertSame([$ticket->id], array_column($show->json('data.support_tickets'), 'id'));
        $this->assertSame($customer->id, $show->json('data.support_tickets.0.raised_by.id'));
        $this->assertCount(1, $show->json('data.refunds'));
        $this->assertSame($ticket->id, $show->json('data.refunds.0.ticket_id'));
        $this->assertEquals(130, $show->json('data.refund_summary.remaining_refundable_amount'));
        $this->assertEquals(20, $show->json('data.refund_summary.previously_refunded_amount'));
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeSuperAdmin(): User
    {
        Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::where('slug', 'super_admin')->first()->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeScopedAdmin(array $slugs, string $roleSlug = 'support_admin'): User
    {
        $role = Role::updateOrCreate(['slug' => $roleSlug], ['name' => $roleSlug, 'is_system' => $roleSlug === 'support_admin']);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    private function makeCustomer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function makeRide(User $customer, string $status, string $method, string $paymentStatus): Ride
    {
        $vehicleType = VehicleType::factory()->create();
        $driver = Driver::factory()->create(['vehicle_type_id' => $vehicleType->id]);

        return Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => $status,
            'pickup_address' => 'Airport Road',
            'pickup_latitude' => 21.49,
            'pickup_longitude' => 86.93,
            'destination_address' => 'Station Square',
            'destination_latitude' => 21.50,
            'destination_longitude' => 86.92,
            'estimated_fare' => 140,
            'final_fare' => $status === Ride::STATUS_COMPLETED ? 150 : null,
            'payment_method' => $method,
            'payment_status' => $paymentStatus,
            'cash_collected' => $method === 'cash' && $paymentStatus === Ride::PAYMENT_STATUS_PAID,
            'cash_settled' => $method === 'cash' && $paymentStatus === Ride::PAYMENT_STATUS_PAID,
            'otp' => '1234',
        ]);
    }

    private function makeRidePayment(User $customer, Ride $ride, float $amount): Payment
    {
        return $ride->payments()->create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'amount' => $amount,
            'amount_paise' => (int) round($amount * 100),
            'currency' => 'INR',
            'method' => 'card',
            'gateway' => 'razorpay',
            'provider_payment_id' => 'pay_'.Str::random(8),
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_'.Str::random(10),
        ]);
    }

    private function makeOrder(User $customer): Order
    {
        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'order_type' => 'food',
            'status' => 'DELIVERED',
            'payment_status' => 'PAID',
            'payment_method' => 'wallet',
            'subtotal' => 100,
            'tax_amount' => 5,
            'delivery_fee' => 20,
            'discount_amount' => 0,
            'total_amount' => 125,
        ]);
    }

    private function makeTicket(User $user, ?string $referenceType, ?int $referenceId, string $status): SupportTicket
    {
        return SupportTicket::create([
            'ticket_number' => 'TKT_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'ticket_type' => $referenceType ?? 'general',
            'subject' => 'Issue '.Str::random(4),
            'description' => 'Something went wrong',
            'priority' => 'medium',
            'status' => $status,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'meta' => ['module' => $referenceType ?? 'general'],
        ]);
    }
}
