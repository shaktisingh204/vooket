<?php

namespace Tests\Feature;

use App\Exceptions\VehicleRegistrationConflictException;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleType;
use App\Services\DriverVehicleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverVehicleDocumentsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_driver_registration_creates_the_vehicle_record(): void
    {
        $vehicleType = VehicleType::factory()->create();
        Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']);

        $this->postJson('/api/v1/auth/partner/register', [
            'role' => 'driver',
            'name' => 'Vehicle Driver',
            'email' => 'vehicle.driver@example.com',
            'phone' => '9811122233',
            'password' => 'secret123',
            'vehicle_type_id' => $vehicleType->id,
            'vehicle_number' => 'ka-01 ab-1234',
            'vehicle_model' => 'Maruti Swift',
            'vehicle_color' => 'White',
            'license_number' => 'DL-1234567',
            'license_expiry' => now()->addYear()->toDateString(),
            'aadhar_number' => '111122223333',
        ])->assertCreated();

        $driver = Driver::whereHas('user', fn ($q) => $q->where('email', 'vehicle.driver@example.com'))->firstOrFail();
        $vehicle = $driver->vehicles()->firstOrFail();

        $this->assertSame('KA01AB1234', $vehicle->registration_number);
        $this->assertSame('Maruti Swift', $vehicle->model);
        $this->assertSame('White', $vehicle->color);
        $this->assertSame($vehicleType->id, $vehicle->vehicle_type_id);
        $this->assertSame('pending', $vehicle->status);
    }

    public function test_pending_driver_with_legacy_profile_can_upload_documents_linked_to_a_new_vehicle(): void
    {
        $driver = $this->makeDriver(status: 'pending', vehicleNumber: 'RJ14 CD 5678');
        $this->assertSame(0, $driver->vehicles()->count());
        Sanctum::actingAs($driver->user, ['*']);

        $this->postJson('/api/v1/driver/documents', [
            'documents' => [
                ['type' => 'license', 'file' => UploadedFile::fake()->create('license.pdf', 100, 'application/pdf')],
                ['type' => 'rc', 'file' => UploadedFile::fake()->create('rc.pdf', 100, 'application/pdf')],
            ],
        ])->assertCreated()->assertJsonCount(2, 'data');

        $vehicle = $driver->vehicles()->firstOrFail();
        $this->assertSame('RJ14CD5678', $vehicle->registration_number);
        $this->assertSame(2, VehicleDocument::where('driver_id', $driver->id)->where('vehicle_id', $vehicle->id)->count());
        $this->getJson('/api/v1/driver/profile')
            ->assertOk()
            ->assertJsonCount(2, 'data.vehicle_documents')
            ->assertJsonMissingPath('data.vehicle_documents.0.file_path');
    }

    public function test_profile_update_syncs_the_vehicle_and_marks_a_new_registration_pending(): void
    {
        $driver = $this->makeDriver(status: 'approved', vehicleNumber: 'RJ14AA0001');
        $vehicle = Vehicle::create([
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id,
            'model' => 'Alto',
            'color' => 'Red',
            'registration_number' => 'RJ14AA0001',
            'status' => 'approved',
        ]);
        Sanctum::actingAs($driver->user, ['*']);

        $this->putJson('/api/v1/driver/profile', [
            'vehicle_number' => 'RJ14BB0002',
            'vehicle_model' => 'Dzire',
            'vehicle_color' => 'Blue',
        ])->assertOk()->assertJsonPath('data.vehicles.0.registration_number', 'RJ14BB0002');

        $vehicle->refresh();
        $this->assertSame('RJ14BB0002', $vehicle->registration_number);
        $this->assertSame('Dzire', $vehicle->model);
        $this->assertSame('Blue', $vehicle->color);
        $this->assertSame('pending', $vehicle->status);
        $this->assertSame(1, $driver->vehicles()->count());
    }

    public function test_driver_cannot_claim_another_drivers_vehicle_number(): void
    {
        $owner = $this->makeDriver(status: 'approved', vehicleNumber: 'RJ14ZZ9999');
        Vehicle::create([
            'driver_id' => $owner->id,
            'vehicle_type_id' => $owner->vehicle_type_id,
            'registration_number' => 'RJ14ZZ9999',
        ]);

        $driver = $this->makeDriver(status: 'approved', vehicleNumber: 'RJ14YY1111');
        Sanctum::actingAs($driver->user, ['*']);

        $this->putJson('/api/v1/driver/profile', ['vehicle_number' => 'rj14-zz-9999'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vehicle_number');

        $this->assertSame('RJ14YY1111', $driver->fresh()->vehicle_number);
        $this->assertSame(1, Vehicle::where('registration_number', 'RJ14ZZ9999')->count());
        $this->assertSame($owner->id, Vehicle::where('registration_number', 'RJ14ZZ9999')->value('driver_id'));
    }

    public function test_losing_the_registration_race_returns_422_instead_of_500(): void
    {
        $owner = $this->makeDriver(status: 'approved', vehicleNumber: 'RJ14RC0001');
        Vehicle::create([
            'driver_id' => $owner->id,
            'vehicle_type_id' => $owner->vehicle_type_id,
            'registration_number' => 'RJ14RC0001',
        ]);
        $driver = $this->makeDriver(status: 'approved', vehicleNumber: 'RJ14RC0002');
        Vehicle::create([
            'driver_id' => $driver->id,
            'vehicle_type_id' => $driver->vehicle_type_id,
            'registration_number' => 'RJ14RC0002',
        ]);

        // Simulate the concurrent save: the up-front check passes, then the
        // vehicles.registration_number unique index rejects the write.
        $this->app->instance(DriverVehicleService::class, new class extends DriverVehicleService
        {
            public function registrationTakenByAnotherDriver(Driver $driver, ?string $vehicleNumber): bool
            {
                return false;
            }
        });
        Sanctum::actingAs($driver->user, ['*']);

        $this->putJson('/api/v1/driver/profile', ['vehicle_number' => 'RJ14RC0001'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('vehicle_number');

        $this->assertSame('RJ14RC0002', $driver->fresh()->vehicle_number, 'The profile change must roll back with the vehicle write.');
        $this->assertSame('RJ14RC0002', $driver->vehicles()->value('registration_number'));
        $this->assertSame($owner->id, Vehicle::where('registration_number', 'RJ14RC0001')->value('driver_id'));
    }

    public function test_lenient_sync_keeps_the_existing_vehicle_when_the_unique_index_rejects_it(): void
    {
        $owner = $this->makeDriver(status: 'approved', vehicleNumber: 'RJ14RC0003');
        Vehicle::create([
            'driver_id' => $owner->id,
            'vehicle_type_id' => $owner->vehicle_type_id,
            'registration_number' => 'RJ14RC0003',
        ]);
        $driver = $this->makeDriver(status: 'pending', vehicleNumber: 'RJ14RC0003');

        $service = new class extends DriverVehicleService
        {
            public function registrationTakenByAnotherDriver(Driver $driver, ?string $vehicleNumber): bool
            {
                return false;
            }
        };

        $this->assertNull($service->syncFromDriver($driver));
        $this->assertSame(0, $driver->vehicles()->count());

        $this->expectException(VehicleRegistrationConflictException::class);
        $service->syncFromDriver($driver, failOnConflict: true);
    }

    public function test_rejected_driver_resubmits_with_details_and_vehicle_is_synced(): void
    {
        $driver = $this->makeDriver(status: 'rejected', vehicleNumber: 'RJ14AB0001');
        $driver->update(['rejection_reason' => 'Blurry RC']);
        Sanctum::actingAs($driver->user, ['*']);

        $this->postJson('/api/v1/auth/partner/reapply', [
            'vehicle_number' => 'RJ14AB0002',
            'vehicle_model' => 'Wagon R',
            'license_number' => 'DL-7654321',
        ])->assertOk()->assertJsonPath('data.status', 'pending');

        $driver->refresh();
        $this->assertNull($driver->rejection_reason);
        $this->assertSame('RJ14AB0002', $driver->vehicles()->value('registration_number'));
    }

    public function test_suspended_or_approved_partners_cannot_reset_themselves_to_pending(): void
    {
        $driver = $this->makeDriver(status: 'suspended', vehicleNumber: 'RJ14AB0003');
        Sanctum::actingAs($driver->user, ['*']);

        $this->postJson('/api/v1/auth/partner/reapply', [])->assertStatus(422);
        $this->assertSame('suspended', $driver->fresh()->status);

        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));
        $partner = DeliveryPartner::create(['user_id' => $partnerUser->id, 'status' => 'approved', 'service_type' => 'food']);
        Sanctum::actingAs($partnerUser, ['*']);

        $this->postJson('/api/v1/auth/partner/reapply', ['vehicle_number' => 'KA01XY0001'])->assertStatus(422);
        $this->assertSame('approved', $partner->fresh()->status);
    }

    public function test_pending_delivery_partner_can_upload_documents(): void
    {
        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));
        $partner = DeliveryPartner::create(['user_id' => $partnerUser->id, 'status' => 'pending', 'service_type' => 'food']);
        Sanctum::actingAs($partnerUser, ['*']);

        $this->postJson('/api/v1/delivery-partner/documents', [
            'documents' => [['type' => 'license', 'file' => UploadedFile::fake()->create('license.pdf', 100, 'application/pdf')]],
        ])->assertCreated();

        $this->assertCount(1, $partner->fresh()->documents);
    }

    private function makeDriver(string $status, string $vehicleNumber): Driver
    {
        $vehicleType = VehicleType::factory()->create();
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        return Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'vehicle_number' => $vehicleNumber,
            'vehicle_model' => 'Alto',
            'vehicle_color' => 'White',
            'status' => $status,
        ]);
    }
}
