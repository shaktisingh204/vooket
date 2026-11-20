<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\IntegrationSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleDocument;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminPartnerPersonalDetailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['integrations.mode' => 'test']);
        Cache::flush();
    }

    public function test_rider_list_and_detail_show_personal_details_without_the_password(): void
    {
        $driver = $this->makeDriver([
            'address' => '12 MG Road',
            'city' => 'Balasore',
            'state' => 'Odisha',
            'pincode' => '756001',
            'rating' => 4.62,
            'rating_count' => 37,
        ], ['avatar' => 'avatars/rider.jpg']);

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $list = $this->getJson('/api/v1/admin/drivers')->assertOk();
        $row = collect($list->json('data.data'))->firstWhere('id', $driver->id);
        $this->assertSame(sprintf('RIDER-%06d', $driver->id), $row['personal_details']['partner_code']);
        $this->assertSame('Ravi Kumar', $row['personal_details']['name']);
        $this->assertSame('+91 9876543210', $row['personal_details']['mobile']);
        $this->assertSame('ravi@example.com', $row['personal_details']['email']);
        $this->assertStringEndsWith('/storage/avatars/rider.jpg', $row['personal_details']['profile_photo_url']);
        $this->assertSame('12 MG Road, Balasore, Odisha, 756001', $row['personal_details']['full_address']);
        $this->assertEquals(4.62, $row['personal_details']['rating']);
        $this->assertSame(37, $row['personal_details']['rating_count']);
        // Bank/KYC stay on the detail view; the address is part of personal details only.
        $this->assertArrayNotHasKey('bank_account_number', $row);

        $detail = $this->getJson("/api/v1/admin/drivers/{$driver->id}")->assertOk();
        $detail->assertJsonPath('data.personal_details.partner_code', sprintf('RIDER-%06d', $driver->id))
            ->assertJsonPath('data.personal_details.city', 'Balasore')
            ->assertJsonPath('data.personal_details.pincode', '756001')
            ->assertJsonPath('data.personal_details.has_password', true)
            ->assertJsonMissingPath('data.user.password');

        // Neither the hash nor any password field is ever serialised.
        $this->assertStringNotContainsString($driver->user->fresh()->getAuthPassword(), $list->getContent());
        $this->assertStringNotContainsString($driver->user->fresh()->getAuthPassword(), $detail->getContent());
    }

    public function test_rider_list_can_be_searched_by_rider_id_and_email(): void
    {
        $driver = $this->makeDriver();
        $this->makeDriver([], ['email' => 'other@example.com', 'phone' => '9000000001']);

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $byCode = $this->getJson('/api/v1/admin/drivers?search='.sprintf('RIDER-%06d', $driver->id))->assertOk();
        $this->assertSame([$driver->id], collect($byCode->json('data.data'))->pluck('id')->all());

        $byEmail = $this->getJson('/api/v1/admin/drivers?search=other@example.com')->assertOk();
        $this->assertCount(1, $byEmail->json('data.data'));
        $this->assertNotSame($driver->id, $byEmail->json('data.data.0.id'));
    }

    public function test_profile_photo_falls_back_to_the_public_kyc_photo(): void
    {
        $driver = $this->makeDriver();
        VehicleDocument::create([
            'driver_id' => $driver->id,
            'type' => 'profile_photo',
            'file_path' => 'driver-documents/face.jpg',
            'filename' => 'face.jpg',
            'status' => 'pending',
        ]);
        // A private KYC file must never turn into a photo URL.
        VehicleDocument::create([
            'driver_id' => $driver->id,
            'type' => 'aadhar',
            'file_path' => 'driver-documents/aadhar.jpg',
            'filename' => 'aadhar.jpg',
            'status' => 'pending',
        ]);

        $partner = $this->makePartner([
            'documents' => [
                ['type' => 'aadhar', 'file_path' => 'delivery-partner-documents/aadhar.jpg', 'disk' => 'local', 'status' => 'pending'],
                ['type' => 'profile_photo', 'file_path' => 'delivery-partner-documents/face.jpg', 'disk' => 'public', 'status' => 'pending'],
            ],
        ]);

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $driverPhoto = $this->getJson("/api/v1/admin/drivers/{$driver->id}")->assertOk()->json('data.personal_details.profile_photo_url');
        $this->assertStringEndsWith('/storage/driver-documents/face.jpg', $driverPhoto);

        // The driver's own profile (which loads its documents without file paths) gets it too.
        Sanctum::actingAs($driver->user, ['*']);
        $this->getJson('/api/v1/driver/profile')->assertOk()->assertJsonPath('data.profile_photo_url', $driverPhoto);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $listRow = collect($this->getJson('/api/v1/admin/drivers')->assertOk()->json('data.data'))->firstWhere('id', $driver->id);
        $this->assertSame($driverPhoto, $listRow['personal_details']['profile_photo_url']);
        $this->assertArrayNotHasKey('vehicle_documents', $listRow);

        $this->getJson("/api/v1/admin/delivery-partners/{$partner->id}")
            ->assertOk()
            ->assertJsonPath('data.personal_details.partner_code', sprintf('DP-%06d', $partner->id))
            ->assertJsonPath('data.personal_details.profile_photo_url', fn ($url) => str_ends_with((string) $url, '/storage/delivery-partner-documents/face.jpg'));
    }

    public function test_address_is_hidden_from_default_serialisation(): void
    {
        $driver = $this->makeDriver(['address' => '12 MG Road', 'pincode' => '756001']);
        $partner = $this->makePartner(['address' => '5 Station Road']);

        // Customers see drivers/partners through rides and orders: no home address.
        $this->assertArrayNotHasKey('address', $driver->fresh()->toArray());
        $this->assertArrayNotHasKey('pincode', $driver->fresh()->toArray());
        $this->assertArrayNotHasKey('address', $partner->fresh()->toArray());
        $this->assertSame('12 MG Road', $driver->fresh()->revealSensitive()->toArray()['address']);
    }

    public function test_driver_and_partner_can_set_their_address_from_the_app(): void
    {
        $driver = $this->makeDriver();
        Sanctum::actingAs($driver->user, ['*']);

        $this->putJson('/api/v1/driver/profile', [
            'address' => '12 MG Road',
            'city' => 'Balasore',
            'state' => 'Odisha',
            'pincode' => '756001',
        ])->assertOk()->assertJsonPath('data.city', 'Balasore');
        $this->assertSame('756001', $driver->fresh()->pincode);

        $this->putJson('/api/v1/driver/profile', ['pincode' => '12AB'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pincode');
        $this->putJson('/api/v1/driver/profile', ['address' => str_repeat('a', 501)])->assertStatus(422);
        $this->assertSame('756001', $driver->fresh()->pincode);

        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user, ['*']);

        $this->putJson('/api/v1/delivery-partner/profile', ['address' => '5 Station Road', 'pincode' => '751001'])
            ->assertOk()
            ->assertJsonPath('data.address', '5 Station Road');
        $this->assertSame('751001', $partner->fresh()->pincode);
    }

    public function test_photo_uploaded_from_the_app_shows_on_the_partner_profile_and_admin_card(): void
    {
        Storage::fake('public');
        $partner = $this->makePartner();
        Sanctum::actingAs($partner->user, ['*']);

        $this->getJson('/api/v1/delivery-partner/profile')->assertOk()->assertJsonPath('data.profile_photo_url', null);

        $this->post('/api/v1/profile/avatar', ['avatar' => UploadedFile::fake()->image('me.jpg')], ['Accept' => 'application/json'])->assertOk();
        $avatar = $partner->user->fresh()->avatar;
        Storage::disk('public')->assertExists($avatar);

        $this->getJson('/api/v1/delivery-partner/profile')
            ->assertOk()
            ->assertJsonPath('data.profile_photo_url', Storage::disk('public')->url($avatar));

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $this->getJson("/api/v1/admin/delivery-partners/{$partner->id}")
            ->assertOk()
            ->assertJsonPath('data.personal_details.profile_photo_url', Storage::disk('public')->url($avatar));
    }

    public function test_admin_can_send_a_password_reset_link_and_it_is_audited(): void
    {
        Notification::fake();
        $this->enableSmtp();
        $driver = $this->makeDriver();
        $originalHash = $driver->user->getAuthPassword();

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->postJson("/api/v1/admin/drivers/{$driver->id}/password-reset")
            ->assertOk()
            ->assertJsonPath('data.email', 'ravi@example.com');

        Notification::assertSentTo($driver->user, ResetPasswordNotification::class);
        $this->assertSame($originalHash, $driver->user->fresh()->getAuthPassword());
        $this->assertTrue(AuditLog::where('action', 'partner_password_reset_link_sent')
            ->where('entity_type', Driver::class)
            ->where('entity_id', $driver->id)
            ->exists());
    }

    public function test_reset_link_needs_mail_and_an_email_address(): void
    {
        Notification::fake();
        $driver = $this->makeDriver();
        $partner = $this->makePartner([], ['email' => null]);

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        // SMTP not configured: nothing is sent, nothing is audited.
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/password-reset")->assertStatus(503);

        $this->enableSmtp();
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/password-reset")->assertStatus(422);

        Notification::assertNothingSent();
        $this->assertFalse(AuditLog::where('action', 'partner_password_reset_link_sent')->exists());
    }

    public function test_temporary_password_is_returned_once_signs_out_devices_and_is_audited_without_the_secret(): void
    {
        $partner = $this->makePartner();
        $user = $partner->user;
        $user->createToken('device');
        $this->assertSame(1, $user->tokens()->count());

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $response = $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/temporary-password")->assertOk();
        $temporary = $response->json('data.temporary_password');

        $this->assertIsString($temporary);
        $this->assertSame(12, strlen($temporary));
        $this->assertTrue(Hash::check($temporary, $user->fresh()->getAuthPassword()));
        $this->assertFalse(Hash::check('password', $user->fresh()->getAuthPassword()));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $log = AuditLog::where('action', 'partner_temporary_password_set')->where('entity_id', $partner->id)->first();
        $this->assertNotNull($log);
        $this->assertSame(DeliveryPartner::class, $log->entity_type);
        $this->assertStringNotContainsString($temporary, json_encode([$log->old_values, $log->new_values, $log->description]));

        $this->assertTrue(\App\Models\Notification::where('user_id', $user->id)->where('title', 'Your password was changed')->exists());

        // The new password logs in; the detail view still never shows it.
        $this->postJson('/api/v1/auth/login/email', ['email' => $user->email, 'password' => $temporary])->assertOk();
        $detail = $this->getJson("/api/v1/admin/delivery-partners/{$partner->id}")->assertOk();
        $this->assertStringNotContainsString($temporary, $detail->getContent());
    }

    public function test_password_actions_need_the_update_permission(): void
    {
        $driver = $this->makeDriver();
        $originalHash = $driver->user->getAuthPassword();

        Sanctum::actingAs($this->makeGranularAdmin(['drivers.view']), ['*']);
        $this->getJson("/api/v1/admin/drivers/{$driver->id}")->assertOk();
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/temporary-password")->assertStatus(403);

        // Onboarding riders (create) is not a licence to change their password.
        Sanctum::actingAs($this->makeGranularAdmin(['drivers.create']), ['*']);
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/temporary-password")->assertStatus(403);
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/password-reset")->assertStatus(403);

        // A delivery-partner admin cannot reach riders either.
        Sanctum::actingAs($this->makeGranularAdmin(['delivery_partners.update']), ['*']);
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/temporary-password")->assertStatus(403);

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/temporary-password")->assertStatus(403);

        $this->assertSame($originalHash, $driver->user->fresh()->getAuthPassword());

        Sanctum::actingAs($this->makeGranularAdmin(['drivers.update']), ['*']);
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/temporary-password")->assertOk();
        $this->postJson('/api/v1/admin/drivers/999999/temporary-password')->assertStatus(404);
    }

    public function test_an_admin_account_behind_a_rider_profile_cannot_be_taken_over(): void
    {
        $driver = $this->makeDriver();
        $superAdminRole = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $driver->user->roles()->attach($superAdminRole->id);
        $originalHash = $driver->user->getAuthPassword();

        Sanctum::actingAs($this->makeGranularAdmin(['drivers.update']), ['*']);

        $this->postJson("/api/v1/admin/drivers/{$driver->id}/temporary-password")->assertStatus(403);
        $this->postJson("/api/v1/admin/drivers/{$driver->id}/password-reset")->assertStatus(403);

        $this->assertSame($originalHash, $driver->user->fresh()->getAuthPassword());
        $this->assertFalse(AuditLog::where('action', 'partner_temporary_password_set')->exists());
    }

    public function test_a_vendor_login_behind_a_partner_profile_needs_vendor_rights(): void
    {
        $partner = $this->makePartner();
        $partner->user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor', 'is_system' => true])->id);
        $originalHash = $partner->user->getAuthPassword();

        Sanctum::actingAs($this->makeGranularAdmin(['delivery_partners.update']), ['*']);
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/temporary-password")->assertStatus(403);
        $this->assertSame($originalHash, $partner->user->fresh()->getAuthPassword());

        Sanctum::actingAs($this->makeGranularAdmin(['delivery_partners.update', 'vendors.update']), ['*']);
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/temporary-password")->assertOk();
        $this->assertNotSame($originalHash, $partner->user->fresh()->getAuthPassword());
    }

    public function test_delivery_partner_list_search_and_permission_scope(): void
    {
        $partner = $this->makePartner();
        $this->makePartner([], ['email' => 'other-partner@example.com', 'phone' => '9000000002']);

        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $byCode = $this->getJson('/api/v1/admin/delivery-partners?search='.sprintf('DP-%06d', $partner->id))->assertOk();
        $this->assertSame([$partner->id], collect($byCode->json('data.data'))->pluck('id')->all());
        $this->assertSame(sprintf('DP-%06d', $partner->id), $byCode->json('data.data.0.personal_details.partner_code'));

        $byEmail = $this->getJson('/api/v1/admin/delivery-partners?search=other-partner@example.com')->assertOk();
        $this->assertCount(1, $byEmail->json('data.data'));
        $this->assertNotSame($partner->id, $byEmail->json('data.data.0.id'));

        // A rider admin cannot reach delivery partner passwords.
        Sanctum::actingAs($this->makeGranularAdmin(['drivers.update']), ['*']);
        $this->postJson("/api/v1/admin/delivery-partners/{$partner->id}/temporary-password")->assertStatus(403);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $userAttributes
     */
    private function makeDriver(array $attributes = [], array $userAttributes = []): Driver
    {
        $user = User::factory()->create(array_merge([
            'name' => 'Ravi Kumar',
            'email' => 'ravi@example.com',
            'phone' => '9876543210',
            'country_code' => '+91',
            'user_type' => 'driver',
            'is_active' => true,
        ], $userAttributes));
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        return Driver::factory()->create(array_merge(['user_id' => $user->id], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $userAttributes
     */
    private function makePartner(array $attributes = [], array $userAttributes = []): DeliveryPartner
    {
        $user = User::factory()->create(array_merge([
            'name' => 'Asha Das',
            'email' => 'asha@example.com',
            'phone' => '9876500000',
            'country_code' => '+91',
            'user_type' => 'delivery_partner',
            'is_active' => true,
        ], $userAttributes));
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create(array_merge(['user_id' => $user->id, 'status' => 'approved', 'service_type' => 'food'], $attributes));
    }

    private function makeSuperAdmin(): User
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeGranularAdmin(array $slugs): User
    {
        $role = Role::create(['slug' => 'ops_'.uniqid(), 'name' => 'Ops '.uniqid(), 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => Permission::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'module' => explode('.', $slug)[0]],
        )->id));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    private function enableSmtp(): void
    {
        IntegrationSetting::query()->updateOrCreate(['service' => 'smtp'], [
            'provider' => 'smtp',
            'environment' => 'test',
            'is_enabled' => true,
            'credentials' => [
                'host' => 'smtp.example.com',
                'port' => '587',
                'encryption' => 'tls',
                'username' => 'mailer@example.com',
                'password' => 'super-secret-password',
                'from_email' => 'no-reply@example.com',
                'from_name' => 'Super App',
            ],
        ]);

        Cache::flush();
    }
}
