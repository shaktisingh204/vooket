<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Role;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class KycDocumentSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function rejectedFiles(): array
    {
        return [
            'html page' => ['evil.html', 'text/html'],
            'svg image' => ['logo.svg', 'image/svg+xml'],
            'html renamed to png' => ['photo.png', 'text/html'],
            'javascript' => ['script.js', 'application/javascript'],
        ];
    }

    #[DataProvider('rejectedFiles')]
    public function test_partner_upload_rejects_non_kyc_file_types(string $name, string $mime): void
    {
        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user, ['*']);

        $this->postJson('/api/v1/delivery-partner/documents', [
            'documents' => [['type' => 'aadhar', 'file' => UploadedFile::fake()->create($name, 10, $mime)]],
        ])->assertStatus(422)->assertJsonValidationErrors('documents.0.file');

        $this->assertNull($partner->fresh()->documents);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[DataProvider('rejectedFiles')]
    public function test_driver_upload_rejects_non_kyc_file_types(string $name, string $mime): void
    {
        [$driver] = $this->makeDriverWithVehicle();
        Sanctum::actingAs($driver->user, ['*']);

        $this->postJson('/api/v1/driver/documents', [
            'documents' => [['type' => 'license', 'file' => UploadedFile::fake()->create($name, 10, $mime)]],
        ])->assertStatus(422)->assertJsonValidationErrors('documents.0.file');

        $this->assertSame(0, VehicleDocument::count());
    }

    public function test_upload_rejects_files_over_five_megabytes(): void
    {
        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user, ['*']);

        $this->postJson('/api/v1/delivery-partner/documents', [
            'documents' => [['type' => 'aadhar', 'file' => UploadedFile::fake()->create('aadhaar.pdf', 5121, 'application/pdf')]],
        ])->assertStatus(422)->assertJsonValidationErrors('documents.0.file');
    }

    public function test_profile_photo_must_be_an_image(): void
    {
        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user, ['*']);

        $this->postJson('/api/v1/delivery-partner/documents', [
            'documents' => [['type' => 'profile_photo', 'file' => UploadedFile::fake()->create('me.pdf', 10, 'application/pdf')]],
        ])->assertStatus(422)->assertJsonValidationErrors('documents.0.file');
    }

    public function test_partner_kyc_documents_are_stored_privately_and_profile_photo_publicly(): void
    {
        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user, ['*']);

        $this->postJson('/api/v1/delivery-partner/documents', [
            'documents' => [
                ['type' => 'aadhar', 'file' => UploadedFile::fake()->create('aadhaar.pdf', 100, 'application/pdf')],
                ['type' => 'license', 'file' => UploadedFile::fake()->image('licence.jpg')],
                ['type' => 'profile_photo', 'file' => UploadedFile::fake()->image('me.png')],
            ],
        ])->assertCreated();

        $documents = $partner->fresh()->documents;
        $this->assertCount(3, $documents);

        [$aadhaar, $licence, $photo] = $documents;
        $this->assertSame('local', $aadhaar['disk']);
        $this->assertSame('local', $licence['disk']);
        Storage::disk('local')->assertExists($aadhaar['file_path']);
        Storage::disk('local')->assertExists($licence['file_path']);
        Storage::disk('public')->assertMissing($aadhaar['file_path']);
        Storage::disk('public')->assertMissing($licence['file_path']);

        $this->assertSame('public', $photo['disk']);
        Storage::disk('public')->assertExists($photo['file_path']);
    }

    public function test_driver_kyc_documents_are_stored_privately(): void
    {
        [$driver] = $this->makeDriverWithVehicle();
        Sanctum::actingAs($driver->user, ['*']);

        $this->postJson('/api/v1/driver/documents', [
            'documents' => [['type' => 'rc', 'file' => UploadedFile::fake()->create('rc.pdf', 100, 'application/pdf')]],
        ])->assertCreated();

        $document = VehicleDocument::firstOrFail();
        Storage::disk('local')->assertExists($document->file_path);
        Storage::disk('public')->assertMissing($document->file_path);
    }

    public function test_driver_without_a_vehicle_can_upload_documents_attached_to_the_driver(): void
    {
        [$driver, $vehicle] = $this->makeDriverWithVehicle();
        $vehicle->delete();
        Sanctum::actingAs($driver->user, ['*']);

        $this->postJson('/api/v1/driver/documents', [
            'documents' => [['type' => 'rc', 'file' => UploadedFile::fake()->create('rc.pdf', 100, 'application/pdf')]],
        ])->assertCreated();

        $document = VehicleDocument::firstOrFail();
        $this->assertSame($driver->id, $document->driver_id);
        $this->assertNull($document->vehicle_id);
        Storage::disk('local')->assertExists($document->file_path);

        $this->get("/api/v1/kyc-documents/driver/{$driver->id}/{$document->id}")->assertOk();
    }

    public function test_owner_and_admin_can_download_a_partner_document_but_other_users_cannot(): void
    {
        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user, ['*']);
        $this->postJson('/api/v1/delivery-partner/documents', [
            'documents' => [['type' => 'aadhar', 'file' => UploadedFile::fake()->create('aadhaar.pdf', 100, 'application/pdf')]],
        ])->assertCreated();

        $url = "/api/v1/kyc-documents/delivery_partner/{$partner->id}/0";

        $this->get($url)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        Sanctum::actingAs($this->makePartner()->user, ['*']);
        $this->getJson($url)->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);
        $this->getJson($url)->assertForbidden();

        Sanctum::actingAs($this->makeAdmin(), ['*']);
        $this->get($url)->assertOk();
        $this->getJson("/api/v1/kyc-documents/delivery_partner/{$partner->id}/5")->assertNotFound();
    }

    public function test_driver_document_download_is_limited_to_the_owner_and_admins(): void
    {
        [$driver, $vehicle] = $this->makeDriverWithVehicle();
        Storage::disk('local')->put('driver-documents/rc.pdf', '%PDF-1.4 test');
        $document = VehicleDocument::create([
            'vehicle_id' => $vehicle->id,
            'type' => 'rc',
            'file_path' => 'driver-documents/rc.pdf',
            'filename' => 'rc.pdf',
            'status' => 'pending',
        ]);
        $url = "/api/v1/kyc-documents/driver/{$driver->id}/{$document->id}";

        Sanctum::actingAs($driver->user, ['*']);
        $this->get($url)->assertOk();

        // Another driver cannot read it, even by addressing it through their own profile.
        [$otherDriver] = $this->makeDriverWithVehicle('RJ14XX0002');
        Sanctum::actingAs($otherDriver->user, ['*']);
        $this->getJson($url)->assertForbidden();
        $this->getJson("/api/v1/kyc-documents/driver/{$otherDriver->id}/{$document->id}")->assertNotFound();

        Sanctum::actingAs($this->makeAdmin(), ['*']);
        $this->get($url)->assertOk();
    }

    public function test_vendor_document_download_is_limited_to_the_owner_and_admins(): void
    {
        $vendor = $this->makeVendor();
        Storage::disk('local')->put('vendor-documents/gst.pdf', '%PDF-1.4 test');
        $document = VendorDocument::create([
            'vendor_id' => $vendor->id,
            'type' => 'gst',
            'file_path' => 'vendor-documents/gst.pdf',
            'filename' => 'gst.pdf',
            'status' => 'pending',
        ]);
        $url = "/api/v1/kyc-documents/vendor/{$vendor->id}/{$document->id}";

        Sanctum::actingAs($vendor->user, ['*']);
        $this->get($url)->assertOk();

        Sanctum::actingAs($this->makeVendor()->user, ['*']);
        $this->getJson($url)->assertForbidden();

        Sanctum::actingAs($this->makeAdmin(), ['*']);
        $this->get($url)->assertOk();
    }

    public function test_download_requires_authentication(): void
    {
        $partner = $this->makePartner();

        $this->getJson("/api/v1/kyc-documents/delivery_partner/{$partner->id}/0")->assertUnauthorized();
    }

    public function test_legacy_public_files_are_served_but_never_as_html(): void
    {
        $vendor = $this->makeVendor();
        Storage::disk('public')->put('vendor-documents/old.html', '<html><script>alert(1)</script></html>');
        $document = VendorDocument::create([
            'vendor_id' => $vendor->id,
            'type' => 'other',
            'file_path' => 'vendor-documents/old.html',
            'filename' => 'old.html',
            'status' => 'pending',
        ]);

        Sanctum::actingAs($this->makeAdmin(), ['*']);
        $this->get("/api/v1/kyc-documents/vendor/{$vendor->id}/{$document->id}")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream');
    }

    public function test_privatize_command_moves_legacy_public_kyc_files(): void
    {
        $partner = $this->makePartner();
        Storage::disk('public')->put('delivery-partner-documents/aadhaar.pdf', '%PDF');
        Storage::disk('public')->put('delivery-partner-documents/me.png', 'png');
        $partner->update(['documents' => [
            ['type' => 'aadhar', 'file_path' => 'delivery-partner-documents/aadhaar.pdf', 'filename' => 'a.pdf', 'status' => 'pending'],
            ['type' => 'profile_photo', 'file_path' => 'delivery-partner-documents/me.png', 'filename' => 'me.png', 'status' => 'pending'],
        ]]);

        $this->artisan('kyc:privatize-documents')->assertSuccessful();

        Storage::disk('public')->assertMissing('delivery-partner-documents/aadhaar.pdf');
        Storage::disk('local')->assertExists('delivery-partner-documents/aadhaar.pdf');
        Storage::disk('public')->assertExists('delivery-partner-documents/me.png');
        $this->assertSame('local', $partner->fresh()->documents[0]['disk']);

        // Re-running is a no-op.
        $this->artisan('kyc:privatize-documents')->assertSuccessful();
        Storage::disk('local')->assertExists('delivery-partner-documents/aadhaar.pdf');
    }

    private function makePartner(): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
        ]);
    }

    /**
     * @return array{0: Driver, 1: Vehicle}
     */
    private function makeDriverWithVehicle(string $registration = 'RJ14XX0001'): array
    {
        $vehicleType = VehicleType::factory()->create();
        $user = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        $driver = Driver::create([
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => 'approved',
        ]);

        $vehicle = Vehicle::create([
            'driver_id' => $driver->id,
            'vehicle_type_id' => $vehicleType->id,
            'make' => 'Maruti',
            'model' => 'Alto',
            'color' => 'White',
            'registration_number' => $registration,
        ]);

        return [$driver, $vehicle];
    }

    private function makeVendor(): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Doc Vendor',
            'owner_name' => 'Doc Owner',
            'phone' => '9898989222',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
        ]);
    }

    private function makeAdmin(): User
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
