<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorPenaltyRule;
use App\Models\Zone;
use App\Services\VendorPenaltyService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VendorPenaltyZoneFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_penalties_filter_by_the_vendors_zone_and_combine_with_vendor_reason_and_status(): void
    {
        $admin = $this->admin();
        $north = $this->makeZone('North');
        $south = $this->makeZone('South');

        $northA = $this->makeVendor('North Kitchen', $north);
        $northB = $this->makeVendor('North Mart', $north);
        $southVendor = $this->makeVendor('South Diner', $south);
        $noZone = $this->makeVendor('Unzoned Cafe', null);

        $penalties = app(VendorPenaltyService::class);
        $northAPenalty = $penalties->chargeManually($northA, VendorPenaltyRule::REASON_OUT_OF_STOCK, Money::fromMajor(50), 'Item missing', null, $admin);
        $penalties->chargeManually($northB, VendorPenaltyRule::REASON_STORE_CLOSED, Money::fromMajor(80), 'Closed early', null, $admin);
        $penalties->chargeManually($southVendor, VendorPenaltyRule::REASON_OUT_OF_STOCK, Money::fromMajor(40), 'Item missing', null, $admin);
        $penalties->chargeManually($noZone, VendorPenaltyRule::REASON_OTHER, Money::fromMajor(30), 'Late handover', null, $admin);

        Sanctum::actingAs($admin, ['*']);

        $this->getJson("/api/v1/admin/vendor-penalties?zone_id={$north->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('meta.summary.total_count', 2)
            ->assertJsonPath('meta.summary.total_amount', 130);

        $this->getJson("/api/v1/admin/vendor-penalties?zone_id={$north->id}&vendor_id={$northA->id}&reason=out_of_stock&status=applied")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $northAPenalty->id);

        // A vendor from another zone yields nothing, even when picked directly.
        $this->getJson("/api/v1/admin/vendor-penalties?zone_id={$north->id}&vendor_id={$southVendor->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.summary.total_count', 0);

        $this->getJson('/api/v1/admin/vendor-penalties?zone_id=999999')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/vendor-penalties')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('/api/v1/admin/vendor-penalties?zone_id=north')->assertStatus(422);
    }

    public function test_vendor_list_filters_by_zone_for_the_dependent_vendor_dropdown(): void
    {
        $north = $this->makeZone('North');
        $south = $this->makeZone('South');
        $northVendor = $this->makeVendor('North Kitchen', $north);
        $this->makeVendor('South Diner', $south);

        Sanctum::actingAs($this->admin(), ['*']);

        $this->getJson("/api/v1/admin/vendors?zone_id={$north->id}&per_page=500")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $northVendor->id)
            ->assertJsonPath('data.0.zone_id', $north->id);
    }

    public function test_zone_filter_needs_the_vendor_penalties_permission(): void
    {
        $zone = $this->makeZone('North');

        Sanctum::actingAs($this->limitedAdmin(['zones.view']), ['*']);
        $this->getJson("/api/v1/admin/vendor-penalties?zone_id={$zone->id}")->assertForbidden();

        Sanctum::actingAs($this->limitedAdmin(['vendor_penalties.view']), ['*']);
        $this->getJson("/api/v1/admin/vendor-penalties?zone_id={$zone->id}")->assertOk();
    }

    private function makeZone(string $name): Zone
    {
        return Zone::create([
            'name' => $name,
            'code' => 'ZONE-'.Str::upper(Str::random(6)),
            'type' => 'multi',
            'country' => 'IN',
            'food_enabled' => true,
            'grocery_enabled' => true,
            'ride_enabled' => false,
            'priority' => 1,
            'center_latitude' => 21.05,
            'center_longitude' => 86.5,
            'radius_km' => 3,
            'polygon' => [
                ['lat' => 21.02, 'lng' => 86.47],
                ['lat' => 21.02, 'lng' => 86.53],
                ['lat' => 21.08, 'lng' => 86.53],
                ['lat' => 21.08, 'lng' => 86.47],
            ],
            'is_active' => true,
        ]);
    }

    private function makeVendor(string $name, ?Zone $zone): Vendor
    {
        $owner = User::factory()->create(['user_type' => 'vendor', 'is_active' => true]);
        $owner->roles()->attach(Role::firstOrCreate(['slug' => 'vendor'], ['name' => 'Vendor'])->id);

        return Vendor::create([
            'user_id' => $owner->id,
            'business_name' => $name,
            'owner_name' => 'Owner',
            'phone' => '98'.random_int(10000000, 99999999),
            'vendor_type' => 'restaurant',
            'status' => 'approved',
            'is_active' => true,
            'latitude' => 21.05,
            'longitude' => 86.5,
            'zone_id' => $zone?->id,
        ]);
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin', 'is_system' => true])->id]);

        return $admin;
    }

    /**
     * @param  list<string>  $slugs
     */
    private function limitedAdmin(array $slugs): User
    {
        $role = Role::create(['slug' => 'ops_'.Str::lower(Str::random(6)), 'name' => 'Ops '.Str::random(6), 'is_system' => false]);
        $role->permissions()->sync(collect($slugs)->map(
            fn (string $slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug, 'module' => explode('.', $slug)[0]])->id
        ));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
