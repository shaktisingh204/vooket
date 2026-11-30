<?php

namespace App\Console\Commands;

use App\Models\Country;
use App\Models\District;
use App\Models\State;
use App\Support\Geography\IndiaDistricts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SeedDistricts extends Command
{
    protected $signature = 'geography:seed-districts';

    protected $description = 'Upsert the canonical district list for every state in IndiaDistricts and fold any aliased typo rows back into their canonical district.';

    public function handle(): int
    {
        $india = Country::firstOrCreate(
            ['code' => 'IN'],
            ['name' => 'India', 'phone_code' => '+91', 'currency' => 'INR', 'is_active' => true],
        );

        $created = 0;
        $reassigned = 0;

        foreach (IndiaDistricts::all() as $stateName => $districts) {
            $state = State::firstOrCreate(
                ['country_id' => $india->id, 'name' => $stateName],
                ['is_active' => true],
            );

            foreach ($districts as $districtName) {
                $existing = District::query()
                    ->where('state_id', $state->id)
                    ->whereRaw('LOWER(name) = ?', [Str::lower($districtName)])
                    ->first();

                if (! $existing) {
                    District::create([
                        'state_id' => $state->id,
                        'name' => $districtName,
                        'is_active' => true,
                    ]);
                    $created++;
                }
            }
        }

        foreach (IndiaDistricts::aliases() as $alias => $target) {
            $state = State::query()->whereRaw('LOWER(name) = ?', [Str::lower($target['state'])])->first();

            if (! $state) {
                continue;
            }

            $canonical = District::query()
                ->where('state_id', $state->id)
                ->whereRaw('LOWER(name) = ?', [Str::lower($target['canonical'])])
                ->first();

            $aliasRow = District::query()
                ->where('state_id', $state->id)
                ->whereRaw('LOWER(name) = ?', [Str::lower($alias)])
                ->first();

            if (! $canonical || ! $aliasRow || $canonical->id === $aliasRow->id) {
                continue;
            }

            DB::table('zones')->where('district_id', $aliasRow->id)->update(['district_id' => $canonical->id]);
            DB::table('vendors')->where('district_id', $aliasRow->id)->update(['district_id' => $canonical->id]);
            DB::table('restaurants')->where('district_id', $aliasRow->id)->update(['district_id' => $canonical->id]);
            DB::table('stores')->where('district_id', $aliasRow->id)->update(['district_id' => $canonical->id]);
            $aliasRow->delete();
            $reassigned++;
        }

        $this->info("Districts upserted: {$created}. Aliased rows folded into canonical: {$reassigned}.");

        return self::SUCCESS;
    }
}
