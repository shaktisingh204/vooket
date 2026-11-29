<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Role;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R4-9f: food / grocery delivery partners cannot promote themselves to the
 * ride vertical through any partner endpoint. Ride drivers go through a
 * separate registration flow (role=driver) with its own licence + vehicle
 * fields. The rule is enforced at:
 *
 *  - the partner registration endpoint (422 on `service_types`);
 *  - the partner profile-update endpoint (422);
 *  - the admin partner onboarding endpoint (422);
 *  - the model, which silently drops `ride` from `service_types` if a
 *    rogue write reaches the row.
 */
class PartnerRideSeparationTest extends TestCase
{
    use RefreshDatabase;

    public function test_partner_registration_rejects_ride_in_service_types(): void
    {
        $zone = Zone::create([
            'name' => 'Central',
            'is_active' => true,
            'center_latitude' => 12.97,
            'center_longitude' => 77.59,
            'radius_km' => 5,
        ]);

        Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']);

        $response = $this->postJson('/api/v1/auth/partner/register', [
            'role' => 'delivery_partner',
            'name' => 'Ride Smuggler',
            'email' => 'smuggler@test.com',
            'phone' => '9000000099',
            'password' => 'password123',
            'country_code' => '91',
            'vehicle_type' => 'bike',
            'service_type' => 'food',
            'service_types' => ['food', 'ride'],
            'zone_id' => $zone->id,
            'vehicle_number' => 'KA01AB1234',
            'license_number' => 'DL1234',
            'license_expiry' => now()->addYear()->toDateString(),
            'aadhar_number' => '1234-5678-9012',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['service_types.1']);
    }

    public function test_partner_profile_update_rejects_ride_in_service_types(): void
    {
        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user);

        $this->putJson('/api/v1/delivery-partner/service-types', [
            'service_types' => ['grocery', 'ride'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['service_types.1']);
    }

    public function test_model_silently_filters_ride_from_service_types_if_bypassed(): void
    {
        $partner = $this->makePartner();

        $partner->service_types = ['food', 'ride', 'grocery'];
        $partner->save();

        $this->assertSame(['food', 'grocery'], array_values($partner->fresh()->service_types));
    }

    public function test_services_constant_excludes_ride(): void
    {
        $this->assertNotContains('ride', DeliveryPartner::SERVICES);
    }

    private function makePartner(): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner']);
        $role = Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']);
        $user->roles()->attach($role);

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'address' => 'Test',
            'city' => 'Test',
            'state' => 'Test',
            'pincode' => '560001',
            'status' => 'approved',
            'service_type' => 'food',
            'service_types' => ['food'],
            'vehicle_type' => 'bike',
            'vehicle_number' => 'KA01AB1234',
            'license_number' => 'DL1234',
            'license_expiry' => now()->addYear(),
            'aadhar_number' => '1234-5678-9012',
        ]);
    }
}
