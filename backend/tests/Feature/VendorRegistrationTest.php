<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorRegistrationTest extends TestCase
{
    use RefreshDatabase;

    private Role $vendorRole;

    private Role $adminRole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vendorRole = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
        $this->adminRole = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
    }

    /**
     * Seed the KYC documents VendorManagementController requires on approve.
     * The test file path doesn't need to exist on disk — only the row's type.
     */
    private function seedRequiredKycDocuments(Vendor $vendor): void
    {
        $types = $vendor->vendor_type === 'restaurant'
            ? ['pan_card', 'fssai_license']
            : ['pan_card'];

        foreach ($types as $type) {
            VendorDocument::create([
                'vendor_id' => $vendor->id,
                'type' => $type,
                'file_path' => "vendor-documents/{$vendor->id}/{$type}.pdf",
                'filename' => "{$type}.pdf",
                'status' => 'pending',
            ]);
        }
    }

    private function restaurantPayload(): array
    {
        return [
            'vendor_type' => 'restaurant',
            'business_name' => 'Spice Villa',
            'owner_name' => 'Rahul Sharma',
            'email' => 'vendor.restaurant@example.com',
            'phone' => '9898989898',
            'password' => 'secret123',
            'address' => 'MG Road, Bengaluru',
            'gst_number' => '29ABCDE1234F1Z5',
            'pan_number' => 'ABCDE1234F',
            'fssai_number' => '12345678901234',
            'bank_account_name' => 'Rahul Sharma',
            'bank_account_number' => '50200011111',
            'bank_ifsc' => 'HDFC0000123',
            'bank_name' => 'HDFC Bank',
            'avg_prep_time_min' => 25,
            'opens_at' => '10:00',
            'closes_at' => '23:00',
        ];
    }

    public function test_restaurant_registration_creates_pending_profile(): void
    {
        $response = $this->postJson('/api/v1/auth/vendor/register', $this->restaurantPayload());

        $response->assertStatus(201);

        $user = User::where('email', 'vendor.restaurant@example.com')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->hasRole('vendor'));
        $this->assertEquals('vendor', $user->user_type);

        $vendor = Vendor::where('user_id', $user->id)->first();
        $this->assertNotNull($vendor);
        $this->assertEquals('restaurant', $vendor->vendor_type);
        $this->assertEquals('pending', $vendor->status);
        $this->assertEquals('Spice Villa', $vendor->business_name);
        $this->assertEquals('HDFC0000123', $vendor->bank_ifsc);
        // Pending vendors stay inactive until an admin approves them.
        $this->assertFalse($vendor->is_active);
    }

    public function test_grocery_registration_does_not_require_fssai(): void
    {
        $payload = [
            'vendor_type' => 'grocery',
            'business_name' => 'FreshMart',
            'owner_name' => 'Priya Patel',
            'email' => 'vendor.grocery@example.com',
            'phone' => '9797979797',
            'password' => 'secret123',
            'gst_number' => '',
            'pan_number' => '',
            'bank_name' => '',
        ];

        $response = $this->postJson('/api/v1/auth/vendor/register', $payload);

        $response->assertStatus(201);

        $user = User::where('email', 'vendor.grocery@example.com')->first();
        $vendor = Vendor::where('user_id', $user->id)->first();
        $this->assertEquals('grocery', $vendor->vendor_type);
        $this->assertEquals('pending', $vendor->status);
    }

    public function test_admin_can_review_and_approve_vendor(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', $this->restaurantPayload());
        $vendor = Vendor::first();
        $this->seedRequiredKycDocuments($vendor);

        $admin = User::factory()->create();
        $admin->roles()->attach($this->adminRole->id);
        Sanctum::actingAs($admin, ['*']);

        $detail = $this->getJson("/api/v1/admin/vendors/{$vendor->id}");
        $detail->assertStatus(200);
        $this->assertEquals('Spice Villa', $detail->json('data.business_name'));
        $this->assertEquals('vendor.restaurant@example.com', $detail->json('data.email'));

        $approve = $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", ['action' => 'approve', 'commission_rate' => 10]);
        $approve->assertStatus(200);
        $vendor->refresh();
        $this->assertEquals('approved', $vendor->status);
        $this->assertNotNull($vendor->approved_at);
        $this->assertTrue($vendor->is_active);
    }

    public function test_approve_requires_restaurant_kyc_documents(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', $this->restaurantPayload());
        $vendor = Vendor::first();

        // Vendor newly registered, no documents uploaded yet.
        $this->assertFalse($vendor->is_active);

        $admin = User::factory()->create();
        $admin->roles()->attach($this->adminRole->id);
        Sanctum::actingAs($admin, ['*']);

        $approve = $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", [
            'action' => 'approve',
            'commission_rate' => 10,
        ]);
        $approve->assertStatus(422);
        $approve->assertJsonFragment(['message' => 'Cannot approve: required KYC documents are missing.']);
        $this->assertEquals('pending', $vendor->fresh()->status);

        // Only PAN uploaded, FSSAI still missing -> still blocked.
        VendorDocument::create([
            'vendor_id' => $vendor->id,
            'type' => 'pan_card',
            'file_path' => "vendor-documents/{$vendor->id}/pan_card.pdf",
            'filename' => 'pan_card.pdf',
            'status' => 'pending',
        ]);
        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", [
            'action' => 'approve',
            'commission_rate' => 10,
        ])->assertStatus(422);

        // FSSAI added -> passes.
        VendorDocument::create([
            'vendor_id' => $vendor->id,
            'type' => 'fssai_license',
            'file_path' => "vendor-documents/{$vendor->id}/fssai_license.pdf",
            'filename' => 'fssai_license.pdf',
            'status' => 'pending',
        ]);
        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", [
            'action' => 'approve',
            'commission_rate' => 10,
        ])->assertStatus(200);
        $this->assertEquals('approved', $vendor->fresh()->status);
    }

    public function test_approve_ignores_rejected_documents_when_checking_coverage(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', $this->restaurantPayload());
        $vendor = Vendor::first();

        foreach (['pan_card', 'fssai_license'] as $type) {
            VendorDocument::create([
                'vendor_id' => $vendor->id,
                'type' => $type,
                'file_path' => "vendor-documents/{$vendor->id}/{$type}.pdf",
                'filename' => "{$type}.pdf",
                'status' => 'rejected',
            ]);
        }

        $admin = User::factory()->create();
        $admin->roles()->attach($this->adminRole->id);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", [
            'action' => 'approve',
            'commission_rate' => 10,
        ])->assertStatus(422);
    }

    public function test_vendor_registration_leaves_vendor_inactive_until_approved(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', $this->restaurantPayload())->assertCreated();
        $vendor = Vendor::sole();

        // Pending vendor must not appear "active" anywhere.
        $this->assertFalse($vendor->is_active);
        $this->assertEquals('pending', $vendor->status);
    }

    public function test_approving_restaurant_vendor_creates_auto_outlet_restaurant(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', $this->restaurantPayload());
        $vendor = Vendor::first();
        $this->seedRequiredKycDocuments($vendor);

        $admin = User::factory()->create();
        $admin->roles()->attach($this->adminRole->id);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", ['action' => 'approve', 'commission_rate' => 10]);

        $restaurant = Restaurant::where('vendor_id', $vendor->id)->first();
        $this->assertNotNull($restaurant);
        $this->assertEquals('Spice Villa', $restaurant->name);
        $this->assertEquals('both', $restaurant->order_type);
        $this->assertFalse($restaurant->is_open);
        $this->assertEquals($vendor->phone, $restaurant->phone);

        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", ['action' => 'approve', 'commission_rate' => 10]);
        $this->assertEquals(1, Restaurant::where('vendor_id', $vendor->id)->count());
    }

    public function test_approving_grocery_vendor_creates_auto_outlet_store(): void
    {
        $payload = [
            'vendor_type' => 'grocery',
            'business_name' => 'FreshMart',
            'owner_name' => 'Priya Patel',
            'email' => 'vendor.grocery@example.com',
            'phone' => '9797979797',
            'password' => 'secret123',
            'gst_number' => '',
            'pan_number' => '',
            'bank_name' => '',
        ];
        $this->postJson('/api/v1/auth/vendor/register', $payload);
        $vendor = Vendor::first();
        $this->seedRequiredKycDocuments($vendor);

        $admin = User::factory()->create();
        $admin->roles()->attach($this->adminRole->id);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", ['action' => 'approve']);

        $store = Store::where('vendor_id', $vendor->id)->first();
        $this->assertNotNull($store);
        $this->assertEquals('FreshMart', $store->name);
        $this->assertEquals('supermarket', $store->store_type);
        $this->assertFalse($store->is_open);
    }

    public function test_admin_can_reject_vendor_and_user_stays_active_for_reapply(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', $this->restaurantPayload());
        $user = User::where('email', 'vendor.restaurant@example.com')->first();
        $vendor = Vendor::first();

        $admin = User::factory()->create();
        $admin->roles()->attach($this->adminRole->id);
        Sanctum::actingAs($admin, ['*']);

        $reject = $this->postJson("/api/v1/admin/vendors/{$vendor->id}/review", [
            'action' => 'reject',
            'rejection_reason' => 'FSSAI documents not provided',
        ]);
        $reject->assertStatus(200);
        $vendor->refresh();
        $this->assertEquals('rejected', $vendor->status);
        $this->assertEquals('FSSAI documents not provided', $vendor->rejection_reason);
        $this->assertTrue($user->fresh()->is_active);
        $this->assertFalse($vendor->fresh()->is_active);
    }

    public function test_rejected_vendor_can_reapply(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', $this->restaurantPayload());
        $user = User::where('email', 'vendor.restaurant@example.com')->first();
        $vendor = Vendor::first();
        $vendor->update(['status' => 'rejected', 'rejection_reason' => 'Missing FSSAI', 'is_active' => false]);
        $user->update(['is_active' => false]);

        Sanctum::actingAs($user, ['*']);
        $response = $this->postJson('/api/v1/auth/vendor/reapply', [
            'fssai_number' => '12345678901234',
        ]);

        $response->assertStatus(200);
        $vendor->refresh();
        $this->assertEquals('pending', $vendor->status);
        $this->assertNull($vendor->rejection_reason);
        // A re-applied vendor stays inactive until an admin re-approves it,
        // same as a brand-new registration.
        $this->assertFalse($vendor->is_active);
        $this->assertTrue($user->fresh()->is_active);
        $this->assertEquals('12345678901234', $vendor->fssai_number);
    }

    public function test_fssai_number_must_be_a_14_digit_licence_at_sign_up_and_reapply(): void
    {
        $this->postJson('/api/v1/auth/vendor/register', ['fssai_number' => 'FSSAI-1234-5678'] + $this->restaurantPayload())
            ->assertStatus(422)
            ->assertJsonPath('errors.fssai_number.0', 'The FSSAI licence number must be exactly 14 digits.');
        $this->assertFalse(User::where('email', 'vendor.restaurant@example.com')->exists());

        // Spaces typed between the digit groups are stripped, not rejected.
        $this->postJson('/api/v1/auth/vendor/register', ['fssai_number' => ' 1234 5678 901234 '] + $this->restaurantPayload())
            ->assertCreated();
        $vendor = Vendor::sole();
        $this->assertSame('12345678901234', $vendor->fssai_number);

        $vendor->update(['status' => 'rejected']);
        Sanctum::actingAs($vendor->user, ['*']);
        $this->postJson('/api/v1/auth/vendor/reapply', ['fssai_number' => '1234567890123'])
            ->assertStatus(422)
            ->assertJsonPath('errors.fssai_number.0', 'The FSSAI licence number must be exactly 14 digits.');
        $this->assertSame('rejected', $vendor->fresh()->status);
        $this->assertSame('12345678901234', $vendor->fresh()->fssai_number);
    }
}
