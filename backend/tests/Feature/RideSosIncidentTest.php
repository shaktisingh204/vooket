<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Ride;
use App\Models\Role;
use App\Models\SosIncident;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RideSosIncidentTest extends TestCase
{
    use RefreshDatabase;

    public function test_sos_records_incident_alerts_admins_and_responds_truthfully(): void
    {
        $admin = $this->makeAdmin();
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, 'IN_PROGRESS');

        Sanctum::actingAs($customer, ['*']);

        $response = $this->postJson("/api/v1/rides/{$ride->id}/sos", [
            'latitude' => 26.91,
            'longitude' => 75.78,
            'message' => 'Driver is not following the route',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', SosIncident::STATUS_OPEN)
            ->assertJsonPath('data.emergency_number', '112');

        $message = $response->json('message');
        $this->assertStringContainsString('support team has been alerted', $message);
        $this->assertStringContainsString('112', $message);
        $this->assertStringNotContainsStringIgnoringCase('emergency services have been notified', $message);

        $incident = SosIncident::sole();
        $this->assertSame($ride->id, $incident->ride_id);
        $this->assertSame($customer->id, $incident->user_id);
        $this->assertSame('IN_PROGRESS', $incident->ride_status);
        $this->assertSame('Driver is not following the route', $incident->message);
        $this->assertEqualsWithDelta(26.91, $incident->latitude, 0.0001);

        $this->assertDatabaseHas('ride_status_histories', ['ride_id' => $ride->id, 'status' => 'SOS']);
        $this->assertDatabaseHas('notifications', [
            'user_id' => $admin->id,
            'reference_type' => SosIncident::class,
            'reference_id' => $incident->id,
        ]);
    }

    public function test_repeated_sos_returns_the_open_incident_instead_of_duplicating(): void
    {
        $this->makeAdmin();
        $customer = $this->makeCustomer();
        $ride = $this->makeRide($customer, 'DRIVER_ARRIVED');

        Sanctum::actingAs($customer, ['*']);

        $first = $this->postJson("/api/v1/rides/{$ride->id}/sos")->assertCreated();
        $second = $this->postJson("/api/v1/rides/{$ride->id}/sos")->assertOk();

        $this->assertSame($first->json('data.sos_incident_id'), $second->json('data.sos_incident_id'));
        $this->assertSame(1, SosIncident::count());
        $this->assertSame(1, Notification::count());
    }

    public function test_sos_is_rejected_for_other_users_rides_and_inactive_rides(): void
    {
        $owner = $this->makeCustomer();
        $intruder = $this->makeCustomer();
        $activeRide = $this->makeRide($owner, 'IN_PROGRESS');
        $completedRide = $this->makeRide($owner, 'COMPLETED');

        Sanctum::actingAs($intruder, ['*']);
        $this->postJson("/api/v1/rides/{$activeRide->id}/sos")->assertNotFound();

        Sanctum::actingAs($owner, ['*']);
        $this->postJson("/api/v1/rides/{$completedRide->id}/sos")->assertStatus(400);
        $this->postJson("/api/v1/rides/{$activeRide->id}/sos", ['latitude' => 500])->assertStatus(422);

        $this->assertSame(0, SosIncident::count());
    }

    public function test_admin_can_list_and_filter_sos_incidents(): void
    {
        $admin = $this->makeAdmin();
        $open = SosIncident::factory()->create();
        SosIncident::factory()->resolved()->create();

        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/v1/admin/sos-incidents')
            ->assertOk()
            ->assertJsonPath('meta.open_count', 1)
            ->assertJsonCount(2, 'data.data');

        $this->getJson('/api/v1/admin/sos-incidents?status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $open->id);

        $this->getJson("/api/v1/admin/sos-incidents/{$open->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $open->id);
    }

    public function test_non_admins_cannot_access_the_sos_queue(): void
    {
        $incident = SosIncident::factory()->create();
        Sanctum::actingAs($this->makeCustomer(), ['*']);

        $this->getJson('/api/v1/admin/sos-incidents')->assertForbidden();
        $this->putJson("/api/v1/admin/sos-incidents/{$incident->id}", ['status' => 'resolved'])->assertForbidden();

        $this->assertSame(SosIncident::STATUS_OPEN, $incident->fresh()->status);
    }

    public function test_admin_acknowledges_then_resolves_and_resolved_is_final(): void
    {
        $admin = $this->makeAdmin();
        $incident = SosIncident::factory()->create();

        Sanctum::actingAs($admin, ['*']);

        $this->putJson("/api/v1/admin/sos-incidents/{$incident->id}", ['status' => 'acknowledged'])
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertJsonPath('data.acknowledged_by', $admin->id);

        $this->putJson("/api/v1/admin/sos-incidents/{$incident->id}", ['status' => 'resolved', 'admin_notes' => 'Called rider, safe.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.resolved_by', $admin->id)
            ->assertJsonPath('data.admin_notes', 'Called rider, safe.');

        $this->putJson("/api/v1/admin/sos-incidents/{$incident->id}", ['status' => 'acknowledged'])->assertStatus(422);
        $this->putJson("/api/v1/admin/sos-incidents/{$incident->id}", ['status' => 'open'])->assertStatus(422);
    }

    private function makeAdmin(): User
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::create([
            'name' => 'SOS Admin',
            'email' => 'sos-admin@example.com',
            'phone' => '9000000911',
            'password' => Hash::make('secret'),
            'user_type' => 'super_admin',
            'is_active' => true,
        ]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    private function makeCustomer(): User
    {
        return User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
    }

    private function makeRide(User $user, string $status): Ride
    {
        return Ride::create([
            'ride_number' => 'RD_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'status' => $status,
            'pickup_address' => '12 MG Road',
            'pickup_latitude' => 26.9124,
            'pickup_longitude' => 75.7873,
            'destination_address' => 'Airport Road',
            'destination_latitude' => 26.9490,
            'destination_longitude' => 75.8017,
            'estimated_fare' => 275,
        ]);
    }
}
