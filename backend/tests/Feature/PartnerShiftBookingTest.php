<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\PartnerShiftBooking;
use App\Models\PartnerShiftSlot;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * R4-9a: delivery partners can self-book an open slot. At-capacity slots
 * refuse further bookings; `myBookings` returns the just-booked row.
 */
class PartnerShiftBookingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ConfigurationSeeder::class);
    }

    public function test_partner_can_book_an_open_slot_and_see_it_in_mine(): void
    {
        $user = $this->makePartnerUser();
        $partner = $this->makePartner($user);

        $slot = PartnerShiftSlot::create([
            'shift_date' => now()->addDay()->toDateString(),
            'service' => 'food',
            'starts_at' => '09:00:00',
            'ends_at' => '12:00:00',
            'capacity' => 2,
            'slot_fee' => 0,
        ]);

        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson("/api/v1/delivery-partner/shifts/{$slot->id}/book");
        $response->assertStatus(201);

        $this->assertDatabaseHas('partner_shift_bookings', [
            'shift_id' => $slot->id,
            'party_type' => PartnerShiftBooking::PARTY_DELIVERY_PARTNER,
            'subject_id' => $partner->id,
            'status' => PartnerShiftBooking::STATUS_BOOKED,
        ]);

        $mine = $this->getJson('/api/v1/delivery-partner/shifts/mine');
        $mine->assertOk();
        $mine->assertJsonPath('data.bookings.0.shift_id', $slot->id);
    }

    public function test_at_capacity_slot_rejects_new_booking(): void
    {
        $slot = PartnerShiftSlot::create([
            'shift_date' => now()->addDay()->toDateString(),
            'service' => 'food',
            'starts_at' => '09:00:00',
            'ends_at' => '12:00:00',
            'capacity' => 1,
            'slot_fee' => 0,
        ]);

        // Fill the slot with a different partner.
        $filler = $this->makePartner($this->makePartnerUser('filler@example.com'));
        PartnerShiftBooking::create([
            'shift_id' => $slot->id,
            'party_type' => PartnerShiftBooking::PARTY_DELIVERY_PARTNER,
            'subject_id' => $filler->id,
            'fee_paid' => 0,
            'status' => PartnerShiftBooking::STATUS_BOOKED,
        ]);

        $user = $this->makePartnerUser('late@example.com');
        $this->makePartner($user);
        Sanctum::actingAs($user, ['*']);

        $response = $this->postJson("/api/v1/delivery-partner/shifts/{$slot->id}/book");
        $response->assertStatus(409);
        $this->assertSame(1, PartnerShiftBooking::where('shift_id', $slot->id)->count());
    }

    private function makePartnerUser(string $email = 'partner@example.com'): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'user_type' => 'delivery_partner',
        ]);

        $role = Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']);
        $user->roles()->attach($role);

        return $user;
    }

    private function makePartner(User $user): DeliveryPartner
    {
        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'service_types' => ['food'],
            'vehicle_type' => 'bike',
            'vehicle_number' => 'KA01AB'.$user->id,
        ]);
    }
}
