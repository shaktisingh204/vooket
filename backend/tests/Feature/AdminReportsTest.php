<?php

namespace Tests\Feature;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminReportsTest extends TestCase
{
    use RefreshDatabase;

    private Zone $centralZone;

    private Zone $northZone;

    private Vendor $restaurant;

    private Vendor $groceryStore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-10 12:00:00');
        $this->seedActivity();
    }

    public function test_summary_totals_and_breakdowns_reconcile_across_services_vendors_zones_and_days(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $response = $this->getJson('/api/v1/admin/reports?from=2026-11-01&to=2026-11-10')->assertOk();

        $this->assertEquals([
            'orders' => 5,
            'completed' => 3,
            'cancelled' => 2,
            'gmv' => 1050,
            'commission' => 130,
            'refunds' => 100,
            'delivery_fees' => 60,
            'ride_fares' => 250,
            'partner_earnings' => 35,
            'driver_earnings' => 200,
        ], $response->json('data.totals'));

        $byService = collect($response->json('data.by_service'))->keyBy('service');
        $this->assertSame(['food', 'grocery', 'ride'], $byService->keys()->all());
        $this->assertEquals(['orders' => 2, 'gmv' => 500, 'commission' => 50, 'delivery_fees' => 40, 'partner_earnings' => 35, 'refunds' => 0], collect($byService['food'])->only(['orders', 'gmv', 'commission', 'delivery_fees', 'partner_earnings', 'refunds'])->all());
        $this->assertEquals(['orders' => 1, 'gmv' => 300, 'commission' => 30, 'refunds' => 100], collect($byService['grocery'])->only(['orders', 'gmv', 'commission', 'refunds'])->all());
        $this->assertEquals(['orders' => 2, 'completed' => 1, 'cancelled' => 1, 'gmv' => 250, 'ride_fares' => 250, 'commission' => 50, 'driver_earnings' => 200], collect($byService['ride'])->only(['orders', 'completed', 'cancelled', 'gmv', 'ride_fares', 'commission', 'driver_earnings'])->all());

        $byVendor = $response->json('data.by_vendor');
        $this->assertSame([$this->restaurant->id, $this->groceryStore->id], array_column($byVendor, 'vendor_id'));
        $this->assertEquals([500, 300], array_column($byVendor, 'gmv'));
        $this->assertSame('restaurant', $byVendor[0]['vendor_type']);
        $response->assertJsonPath('data.vendor_count', 2);

        $byZone = collect($response->json('data.by_zone'))->keyBy('zone_id');
        $this->assertEquals(750, $byZone[$this->centralZone->id]['gmv'], 'Vendor-zone fallback order plus the zone ride');
        $this->assertSame(4, $byZone[$this->centralZone->id]['orders']);
        $this->assertEquals(300, $byZone[$this->northZone->id]['gmv']);
        $this->assertSame('North Zone', $byZone[$this->northZone->id]['label']);

        $series = collect($response->json('data.series'))->keyBy('date');
        $this->assertCount(10, $series, 'Every day in the range is present, including idle days');
        $this->assertEquals(['food' => 500, 'grocery' => 0, 'ride' => 0], $series['2026-11-05']['gmv_by_service']);
        $this->assertEquals(250, $series['2026-11-07']['gmv']);
        $this->assertSame(0, $series['2026-11-01']['orders']);
    }

    public function test_filters_narrow_the_report_to_a_service_vendor_or_zone(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $range = 'from=2026-11-01&to=2026-11-10';

        $this->getJson("/api/v1/admin/reports?{$range}&service=ride")
            ->assertOk()
            ->assertJsonPath('data.totals.gmv', 250)
            ->assertJsonPath('data.totals.orders', 2)
            ->assertJsonCount(1, 'data.by_service')
            ->assertJsonCount(0, 'data.by_vendor');

        $this->getJson("/api/v1/admin/reports?{$range}&vendor_id={$this->groceryStore->id}")
            ->assertOk()
            ->assertJsonPath('data.totals.gmv', 300)
            ->assertJsonPath('data.totals.ride_fares', 0)
            ->assertJsonPath('data.totals.refunds', 100);

        $this->getJson("/api/v1/admin/reports?{$range}&zone_id={$this->northZone->id}")
            ->assertOk()
            ->assertJsonPath('data.totals.gmv', 300)
            ->assertJsonPath('data.totals.orders', 1);
    }

    public function test_default_range_is_the_last_thirty_days(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->getJson('/api/v1/admin/reports')
            ->assertOk()
            ->assertJsonPath('data.filters.from', '2026-10-12')
            ->assertJsonPath('data.filters.to', '2026-11-10')
            ->assertJsonPath('data.totals.gmv', 1050);
    }

    /**
     * @param  array<string, string>  $query
     */
    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_are_rejected(array $query, string $field, string $message): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->getJson('/api/v1/admin/reports?'.http_build_query($query))
            ->assertUnprocessable()
            ->assertJsonValidationErrors([$field => $message]);
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: string, 2: string}>
     */
    public static function invalidFilters(): array
    {
        return [
            'end before start' => [['from' => '2026-11-05', 'to' => '2026-11-01'], 'to', 'must be a date after or equal to from'],
            'range over a year' => [['from' => '2025-01-01', 'to' => '2026-11-10'], 'from', 'A report can cover at most 366 days.'],
            'unknown service' => [['service' => 'parcel'], 'service', 'The selected service is invalid.'],
            'unknown vendor' => [['vendor_id' => '999999'], 'vendor_id', 'The selected vendor id is invalid.'],
            'malformed date' => [['from' => '10/11/2026'], 'from', 'must match the format Y-m-d'],
        ];
    }

    public function test_guest_cannot_read_reports(): void
    {
        $this->getJson('/api/v1/admin/reports')->assertUnauthorized();
        $this->getJson('/api/v1/admin/reports/export')->assertUnauthorized();
    }

    public function test_admin_without_reports_view_is_refused(): void
    {
        Sanctum::actingAs($this->makeFinanceAdmin(['transactions.view']), ['*']);

        $this->getJson('/api/v1/admin/reports')->assertForbidden();
    }

    public function test_commission_is_reported_net_of_partial_reversals(): void
    {
        $groceryCommissionId = DB::table('commissions')
            ->where('source_type', 'order')
            ->where('commission_amount', 30)
            ->value('id');
        DB::table('commissions')->where('id', $groceryCommissionId)->update(['status' => 'partially_reversed']);
        DB::table('commission_reversals')->insert([
            'commission_id' => $groceryCommissionId,
            'reversal_key' => 'refund:test',
            'amount' => 10,
            'created_at' => now(),
        ]);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $response = $this->getJson('/api/v1/admin/reports?from=2026-11-01&to=2026-11-10')->assertOk();

        $this->assertEquals(120, $response->json('data.totals.commission'));
        $this->assertEquals(20, collect($response->json('data.by_service'))->firstWhere('service', 'grocery')['commission']);
    }

    public function test_an_end_date_alone_reports_the_thirty_days_before_it(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->getJson('/api/v1/admin/reports?to=2026-11-06')
            ->assertOk()
            ->assertJsonPath('data.filters.from', '2026-10-08')
            ->assertJsonPath('data.totals.gmv', 800);
    }

    public function test_filter_options_need_reports_view_only(): void
    {
        Sanctum::actingAs($this->makeFinanceAdmin(['reports.view']), ['*']);

        $response = $this->getJson('/api/v1/admin/reports/options')->assertOk();

        $this->assertSame(['Fresh Basket', 'Spice Route'], array_column($response->json('data.vendors'), 'name'));
        $this->assertSame(['Central Zone', 'North Zone'], array_column($response->json('data.zones'), 'name'));
    }

    public function test_filter_options_list_services_then_zones_with_per_service_vendor_counts(): void
    {
        $northRestaurant = $this->makeVendor('Biryani House', 'restaurant', $this->northZone);
        $unzonedStore = $this->makeVendor('Corner Mart', 'grocery', $this->northZone);
        $unzonedStore->update(['zone_id' => null]);
        Sanctum::actingAs($this->makeFinanceAdmin(['reports.view']), ['*']);

        $response = $this->getJson('/api/v1/admin/reports/options')->assertOk();

        $this->assertSame([
            ['key' => 'food', 'label' => 'Food', 'has_vendors' => true],
            ['key' => 'grocery', 'label' => 'Grocery', 'has_vendors' => true],
            ['key' => 'ride', 'label' => 'Ride', 'has_vendors' => false],
        ], $response->json('data.services'));

        $zones = collect($response->json('data.zones'))->keyBy('id');
        $this->assertSame(['food' => 1, 'grocery' => 0], $zones[$this->centralZone->id]['vendor_counts']);
        $this->assertSame(['food' => 1, 'grocery' => 1], $zones[$this->northZone->id]['vendor_counts'], 'The unzoned store is not counted in any zone');
        $this->assertSame(['food' => 2, 'grocery' => 2], $response->json('data.vendor_counts'), 'All zones counts every vendor, unzoned ones included');

        $vendors = collect($response->json('data.vendors'))->keyBy('id');
        $this->assertSame(['id' => $northRestaurant->id, 'name' => 'Biryani House', 'vendor_type' => 'restaurant', 'service' => 'food', 'zone_id' => $this->northZone->id], $vendors[$northRestaurant->id]);
        $this->assertSame('grocery', $vendors[$unzonedStore->id]['service']);
        $this->assertNull($vendors[$unzonedStore->id]['zone_id']);
    }

    public function test_service_zone_and_vendor_filters_combine_in_the_report_and_the_export(): void
    {
        $this->makeVendor('Biryani House', 'restaurant', $this->northZone);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $range = 'from=2026-11-01&to=2026-11-10';

        $this->getJson("/api/v1/admin/reports?{$range}&service=food&zone_id={$this->centralZone->id}")
            ->assertOk()
            ->assertJsonPath('data.totals.gmv', 500)
            ->assertJsonPath('data.totals.orders', 2)
            ->assertJsonPath('data.totals.ride_fares', 0)
            ->assertJsonPath('data.vendor_count', 1);

        $this->getJson("/api/v1/admin/reports?{$range}&service=food&zone_id={$this->northZone->id}")
            ->assertOk()
            ->assertJsonPath('data.totals.orders', 0)
            ->assertJsonPath('data.vendor_count', 0);

        $this->getJson("/api/v1/admin/reports?{$range}&service=grocery&zone_id={$this->northZone->id}&vendor_id={$this->groceryStore->id}")
            ->assertOk()
            ->assertJsonPath('data.totals.gmv', 300)
            ->assertJsonPath('data.filters.vendor_id', $this->groceryStore->id);

        $this->getJson("/api/v1/admin/reports?{$range}&service=ride&zone_id={$this->centralZone->id}")
            ->assertOk()
            ->assertJsonPath('data.totals.gmv', 250)
            ->assertJsonPath('data.totals.orders', 2)
            ->assertJsonCount(0, 'data.by_vendor');

        $food = $this->get("/api/v1/admin/reports/export?{$range}&type=transactions&service=food&zone_id={$this->centralZone->id}")->assertOk();
        $this->assertEqualsCanonicalizing(['ORD-FOOD', 'ORD-CANCELLED'], array_column(array_slice($this->csvRows($food->streamedContent()), 1), 1));

        $rides = $this->get("/api/v1/admin/reports/export?{$range}&type=transactions&service=ride&zone_id={$this->centralZone->id}")->assertOk();
        $this->assertEqualsCanonicalizing(['RIDE-DONE', 'RIDE-CANCELLED'], array_column(array_slice($this->csvRows($rides->streamedContent()), 1), 1));
    }

    public function test_a_zone_report_follows_the_vendors_zone_even_when_the_pickup_zone_differs(): void
    {
        $customer = User::factory()->create(['user_type' => 'customer']);
        $northKitchen = $this->makeVendor('Biryani House', 'restaurant', $this->northZone);
        $this->makeOrder('ORD-NORTH', $customer, $northKitchen, 'food', 'DELIVERED', 400, 0, '2026-11-09 10:00:00', $this->centralZone);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $range = 'from=2026-11-01&to=2026-11-10';

        $this->getJson("/api/v1/admin/reports?{$range}&service=food&zone_id={$this->northZone->id}&vendor_id={$northKitchen->id}")
            ->assertOk()
            ->assertJsonPath('data.totals.gmv', 400)
            ->assertJsonPath('data.totals.orders', 1);

        $this->getJson("/api/v1/admin/reports?{$range}&service=food&zone_id={$this->centralZone->id}")
            ->assertOk()
            ->assertJsonPath('data.totals.gmv', 500)
            ->assertJsonPath('data.vendor_count', 1);

        $central = $this->get("/api/v1/admin/reports/export?{$range}&type=transactions&service=food&zone_id={$this->centralZone->id}")->assertOk();
        $this->assertNotContains('ORD-NORTH', array_column(array_slice($this->csvRows($central->streamedContent()), 1), 1));
    }

    public function test_a_ride_report_refuses_a_vendor_filter(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);
        $message = 'Rides have no vendor, so the ride report takes no vendor filter.';

        $this->getJson("/api/v1/admin/reports?service=ride&vendor_id={$this->restaurant->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vendor_id' => $message]);

        $this->getJson("/api/v1/admin/reports/export?type=transactions&service=ride&vendor_id={$this->restaurant->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vendor_id' => $message]);

        $this->assertDatabaseMissing('audit_logs', ['action' => 'reports.exported']);
    }

    public function test_a_vendor_outside_the_selected_service_or_zone_is_refused(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->getJson("/api/v1/admin/reports?service=food&vendor_id={$this->groceryStore->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vendor_id' => 'The selected vendor does not offer the selected service.']);

        $this->getJson("/api/v1/admin/reports?service=food&zone_id={$this->northZone->id}&vendor_id={$this->restaurant->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vendor_id' => 'The selected vendor is not in the selected zone.']);

        $this->restaurant->update(['zone_id' => null]);
        $this->getJson("/api/v1/admin/reports?zone_id={$this->centralZone->id}&vendor_id={$this->restaurant->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vendor_id' => 'The selected vendor is not in the selected zone.']);

        $this->getJson("/api/v1/admin/reports/export?type=vendor&service=grocery&zone_id={$this->centralZone->id}&vendor_id={$this->groceryStore->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['vendor_id' => 'The selected vendor is not in the selected zone.']);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'reports.exported']);
    }

    public function test_filter_options_are_refused_without_reports_view(): void
    {
        Sanctum::actingAs($this->makeFinanceAdmin(['vendors.view']), ['*']);

        $this->getJson('/api/v1/admin/reports/options')->assertForbidden();
    }

    public function test_admin_with_view_but_not_export_cannot_download_csv(): void
    {
        Sanctum::actingAs($this->makeFinanceAdmin(['reports.view']), ['*']);

        $this->getJson('/api/v1/admin/reports')->assertOk();
        $this->get('/api/v1/admin/reports/export', ['Accept' => 'application/json'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You do not have permission to export reports.');
    }

    public function test_reports_export_held_through_a_vendor_role_does_not_grant_export(): void
    {
        $admin = $this->makeFinanceAdmin(['reports.view']);
        $vendorRole = Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor', 'is_system' => true]);
        $vendorRole->permissions()->sync([$this->permission('reports.export')->id]);
        $admin->roles()->attach($vendorRole->id);
        Sanctum::actingAs($admin, ['*']);

        $this->get('/api/v1/admin/reports/export', ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_transactions_export_streams_one_row_per_order_and_ride_in_range(): void
    {
        Sanctum::actingAs($this->makeFinanceAdmin(['reports.view', 'reports.export']), ['*']);

        $response = $this->get('/api/v1/admin/reports/export?from=2026-11-01&to=2026-11-10&type=transactions');

        $response->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertDownload('vooket-transactions-report-2026-11-01-to-2026-11-10.csv');

        $rows = $this->csvRows($response->streamedContent());
        $this->assertSame(['Service', 'Reference', 'Placed at', 'Status'], array_slice($rows[0], 0, 4));
        $this->assertCount(6, $rows, 'Header + 3 orders + 2 rides; the October order is out of range');
        $references = array_column(array_slice($rows, 1), 1);
        $this->assertNotContains('ORD-OLD', $references);

        $byReference = collect(array_slice($rows, 1))->keyBy(1);
        $this->assertSame('0.00', $byReference['ORD-CANCELLED'][9], 'Cancelled order contributes no GMV');
        $this->assertSame('100.00', $byReference['ORD-GROCERY'][13]);
        $this->assertSame('200.00', $byReference['RIDE-DONE'][15]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'reports.exported', 'entity_type' => 'report']);
    }

    public function test_vendor_export_neutralises_formula_names_and_ends_with_totals(): void
    {
        $this->restaurant->update(['business_name' => '=HYPERLINK("http://evil.test","x")']);
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $response = $this->get('/api/v1/admin/reports/export?from=2026-11-01&to=2026-11-10&type=vendor')->assertOk();
        $rows = $this->csvRows($response->streamedContent());

        $this->assertSame(['Vendor ID', 'Vendor', 'Vendor type', 'Orders/Rides'], array_slice($rows[0], 0, 4));
        $this->assertSame('\'=HYPERLINK("http://evil.test","x")', $rows[1][1]);
        $total = end($rows);
        $this->assertSame('TOTAL', $total[0]);
        $this->assertSame('800.00', $total[6], 'Vendor totals cover orders only');
    }

    public function test_export_rejects_an_unknown_type(): void
    {
        Sanctum::actingAs($this->makeSuperAdmin(), ['*']);

        $this->getJson('/api/v1/admin/reports/export?type=passwords')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['type' => 'The selected type is invalid.']);
    }

    private function seedActivity(): void
    {
        $this->centralZone = Zone::create(['name' => 'Central Zone', 'code' => 'CENTRAL']);
        $this->northZone = Zone::create(['name' => 'North Zone', 'code' => 'NORTH']);
        $this->restaurant = $this->makeVendor('Spice Route', 'restaurant', $this->centralZone);
        $this->groceryStore = $this->makeVendor('Fresh Basket', 'grocery', $this->northZone);
        $customer = User::factory()->create(['user_type' => 'customer']);
        $partner = DeliveryPartner::create(['user_id' => User::factory()->create(['user_type' => 'delivery_partner'])->id, 'status' => 'approved']);
        $driver = Driver::factory()->create();

        $food = $this->makeOrder('ORD-FOOD', $customer, $this->restaurant, 'food', 'DELIVERED', 500, 40, '2026-11-05 10:00:00');
        $this->makeCommission('order', $food->id, 'vendor', 'food', 50);
        DB::table('delivery_partner_earnings')->insert([
            'delivery_partner_id' => $partner->id, 'order_id' => $food->id, 'earning_number' => 'EARN-1',
            'amount' => 35, 'currency' => 'INR', 'type' => 'delivery', 'status' => 'earned',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $grocery = $this->makeOrder('ORD-GROCERY', $customer, $this->groceryStore, 'grocery', 'DELIVERED', 300, 20, '2026-11-06 10:00:00', $this->northZone);
        $this->makeCommission('order', $grocery->id, 'vendor', 'grocery', 30);
        $this->makeRefund($customer, Order::class, $grocery->id, 100, 'COMPLETED');
        $this->makeRefund($customer, Order::class, $grocery->id, 999, 'REQUESTED');

        $cancelled = $this->makeOrder('ORD-CANCELLED', $customer, $this->restaurant, 'food', 'CANCELLED', 200, 30, '2026-11-08 10:00:00');
        $this->makeCommission('order', $cancelled->id, 'vendor', 'food', 20, 'REVERSED');

        $old = $this->makeOrder('ORD-OLD', $customer, $this->restaurant, 'food', 'DELIVERED', 1000, 50, '2026-09-01 10:00:00');
        $this->makeCommission('order', $old->id, 'vendor', 'food', 100);

        $ride = $this->makeRide('RIDE-DONE', $customer, $driver, 'COMPLETED', 250, '2026-11-07 10:00:00');
        $this->makeCommission('ride', $ride, 'driver', 'ride', 50);
        DB::table('driver_earnings')->insert([
            'driver_id' => $driver->id, 'ride_id' => $ride, 'trip_fare' => 250, 'earning_amount' => 200,
            'commission_amount' => 50, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->makeRide('RIDE-CANCELLED', $customer, $driver, 'CANCELLED', null, '2026-11-09 10:00:00');
    }

    private function makeVendor(string $name, string $type, Zone $zone): Vendor
    {
        return Vendor::create([
            'user_id' => User::factory()->create(['user_type' => 'vendor'])->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => $type,
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 26.9124,
            'longitude' => 75.7873,
            'zone_id' => $zone->id,
        ]);
    }

    private function makeOrder(string $number, User $customer, Vendor $vendor, string $type, string $status, float $total, float $deliveryFee, string $placedAt, ?Zone $pickupZone = null): Order
    {
        $order = Order::create([
            'order_number' => $number,
            'user_id' => $customer->id,
            'vendor_id' => $vendor->id,
            'order_type' => $type,
            'status' => $status,
            'payment_status' => 'PAID',
            'payment_method' => 'online',
            'subtotal' => $total - $deliveryFee,
            'delivery_fee' => $deliveryFee,
            'total_amount' => $total,
            'pickup_zone_id' => $pickupZone?->id,
        ]);
        DB::table('orders')->where('id', $order->id)->update(['created_at' => $placedAt]);

        return $order;
    }

    private function makeRide(string $number, User $customer, Driver $driver, string $status, ?float $finalFare, string $placedAt): int
    {
        return DB::table('rides')->insertGetId([
            'ride_number' => $number,
            'user_id' => $customer->id,
            'driver_id' => $driver->id,
            'status' => $status,
            'pickup_latitude' => 26.91,
            'pickup_longitude' => 75.78,
            'destination_latitude' => 26.95,
            'destination_longitude' => 75.80,
            'pickup_zone_id' => $this->centralZone->id,
            'estimated_fare' => 150,
            'final_fare' => $finalFare,
            'created_at' => $placedAt,
            'updated_at' => $placedAt,
        ]);
    }

    private function makeCommission(string $sourceType, int $sourceId, string $partyType, string $service, float $amount, string $status = 'calculated'): void
    {
        DB::table('commissions')->insert([
            'commission_number' => 'CMM-'.Str::random(8),
            'service' => $service,
            'party_type' => $partyType,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'gross_amount' => $amount * 10,
            'commission_amount' => $amount,
            'commission_rate' => 10,
            'commission_type' => 'percentage',
            'net_amount' => $amount * 9,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeRefund(User $customer, string $type, int $id, float $amount, string $status): void
    {
        DB::table('refunds')->insert([
            'refund_number' => 'RFD-'.Str::random(8),
            'user_id' => $customer->id,
            'refundable_type' => $type,
            'refundable_id' => $id,
            'amount' => $amount,
            'status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function makeSuperAdmin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function makeFinanceAdmin(array $slugs): User
    {
        $role = Role::updateOrCreate(['slug' => 'finance_admin'], ['name' => 'Finance Admin', 'is_system' => true]);
        $role->permissions()->sync(collect($slugs)->map(fn (string $slug) => $this->permission($slug)->id));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    private function permission(string $slug): Permission
    {
        return Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => explode('.', $slug)[0]]);
    }

    /**
     * @return list<list<string>>
     */
    private function csvRows(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);
        $lines = array_filter(preg_split('/\r?\n/', trim($content)));

        return array_values(array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), $lines));
    }
}
