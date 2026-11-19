<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\Ride;
use App\Models\Role;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\Dispatch\DeliveryPartnerEligibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartnerOperationsTest extends TestCase
{
    use RefreshDatabase;

    private function makeDriver(): Driver
    {
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        return Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => VehicleType::factory()->create()->id,
            'status' => 'approved',
            'vehicle_number' => 'RJ14AB1234',
            'license_number' => 'DL-123',
        ]);
    }

    private function makePartner(string $service = 'food'): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create(['user_id' => $user->id, 'status' => 'approved', 'service_type' => $service]);
    }

    public function test_driver_sees_only_own_per_ride_earnings(): void
    {
        $driver = $this->makeDriver();
        $other = $this->makeDriver();
        $mine = $this->earningFor($driver, 300, 240);
        $this->earningFor($other, 500, 400);

        Sanctum::actingAs($driver->user, ['*']);

        $response = $this->getJson('/api/v1/driver/earnings/rides')->assertOk();
        $rows = $response->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame($mine->ride_id, $rows[0]['ride_id']);
        $this->assertEquals(240, $rows[0]['earning']);
        $this->assertEquals(60, $rows[0]['commission']);
        $this->assertSame('Airport Road', $rows[0]['pickup']);
        $this->assertSame(1, $response->json('meta.pagination.total'));
    }

    public function test_driver_per_ride_earnings_can_be_filtered_by_period(): void
    {
        $driver = $this->makeDriver();
        $this->travelTo(now()->subMonths(2));
        $this->earningFor($driver, 200, 160);
        $this->travelBack();
        $today = $this->earningFor($driver, 300, 240);

        Sanctum::actingAs($driver->user, ['*']);

        $this->getJson('/api/v1/driver/earnings/rides?period=today')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $today->id);
        $this->getJson('/api/v1/driver/earnings/rides?period=month')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/driver/earnings/rides?period=all')->assertOk()->assertJsonCount(2, 'data');
        // An unknown period is ignored rather than hiding earnings.
        $this->getJson('/api/v1/driver/earnings/rides?period=bogus')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_partner_cannot_read_driver_earnings(): void
    {
        Sanctum::actingAs($this->makePartner()->user, ['*']);

        $this->getJson('/api/v1/driver/earnings/rides')->assertForbidden();
    }

    public function test_partner_and_driver_support_tickets_are_isolated(): void
    {
        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user, ['*']);

        $id = $this->postJson('/api/v1/partner/support-tickets', [
            'subject' => 'Payout delayed',
            'description' => 'My weekly payout has not arrived.',
            'category' => 'payout',
        ])->assertCreated()->json('data.id');

        $this->assertSame('delivery', SupportTicket::find($id)->ticket_type);
        $this->getJson('/api/v1/partner/support-tickets')->assertOk()->assertJsonPath('data.data.0.id', $id);
        $this->postJson("/api/v1/partner/support-tickets/{$id}/messages", ['message' => 'Any update?'])->assertCreated();
        $this->getJson("/api/v1/partner/support-tickets/{$id}")->assertOk()->assertJsonCount(2, 'data.messages');

        $this->postJson('/api/v1/partner/support-tickets', ['subject' => ''])->assertStatus(422);

        // Another driver cannot see it, and a partner cannot use the driver endpoints.
        $driver = $this->makeDriver();
        Sanctum::actingAs($driver->user, ['*']);
        $this->getJson("/api/v1/driver/support-tickets/{$id}")->assertNotFound();
        $this->getJson('/api/v1/partner/support-tickets')->assertForbidden();
        $this->postJson('/api/v1/driver/support-tickets', ['subject' => 'Fare', 'description' => 'Wrong fare'])
            ->assertCreated()->assertJsonPath('data.subject', 'Fare');
    }

    public function test_driver_can_register_as_delivery_partner_on_same_account(): void
    {
        $driver = $this->makeDriver();
        Sanctum::actingAs($driver->user, ['*']);

        $this->postJson('/api/v1/auth/partner/add-role', [
            'role' => 'delivery_partner',
            'vehicle_type' => 'bike',
            'service_types' => ['food', 'grocery'],
        ])->assertCreated()->assertJsonPath('data.role', 'delivery_partner');

        $user = $driver->user->fresh();
        $this->assertTrue($user->hasRole('driver'));
        $this->assertTrue($user->hasRole('delivery_partner'));

        $partner = DeliveryPartner::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('pending', $partner->status);
        $this->assertSame(['food', 'grocery'], $partner->serviceTypes());
        $this->assertSame('RJ14AB1234', $partner->vehicle_number);

        // Second attempt is rejected.
        $this->postJson('/api/v1/auth/partner/add-role', ['role' => 'delivery_partner', 'vehicle_type' => 'bike', 'service_types' => ['food']])
            ->assertStatus(409);

        $this->getJson('/api/v1/auth/partner/roles')->assertOk()->assertJsonPath('data.delivery_partner.status', 'pending');
    }

    public function test_customer_cannot_add_fleet_role(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->postJson('/api/v1/auth/partner/add-role', ['role' => 'delivery_partner', 'vehicle_type' => 'bike', 'service_types' => ['food']])
            ->assertForbidden();
        $this->assertSame(0, DeliveryPartner::count());
    }

    public function test_multi_service_partner_is_eligible_for_food_and_grocery(): void
    {
        $partner = $this->makePartner('food');
        $this->assertSame(['food'], $partner->fresh()->serviceTypes());

        Sanctum::actingAs($partner->user, ['*']);
        $this->putJson('/api/v1/delivery-partner/service-types', ['service_types' => ['food', 'grocery']])->assertOk();
        $this->putJson('/api/v1/delivery-partner/service-types', ['service_types' => ['pharmacy']])->assertStatus(422);

        $partner->refresh();
        $service = app(DeliveryPartnerEligibilityService::class);
        $this->assertTrue($partner->servesService('grocery'));
        $this->assertTrue($service->servicePartners('grocery')->whereKey($partner->id)->exists());
        $this->assertTrue($service->servicePartners('food')->whereKey($partner->id)->exists());

        // Writing only the legacy single column narrows back to that vertical.
        $partner->update(['service_type' => 'grocery']);
        $this->assertSame(['grocery'], $partner->fresh()->serviceTypes());
        $this->assertFalse($service->servicePartners('food')->whereKey($partner->id)->exists());
        $this->assertFalse($partner->fresh()->servesService('food'));
    }

    private function earningFor(Driver $driver, float $fare, float $earning): DriverEarning
    {
        $ride = Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create()->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id,
            'status' => Ride::STATUS_COMPLETED,
            'pickup_address' => 'Airport Road',
            'pickup_latitude' => 28.5562,
            'pickup_longitude' => 77.1,
            'destination_address' => 'Connaught Place',
            'destination_latitude' => 28.6315,
            'destination_longitude' => 77.2167,
            'estimated_fare' => $fare,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PAID,
            'distance_km' => 12.5,
            'duration_min' => 30,
        ]);

        return DriverEarning::create([
            'driver_id' => $driver->id,
            'ride_id' => $ride->id,
            'trip_fare' => $fare,
            'commission_amount' => $fare - $earning,
            'earning_amount' => $earning,
            'status' => DriverEarning::STATUS_PENDING,
        ]);
    }
}
