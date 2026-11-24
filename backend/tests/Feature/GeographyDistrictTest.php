<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\State;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\Geography\DistrictBackfillService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class GeographyDistrictTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Insert a zone the way old rows exist in production: free-text state and
     * city, no State/District link (bypasses the model hooks).
     */
    private function legacyZone(string $name, ?string $state, ?string $city): int
    {
        return DB::table('zones')->insertGetId([
            'name' => $name,
            'code' => strtoupper(str_replace(' ', '-', $name)),
            'country' => 'IN',
            'state' => $state,
            'city' => $city,
            'type' => 'multi',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function vendor(string $type, ?int $zoneId, string $name = 'Vendor'): Vendor
    {
        $user = User::factory()->create();

        return Vendor::create([
            'user_id' => $user->id,
            'business_name' => $name,
            'vendor_type' => $type,
            'owner_name' => 'Owner',
            'phone' => '9000000000',
            'status' => 'approved',
            'zone_id' => $zoneId,
        ]);
    }

    public function test_backfill_maps_odisha_towns_onto_baleswar_and_bhadrak_districts(): void
    {
        $balasore = $this->legacyZone('Balasore Town', 'Odisha', 'Balasore');
        $soro = $this->legacyZone('Soro Zone', 'Orissa', 'Soro');
        $bhadrak = $this->legacyZone('Bhadrak Main', null, 'Bhadrak');
        $nameOnly = $this->legacyZone('Remuna Chowk', null, null);
        $unknown = $this->legacyZone('Somewhere', null, null);

        $restaurantVendor = $this->vendor('restaurant', $soro, 'Dalma Ghara');
        $restaurant = $restaurantVendor->restaurants()->create(['name' => 'Dalma Ghara', 'slug' => 'dalma-ghara']);
        $groceryVendor = $this->vendor('grocery', $bhadrak, 'Fresh Mart');
        $store = $groceryVendor->stores()->create(['name' => 'Fresh Mart', 'slug' => 'fresh-mart']);
        DB::table('vendors')->update(['state_id' => null, 'district_id' => null]);
        DB::table('restaurants')->update(['zone_id' => null, 'state_id' => null, 'district_id' => null]);
        DB::table('stores')->update(['zone_id' => null, 'state_id' => null, 'district_id' => null]);

        $this->artisan('geography:backfill-districts')->assertSuccessful();

        $odisha = State::where('name', 'Odisha')->sole();
        $baleswar = District::where('name', 'Baleswar')->sole();
        $bhadrakDistrict = District::where('name', 'Bhadrak')->sole();

        $this->assertSame($odisha->id, $baleswar->state_id);
        $this->assertSame($odisha->id, $bhadrakDistrict->state_id);
        $this->assertSame(1, State::count(), 'Orissa must map onto the same Odisha state');

        foreach ([$balasore, $soro, $nameOnly] as $zoneId) {
            $this->assertDatabaseHas('zones', ['id' => $zoneId, 'state_id' => $odisha->id, 'district_id' => $baleswar->id]);
        }
        $this->assertDatabaseHas('zones', ['id' => $bhadrak, 'state_id' => $odisha->id, 'district_id' => $bhadrakDistrict->id]);
        $this->assertDatabaseHas('zones', ['id' => $unknown, 'state_id' => null, 'district_id' => null]);

        $this->assertDatabaseHas('vendors', ['id' => $restaurantVendor->id, 'district_id' => $baleswar->id]);
        $this->assertDatabaseHas('restaurants', ['id' => $restaurant->id, 'zone_id' => $soro, 'state_id' => $odisha->id, 'district_id' => $baleswar->id]);
        $this->assertDatabaseHas('stores', ['id' => $store->id, 'zone_id' => $bhadrak, 'district_id' => $bhadrakDistrict->id]);
    }

    public function test_backfill_keeps_districts_that_are_already_set(): void
    {
        $district = District::factory()->create(['name' => 'Custom']);
        $zoneId = $this->legacyZone('Balasore Town', 'Odisha', 'Balasore');
        DB::table('zones')->where('id', $zoneId)->update(['state_id' => $district->state_id, 'district_id' => $district->id]);

        $this->artisan('geography:backfill-districts')->assertSuccessful();

        $this->assertDatabaseHas('zones', ['id' => $zoneId, 'district_id' => $district->id]);
        $this->assertDatabaseMissing('districts', ['name' => 'Baleswar']);
    }

    public function test_new_zone_is_linked_to_a_district_from_its_city(): void
    {
        $zone = Zone::create(['name' => 'Chandbali', 'code' => 'CHB', 'state' => 'Odisha', 'city' => 'Chandbali']);

        $this->assertSame('Bhadrak', $zone->district->name);
        $this->assertSame('Odisha', $zone->stateRecord->name);
    }

    public function test_moving_a_zone_to_another_district_moves_its_vendors_and_outlets(): void
    {
        $from = District::factory()->create();
        $to = District::factory()->create();
        $zone = Zone::create(['name' => 'Zone A', 'code' => 'ZA', 'district_id' => $from->id]);
        $vendor = $this->vendor('restaurant', $zone->id);
        $outlet = $vendor->ensureOutlet();

        $this->assertSame($from->id, $vendor->district_id);
        $this->assertSame($from->id, $outlet->district_id);

        $zone->update(['district_id' => $to->id]);

        $this->assertDatabaseHas('vendors', ['id' => $vendor->id, 'district_id' => $to->id, 'state_id' => $to->state_id]);
        $this->assertDatabaseHas('restaurants', ['id' => $outlet->id, 'district_id' => $to->id, 'state_id' => $to->state_id]);
    }

    public function test_public_lists_only_offer_places_with_active_zones(): void
    {
        $served = District::factory()->create(['name' => 'Baleswar']);
        $unserved = District::factory()->create(['name' => 'Cuttack']);
        $active = Zone::create(['name' => 'Soro', 'code' => 'SORO', 'district_id' => $served->id, 'is_active' => true, 'food_enabled' => true, 'grocery_enabled' => false]);
        Zone::create(['name' => 'Closed', 'code' => 'CLOSED', 'district_id' => $unserved->id, 'is_active' => false]);

        $this->getJson('/api/v1/geo/states')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $served->state_id);

        $this->getJson('/api/v1/geo/districts?state_id='.$served->state_id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Baleswar');

        $this->getJson('/api/v1/geo/zones?district_id='.$served->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id);

        $this->getJson('/api/v1/geo/zones?district_id='.$served->id.'&service=grocery')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_admin_can_list_all_geography_and_add_a_district(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id);
        Sanctum::actingAs($admin, ['*']);

        $state = State::factory()->create(['name' => 'Odisha']);
        $district = District::factory()->create(['state_id' => $state->id, 'name' => 'Bhadrak']);
        Zone::create(['name' => 'Inactive', 'code' => 'IN-1', 'district_id' => $district->id, 'is_active' => false]);

        $this->getJson('/api/v1/admin/geo/zones?district_id='.$district->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_active', false);

        $this->postJson('/api/v1/admin/geo/districts', ['state_id' => $state->id, 'name' => 'Baleswar'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Baleswar');

        $this->postJson('/api/v1/admin/geo/districts', ['state_id' => $state->id, 'name' => 'Bhadrak'])
            ->assertStatus(422);

        $this->getJson('/api/v1/admin/geo/districts?state_id='.$state->id)
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }

    public function test_geography_lists_require_admin(): void
    {
        $this->getJson('/api/v1/admin/geo/states')->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson('/api/v1/admin/geo/states')->assertForbidden();
    }

    public function test_store_restaurant_models_copy_state_and_district_from_zone(): void
    {
        $district = District::factory()->create();
        $zone = Zone::create(['name' => 'Z', 'code' => 'Z1', 'district_id' => $district->id]);
        $vendor = $this->vendor('grocery', null);

        $store = Store::create(['vendor_id' => $vendor->id, 'name' => 'S', 'slug' => 's', 'zone_id' => $zone->id]);
        $restaurant = Restaurant::create(['vendor_id' => $vendor->id, 'name' => 'R', 'slug' => 'r', 'zone_id' => $zone->id]);

        $this->assertSame($district->id, $store->district_id);
        $this->assertSame($district->state_id, $store->state_id);
        $this->assertSame($district->id, $restaurant->district_id);
    }

    public function test_backfill_maps_a_bls_zone_code_and_reports_zones_it_cannot_map(): void
    {
        $arjunpur = $this->legacyZone('Arjunpur', 'Odisha', 'Arjunpur');
        DB::table('zones')->where('id', $arjunpur)->update(['code' => 'BLS-ARJUNPUR']);
        $this->legacyZone('Test Nostate', null, null);

        $summary = app(DistrictBackfillService::class)->run();

        $baleswar = District::query()->where('name', 'Baleswar')->firstOrFail();
        $this->assertDatabaseHas('zones', ['id' => $arjunpur, 'district_id' => $baleswar->id]);
        $this->assertDatabaseMissing('districts', ['name' => 'Arjunpur']);
        $this->assertSame(['TEST-NOSTATE'], $summary['unmapped']);

        $this->artisan('geography:backfill-districts')
            ->expectsOutputToContain('TEST-NOSTATE')
            ->assertSuccessful();
    }

    public function test_admin_picks_a_zone_district_and_can_correct_a_wrong_guess(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'Super Admin'])->id);
        Sanctum::actingAs($admin, ['*']);

        $state = State::factory()->create(['name' => 'Odisha']);
        $kendujhar = District::factory()->create(['state_id' => $state->id, 'name' => 'Kendujhar']);

        // A town not on the known list: the guess is a district named after it.
        $zone = Zone::create(['name' => 'Anandapur', 'code' => 'ANP', 'state' => 'Odisha', 'city' => 'Anandapur']);
        $this->assertSame('Anandapur', $zone->district->name);

        // The admin picks the real district; it wins even with the city text sent along.
        $this->putJson('/api/v1/admin/zones/'.$zone->id, [
            'name' => 'Anandapur',
            'city' => 'Anandapur Town',
            'state' => 'Odisha',
            'district_id' => $kendujhar->id,
        ])->assertOk()->assertJsonPath('data.district_id', $kendujhar->id);

        // Without a pick, correcting the city text re-maps the district.
        $this->putJson('/api/v1/admin/zones/'.$zone->id, ['name' => 'Anandapur', 'city' => 'Soro', 'state' => 'Odisha'])
            ->assertOk();
        $this->assertSame('Baleswar', $zone->fresh()->district->name);

        // Creating a zone with a picked district links state and district.
        $this->postJson('/api/v1/admin/zones', ['name' => 'Keonjhar Town', 'district_id' => $kendujhar->id])
            ->assertCreated()
            ->assertJsonPath('data.district_id', $kendujhar->id)
            ->assertJsonPath('data.state_id', $state->id);
    }
}
