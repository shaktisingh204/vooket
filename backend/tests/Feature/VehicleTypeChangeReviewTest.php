<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A driver or delivery partner may change their vehicle type from the app,
 * but never self-approve it: the profile goes offline and back to review.
 */
class VehicleTypeChangeReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_approved_driver_changing_vehicle_type_goes_offline_and_back_to_review(): void
    {
        $driver = $this->makeDriver('approved');
        $premium = VehicleType::factory()->create();
        Sanctum::actingAs($driver->user, ['*']);

        $this->putJson('/api/v1/driver/profile', ['vehicle_type_id' => $premium->id])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $driver->refresh();
        $this->assertSame($premium->id, (int) $driver->vehicle_type_id);
        $this->assertSame('pending', $driver->status);
        $this->assertFalse((bool) $driver->is_online);

        // A pending driver cannot go back online until an admin approves.
        $this->postJson('/api/v1/driver/availability', ['online' => true])->assertStatus(422);
    }

    public function test_driver_keeping_the_same_vehicle_type_stays_approved(): void
    {
        $driver = $this->makeDriver('approved');
        Sanctum::actingAs($driver->user, ['*']);

        $this->putJson('/api/v1/driver/profile', ['vehicle_type_id' => $driver->vehicle_type_id, 'vehicle_color' => 'Red'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertTrue((bool) $driver->fresh()->is_online);
    }

    public function test_busy_driver_cannot_change_vehicle_type(): void
    {
        $driver = $this->makeDriver('approved');
        $driver->update(['is_busy' => true]);
        $other = VehicleType::factory()->create();
        Sanctum::actingAs($driver->user, ['*']);

        $this->putJson('/api/v1/driver/profile', ['vehicle_type_id' => $other->id])->assertStatus(409);

        $driver->refresh();
        $this->assertNotSame($other->id, (int) $driver->vehicle_type_id);
        $this->assertSame('approved', $driver->status);
    }

    public function test_suspended_driver_is_not_reset_to_pending_by_a_vehicle_change(): void
    {
        $driver = $this->makeDriver('suspended');
        $other = VehicleType::factory()->create();
        Sanctum::actingAs($driver->user, ['*']);

        $this->putJson('/api/v1/driver/profile', ['vehicle_type_id' => $other->id])->assertOk();

        $this->assertSame('suspended', $driver->fresh()->status);
    }

    public function test_approved_partner_changing_vehicle_type_goes_back_to_review(): void
    {
        $partner = $this->makePartner('approved', 'bicycle');
        Sanctum::actingAs($partner->user, ['*']);

        $this->putJson('/api/v1/delivery-partner/profile', ['vehicle_type' => 'bike'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $partner->refresh();
        $this->assertSame('bike', $partner->vehicle_type);
        $this->assertFalse((bool) $partner->is_online);
    }

    public function test_partner_vehicle_type_must_be_a_known_type_and_busy_partner_cannot_change_it(): void
    {
        $partner = $this->makePartner('approved', 'bike');
        Sanctum::actingAs($partner->user, ['*']);

        $this->putJson('/api/v1/delivery-partner/profile', ['vehicle_type' => 'helicopter'])
            ->assertStatus(422);

        $partner->update(['is_busy' => true]);
        $this->putJson('/api/v1/delivery-partner/profile', ['vehicle_type' => 'car'])->assertStatus(409);

        $partner->refresh();
        $this->assertSame('bike', $partner->vehicle_type);
        $this->assertSame('approved', $partner->status);
    }

    private function makeDriver(string $status): Driver
    {
        $vehicleType = VehicleType::factory()->create();
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        return Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'vehicle_number' => 'RJ14'.fake()->unique()->numerify('AB####'),
            'status' => $status,
            'is_online' => true,
            'is_busy' => false,
            'is_verified' => true,
        ]);
    }

    private function makePartner(string $status, string $vehicleType): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => $status,
            'service_type' => 'food',
            'vehicle_type' => $vehicleType,
            'is_online' => true,
            'is_busy' => false,
        ]);
    }
}
