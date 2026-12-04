<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\PartnerShiftBooking;
use App\Models\PartnerShiftSlot;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R4-9b: a delivery partner / driver who has an in-window booked shift
 * cannot flip themselves offline until an admin approves the request.
 * Outside the shift window the toggle works as before.
 */
class PartnerCannotSelfOfflineDuringShiftTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ConfigurationSeeder::class);
    }

    public function test_delivery_partner_cannot_go_offline_during_booked_shift(): void
    {
        [$user, $partner] = $this->makePartner();
        $slot = $this->bookDeliveryPartnerIntoCurrentShift($partner);

        $partner->update(['is_online' => true]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/delivery-partner/availability', ['online' => false])
            ->assertStatus(403);

        $this->assertTrue((bool) $partner->fresh()->is_online);

        // Admin approves the offline request → the toggle now goes through.
        PartnerShiftBooking::where('shift_id', $slot->id)
            ->where('subject_id', $partner->id)
            ->update(['admin_approved_offline' => true]);

        $this->postJson('/api/v1/delivery-partner/availability', ['online' => false])
            ->assertOk();

        $this->assertFalse((bool) $partner->fresh()->is_online);
    }

    public function test_delivery_partner_offline_outside_shift_window_passes(): void
    {
        [$user, $partner] = $this->makePartner();

        // Book into a shift that is already over — no gate.
        $slot = PartnerShiftSlot::create([
            'shift_date' => now()->subDay()->toDateString(),
            'service' => 'food',
            'starts_at' => '08:00:00',
            'ends_at' => '09:00:00',
            'capacity' => 5,
            'slot_fee' => 0,
        ]);
        PartnerShiftBooking::create([
            'shift_id' => $slot->id,
            'party_type' => PartnerShiftBooking::PARTY_DELIVERY_PARTNER,
            'subject_id' => $partner->id,
            'fee_paid' => 0,
            'status' => PartnerShiftBooking::STATUS_BOOKED,
        ]);

        $partner->update(['is_online' => true]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/delivery-partner/availability', ['online' => false])
            ->assertOk();

        $this->assertFalse((bool) $partner->fresh()->is_online);
    }

    public function test_driver_cannot_go_offline_during_booked_shift(): void
    {
        [$user, $driver] = $this->makeDriver();
        $this->bookDriverIntoCurrentShift($driver);

        $driver->update(['is_online' => true]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/driver/availability', ['online' => false])
            ->assertStatus(403);

        $this->assertTrue((bool) $driver->fresh()->is_online);
    }

    public function test_driver_offline_outside_shift_window_passes(): void
    {
        [$user, $driver] = $this->makeDriver();
        $driver->update(['is_online' => true]);

        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/v1/driver/availability', ['online' => false])
            ->assertOk();

        $this->assertFalse((bool) $driver->fresh()->is_online);
    }

    /**
     * @return array{0: User, 1: DeliveryPartner}
     */
    private function makePartner(): array
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner']);
        $role = Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']);
        $user->roles()->attach($role);

        $partner = DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'service_types' => ['food'],
            'vehicle_type' => 'bike',
            'vehicle_number' => 'KA01AB'.$user->id,
        ]);

        return [$user, $partner];
    }

    /**
     * @return array{0: User, 1: Driver}
     */
    private function makeDriver(): array
    {
        $user = User::factory()->create(['user_type' => 'driver']);
        $role = Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']);
        $user->roles()->attach($role);

        $vehicleType = VehicleType::factory()->create();

        $driver = Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => 'approved',
            'vehicle_number' => 'KA01CD'.$user->id,
            'is_active' => true,
        ]);

        return [$user, $driver];
    }

    private function bookDeliveryPartnerIntoCurrentShift(DeliveryPartner $partner): PartnerShiftSlot
    {
        $slot = PartnerShiftSlot::create([
            'shift_date' => now()->toDateString(),
            'service' => 'food',
            'starts_at' => now()->subHour()->format('H:i:s'),
            'ends_at' => now()->addHours(3)->format('H:i:s'),
            'capacity' => 5,
            'slot_fee' => 0,
        ]);

        PartnerShiftBooking::create([
            'shift_id' => $slot->id,
            'party_type' => PartnerShiftBooking::PARTY_DELIVERY_PARTNER,
            'subject_id' => $partner->id,
            'fee_paid' => 0,
            'status' => PartnerShiftBooking::STATUS_BOOKED,
        ]);

        return $slot;
    }

    private function bookDriverIntoCurrentShift(Driver $driver): PartnerShiftSlot
    {
        $slot = PartnerShiftSlot::create([
            'shift_date' => now()->toDateString(),
            'service' => 'ride',
            'starts_at' => now()->subHour()->format('H:i:s'),
            'ends_at' => now()->addHours(3)->format('H:i:s'),
            'capacity' => 5,
            'slot_fee' => 0,
        ]);

        PartnerShiftBooking::create([
            'shift_id' => $slot->id,
            'party_type' => PartnerShiftBooking::PARTY_DRIVER,
            'subject_id' => $driver->id,
            'fee_paid' => 0,
            'status' => PartnerShiftBooking::STATUS_BOOKED,
        ]);

        return $slot;
    }
}
