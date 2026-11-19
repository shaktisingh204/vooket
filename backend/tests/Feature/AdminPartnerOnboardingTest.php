<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleDocument;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Models\VendorDocument;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminPartnerOnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']);
        Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']);
    }

    private function actingAsAdmin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->attach($role->id);
        Sanctum::actingAs($admin, ['*']);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function actingAsOperationsAdmin(array $slugs): User
    {
        $role = Role::updateOrCreate(['slug' => 'operations_admin'], ['name' => 'Operations Admin', 'is_system' => true]);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin, ['*']);

        return $admin;
    }

    private function zone(): Zone
    {
        return Zone::firstOrCreate(['code' => 'ONBOARD-ZONE'], [
            'name' => 'Onboard Zone', 'type' => 'multi', 'city' => 'Jaipur', 'country' => 'IN',
            'food_enabled' => true, 'grocery_enabled' => true, 'ride_enabled' => true, 'priority' => 10, 'is_active' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function partnerPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ravi Rider',
            'email' => 'ravi.rider@example.com',
            'phone' => '9876501234',
            'password' => 'secret-pass',
            'vehicle_type' => 'bike',
            'service_types' => ['food', 'grocery'],
            'zone_id' => $this->zone()->id,
            'vehicle_number' => 'RJ14AB1234',
            'license_number' => 'DL-1234567',
            'license_expiry' => now()->addYear()->toDateString(),
            'aadhar_number' => '123412341234',
            'approve' => true,
            'documents' => [
                ['type' => 'license', 'file' => UploadedFile::fake()->create('licence.pdf', 120, 'application/pdf')],
                ['type' => 'aadhar', 'file' => UploadedFile::fake()->image('aadhar.jpg')],
            ],
        ], $overrides);
    }

    public function test_admin_onboards_an_approved_delivery_partner_with_private_kyc_documents(): void
    {
        $this->actingAsAdmin();

        $response = $this->post('/api/v1/admin/delivery-partners', $this->partnerPayload(), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'approved');

        $partner = DeliveryPartner::findOrFail($response->json('data.id'));
        $this->assertSame(['food', 'grocery'], $partner->service_types);
        $this->assertTrue($partner->user->hasRole('delivery_partner'));
        $this->assertCount(2, $partner->documents);
        $this->assertSame('approved', $partner->documents[0]['status']);
        Storage::disk('local')->assertExists($partner->documents[0]['file_path']);

        // The partner can sign in with the password the admin set.
        $this->assertTrue(password_verify('secret-pass', (string) $partner->user->password));
    }

    public function test_onboarding_refuses_an_existing_phone_number_and_keeps_no_files(): void
    {
        $this->actingAsAdmin();
        User::factory()->create(['phone' => '9876501234']);

        $this->post('/api/v1/admin/delivery-partners', $this->partnerPayload(), ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone', 'errors');

        $this->assertSame(0, DeliveryPartner::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_partner_cannot_onboard_other_partners(): void
    {
        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner']);
        $partnerUser->roles()->attach(Role::where('slug', 'delivery_partner')->value('id'));
        Sanctum::actingAs($partnerUser, ['*']);

        $this->post('/api/v1/admin/delivery-partners', $this->partnerPayload(), ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertSame(0, DeliveryPartner::count());
    }

    public function test_admin_onboards_a_pending_driver_with_vehicle_documents(): void
    {
        $this->actingAsAdmin();
        $type = VehicleType::create(['name' => 'Cab', 'code' => 'cab']);

        $response = $this->post('/api/v1/admin/drivers', [
            'name' => 'Deepak Driver',
            'email' => 'deepak@example.com',
            'phone' => '9876505555',
            'password' => 'secret-pass',
            'vehicle_type_id' => $type->id,
            'vehicle_number' => 'RJ14CA0001',
            'license_number' => 'DL-7654321',
            'license_expiry' => now()->addYears(2)->toDateString(),
            'aadhar_number' => '999988887777',
            'approve' => false,
            'documents' => [['type' => 'rc', 'file' => UploadedFile::fake()->create('rc.pdf', 50, 'application/pdf')]],
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'pending');

        $driver = Driver::findOrFail($response->json('data.id'));
        $this->assertFalse((bool) $driver->is_verified);
        $document = VehicleDocument::where('driver_id', $driver->id)->sole();
        $this->assertSame('pending', $document->status);
        $this->assertNotNull($document->vehicle_id);
    }

    public function test_admin_approves_and_rejects_individual_partner_documents(): void
    {
        $this->actingAsAdmin();
        $id = $this->post('/api/v1/admin/delivery-partners', $this->partnerPayload(['approve' => false]), ['Accept' => 'application/json'])
            ->assertCreated()->json('data.id');

        $this->putJson("/api/v1/admin/delivery-partners/{$id}/documents/1", ['status' => 'rejected'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('rejection_reason', 'errors');

        $this->putJson("/api/v1/admin/delivery-partners/{$id}/documents/1", ['status' => 'rejected', 'rejection_reason' => 'Photo is blurred'])
            ->assertOk()
            ->assertJsonPath('data.1.status', 'rejected')
            ->assertJsonPath('data.1.rejection_reason', 'Photo is blurred')
            ->assertJsonPath('data.0.status', 'pending');

        $this->putJson("/api/v1/admin/delivery-partners/{$id}/documents/0", ['status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('data.0.status', 'approved');

        $this->putJson("/api/v1/admin/delivery-partners/{$id}/documents/7", ['status' => 'approved'])->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['action' => 'KYC_DOCUMENT_REJECTED']);
    }

    public function test_driver_document_review_is_scoped_to_that_driver(): void
    {
        $this->actingAsAdmin();
        $driver = Driver::factory()->create();
        $other = Driver::factory()->create();
        $foreign = VehicleDocument::create(['driver_id' => $other->id, 'type' => 'license', 'file_path' => 'x.pdf', 'filename' => 'x.pdf', 'status' => 'pending']);
        $own = VehicleDocument::create(['driver_id' => $driver->id, 'type' => 'license', 'file_path' => 'y.pdf', 'filename' => 'y.pdf', 'status' => 'pending']);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}/documents/{$foreign->id}", ['status' => 'approved'])->assertNotFound();
        $this->assertSame('pending', $foreign->fresh()->status);

        $this->putJson("/api/v1/admin/drivers/{$driver->id}/documents/{$own->id}", ['status' => 'approved'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
        $this->assertNotNull($own->fresh()->reviewed_at);
    }

    public function test_admin_reviews_a_vendor_document(): void
    {
        $this->actingAsAdmin();
        $owner = User::factory()->create(['user_type' => 'vendor']);
        $vendor = Vendor::create(['user_id' => $owner->id, 'business_name' => 'Spice Hub', 'vendor_type' => 'restaurant', 'owner_name' => 'Owner', 'phone' => '9000000001', 'status' => 'pending']);
        $document = VendorDocument::create(['vendor_id' => $vendor->id, 'type' => 'fssai', 'file_path' => 'f.pdf', 'filename' => 'f.pdf', 'status' => 'pending']);

        $this->putJson("/api/v1/admin/vendors/{$vendor->id}/documents/{$document->id}/review", ['status' => 'rejected', 'rejection_reason' => 'Expired licence'])
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected');

        $this->assertSame('Expired licence', $document->fresh()->rejection_reason);
    }

    public function test_an_admin_who_may_only_create_partners_cannot_approve_them_on_onboarding(): void
    {
        $this->actingAsOperationsAdmin(['delivery_partners.create']);

        $this->post('/api/v1/admin/delivery-partners', $this->partnerPayload(['approve' => true]), ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->assertSame(0, DeliveryPartner::count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->post('/api/v1/admin/delivery-partners', $this->partnerPayload(['approve' => false]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');
    }

    public function test_vendor_document_review_needs_the_vendor_approve_permission(): void
    {
        $owner = User::factory()->create(['user_type' => 'vendor']);
        $vendor = Vendor::create(['user_id' => $owner->id, 'business_name' => 'Green Mart', 'vendor_type' => 'grocery', 'owner_name' => 'Owner', 'phone' => '9000000002', 'status' => 'pending']);
        $document = VendorDocument::create(['vendor_id' => $vendor->id, 'type' => 'gst', 'file_path' => 'g.pdf', 'filename' => 'g.pdf', 'status' => 'pending']);
        $url = "/api/v1/admin/vendors/{$vendor->id}/documents/{$document->id}/review";

        $this->actingAsOperationsAdmin(['vendors.view', 'vendors.update']);
        $this->putJson($url, ['status' => 'approved'])->assertForbidden();
        $this->assertSame('pending', $document->fresh()->status);

        $this->actingAsOperationsAdmin(['vendors.view', 'vendors.approve']);
        $this->putJson($url, ['status' => 'approved'])->assertOk();
        $this->assertSame('approved', $document->fresh()->status);
    }
}
