<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\Ride;
use App\Models\Role;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\Vendor;
use App\Models\Zone;
use App\Models\ZoneServiceClosure;
use App\Services\Dispatch\DeliveryPartnerEligibilityService;
use App\Services\Maps\ZoneService;
use App\Services\Pricing\ZoneDeliveryConfigService;
use App\Services\Ride\DriverEligibilityService;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Temporary zone service pauses (riot, festival, weather...): admin pause /
 * reopen / log, editable preset reasons, and backend enforcement on
 * serviceability, listings, cart, order placement, ride requests, dispatch
 * and the vendor banner.
 */
class ZoneServiceClosureTest extends TestCase
{
    use RefreshDatabase;

    private const LAT = 12.9716;

    private const LNG = 77.5946;

    private const CUSTOMER_LAT = 12.9800;

    private const CUSTOMER_LNG = 77.6000;

    private Zone $zone;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(ConfigurationSeeder::class);

        $this->zone = Zone::create([
            'name' => 'Central',
            'code' => 'CEN-'.Str::upper(Str::random(5)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => true,
            'priority' => 10,
            'center_latitude' => self::LAT,
            'center_longitude' => self::LNG,
            'radius_km' => 3,
            'polygon' => [
                ['lat' => self::LAT - 0.03, 'lng' => self::LNG - 0.03],
                ['lat' => self::LAT - 0.03, 'lng' => self::LNG + 0.03],
                ['lat' => self::LAT + 0.03, 'lng' => self::LNG + 0.03],
                ['lat' => self::LAT + 0.03, 'lng' => self::LNG - 0.03],
            ],
            'is_active' => true,
        ]);

        app(ZoneDeliveryConfigService::class)->upsert($this->zone, 'food', 'standard', [
            'delivery_fee_per_km' => 10,
            'delivery_fee_paid_by_admin_per_km' => 2,
            'free_delivery_above' => null,
            'free_delivery_km' => 0,
            'delivery_gst_percent' => 0,
            'partner_free_distance_earning' => 10,
            'packaging_charge' => 0,
            'handling_fee' => 0,
        ]);
    }

    public function test_admin_pauses_a_service_with_a_preset_reason_and_the_pause_is_logged(): void
    {
        $admin = $this->actingAsAdmin();

        $response = $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures", [
            'service' => 'food',
            'reason_code' => 'festival',
            'message' => 'Diwali night',
            'reopens_at' => now()->addHours(6)->toIso8601String(),
        ])->assertCreated();

        $response->assertJsonPath('data.service', 'food')
            ->assertJsonPath('data.reason_label', 'Festival')
            ->assertJsonPath('data.reason', 'Festival')
            ->assertJsonPath('data.message', 'Diwali night')
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.until_further_notice', false)
            ->assertJsonPath('data.closed_by', $admin->id);

        $this->assertStringStartsWith('Temporarily unavailable in your area: Festival. Expected back ', $response->json('data.customer_message'));

        $this->assertDatabaseHas('zone_service_closures', [
            'zone_id' => $this->zone->id,
            'service' => 'food',
            'reason_code' => 'festival',
            'closed_by' => $admin->id,
            'reopened_at' => null,
        ]);
        $this->assertTrue(AuditLog::query()->where('action', 'zone_closure.created')->where('user_id', $admin->id)->exists());

        $this->getJson('/api/v1/admin/zones?per_page=50')
            ->assertOk()
            ->assertJsonPath('data.data.0.active_closures.0.service', 'food')
            ->assertJsonPath('data.data.0.active_closures.0.closed_by_name', $admin->name);
    }

    public function test_pause_requests_are_validated(): void
    {
        $this->actingAsAdmin();
        $url = "/api/v1/admin/zones/{$this->zone->id}/closures";

        $this->postJson($url, ['service' => 'food', 'reason_code' => 'other', 'until_further_notice' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('message', 'errors');

        $this->postJson($url, ['service' => 'food', 'reason_code' => 'riot'])
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('reopens_at', 'errors');

        $this->postJson($url, ['service' => 'food', 'reason_code' => 'riot', 'reopens_at' => now()->subHour()->toIso8601String()])
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('reopens_at', 'errors');

        $this->postJson($url, ['service' => 'food', 'reason_code' => 'not-a-reason', 'until_further_notice' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('reason_code', 'errors');

        $this->postJson($url, ['service' => 'all', 'reason_code' => 'riot', 'until_further_notice' => true])->assertCreated();

        // Already covered by the "all" pause.
        $this->postJson($url, ['service' => 'ride', 'reason_code' => 'weather', 'until_further_notice' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrorFor('service', 'errors');
    }

    public function test_only_admins_can_pause_a_zone(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        Sanctum::actingAs($customer);

        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures", [
            'service' => 'food',
            'reason_code' => 'riot',
            'until_further_notice' => true,
        ])->assertForbidden();

        $this->assertDatabaseCount('zone_service_closures', 0);
    }

    public function test_admin_can_customise_the_preset_reasons(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/v1/admin/zones/closure-reasons')
            ->assertOk()
            ->assertJsonPath('data.reasons.0.label', 'Riot / law & order')
            ->assertJsonPath('data.reasons.4.code', 'other');

        $this->putJson('/api/v1/admin/zones/closure-reasons', [
            'reasons' => [['label' => 'Curfew'], ['label' => 'Election day']],
        ])->assertOk();

        $this->getJson('/api/v1/admin/zones/closure-reasons')
            ->assertOk()
            ->assertJsonPath('data.reasons', [
                ['code' => 'curfew', 'label' => 'Curfew'],
                ['code' => 'election_day', 'label' => 'Election day'],
                ['code' => 'other', 'label' => 'Other'],
            ]);

        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures", [
            'service' => 'grocery',
            'reason_code' => 'curfew',
            'until_further_notice' => true,
        ])->assertCreated()->assertJsonPath('data.reason', 'Curfew');

        $this->assertSame('json', AppSetting::query()->where('key', 'zone_closure_reasons')->value('type'));
    }

    public function test_serviceability_reports_the_pause_only_for_the_paused_service(): void
    {
        $this->pause('food', untilFurtherNotice: true, reason: 'riot');

        $this->getJson('/api/v1/serviceability?'.http_build_query([
            'latitude' => self::CUSTOMER_LAT,
            'longitude' => self::CUSTOMER_LNG,
            'service' => 'food',
        ]))
            ->assertOk()
            ->assertJsonPath('data.serviceable', false)
            ->assertJsonPath('data.reason', ZoneService::REASON_TEMPORARILY_CLOSED)
            ->assertJsonPath('data.zone.id', $this->zone->id)
            ->assertJsonPath('data.closure.customer_message', 'Temporarily unavailable in your area: Riot / law & order. Expected back: until further notice.');

        $this->getJson('/api/v1/serviceability?'.http_build_query([
            'latitude' => self::CUSTOMER_LAT,
            'longitude' => self::CUSTOMER_LNG,
            'service' => 'grocery',
        ]))
            ->assertOk()
            ->assertJsonPath('data.serviceable', true);
    }

    public function test_food_listing_shows_the_closed_state_instead_of_restaurants(): void
    {
        [$vendor] = $this->foodVendor();
        Restaurant::create([
            'vendor_id' => $vendor->id,
            'name' => 'Open Kitchen',
            'slug' => 'open-kitchen-'.Str::lower(Str::random(5)),
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'is_open' => true,
        ]);

        $query = http_build_query(['latitude' => self::CUSTOMER_LAT, 'longitude' => self::CUSTOMER_LNG]);

        $this->assertNotEmpty($this->getJson('/api/v1/food/restaurants?'.$query)->assertOk()->json('data.data'));

        $this->pause('food', reason: 'weather');

        $response = $this->getJson('/api/v1/food/restaurants?'.$query)->assertOk();

        $this->assertSame([], $response->json('data.data'));
        $response->assertJsonPath('meta.serviceability.is_serviceable', false)
            ->assertJsonPath('meta.serviceability.reason', ZoneService::REASON_TEMPORARILY_CLOSED)
            ->assertJsonPath('meta.serviceability.zone_id', $this->zone->id)
            ->assertJsonPath('meta.serviceability.closure.reason', 'Weather / natural calamity');
    }

    public function test_cart_and_order_placement_are_refused_while_food_is_paused(): void
    {
        [$vendor, $product] = $this->foodVendor();
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $address = $this->address($customer);
        $this->foodCart($customer, $vendor, $product);

        $this->pause('food', reason: 'riot');
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/cart/items', [
            'product_id' => $product->id,
            'quantity' => 1,
            'cart_type' => 'food',
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SERVICE_TEMPORARILY_CLOSED')
            ->assertJsonPath('closure.service', 'food');

        $this->getJson('/api/v1/cart?type=food')
            ->assertOk()
            ->assertJsonPath('data.cart.pricing_quote.service_closure.reason', 'Riot / law & order');

        $response = $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SERVICE_TEMPORARILY_CLOSED');

        $this->assertStringStartsWith('Temporarily unavailable in your area: Riot / law & order. Expected back ', $response->json('message'));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_reopening_early_restores_ordering_and_records_who_reopened(): void
    {
        $closure = $this->pause('food', untilFurtherNotice: true);
        $admin = $this->actingAsAdmin();

        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures/{$closure->id}/reopen")
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.reopen_type', 'manual')
            ->assertJsonPath('data.reopened_by', $admin->id);

        $this->postJson("/api/v1/admin/zones/{$this->zone->id}/closures/{$closure->id}/reopen")->assertStatus(422);

        $this->getJson("/api/v1/admin/zones/{$this->zone->id}/closures")
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $closure->id)
            ->assertJsonPath('data.data.0.reopened_by_name', $admin->name);

        [$vendor, $product] = $this->foodVendor();
        $customer = User::factory()->create(['user_type' => 'customer', 'is_active' => true]);
        $address = $this->address($customer);
        $this->foodCart($customer, $vendor, $product);
        Sanctum::actingAs($customer);

        $this->postJson('/api/v1/orders', [
            'order_type' => 'food',
            'payment_method' => 'cash_on_delivery',
            'address_id' => $address->id,
        ])->assertCreated();
    }

    public function test_a_pause_ends_at_its_reopen_time_and_the_scheduler_logs_it(): void
    {
        $closure = $this->pause('grocery', reopensInHours: 2);

        $this->assertFalse($this->serviceable('grocery'));

        $this->travel(3)->hours();

        // Already open again before the scheduler runs.
        $this->assertTrue($this->serviceable('grocery'));

        $this->artisan('zones:reopen-due-closures')->assertSuccessful();

        $closure->refresh();
        $this->assertSame(ZoneServiceClosure::REOPEN_SCHEDULED, $closure->reopen_type);
        $this->assertNull($closure->reopened_by);
        $this->assertTrue($closure->reopened_at->equalTo($closure->reopens_at));
    }

    public function test_ride_estimate_and_booking_are_refused_while_ride_is_paused(): void
    {
        $this->pause('all', untilFurtherNotice: true, reason: 'riot');
        $vehicleType = VehicleType::factory()->create(['is_active' => true]);
        $trip = [
            'pickup_latitude' => self::CUSTOMER_LAT,
            'pickup_longitude' => self::CUSTOMER_LNG,
            'destination_latitude' => self::LAT,
            'destination_longitude' => self::LNG,
        ];

        $this->postJson('/api/v1/rides/estimate', $trip)
            ->assertStatus(422)
            ->assertJsonPath('code', 'SERVICE_TEMPORARILY_CLOSED');

        Sanctum::actingAs(User::factory()->create(['user_type' => 'customer']));

        $this->postJson('/api/v1/rides', $trip + ['vehicle_type_id' => $vehicleType->id, 'payment_method' => 'cash'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'SERVICE_TEMPORARILY_CLOSED')
            ->assertJsonPath('closure.service', 'all');

        $this->assertSame(0, Ride::query()->count());
    }

    public function test_no_new_dispatch_to_partners_or_drivers_in_a_paused_zone(): void
    {
        $partner = DeliveryPartner::create([
            'user_id' => User::factory()->create(['user_type' => 'delivery_partner'])->id,
            'status' => 'approved',
            'service_type' => 'food',
            'is_online' => true,
            'is_busy' => false,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'last_location_at' => now(),
            'current_zone_id' => $this->zone->id,
        ]);
        $order = new Order(['order_type' => 'food', 'pickup_zone_id' => $this->zone->id]);

        $vehicleType = VehicleType::factory()->create(['is_active' => true]);
        $driver = Driver::create([
            'user_id' => User::factory()->create(['user_type' => 'driver'])->id,
            'vehicle_type_id' => $vehicleType->id,
            'status' => 'approved',
            'vehicle_number' => 'KA01AB1234',
            'license_number' => 'KA0120180001',
            'is_online' => true,
            'is_busy' => false,
            'is_verified' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'last_location_at' => now(),
            'current_zone_id' => $this->zone->id,
        ]);
        $ride = new Ride(['vehicle_type_id' => $vehicleType->id, 'pickup_zone_id' => $this->zone->id]);

        $partners = app(DeliveryPartnerEligibilityService::class);
        $drivers = app(DriverEligibilityService::class);

        $this->assertTrue($partners->isEligible($partner, $order));
        $this->assertTrue($drivers->isEligible($driver, $ride));

        $this->pause('food');

        $this->assertFalse($partners->isEligible($partner, $order));
        $this->assertCount(0, $partners->eligibleCandidates($order));
        // Ride is still open in this zone.
        $this->assertTrue($drivers->isEligible($driver, $ride));

        $this->pause('ride');

        $this->assertFalse($drivers->isEligible($driver, $ride));
        $this->assertCount(0, $drivers->eligibleCandidates($ride));
    }

    public function test_vendor_in_a_paused_zone_sees_the_closure_banner_text(): void
    {
        [$vendor] = $this->foodVendor();
        Sanctum::actingAs($vendor->user);

        $this->getJson('/api/v1/vendor/zone-closure')->assertOk()->assertJsonPath('data.closure', null);

        $this->pause('grocery', untilFurtherNotice: true);
        $this->getJson('/api/v1/vendor/zone-closure')->assertOk()->assertJsonPath('data.closure', null);

        $this->pause('food', untilFurtherNotice: true, reason: 'maintenance');

        $this->getJson('/api/v1/vendor/zone-closure')
            ->assertOk()
            ->assertJsonPath('data.closure.vendor_message', 'Temporarily closed by Vooket: Maintenance. Reopens: until further notice.');
    }

    public function test_partner_and_driver_see_the_pause_in_their_zone(): void
    {
        $partnerUser = User::factory()->create(['user_type' => 'delivery_partner', 'is_active' => true]);
        $partnerUser->roles()->attach(Role::firstOrCreate(['slug' => 'delivery_partner'], ['name' => 'Delivery Partner']));
        DeliveryPartner::create([
            'user_id' => $partnerUser->id,
            'status' => 'approved',
            'service_type' => 'food',
            'service_types' => ['food', 'grocery'],
            'current_zone_id' => $this->zone->id,
        ]);

        $driverUser = User::factory()->create(['user_type' => 'driver', 'is_active' => true]);
        $driverUser->roles()->attach(Role::firstOrCreate(['slug' => 'driver'], ['name' => 'Driver']));
        Driver::create([
            'user_id' => $driverUser->id,
            'vehicle_type_id' => VehicleType::factory()->create(['is_active' => true])->id,
            'status' => 'approved',
            'vehicle_number' => 'KA01AB9999',
            'license_number' => 'KA0120180009',
            'current_zone_id' => $this->zone->id,
        ]);

        Sanctum::actingAs($partnerUser);
        $this->getJson('/api/v1/delivery-partner/zone-closure')
            ->assertOk()
            ->assertJsonPath('data.closure', null)
            ->assertJsonPath('data.closures', []);

        $this->pause('ride', untilFurtherNotice: true);
        $this->getJson('/api/v1/delivery-partner/zone-closure')->assertOk()->assertJsonPath('data.closure', null);

        // A grocery pause reaches a partner who also delivers grocery.
        $this->pause('grocery', untilFurtherNotice: true, reason: 'maintenance');
        $this->getJson('/api/v1/delivery-partner/zone-closure')
            ->assertOk()
            ->assertJsonPath('data.paused_services', ['grocery'])
            ->assertJsonPath('data.closure.partner_message', 'Grocery deliveries paused in your zone by Vooket: Maintenance. You will not get new jobs here until further notice.')
            ->assertJsonMissingPath('data.closure.closed_by');

        // Drivers only care about Ride.
        Sanctum::actingAs($driverUser);
        $this->getJson('/api/v1/driver/zone-closure')
            ->assertOk()
            ->assertJsonPath('data.closure.service', 'ride')
            ->assertJsonPath('data.closure.until_further_notice', true);

        // Each role only reaches its own endpoint.
        $this->getJson('/api/v1/delivery-partner/zone-closure')->assertForbidden();
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private function actingAsAdmin(): User
    {
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin']);
        $admin = User::factory()->create(['user_type' => 'super_admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);
        Sanctum::actingAs($admin);

        return $admin;
    }

    private function pause(string $service, bool $untilFurtherNotice = false, string $reason = 'festival', int $reopensInHours = 4): ZoneServiceClosure
    {
        $labels = collect(config('zone_closures.default_reasons'))->pluck('label', 'code');

        return ZoneServiceClosure::factory()->for($this->zone)->service($service)->create([
            'reason_code' => $reason,
            'reason_label' => $labels[$reason],
            'reopens_at' => $untilFurtherNotice ? null : now()->addHours($reopensInHours),
        ]);
    }

    private function serviceable(string $service): bool
    {
        return (bool) $this->getJson('/api/v1/serviceability?'.http_build_query([
            'latitude' => self::CUSTOMER_LAT,
            'longitude' => self::CUSTOMER_LNG,
            'service' => $service,
        ]))->assertOk()->json('data.serviceable');
    }

    /**
     * @return array{0: Vendor, 1: Product}
     */
    private function foodVendor(): array
    {
        $vendorUser = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $vendorUser->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor']));

        $vendor = Vendor::create([
            'user_id' => $vendorUser->id,
            'business_name' => 'Kitchen '.Str::random(5),
            'owner_name' => 'Owner',
            'phone' => '9'.random_int(100000000, 999999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => self::LAT,
            'longitude' => self::LNG,
            'zone_id' => $this->zone->id,
        ]);

        $product = Product::create([
            'vendor_id' => $vendor->id,
            'name' => 'Burger '.Str::random(6),
            'slug' => 'burger-'.Str::lower(Str::random(8)),
            'sku' => 'SKU_'.Str::upper(Str::random(8)),
            'price' => 100,
            'type' => 'food',
            'tax_rate' => 0,
            'is_active' => true,
            'is_available' => true,
        ]);

        return [$vendor, $product];
    }

    private function address(User $user): Address
    {
        return Address::create([
            'user_id' => $user->id,
            'label' => 'Home',
            'contact_name' => 'Customer',
            'contact_phone' => '9'.random_int(100000000, 999999999),
            'address_line_1' => '12, Main Road',
            'city' => 'Bengaluru',
            'state' => 'Karnataka',
            'postal_code' => '560001',
            'country' => 'IN',
            'latitude' => self::CUSTOMER_LAT,
            'longitude' => self::CUSTOMER_LNG,
            'type' => 'home',
            'is_default' => true,
        ]);
    }

    private function foodCart(User $user, Vendor $vendor, Product $product): Cart
    {
        $cart = Cart::create([
            'user_id' => $user->id,
            'cart_type' => 'food',
            'vendor_id' => $vendor->id,
            'subtotal' => 0,
            'discount' => 0,
            'tax' => 0,
            'delivery_fee' => 0,
            'total' => 0,
            'items_count' => 0,
        ]);

        CartItem::create([
            'cart_id' => $cart->id,
            'product_id' => $product->id,
            'unit_price' => $product->price,
            'quantity' => 4,
            'line_total' => 400,
        ]);

        return $cart;
    }
}
