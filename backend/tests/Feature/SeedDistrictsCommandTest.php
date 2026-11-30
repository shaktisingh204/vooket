<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\District;
use App\Models\State;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SeedDistrictsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_all_odisha_districts_and_folds_soro_into_baleswar(): void
    {
        $india = Country::firstOrCreate(['code' => 'IN'], ['name' => 'India', 'phone_code' => '+91', 'currency' => 'INR', 'is_active' => true]);
        $odisha = State::create(['country_id' => $india->id, 'name' => 'Odisha', 'is_active' => true]);
        $soro = District::create(['state_id' => $odisha->id, 'name' => 'SORO', 'is_active' => true]);

        $zoneId = DB::table('zones')->insertGetId([
            'name' => 'Soro zone',
            'code' => 'SORO-1',
            'type' => 'multi',
            'is_active' => true,
            'state_id' => $odisha->id,
            'district_id' => $soro->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->artisan('geography:seed-districts')->assertSuccessful();

        $this->assertGreaterThanOrEqual(30, District::where('state_id', $odisha->id)->count(), 'all 30 Odisha districts should be seeded');
        $this->assertNotNull(District::where('state_id', $odisha->id)->whereRaw('LOWER(name) = ?', ['baleswar'])->first());
        $this->assertNotNull(District::where('state_id', $odisha->id)->whereRaw('LOWER(name) = ?', ['sundargarh'])->first());
        $this->assertNull(District::whereRaw('LOWER(name) = ?', ['soro'])->first(), 'SORO alias should be removed');

        $baleswar = District::where('state_id', $odisha->id)->whereRaw('LOWER(name) = ?', ['baleswar'])->first();
        $this->assertSame($baleswar->id, DB::table('zones')->where('id', $zoneId)->value('district_id'));
    }

    public function test_second_run_is_idempotent(): void
    {
        $this->artisan('geography:seed-districts')->assertSuccessful();
        $firstCount = District::count();

        $this->artisan('geography:seed-districts')->assertSuccessful();
        $this->assertSame($firstCount, District::count());
    }
}
