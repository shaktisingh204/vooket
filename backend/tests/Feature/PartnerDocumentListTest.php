<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartnerDocumentListTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    public function test_pending_driver_sees_uploaded_documents_as_pending_without_file_paths(): void
    {
        $driver = $this->makeDriver('pending');
        Sanctum::actingAs($driver->user, ['*']);

        $this->postJson('/api/v1/driver/documents', [
            'documents' => [
                ['type' => 'license', 'file' => UploadedFile::fake()->create('license.pdf', 100, 'application/pdf')],
                ['type' => 'rc', 'file' => UploadedFile::fake()->image('rc.jpg')],
            ],
        ])->assertCreated();

        $response = $this->getJson('/api/v1/driver/documents')
            ->assertOk()
            ->assertJsonPath('data.application_status', 'pending')
            ->assertJsonCount(2, 'data.documents')
            ->assertJsonMissingPath('data.documents.0.file_path');

        $documents = collect($response->json('data.documents'))->keyBy('type');
        $this->assertSame('pending', $documents['license']['status']);
        $this->assertSame('pdf', $documents['license']['file_kind']);
        $this->assertSame('image', $documents['rc']['file_kind']);
        $this->assertSame('/kyc-documents/driver/'.$driver->id.'/'.$documents['rc']['key'], $documents['rc']['download_path']);
        $this->assertEqualsCanonicalizing(['insurance', 'aadhar', 'profile_photo'], $response->json('data.missing_types'));

        // The download path the app uses streams the owner's own file.
        $this->get('/api/v1'.$documents['rc']['download_path'])->assertOk();
    }

    public function test_driver_documents_follow_the_profile_review_decision(): void
    {
        $driver = $this->makeDriver('approved', reviewedAt: now()->subDay());
        $reviewed = $this->driverDocument($driver, 'license', now()->subDays(2));
        $reuploaded = $this->driverDocument($driver, 'insurance', now());
        $rejectedOnItsOwn = $this->driverDocument($driver, 'rc', now()->subDays(3), 'rejected');
        Sanctum::actingAs($driver->user, ['*']);

        $documents = collect($this->getJson('/api/v1/driver/documents')->assertOk()->json('data.documents'))->keyBy('key');

        $this->assertSame('approved', $documents[$reviewed->id]['status']);
        $this->assertSame('pending', $documents[$reuploaded->id]['status']);
        $this->assertSame('rejected', $documents[$rejectedOnItsOwn->id]['status']);
    }

    public function test_rejected_driver_sees_documents_rejected_with_the_reason(): void
    {
        $driver = $this->makeDriver('rejected', reviewedAt: now(), rejectionReason: 'Licence photo is blurry');
        $document = $this->driverDocument($driver, 'license', now()->subHour());
        Sanctum::actingAs($driver->user, ['*']);

        $this->getJson('/api/v1/driver/documents')
            ->assertOk()
            ->assertJsonPath('data.documents.0.key', $document->id)
            ->assertJsonPath('data.documents.0.status', 'rejected')
            ->assertJsonPath('data.documents.0.rejection_reason', 'Licence photo is blurry');
    }

    public function test_driver_document_rejected_on_its_own_shows_its_own_reason(): void
    {
        $driver = $this->makeDriver('approved', reviewedAt: now()->subDay(), rejectionReason: 'Old profile note');
        $document = $this->driverDocument($driver, 'insurance', now()->subDays(2), 'rejected');
        $document->update(['rejection_reason' => 'Insurance has expired']);
        Sanctum::actingAs($driver->user, ['*']);

        $this->getJson('/api/v1/driver/documents')
            ->assertOk()
            ->assertJsonPath('data.documents.0.status', 'rejected')
            ->assertJsonPath('data.documents.0.rejection_reason', 'Insurance has expired');
    }

    public function test_driver_never_sees_another_drivers_documents(): void
    {
        $other = $this->makeDriver('approved');
        $this->driverDocument($other, 'license', now());
        $driver = $this->makeDriver('pending');
        Sanctum::actingAs($driver->user, ['*']);

        $this->getJson('/api/v1/driver/documents')
            ->assertOk()
            ->assertJsonCount(0, 'data.documents');
    }

    public function test_delivery_partner_lists_uploaded_documents_with_status(): void
    {
        $partner = $this->makePartner('pending');
        Sanctum::actingAs($partner->user, ['*']);

        $this->postJson('/api/v1/delivery-partner/documents', [
            'documents' => [
                ['type' => 'aadhar', 'file' => UploadedFile::fake()->create('aadhaar.pdf', 100, 'application/pdf')],
            ],
        ])->assertCreated();

        $this->getJson('/api/v1/delivery-partner/documents')
            ->assertOk()
            ->assertJsonCount(1, 'data.documents')
            ->assertJsonPath('data.documents.0.type', 'aadhar')
            ->assertJsonPath('data.documents.0.status', 'pending')
            ->assertJsonPath('data.documents.0.download_path', '/kyc-documents/delivery_partner/'.$partner->id.'/0')
            ->assertJsonMissingPath('data.documents.0.file_path');

        $partner->update(['status' => 'approved', 'reviewed_at' => now()->addMinute()]);

        $this->getJson('/api/v1/delivery-partner/documents')
            ->assertOk()
            ->assertJsonPath('data.documents.0.status', 'approved');
    }

    public function test_document_lists_are_limited_to_the_matching_role(): void
    {
        $partner = $this->makePartner('approved');
        Sanctum::actingAs($partner->user, ['*']);
        $this->getJson('/api/v1/driver/documents')->assertForbidden();

        $driver = $this->makeDriver('approved');
        Sanctum::actingAs($driver->user, ['*']);
        $this->getJson('/api/v1/delivery-partner/documents')->assertForbidden();
    }

    public function test_document_list_requires_authentication(): void
    {
        $this->getJson('/api/v1/driver/documents')->assertUnauthorized();
        $this->getJson('/api/v1/delivery-partner/documents')->assertUnauthorized();
    }

    private function makeDriver(string $status, mixed $reviewedAt = null, ?string $rejectionReason = null): Driver
    {
        $vehicleType = VehicleType::factory()->create();
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        return Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'vehicle_number' => 'RJ14'.fake()->unique()->numerify('AB####'),
            'status' => $status,
            'reviewed_at' => $reviewedAt,
            'rejection_reason' => $rejectionReason,
        ]);
    }

    private function driverDocument(Driver $driver, string $type, mixed $uploadedAt, string $status = 'pending'): VehicleDocument
    {
        $vehicle = Vehicle::firstOrCreate(
            ['driver_id' => $driver->id],
            ['vehicle_type_id' => $driver->vehicle_type_id, 'registration_number' => $driver->vehicle_number],
        );

        $document = VehicleDocument::create([
            'driver_id' => $driver->id,
            'vehicle_id' => $vehicle->id,
            'type' => $type,
            'file_path' => "driver-documents/{$type}.pdf",
            'filename' => "{$type}.pdf",
            'status' => $status,
        ]);
        $document->forceFill(['created_at' => $uploadedAt])->save();

        return $document;
    }

    private function makePartner(string $status): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => $status,
            'service_type' => 'food',
        ]);
    }
}
