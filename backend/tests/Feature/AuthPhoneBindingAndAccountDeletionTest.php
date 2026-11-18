<?php

namespace Tests\Feature;

use App\Infrastructure\Interfaces\SmsProviderInterface;
use App\Models\Address;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OtpCode;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Services\WalletService;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthPhoneBindingAndAccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array{0:string,1:string}> */
    private array $sms = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['customer', 'driver', 'delivery_partner', 'vendor', 'dark_store_staff'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
        }

        config([
            'auth.otp.resend_cooldown_seconds' => 0,
            'auth.otp.allowed_country_codes' => ['+91'],
            'auth.registration.require_phone_otp' => true,
        ]);

        $sms = &$this->sms;
        $this->app->instance(SmsProviderInterface::class, new class($sms) implements SmsProviderInterface
        {
            public function __construct(public array &$sent) {}

            public function send(string $phoneNumber, string $message, array $options = []): bool
            {
                return true;
            }

            public function sendOtp(string $phoneNumber, string $otp): bool
            {
                $this->sent[] = [$phoneNumber, $otp];

                return true;
            }
        });
    }

    // ------------------------------------------------------------ OTP destination binding

    public function test_otp_cannot_be_sent_to_an_unsupported_country_code(): void
    {
        $this->customer('9175550123');

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9175550123', 'country_code' => '+1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('country_code', 'errors');

        $this->assertSame([], $this->sms);
        $this->assertSame(0, OtpCode::count());
    }

    public function test_otp_sent_to_a_foreign_number_cannot_log_into_the_same_digits_in_india(): void
    {
        // Even with a second country enabled, the code is bound to where it went.
        config(['auth.otp.allowed_country_codes' => ['+91', '+1']]);
        $victim = $this->customer('9175550123');

        $token = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9175550123', 'country_code' => '+1'])
            ->assertOk()->json('data.token');
        [$destination, $otp] = $this->sms[0];
        $this->assertSame('+19175550123', $destination);

        // Claiming the Indian number with the code texted to the US number fails.
        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '9175550123', 'otp' => $otp, 'token' => $token, 'country_code' => '+91',
        ])->assertStatus(401);

        // Presenting the same country it went to still cannot reach the +91 account.
        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '9175550123', 'otp' => $otp, 'token' => $token, 'country_code' => '+1',
        ])->assertStatus(401);

        $this->assertSame(0, $victim->tokens()->count());
        $this->assertSame(1, User::where('phone', '9175550123')->count());
    }

    public function test_registration_otp_must_match_the_registered_country(): void
    {
        config(['auth.otp.allowed_country_codes' => ['+91', '+1']]);

        $token = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9175550124', 'country_code' => '+1', 'purpose' => 'verify'])
            ->assertOk()->json('data.token');
        $otp = $this->sms[0][1];

        $this->postJson('/api/v1/auth/register', $this->registerPayload('9175550124', [
            'otp' => $otp, 'otp_token' => $token, 'country_code' => '+91',
        ]))->assertStatus(422);

        $this->assertDatabaseMissing('users', ['phone' => '9175550124']);
    }

    public function test_profile_phone_change_otp_is_bound_to_the_country_it_was_sent_to(): void
    {
        config(['auth.otp.allowed_country_codes' => ['+91', '+1']]);
        $user = $this->customer('9000002001');
        Sanctum::actingAs($user);

        $token = $this->postJson('/api/v1/profile/phone/otp', ['phone' => '9175550125', 'country_code' => '+1'])
            ->assertOk()->json('data.token');
        $otp = $this->sms[0][1];

        $this->postJson('/api/v1/profile/phone', [
            'phone' => '9175550125', 'country_code' => '+91', 'otp' => $otp, 'token' => $token,
        ])->assertStatus(422);

        $this->assertSame('9000002001', $user->fresh()->phone);
        $this->assertSame('+91', $user->fresh()->country_code);
    }

    public function test_profile_phone_change_rejects_an_unsupported_country_code(): void
    {
        Sanctum::actingAs($this->customer('9000002002'));

        $this->postJson('/api/v1/profile/phone/otp', ['phone' => '9175550126', 'country_code' => '+1'])
            ->assertStatus(422);

        $this->assertSame([], $this->sms);
    }

    // ------------------------------------------------------------ phone canonicalisation

    public function test_phone_spellings_are_canonicalised(): void
    {
        foreach (['9876543210', '09876543210', '919876543210', '00919876543210', '+91 98765 43210'] as $spelling) {
            $this->assertSame('9876543210', PhoneNumber::national($spelling, '+91'), $spelling);
        }

        // A genuine 10-digit number that starts with 91 keeps its digits.
        $this->assertSame('9123456789', PhoneNumber::national('9123456789', '+91'));
    }

    public function test_a_second_spelling_of_a_registered_phone_cannot_register_again(): void
    {
        $this->register('9876543210')->assertCreated();

        foreach (['919876543210', '09876543210', '00919876543210'] as $i => $spelling) {
            $this->postJson('/api/v1/auth/register', $this->registerPayload($spelling, [
                'email' => "dup{$i}@example.com",
            ]))->assertStatus(422);
        }

        $this->assertSame(1, User::count());
        $this->assertSame('9876543210', User::first()->phone);
    }

    public function test_otp_login_with_another_spelling_signs_into_the_same_account(): void
    {
        $user = $this->customer('9876543210');

        $token = $this->postJson('/api/v1/auth/otp/send', ['phone' => '919876543210'])->assertOk()->json('data.token');
        [$destination, $otp] = $this->sms[0];
        $this->assertSame('+919876543210', $destination);

        $this->postJson('/api/v1/auth/otp/verify', ['phone' => '09876543210', 'otp' => $otp, 'token' => $token])
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id);

        $this->assertSame(1, User::count());
    }

    public function test_profile_phone_change_rejects_another_spelling_of_a_taken_number(): void
    {
        $this->customer('9876543210');
        Sanctum::actingAs($this->customer('9000002003'));

        $this->postJson('/api/v1/profile/phone/otp', ['phone' => '919876543210'])->assertStatus(422);
        $this->assertSame([], $this->sms);
    }

    public function test_migration_backfills_canonical_phones_without_merging_collisions(): void
    {
        $a = $this->customer('919811100001');
        $b = $this->customer('09811100002');
        $kept = $this->customer('9811100003');
        $dup = $this->customer('919811100003');

        $migration = require database_path('migrations/2026_11_18_220000_bind_otp_destination_and_canonicalise_user_phones.php');
        $migration->up();

        $this->assertSame('9811100001', $a->fresh()->phone);
        $this->assertSame('9811100002', $b->fresh()->phone);
        $this->assertSame('9811100003', $kept->fresh()->phone);
        $this->assertSame('919811100003', $dup->fresh()->phone, 'A colliding row is left for manual review.');
    }

    // ------------------------------------------------------------ account deletion

    public function test_deletion_is_refused_while_an_order_is_in_progress(): void
    {
        $user = $this->customer('9000003001');
        $this->order($user, 'PREPARING');
        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/profile')
            ->assertStatus(409)
            ->assertJsonPath('errors.reason_code', 'active_orders');

        $this->assertFalse($user->fresh()->trashed());
    }

    public function test_deletion_is_refused_while_a_ride_is_in_progress(): void
    {
        $user = $this->customer('9000003002');
        $this->ride($user, Ride::STATUS_IN_PROGRESS);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/account')
            ->assertStatus(409)
            ->assertJsonPath('errors.reason_code', 'active_rides');

        $this->assertFalse($user->fresh()->trashed());
    }

    public function test_deletion_is_refused_while_the_wallet_holds_money(): void
    {
        $user = $this->customer('9000003003');
        app(WalletService::class)->ensureWallet($user, 'customer')->forceFill(['balance' => '150.00'])->save();
        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/profile')
            ->assertStatus(409)
            ->assertJsonPath('errors.reason_code', 'wallet_balance');

        $this->assertFalse($user->fresh()->trashed());
    }

    public function test_vendor_and_driver_accounts_cannot_self_delete(): void
    {
        $vendorUser = $this->customer('9000003004', ['user_type' => 'vendor']);
        Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Open Kitchen',
            'vendor_type' => 'restaurant',
            'owner_name' => 'Owner',
            'email' => 'owner@example.com',
            'phone' => '9000003004',
        ]);
        Sanctum::actingAs($vendorUser);
        $this->deleteJson('/api/v1/profile')
            ->assertStatus(409)
            ->assertJsonPath('errors.reason_code', 'operational_account');
        $this->assertFalse($vendorUser->fresh()->trashed());

        // A driver profile blocks deletion even if user_type was left as customer.
        $driverUser = $this->customer('9000003005');
        Driver::factory()->create(['user_id' => $driverUser->id]);
        Sanctum::actingAs($driverUser);
        $this->deleteJson('/api/v1/profile')
            ->assertStatus(409)
            ->assertJsonPath('errors.reason_code', 'operational_account');
        $this->assertFalse($driverUser->fresh()->trashed());
    }

    public function test_finished_orders_and_rides_do_not_block_deletion(): void
    {
        $user = $this->customer('9000003006');
        $this->order($user, 'DELIVERED');
        $this->order($user, 'CANCELLED');
        $this->ride($user, Ride::STATUS_COMPLETED);
        app(WalletService::class)->ensureWallet($user, 'customer');
        Sanctum::actingAs($user);

        $this->deleteJson('/api/v1/profile')->assertOk();

        $this->assertTrue(User::withTrashed()->find($user->id)->trashed());
    }

    public function test_deletion_hard_deletes_addresses_and_the_avatar_file(): void
    {
        Storage::fake('public');
        $user = $this->customer('9000003007');
        Sanctum::actingAs($user);

        $path = $this->postJson('/api/v1/profile/avatar', [
            'avatar' => UploadedFile::fake()->image('me.png'),
        ])->assertOk()->json('data.avatar');
        $stored = $user->fresh()->getRawOriginal('avatar');
        Storage::disk('public')->assertExists($stored);

        $address = $this->address($user);
        $alreadyRemoved = $this->address($user);
        $alreadyRemoved->delete();

        $this->deleteJson('/api/v1/profile')->assertOk();

        $this->assertNotNull($path);
        $this->assertSame(0, DB::table('addresses')->where('user_id', $user->id)->count());
        $this->assertDatabaseMissing('addresses', ['id' => $address->id]);
        $this->assertDatabaseMissing('addresses', ['contact_phone' => '9000003007']);
        Storage::disk('public')->assertMissing($stored);
    }

    // ------------------------------------------------------------ helpers

    private function customer(string $phone, array $attributes = []): User
    {
        return User::create(array_merge([
            'name' => 'Test User',
            'phone' => $phone,
            'country_code' => '+91',
            'password' => Hash::make('secret123'),
            'user_type' => 'customer',
            'is_active' => true,
        ], $attributes));
    }

    private function registerPayload(string $phone, array $overrides = []): array
    {
        return array_merge([
            'name' => 'New Customer',
            'phone' => $phone,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
        ], $overrides);
    }

    private function register(string $phone)
    {
        $token = $this->postJson('/api/v1/auth/otp/send', ['phone' => $phone, 'purpose' => 'verify'])->json('data.token');
        $otp = end($this->sms)[1];

        return $this->postJson('/api/v1/auth/register', $this->registerPayload($phone, ['otp' => $otp, 'otp_token' => $token]));
    }

    private function order(User $user, string $status): Order
    {
        return Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'idempotency_key' => 'idem-'.uniqid('', true),
            'user_id' => $user->id,
            'order_type' => 'food',
            'status' => $status,
            'payment_status' => 'paid',
            'payment_method' => 'online',
            'subtotal' => 200,
            'delivery_fee' => 40,
            'total_amount' => 240,
        ]);
    }

    private function ride(User $user, string $status): Ride
    {
        $vehicleType = VehicleType::first() ?? VehicleType::factory()->create();

        return Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $user->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => $status,
            'pickup_latitude' => 12.97,
            'pickup_longitude' => 77.59,
            'destination_latitude' => 12.98,
            'destination_longitude' => 77.60,
            'estimated_fare' => 100,
        ]);
    }

    private function address(User $user): Address
    {
        return Address::create([
            'user_id' => $user->id,
            'label' => 'Home',
            'contact_name' => 'Test User',
            'contact_phone' => '9000003007',
            'address_line_1' => '12 MG Road',
            'city' => 'Bengaluru',
            'state' => 'KA',
            'postal_code' => '560001',
            'latitude' => 12.97,
            'longitude' => 77.59,
        ]);
    }
}
