<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Support\VendorContactPrivacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Customers never receive a restaurant / store / vendor phone number: the
 * customer API shows "+9180xxxxxx78" instead, so they cannot call the outlet.
 * Admin and vendor surfaces keep the full number.
 */
class VendorPhoneMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const RESTAURANT_PHONE = '8012345678';

    private const STORE_PHONE = '9123456770';

    private const VENDOR_PHONE = '9988776655';

    private const NEARBY = 'latitude=12.9800&longitude=77.6000';

    private Vendor $vendor;

    private Restaurant $restaurant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->sync([Role::updateOrCreate(['slug' => 'vendor'], ['name' => 'Vendor'])->id]);

        $this->vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Masked Kitchen',
            'owner_name' => 'Masked Owner',
            'phone' => self::VENDOR_PHONE,
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'zone_id' => Zone::create([
                'name' => 'Mask Zone',
                'code' => 'MASK-'.Str::upper(Str::random(6)),
                'type' => 'multi',
                'country' => 'IN',
                'food_enabled' => true,
                'grocery_enabled' => true,
                'ride_enabled' => true,
                'priority' => 10,
                'center_latitude' => 12.9800,
                'center_longitude' => 77.6000,
                'radius_km' => 20,
                'is_active' => true,
            ])->id,
        ]);

        $this->restaurant = Restaurant::create([
            'vendor_id' => $this->vendor->id,
            'name' => 'Masked Kitchen',
            'slug' => 'masked-kitchen-'.Str::lower(Str::random(5)),
            'address' => 'MG Road',
            'phone' => '+91'.self::RESTAURANT_PHONE,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'is_open' => true,
            'is_active' => true,
            'opens_at' => '00:00',
            'closes_at' => '23:59',
        ]);

        $this->store = Store::create([
            'vendor_id' => $this->vendor->id,
            'name' => 'Masked Mart',
            'slug' => 'masked-mart-'.Str::lower(Str::random(5)),
            'store_type' => 'supermarket',
            'address' => 'MG Road',
            'phone' => self::STORE_PHONE,
            'latitude' => 12.9716,
            'longitude' => 77.5946,
            'is_open' => true,
            'is_active' => true,
            'order_type' => 'both',
            'opens_at' => '00:00',
            'closes_at' => '23:59',
        ]);
    }

    /**
     * @return array<string, array{0: string|null, 1: string|null}>
     */
    public static function maskCases(): array
    {
        return [
            'national number' => ['8012345678', '+9180xxxxxx78'],
            'e164' => ['+918012345678', '+9180xxxxxx78'],
            'trunk zero and spaces' => ['080 1234 5678', '+9180xxxxxx78'],
            'country digits without plus' => ['918012345678', '+9180xxxxxx78'],
            'too short to keep digits' => ['1234', '+91xxxx'],
            'null' => [null, null],
            'empty' => ['', ''],
            'no digits' => ['n/a', null],
        ];
    }

    #[DataProvider('maskCases')]
    public function test_mask_keeps_country_code_and_two_digits_each_side(?string $phone, ?string $expected): void
    {
        $this->assertSame($expected, VendorContactPrivacy::mask($phone));
    }

    public function test_public_restaurant_detail_shows_only_the_masked_number(): void
    {
        $response = $this->getJson("/api/v1/food/restaurants/{$this->restaurant->id}")
            ->assertOk()
            ->assertJsonPath('data.phone', '+9180xxxxxx78');

        $this->assertNoFullNumber($response->getContent());
    }

    public function test_restaurant_listing_and_search_never_leak_the_number(): void
    {
        $listing = $this->getJson('/api/v1/food/restaurants?'.self::NEARBY)
            ->assertOk()
            ->assertJsonPath('data.data.0.phone', '+9180xxxxxx78');
        $this->assertNoFullNumber($listing->getContent());

        $search = $this->getJson('/api/v1/discovery/search?q=Masked&'.self::NEARBY)->assertOk();
        $this->assertStringContainsString('+9180xxxxxx78', (string) $search->getContent());
        $this->assertNoFullNumber($search->getContent());
    }

    public function test_store_listing_and_detail_show_only_the_masked_number(): void
    {
        $listing = $this->getJson('/api/v1/grocery/stores?'.self::NEARBY)
            ->assertOk()
            ->assertJsonPath('data.data.0.phone', '+9191xxxxxx70');
        $this->assertNoFullNumber($listing->getContent());

        $detail = $this->getJson("/api/v1/grocery/stores/{$this->store->id}?".self::NEARBY)
            ->assertOk()
            ->assertJsonPath('data.phone', '+9191xxxxxx70');
        $this->assertNoFullNumber($detail->getContent());
    }

    public function test_grocery_order_detail_masks_the_store_number(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $this->vendor->id,
            'store_id' => $this->store->id,
            'order_type' => 'grocery',
            'status' => 'PLACED',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);

        Sanctum::actingAs($customer);

        $response = $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.store.phone', '+9191xxxxxx70');

        $this->assertNoFullNumber($response->getContent());
    }

    public function test_customer_order_detail_and_list_mask_the_outlet_number(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $order = Order::create([
            'order_number' => 'ORD_'.Str::upper(Str::random(8)),
            'user_id' => $customer->id,
            'vendor_id' => $this->vendor->id,
            'restaurant_id' => $this->restaurant->id,
            'order_type' => 'food',
            'status' => 'PLACED',
            'payment_status' => 'pending',
            'payment_method' => 'cash_on_delivery',
            'subtotal' => 200,
            'delivery_fee' => 30,
            'total_amount' => 230,
        ]);

        Sanctum::actingAs($customer);

        $detail = $this->getJson("/api/v1/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.restaurant.phone', '+9180xxxxxx78');
        $this->assertNoFullNumber($detail->getContent());

        $this->assertNoFullNumber($this->getJson('/api/v1/orders')->assertOk()->getContent());
        $this->assertNoFullNumber($this->getJson("/api/v1/orders/{$order->id}/invoice")->assertOk()->getContent());
        $this->assertNoFullNumber($this->getJson("/api/v1/orders/{$order->id}/tracking")->getContent());
    }

    public function test_admin_vendor_detail_keeps_the_full_numbers(): void
    {
        $role = Role::updateOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true]);
        $admin = User::create([
            'name' => 'Phone Admin',
            'email' => 'phone-admin@example.com',
            'password' => Hash::make('secret'),
            'user_type' => 'super_admin',
            'is_active' => true,
        ]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/admin/vendors/{$this->vendor->id}")
            ->assertOk()
            ->assertJsonPath('data.phone', self::VENDOR_PHONE)
            ->assertJsonPath('data.restaurants.0.phone', '+91'.self::RESTAURANT_PHONE)
            ->assertJsonPath('data.stores.0.phone', self::STORE_PHONE);
    }

    public function test_vendor_panel_keeps_its_own_full_number(): void
    {
        Sanctum::actingAs($this->vendor->user);

        $this->getJson('/api/v1/vendor/me')
            ->assertOk()
            ->assertSee(self::VENDOR_PHONE);
    }

    public function test_application_code_still_reads_the_real_number(): void
    {
        $this->getJson("/api/v1/food/restaurants/{$this->restaurant->id}")->assertOk();

        $this->assertSame('+91'.self::RESTAURANT_PHONE, $this->restaurant->fresh()->phone);
    }

    private function assertNoFullNumber(string|false $content): void
    {
        $this->assertIsString($content);

        foreach ([self::RESTAURANT_PHONE, self::STORE_PHONE, self::VENDOR_PHONE] as $number) {
            $this->assertStringNotContainsString($number, $content);
        }
    }
}
