<?php

namespace Tests\Feature;

use App\Jobs\SendUserNotification;
use App\Models\Order;
use App\Models\OtpCode;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Dark store staff end to end: admin provisioning, role-aware OTP login, the
 * vendor panel scoped to the assigned store, realtime vendor channel auth and
 * vendor notifications, all through the vendor_users mapping.
 */
class DarkStoreStaffIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const OTP = '123456';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'broadcasting.connections.reverb.options.port' => 8080,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
        ]);

        $this->app->make(BroadcastManager::class)->purge();
        require base_path('routes/channels.php');

        Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']);
    }

    public function test_admin_provisioned_staff_logs_in_with_otp_and_operates_only_their_store(): void
    {
        $admin = $this->admin();
        $adminToken = $admin->createToken('admin')->plainTextToken;

        $storeId = $this->withToken($adminToken)->postJson('/api/v1/admin/dark-stores', [
            'name' => 'Indiranagar Hub',
            'phone' => '9811100001',
            'address' => '100 Feet Road',
            'latitude' => 12.97,
            'longitude' => 77.64,
            'is_open' => true,
        ])->assertCreated()->json('data.id');

        $staffId = $this->withToken($adminToken)->postJson("/api/v1/admin/dark-stores/{$storeId}/staff", [
            'name' => 'Picker',
            'phone' => '9822200002',
        ])->assertCreated()->json('data.id');

        $darkStore = Vendor::findOrFail($storeId);
        $otherVendor = $this->otherVendor();
        $ownOrder = $this->groceryOrder($darkStore);
        $foreignOrder = $this->groceryOrder($otherVendor);

        // Role-aware OTP login with role "vendor" accepts dark store staff.
        $this->otp('9822200002', 'staff-token');
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '9822200002', 'otp' => self::OTP, 'token' => 'staff-token', 'role' => 'vendor',
        ])->assertOk()->assertJsonPath('data.user.id', $staffId)->json('data.token');
        $this->assertNotEmpty($token);

        $this->app['auth']->forgetGuards();
        $me = $this->withToken($token)->getJson('/api/v1/vendor/me')->assertOk();
        $me->assertJsonPath('data.vendor.id', $darkStore->id)
            ->assertJsonPath('data.vendor.is_dark_store', true)
            ->assertJsonPath('data.vendor.is_open', true)
            ->assertJsonPath('data.is_open', true)
            ->assertJsonPath('data.store.is_dark_store', true)
            ->assertJsonPath('data.is_vendor_staff', true)
            ->assertJsonPath('data.is_dark_store_staff', true);
        $this->assertContains('dark_store_staff', collect($me->json('data.roles'))->pluck('slug')->all());

        $this->withToken($token)->getJson('/api/v1/vendor/status')->assertOk()->assertJsonPath('data.is_open', true);
        $this->withToken($token)->getJson('/api/v1/vendor/hours')->assertOk();
        $this->withToken($token)->patchJson('/api/v1/vendor/status', ['is_open' => false])->assertForbidden();
        $this->assertTrue((bool) $darkStore->stores()->first()->is_open);

        $ids = collect($this->withToken($token)->getJson('/api/v1/vendor/orders')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$ownOrder->id], $ids);
        $this->withToken($token)->getJson('/api/v1/vendor/products')->assertOk();

        $this->withToken($token)->postJson("/api/v1/vendor/orders/{$ownOrder->id}/picking")->assertOk();
        $this->withToken($token)->postJson("/api/v1/vendor/orders/{$ownOrder->id}/packing")->assertOk();
        $this->assertSame('PACKING', $ownOrder->fresh()->status);

        // Cannot reach another vendor's orders.
        $this->withToken($token)->getJson("/api/v1/vendor/orders/{$foreignOrder->id}")->assertNotFound();
        $this->withToken($token)->postJson("/api/v1/vendor/orders/{$foreignOrder->id}/picking")->assertNotFound();
        $this->assertSame('ACCEPTED', $foreignOrder->fresh()->status);

        // Realtime: own store channel and order channel yes, another vendor no.
        $staff = User::findOrFail($staffId);
        $this->authorizeChannel($staff, 'private-vendor.'.$darkStore->id)->assertOk()->assertJsonStructure(['auth']);
        $this->authorizeChannel($staff, 'private-order.'.$ownOrder->id)->assertOk();
        $this->authorizeChannel($staff, 'private-vendor.'.$otherVendor->id)->assertForbidden();
        $this->authorizeChannel($staff, 'private-order.'.$foreignOrder->id)->assertForbidden();

        // Removing the staff member revokes channel access too.
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->deleteJson("/api/v1/admin/dark-stores/{$storeId}/staff/{$staffId}")->assertOk();
        $this->authorizeChannel($staff->fresh(), 'private-vendor.'.$darkStore->id)->assertForbidden();
    }

    public function test_vendor_order_notifications_reach_dark_store_staff_but_not_other_stores_staff(): void
    {
        $darkStore = $this->otherVendor(['is_dark_store' => true]);
        $staff = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $darkStore->staff()->attach($staff->id, ['role' => 'staff']);

        $otherStore = $this->otherVendor(['is_dark_store' => true]);
        $outsider = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $otherStore->staff()->attach($outsider->id, ['role' => 'staff']);

        Queue::fake();

        $this->groceryOrder($darkStore);

        Queue::assertPushed(SendUserNotification::class, fn ($job) => $job->userId === $staff->id && $job->key === 'vendor.order_new');
        Queue::assertPushed(SendUserNotification::class, fn ($job) => $job->userId === (int) $darkStore->user_id && $job->key === 'vendor.order_new');
        Queue::assertNotPushed(SendUserNotification::class, fn ($job) => $job->userId === $outsider->id);
    }

    public function test_staff_of_one_store_cannot_log_in_as_vendor_without_the_role_link(): void
    {
        User::factory()->create(['user_type' => 'customer', 'phone' => '9833300003', 'is_active' => true]);
        $this->otp('9833300003', 'cust-token');

        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '9833300003', 'otp' => self::OTP, 'token' => 'cust-token', 'role' => 'vendor',
        ])->assertNotFound();
    }

    private function admin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->attach($role->id);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function otherVendor(array $overrides = []): Vendor
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);

        return Vendor::create(array_merge([
            'user_id' => $owner->id, 'business_name' => 'Other Mart '.Str::random(4), 'owner_name' => 'X',
            'phone' => '98'.random_int(10000000, 99999999), 'vendor_type' => 'grocery', 'status' => 'approved', 'is_active' => true,
        ], $overrides));
    }

    private function groceryOrder(Vendor $vendor): Order
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);

        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => 'grocery',
            'status' => 'ACCEPTED',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);
    }

    private function otp(string $phone, string $token): void
    {
        OtpCode::create([
            'phone' => $phone,
            'destination' => '+91'.$phone,
            'otp' => bcrypt(self::OTP),
            'purpose' => 'login',
            'token' => $token,
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    private function authorizeChannel(User $user, string $channel): TestResponse
    {
        $token = $user->createToken('test')->plainTextToken;
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channel,
        ]);
    }
}
