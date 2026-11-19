<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Services\DriverVehicleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDriverVehicleUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_correct_driver_vehicle_and_change_is_audited(): void
    {
        $sedan = VehicleType::factory()->create(['name' => 'Sedan', 'code' => 'sedan']);
        $auto = VehicleType::factory()->create(['name' => 'Auto', 'code' => 'auto']);
        $driver = Driver::factory()->create([
            'vehicle_type_id' => $sedan->id,
            'vehicle_number' => 'OD01AB1234',
            'vehicle_model' => 'Honda City',
            'vehicle_color' => 'White',
            'is_busy' => false,
        ]);

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}/vehicle", [
            'vehicle_type_id' => $auto->id,
            'vehicle_number' => 'od 02 cd-5678',
            'vehicle_model' => 'Bajaj RE',
            'vehicle_color' => 'Yellow',
        ])->assertOk()
            ->assertJsonPath('data.vehicle_number', 'OD02CD5678')
            ->assertJsonPath('data.vehicle_type.id', $auto->id);

        $driver->refresh();
        $this->assertSame($auto->id, (int) $driver->vehicle_type_id);
        $this->assertSame('OD02CD5678', $driver->vehicle_number);
        $this->assertSame('Bajaj RE', $driver->vehicle_model);
        $this->assertSame('Yellow', $driver->vehicle_color);

        // The primary Vehicle row follows the profile fields.
        $vehicle = $driver->vehicles()->first();
        $this->assertNotNull($vehicle);
        $this->assertSame('OD02CD5678', $vehicle->registration_number);
        $this->assertSame('Bajaj RE', $vehicle->model);
        $this->assertSame('Yellow', $vehicle->color);
        $this->assertSame($auto->id, (int) $vehicle->vehicle_type_id);

        $log = AuditLog::where('action', 'driver_vehicle_updated')->where('entity_id', $driver->id)->first();
        $this->assertNotNull($log);
        $this->assertSame('OD01AB1234', $log->old_values['vehicle_number']);
        $this->assertSame('OD02CD5678', $log->new_values['vehicle_number']);
        $this->assertSame('White', $log->old_values['vehicle_color']);
        $this->assertSame('Yellow', $log->new_values['vehicle_color']);
    }

    public function test_registration_owned_by_another_driver_is_refused(): void
    {
        $type = VehicleType::factory()->create(['name' => 'Sedan', 'code' => 'sedan']);
        $other = Driver::factory()->create(['vehicle_type_id' => $type->id, 'vehicle_number' => 'OD05XY9999']);
        app(DriverVehicleService::class)->syncFromDriver($other);
        $driver = Driver::factory()->create(['vehicle_type_id' => $type->id, 'vehicle_number' => 'OD01AB1234']);

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}/vehicle", ['vehicle_number' => 'OD05XY9999'])
            ->assertStatus(422)
            ->assertJsonPath('errors.vehicle_number.0', 'This vehicle number is already registered to another driver.');

        $this->assertSame('OD01AB1234', $driver->fresh()->vehicle_number);
        $this->assertFalse(AuditLog::where('action', 'driver_vehicle_updated')->exists());
    }

    public function test_vehicle_type_cannot_change_during_an_active_ride(): void
    {
        $sedan = VehicleType::factory()->create(['name' => 'Sedan', 'code' => 'sedan']);
        $auto = VehicleType::factory()->create(['name' => 'Auto', 'code' => 'auto']);
        $driver = Driver::factory()->create(['vehicle_type_id' => $sedan->id]);
        $customer = User::factory()->create(['user_type' => 'customer']);
        Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'vehicle_type_id' => $sedan->id,
            'status' => Ride::STATUS_IN_PROGRESS,
            'pickup_address' => 'A',
            'pickup_latitude' => 21.49,
            'pickup_longitude' => 86.93,
            'destination_address' => 'B',
            'destination_latitude' => 21.50,
            'destination_longitude' => 86.94,
            'estimated_fare' => 100,
            'payment_method' => 'cash',
        ]);

        Sanctum::actingAs($this->makeAdmin(), ['*']);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}/vehicle", ['vehicle_type_id' => $auto->id])->assertStatus(409);
        $this->assertSame($sedan->id, (int) $driver->fresh()->vehicle_type_id);

        // Correcting the colour alone is still allowed mid-trip.
        $this->putJson("/api/v1/admin/drivers/{$driver->id}/vehicle", ['vehicle_color' => 'Silver'])->assertOk();
        $this->assertSame('Silver', $driver->fresh()->vehicle_color);
    }

    public function test_non_admin_cannot_edit_driver_vehicle(): void
    {
        $driver = Driver::factory()->create();
        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}/vehicle", ['vehicle_color' => 'Red'])->assertStatus(403);
    }

    private function makeAdmin(): User
    {
        Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([Role::where('slug', 'super_admin')->first()->id]);

        return $admin;
    }
}
