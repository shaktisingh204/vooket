<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OtpCode;
use App\Models\Payout;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\RideRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class KycPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const KYC_KEYS = [
        'aadhar_number',
        'pan_number',
        'gst_number',
        'license_number',
        'bank_account_name',
        'bank_account_number',
        'bank_ifsc',
        'bank_name',
        'documents',
        'kyc_data',
        'biometric_data',
    ];

    private const AADHAAR = '999988887777';

    private const ACCOUNT = '50100099998888';

    public function test_customer_ride_detail_returns_a_minimal_driver_and_the_trip_otp(): void
    {
        [$ride, $customer, $driver] = $this->makeRide(Ride::STATUS_DRIVER_ASSIGNED);

        Sanctum::actingAs($customer, ['*']);
        $response = $this->getJson("/api/v1/rides/{$ride->id}")->assertOk();

        $this->assertSame($ride->otp, $response->json('data.otp'));
        $this->assertSame($driver->id, $response->json('data.driver.id'));
        $this->assertSame($driver->user->name, $response->json('data.driver.name'));
        $this->assertSame($driver->user->phone, $response->json('data.driver.phone'));
        $this->assertSame('RJ14PD1234', $response->json('data.driver.vehicle_number'));
        $this->assertNotNull($response->json('data.driver.latitude'));
        $this->assertNoKyc($response->json('data.driver'));
        $this->assertNoKyc($response->json('data.driver.user'));
        $this->assertStringNotContainsString(self::AADHAAR, $response->getContent());
        $this->assertStringNotContainsString(self::ACCOUNT, $response->getContent());
    }

    public function test_customer_ride_history_hides_kyc_and_the_location_of_past_drivers(): void
    {
        [$ride, $customer] = $this->makeRide(Ride::STATUS_COMPLETED);

        Sanctum::actingAs($customer, ['*']);
        $response = $this->getJson('/api/v1/orders?module=rides')->assertOk();

        $driver = $response->json('data.data.0.driver');
        $this->assertSame($ride->driver_id, $driver['id']);
        $this->assertNoKyc($driver);
        $this->assertNull($driver['latitude']);
        $this->assertNull($driver['phone']);
        $this->assertStringNotContainsString(self::AADHAAR, $response->getContent());

        $this->getJson('/api/v1/rides')->assertOk()->assertJsonPath('data.data.0.otp', $ride->otp);
    }

    public function test_another_customer_cannot_read_the_ride(): void
    {
        [$ride] = $this->makeRide(Ride::STATUS_DRIVER_ASSIGNED);

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']), ['*']);
        $this->getJson("/api/v1/rides/{$ride->id}")->assertNotFound();
    }

    public function test_customer_order_detail_has_no_partner_or_vendor_kyc(): void
    {
        $vendor = $this->makeVendor();
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Privacy Kitchen',
            'slug' => 'privacy-kitchen-'.Str::lower(Str::random(5)),
            'is_open' => true,
        ]);
        $partner = $this->makePartner();
        $customer = User::factory()->create(['user_type' => 'customer']);
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'delivery_partner_id' => $partner->id,
            'order_type' => 'food',
            'status' => 'PARTNER_ASSIGNED',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);

        Sanctum::actingAs($customer, ['*']);
        $response = $this->getJson("/api/v1/orders/{$order->id}")->assertOk();

        $this->assertSame($partner->id, $response->json('data.delivery_partner.id'));
        $this->assertSame($partner->user->name, $response->json('data.delivery_partner.name'));
        $this->assertNoKyc($response->json('data.delivery_partner'));
        $this->assertArrayNotHasKey('user', $response->json('data.delivery_partner'));

        $responseVendor = $response->json('data.restaurant.vendor');
        $this->assertSame('Privacy Vendor', $responseVendor['business_name']);
        $this->assertNoKyc($responseVendor);
        $this->assertArrayNotHasKey('email', $responseVendor);
        $this->assertArrayNotHasKey('commission_rate', $responseVendor);

        foreach ([self::AADHAAR, self::ACCOUNT, 'ABCDE1234F'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }

        $listing = $this->getJson('/api/v1/orders')->assertOk();
        $this->assertNoKyc($listing->json('data.data.0.restaurant.vendor'));
        $this->assertStringNotContainsString('ABCDE1234F', $listing->getContent());
    }

    public function test_driver_never_receives_the_ride_otp_before_or_after_accepting(): void
    {
        [$ride, , $driver] = $this->makeRide(Ride::STATUS_REQUESTING, assigned: false);
        $offer = RideRequest::create([
            'ride_id' => $ride->id,
            'driver_id' => $driver->id,
            'status' => RideRequest::STATUS_PENDING,
            'distance_km' => 1.2,
            'sent_at' => now(),
            'expires_at' => now()->addMinute(),
        ]);

        Sanctum::actingAs($driver->user, ['*']);

        $offers = $this->getJson('/api/v1/driver/incoming-requests')->assertOk();
        $this->assertSame($ride->id, $offers->json('data.0.ride.id'));
        $this->assertArrayNotHasKey('otp', $offers->json('data.0.ride'));
        $this->assertStringNotContainsString('"otp":', $offers->getContent());

        $accepted = $this->postJson("/api/v1/driver/requests/{$offer->id}/accept")->assertOk();
        $this->assertArrayNotHasKey('otp', $accepted->json('data'));

        $active = $this->getJson('/api/v1/driver/trips/active')->assertOk();
        $this->assertSame($ride->id, $active->json('data.id'));
        $this->assertArrayNotHasKey('otp', $active->json('data'));

        // The driver still starts the trip by submitting the code the customer reads out.
        $ride->update(['status' => Ride::STATUS_DRIVER_ARRIVED]);
        $this->postJson("/api/v1/driver/rides/{$ride->id}/verify-customer-otp", ['otp' => $ride->otp === '000000' ? '111111' : '000000'])
            ->assertStatus(400);
        $verified = $this->postJson("/api/v1/driver/rides/{$ride->id}/verify-customer-otp", ['otp' => $ride->otp])->assertOk();
        $this->assertArrayNotHasKey('otp', $verified->json('data'));
    }

    public function test_driver_cannot_brute_force_the_ride_otp(): void
    {
        [$ride, , $driver] = $this->makeRide(Ride::STATUS_DRIVER_ARRIVED);
        $originalOtp = $ride->otp;
        $wrongOtp = $originalOtp === '000000' ? '111111' : '000000';
        $url = "/api/v1/driver/rides/{$ride->id}/verify-customer-otp";

        Sanctum::actingAs($driver->user, ['*']);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            $this->postJson($url, ['otp' => $wrongOtp])->assertStatus(400);
        }

        // The fifth wrong guess on this ride rotates the code the customer sees.
        $this->postJson($url, ['otp' => $wrongOtp])->assertStatus(429);
        $rotatedOtp = $ride->fresh()->otp;
        $this->assertNotSame($originalOtp, $rotatedOtp);
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $rotatedOtp);

        // The (N+1)th attempt is throttled even with the correct code.
        $this->postJson($url, ['otp' => $rotatedOtp])->assertStatus(429);
        $this->assertFalse((bool) $ride->fresh()->otp_verified);
        $this->assertSame(Ride::STATUS_DRIVER_ARRIVED, $ride->fresh()->status);

        // Once the window passes, the old code is worthless and only the new one works.
        $this->travel(11)->minutes();
        $this->postJson($url, ['otp' => $originalOtp])->assertStatus(400);
        $this->postJson($url, ['otp' => $rotatedOtp])->assertOk();
        $this->assertTrue((bool) $ride->fresh()->otp_verified);
    }

    public function test_customer_order_detail_withholds_partner_phone_after_delivery(): void
    {
        $vendor = $this->makeVendor();
        $restaurant = Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Closed Kitchen',
            'slug' => 'closed-kitchen-'.Str::lower(Str::random(5)),
            'is_open' => true,
        ]);
        $partner = $this->makePartner();
        $customer = User::factory()->create(['user_type' => 'customer']);
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'restaurant_id' => $restaurant->id,
            'delivery_partner_id' => $partner->id,
            'order_type' => 'food',
            'status' => 'OUT_FOR_DELIVERY',
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);

        Sanctum::actingAs($customer, ['*']);
        $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.delivery_partner.phone', '9876505678');

        $order->update(['status' => 'DELIVERED']);

        $response = $this->getJson("/api/v1/orders/{$order->id}")->assertOk();
        $this->assertSame($partner->id, $response->json('data.delivery_partner.id'));
        $this->assertNull($response->json('data.delivery_partner.phone'));
        $this->assertStringNotContainsString('9876505678', $response->getContent());
    }

    public function test_partner_order_payloads_never_carry_the_delivery_otp(): void
    {
        $partner = $this->makePartner();
        $vendor = $this->makeVendor();
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => User::factory()->create(['user_type' => 'customer', 'phone' => '9811122233'])->id,
            'vendor_id' => $vendor->id,
            'delivery_partner_id' => $partner->id,
            'partner_assigned_at' => now(),
            'order_type' => 'food',
            'status' => 'PARTNER_ASSIGNED',
            'ready_at' => now(),
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);

        Sanctum::actingAs($partner->user, ['*']);
        $responses = [];
        foreach (['picked_up', 'out_for_delivery', 'arrived'] as $status) {
            $responses[] = $this->postJson("/api/v1/delivery-partner/orders/{$order->id}/status", ['status' => $status])->assertOk();
        }
        $responses[] = $this->getJson('/api/v1/delivery-partner/active-job')->assertOk();

        $code = DB::table('otp_codes')->where('order_id', $order->id)->latest('id')->first();
        $this->assertNotNull($code);
        $plain = OtpCode::find($code->id)->otp;

        foreach ($responses as $response) {
            $this->assertStringNotContainsString('"otp":', $response->getContent());
            $this->assertStringNotContainsString((string) $plain, $response->getContent());
        }
    }

    public function test_owner_and_admin_still_see_their_kyc_details(): void
    {
        $partner = $this->makePartner();

        Sanctum::actingAs($partner->user, ['*']);
        $this->getJson('/api/v1/delivery-partner/profile')
            ->assertOk()
            ->assertJsonPath('data.aadhar_number', self::AADHAAR)
            ->assertJsonPath('data.bank_account_number', self::ACCOUNT);

        $vendor = $this->makeVendor();
        Sanctum::actingAs($vendor->user, ['*']);
        $this->getJson('/api/v1/vendor/me')
            ->assertOk()
            ->assertJsonPath('data.vendor.pan_number', 'ABCDE1234F')
            ->assertJsonPath('data.vendor.bank_account_number', self::ACCOUNT);

        $admin = $this->makeAdmin();
        Sanctum::actingAs($admin, ['*']);
        $this->getJson("/api/v1/admin/vendors/{$vendor->id}")
            ->assertOk()
            ->assertJsonPath('data.pan_number', 'ABCDE1234F')
            ->assertJsonPath('data.bank_ifsc', 'HDFC0001234');

        $list = $this->getJson('/api/v1/admin/delivery-partners')->assertOk();
        $this->assertSame('DL-PRIV-1', $list->json('data.data.0.license_number'));
        $this->assertArrayNotHasKey('bank_account_number', $list->json('data.data.0'));
    }

    public function test_kyc_and_bank_fields_are_encrypted_at_rest(): void
    {
        $partner = $this->makePartner();
        $vendor = $this->makeVendor();

        $partnerRow = DB::table('delivery_partners')->where('id', $partner->id)->first();
        $vendorRow = DB::table('vendors')->where('id', $vendor->id)->first();

        $this->assertNotSame(self::AADHAAR, $partnerRow->aadhar_number);
        $this->assertSame(self::AADHAAR, Crypt::decryptString($partnerRow->aadhar_number));
        $this->assertSame(self::ACCOUNT, Crypt::decryptString($partnerRow->bank_account_number));
        $this->assertSame('ABCDE1234F', Crypt::decryptString($vendorRow->pan_number));
        $this->assertSame(self::AADHAAR, $partner->fresh()->aadhar_number);

        $payout = Payout::create([
            'payout_number' => 'PO_'.Str::upper(Str::random(8)),
            'party_type' => 'vendor',
            'vendor_id' => $vendor->id,
            'amount' => 100,
            'bank_account_number' => self::ACCOUNT,
            'bank_ifsc' => 'HDFC0001234',
            'status' => 'pending',
        ]);
        $this->assertSame(self::ACCOUNT, Crypt::decryptString(DB::table('payouts')->where('id', $payout->id)->value('bank_account_number')));
        $this->assertSame(self::ACCOUNT, $payout->fresh()->bank_account_number);
    }

    public function test_encryption_migration_encrypts_plaintext_rows_once_and_skips_encrypted_ones(): void
    {
        $partner = $this->makePartner();
        $encryptedBefore = DB::table('delivery_partners')->where('id', $partner->id)->value('bank_ifsc');

        // A legacy row written before encryption.
        DB::table('delivery_partners')->where('id', $partner->id)->update(['aadhar_number' => '123412341234']);

        $migration = require database_path('migrations/2026_11_18_061136_encrypt_kyc_and_bank_columns.php');
        $migration->up();

        $row = DB::table('delivery_partners')->where('id', $partner->id)->first();
        $this->assertSame('123412341234', Crypt::decryptString($row->aadhar_number));
        $this->assertSame($encryptedBefore, $row->bank_ifsc, 'Already-encrypted values must be left untouched');

        $migration->up();
        $this->assertSame($row->aadhar_number, DB::table('delivery_partners')->where('id', $partner->id)->value('aadhar_number'));
        $this->assertSame('123412341234', $partner->fresh()->aadhar_number);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function assertNoKyc(?array $payload): void
    {
        $this->assertNotNull($payload);

        foreach (self::KYC_KEYS as $key) {
            $this->assertArrayNotHasKey($key, $payload, "Customer payload leaked {$key}");
        }
    }

    /**
     * @return array{0: Ride, 1: User, 2: Driver}
     */
    private function makeRide(string $status, bool $assigned = true): array
    {
        $vehicleType = VehicleType::factory()->create();
        $driverUser = User::factory()->create(['user_type' => 'driver', 'phone' => '9876501234']);
        $driverUser->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));

        $driver = Driver::create([
            'user_id' => $driverUser->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => 'approved',
            'vehicle_number' => 'RJ14PD1234',
            'vehicle_model' => 'Maruti Alto',
            'vehicle_color' => 'White',
            'license_number' => 'RJ14201801234',
            'aadhar_number' => self::AADHAAR,
            'pan_number' => 'ABCDE1234F',
            'bank_account_name' => 'Driver Name',
            'bank_account_number' => self::ACCOUNT,
            'bank_ifsc' => 'HDFC0001234',
            'documents' => [['type' => 'aadhar', 'file_path' => 'driver-documents/a.pdf']],
            'kyc_data' => ['verified' => true],
            'is_online' => true,
            'is_busy' => false,
            'is_verified' => true,
            'latitude' => 26.9124,
            'longitude' => 75.7873,
            'last_location_at' => now(),
            'rating' => 4.5,
        ]);

        $customer = User::factory()->create(['user_type' => 'customer']);

        $ride = Ride::create([
            'ride_number' => 'RIDE_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'driver_id' => $assigned ? $driver->id : null,
            'vehicle_type_id' => $vehicleType->id,
            'status' => $status,
            'pickup_address' => 'Jaipur Gate',
            'pickup_latitude' => 26.9124,
            'pickup_longitude' => 75.7873,
            'destination_address' => 'C-Scheme',
            'destination_latitude' => 26.949,
            'destination_longitude' => 75.8017,
            'estimated_fare' => 150,
            'payment_method' => 'cash',
            'payment_status' => Ride::PAYMENT_STATUS_PENDING,
            'otp' => '482913',
        ]);

        return [$ride, $customer, $driver];
    }

    private function makePartner(): DeliveryPartner
    {
        $user = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true, 'phone' => '9876505678']);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));

        return DeliveryPartner::create([
            'user_id' => $user->id,
            'status' => 'approved',
            'service_type' => 'food',
            'vehicle_type' => 'bike',
            'vehicle_number' => 'KA01AB1234',
            'license_number' => 'DL-PRIV-1',
            'aadhar_number' => self::AADHAAR,
            'bank_account_name' => 'Partner Name',
            'bank_account_number' => self::ACCOUNT,
            'bank_ifsc' => 'HDFC0001234',
            'documents' => [['type' => 'aadhar', 'file_path' => 'delivery-partner-documents/a.pdf']],
            'is_online' => true,
            'is_busy' => true,
            'latitude' => 12.9717,
            'longitude' => 77.5947,
            'last_location_at' => now(),
        ]);
    }

    private function makeVendor(): Vendor
    {
        $user = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $user->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => 'Privacy Vendor',
            'owner_name' => 'Privacy Owner',
            'email' => 'owner-'.Str::lower(Str::random(6)).'@example.com',
            'phone' => '9898989111',
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'gst_number' => '29ABCDE1234F1Z5',
            'pan_number' => 'ABCDE1234F',
            'bank_account_name' => 'Privacy Vendor',
            'bank_account_number' => self::ACCOUNT,
            'bank_ifsc' => 'HDFC0001234',
            'commission_rate' => 18,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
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
