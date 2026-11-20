<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\PaymentGatewayInterface;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

class AdminOpsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_lists_and_filters_rides_with_pagination(): void
    {
        $customer = $this->makeCustomer();
        $driver = $this->makeDriver();
        $this->makeRide($customer, $driver, Ride::STATUS_COMPLETED);
        $active = $this->makeRide($customer, $driver, Ride::STATUS_IN_PROGRESS);
        $this->makeRide($customer, null, Ride::STATUS_REQUESTING);

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $all = $this->getJson('/api/v1/admin/rides?per_page=2')->assertOk();
        $this->assertCount(2, $all->json('data'));
        $this->assertSame(3, $all->json('meta.pagination.total'));

        $inProgress = $this->getJson('/api/v1/admin/rides?status=in_progress')->assertOk()->json('data');
        $this->assertSame([$active->ride_number], array_column($inProgress, 'ride_number'));

        $this->assertCount(2, $this->getJson('/api/v1/admin/rides?status=active')->assertOk()->json('data'));

        // A customer's full ride history, without other customers' rides.
        $otherRide = $this->makeRide($this->makeCustomer(), $driver, Ride::STATUS_COMPLETED);
        $mine = $this->getJson('/api/v1/admin/rides?user_id='.$customer->id)->assertOk();
        $this->assertSame(3, $mine->json('meta.pagination.total'));
        $this->assertNotContains($otherRide->ride_number, array_column($mine->json('data'), 'ride_number'));
        $this->assertSame(0, $this->getJson('/api/v1/admin/rides?user_id='.$this->makeCustomer()->id)->assertOk()->json('meta.pagination.total'));

        $this->getJson("/api/v1/admin/rides/{$active->id}")
            ->assertOk()
            ->assertJsonPath('data.ride_number', $active->ride_number)
            ->assertJsonPath('data.driver.id', $driver->id)
            ->assertJsonMissingPath('data.otp');
    }

    public function test_admin_cancels_active_ride_and_frees_driver(): void
    {
        $customer = $this->makeCustomer();
        $driver = $this->makeDriver(['is_busy' => true]);
        $ride = $this->makeRide($customer, $driver, Ride::STATUS_DRIVER_ASSIGNED);
        $admin = $this->makeAdmin();

        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/v1/admin/rides/{$ride->id}/cancel", ['reason' => 'Customer called support'])
            ->assertOk()
            ->assertJsonPath('data.status', Ride::STATUS_CANCELLED)
            ->assertJsonPath('data.cancelled_by_type', 'admin');

        $this->assertFalse((bool) $driver->fresh()->is_busy);
        $this->assertSame((int) $admin->id, (int) $ride->fresh()->cancelled_by);
        $this->assertTrue(AuditLog::where('action', 'admin.ride.cancelled')->where('entity_id', $ride->id)->exists());
    }

    public function test_admin_cannot_cancel_completed_ride_or_cancel_without_reason(): void
    {
        $customer = $this->makeCustomer();
        $completed = $this->makeRide($customer, $this->makeDriver(), Ride::STATUS_COMPLETED);
        $requesting = $this->makeRide($customer, null, Ride::STATUS_REQUESTING);

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $this->postJson("/api/v1/admin/rides/{$completed->id}/cancel", ['reason' => 'Too late'])->assertStatus(422);
        $this->assertSame(Ride::STATUS_COMPLETED, $completed->fresh()->status);

        $this->postJson("/api/v1/admin/rides/{$requesting->id}/cancel", [])->assertStatus(422);
        $this->assertSame(Ride::STATUS_REQUESTING, $requesting->fresh()->status);

        $this->postJson('/api/v1/admin/rides/999999/cancel', ['reason' => 'Ghost ride'])->assertStatus(404);
    }

    public function test_admin_cannot_cancel_a_ride_whose_cash_was_collected(): void
    {
        $customer = $this->makeCustomer();
        $driver = $this->makeDriver(['is_busy' => true]);
        $ride = $this->makeRide($customer, $driver, Ride::STATUS_IN_PROGRESS);
        $ride->update(['cash_collected' => true, 'cash_collected_amount' => 200, 'payment_status' => Ride::PAYMENT_STATUS_PAID]);

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $this->postJson("/api/v1/admin/rides/{$ride->id}/cancel", ['reason' => 'SOS raised', 'refund' => true])
            ->assertStatus(422);

        $this->assertSame(Ride::STATUS_IN_PROGRESS, $ride->fresh()->status);
        $this->assertTrue((bool) $driver->fresh()->is_busy);
    }

    public function test_admin_cancel_of_an_online_paid_ride_requires_and_issues_a_refund(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, $this->makeDriver(['is_busy' => true]), Ride::STATUS_IN_PROGRESS);
        $ride->update(['payment_method' => 'online', 'payment_status' => Ride::PAYMENT_STATUS_PAID]);
        $ride->payments()->create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'amount' => 200,
            'amount_paise' => 20000,
            'currency' => 'INR',
            'method' => 'card',
            'gateway' => 'razorpay',
            'provider_payment_id' => 'pay_'.Str::random(8),
            'status' => 'SUCCESS',
            'paid_at' => now(),
            'idempotency_key' => 'PG_'.Str::random(10),
        ]);

        $this->mock(PaymentGatewayInterface::class, function (MockInterface $mock) {
            $mock->shouldReceive('refund')->once()->andReturn(['id' => 'rfnd_ride', 'status' => 'processed', 'amount' => 20000]);
        });

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $this->postJson("/api/v1/admin/rides/{$ride->id}/cancel", ['reason' => 'Driver unreachable'])
            ->assertStatus(422);
        $this->assertSame(Ride::STATUS_IN_PROGRESS, $ride->fresh()->status);

        $this->postJson("/api/v1/admin/rides/{$ride->id}/cancel", ['reason' => 'Driver unreachable', 'refund' => true])
            ->assertOk()
            ->assertJsonPath('data.status', Ride::STATUS_CANCELLED);

        $refund = Refund::where('meta->ride_id', $ride->id)->sole();
        $this->assertSame('COMPLETED', $refund->status);
        $this->assertEquals(200, (float) $refund->amount);
        $this->assertSame('REFUNDED', $ride->fresh()->payment_status);
    }

    public function test_non_admins_cannot_reach_admin_ops_endpoints(): void
    {
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, null, Ride::STATUS_REQUESTING);

        $this->getJson('/api/v1/admin/rides')->assertStatus(401);

        Sanctum::actingAs($customer, ['*']);

        $this->getJson('/api/v1/admin/rides')->assertStatus(403);
        $this->postJson("/api/v1/admin/rides/{$ride->id}/cancel", ['reason' => 'I want out'])->assertStatus(403);
        $this->getJson('/api/v1/admin/payments')->assertStatus(403);
        $this->getJson('/api/v1/admin/audit-logs')->assertStatus(403);
        $this->getJson('/api/v1/admin/dashboard/live')->assertStatus(403);

        $this->assertSame(Ride::STATUS_REQUESTING, $ride->fresh()->status);
    }

    public function test_admin_payments_list_includes_failed_and_filters_by_status(): void
    {
        $customer = $this->makeCustomer();
        $this->makePayment($customer, 'SUCCESS');
        $failed = $this->makePayment($customer, 'FAILED', 'Card declined');

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $all = $this->getJson('/api/v1/admin/payments')->assertOk();
        $this->assertCount(2, $all->json('data'));
        $this->assertSame(1, $all->json('meta.failed_count'));

        $onlyFailed = $this->getJson('/api/v1/admin/payments?status=failed')->assertOk()->json('data');
        $this->assertSame([$failed->payment_number], array_column($onlyFailed, 'payment_number'));
        $this->assertSame('Card declined', $onlyFailed[0]['failure_reason']);
    }

    public function test_admin_audit_logs_are_paginated_newest_first(): void
    {
        $admin = $this->makeAdmin();
        AuditLog::create(['user_id' => $admin->id, 'action' => 'first.action', 'entity_type' => Ride::class, 'entity_id' => 1, 'level' => 'info']);
        AuditLog::create(['user_id' => $admin->id, 'action' => 'second.action', 'entity_type' => Ride::class, 'entity_id' => 2, 'level' => 'warning']);

        Sanctum::actingAs($admin, ['*']);

        $response = $this->getJson('/api/v1/admin/audit-logs?per_page=1')->assertOk();
        $this->assertSame('second.action', $response->json('data.0.action'));
        $this->assertSame('Ride', $response->json('data.0.entity_type'));
        $this->assertSame(2, $response->json('meta.pagination.total'));

        $this->assertCount(1, $this->getJson('/api/v1/admin/audit-logs?level=info')->assertOk()->json('data'));
    }

    public function test_dashboard_live_returns_active_boards_and_online_counts(): void
    {
        $customer = $this->makeCustomer();
        $driver = $this->makeDriver(['is_online' => true]);
        $this->makeRide($customer, $driver, Ride::STATUS_IN_PROGRESS);
        $this->makeRide($customer, $driver, Ride::STATUS_COMPLETED);
        $this->makeOrder($customer, 'PREPARING');
        $this->makeOrder($customer, 'DELIVERED');

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $this->getJson('/api/v1/admin/dashboard/live')
            ->assertOk()
            ->assertJsonPath('data.active_orders', 1)
            ->assertJsonPath('data.active_rides', 1)
            ->assertJsonPath('data.online_drivers', 1)
            ->assertJsonPath('data.online_partners', 0)
            ->assertJsonCount(1, 'data.orders')
            ->assertJsonCount(1, 'data.rides');
    }

    public function test_dashboard_counts_only_customers_and_reports_service_split(): void
    {
        $customer = $this->makeCustomer();
        User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $this->makeOrder($customer, 'DELIVERED');
        $this->makeRide($customer, null, Ride::STATUS_REQUESTING);

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $data = $this->getJson('/api/v1/admin/dashboard')->assertOk()->json('data');

        $customers = User::where('user_type', 'customer')->count();
        $this->assertSame($customers, $data['counts']['total_users']);
        $this->assertLessThan(User::count(), $data['counts']['total_users']);
        $this->assertSame(['food' => 1, 'grocery' => 0, 'ride' => 1], $data['service_split']);
        $this->assertArrayHasKey('open_sos', $data['pending_issues']);
        $this->assertSame(1, collect($data['revenue_series'])->firstWhere('date', today()->toDateString())['orders']);
    }

    private function makeAdmin(): User
    {
        Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::create([
            'name' => 'Ops Admin',
            'email' => 'ops-admin-'.Str::random(6).'@example.com',
            'phone' => '90000'.random_int(10000, 99999),
            'password' => Hash::make('secret'),
            'user_type' => 'super_admin',
            'is_active' => true,
        ]);
        $admin->roles()->sync([Role::where('slug', 'super_admin')->first()->id]);

        return $admin;
    }

    private function makeCustomer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function makeDriver(array $attributes = []): Driver
    {
        $vehicleType = VehicleType::factory()->create(['name' => 'Sedan']);

        return Driver::factory()->create(array_merge([
            'vehicle_type_id' => $vehicleType->id,
            'is_online' => false,
            'is_busy' => false,
        ], $attributes));
    }

    private function makeRide(User $customer, ?Driver $driver, string $status): Ride
    {
        $vehicleType = $driver?->vehicleType ?? VehicleType::factory()->create(['name' => 'Auto']);

        $ride = Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'driver_id' => $driver?->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => $status,
            'pickup_address' => 'Airport Road',
            'pickup_latitude' => 28.5562,
            'pickup_longitude' => 77.1000,
            'destination_address' => 'Connaught Place',
            'destination_latitude' => 28.6315,
            'destination_longitude' => 77.2167,
            'estimated_fare' => 200,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PENDING,
            'otp' => '1234',
        ]);

        if ($driver && $status === Ride::STATUS_DRIVER_ASSIGNED) {
            RideRequest::create([
                'ride_id' => $ride->id,
                'driver_id' => $driver->id,
                'status' => RideRequest::STATUS_SENT,
            ]);
        }

        return $ride;
    }

    private function makeOrder(User $customer, string $status): Order
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Ops Kitchen',
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
        ]);

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'idempotency_key' => 'idem-'.uniqid('', true),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
        ]);
    }

    private function makePayment(User $customer, string $status, ?string $failureReason = null): Payment
    {
        return Payment::create([
            'payment_number' => 'PAY_'.Str::upper(Str::random(10)),
            'user_id' => $customer->id,
            'amount' => 240,
            'currency' => 'INR',
            'method' => 'upi',
            'gateway' => 'razorpay',
            'status' => $status,
            'failure_reason' => $failureReason,
            'failed_at' => $status === 'FAILED' ? now() : null,
        ]);
    }
}
