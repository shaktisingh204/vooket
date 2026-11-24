<?php

namespace App\Services\Geography;

use App\Models\Country;
use App\Models\District;
use App\Models\State;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Maps the free-text state/city stored on zones onto real State and District
 * rows, and keeps vendors, restaurants and stores in step with their zone.
 *
 * Zones were created before districts existed, so their location is only the
 * text an admin typed ("Balasore", "Soro", "Bhadrak", "Orissa"). Known towns
 * are mapped to their official district; any other city becomes a district of
 * the same name inside the zone's state.
 */
class DistrictBackfillService
{
    /**
     * Towns and spellings we know belong to a specific district.
     *
     * @var array<string, array{district: string, state: string}>
     */
    public const TOWN_DISTRICTS = [
        'balasore' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        // Zone-code prefix used for Balasore zones (e.g. BLS-ARJUNPUR).
        'bls' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'chandipur' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'baleswar' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'baleshwar' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'soro' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'remuna' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'nilgiri' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'jaleswar' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'basta' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'simulia' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'khaira' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'bahanaga' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'oupada' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'bhograi' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'baliapal' => ['district' => 'Baleswar', 'state' => 'Odisha'],
        'bhadrak' => ['district' => 'Bhadrak', 'state' => 'Odisha'],
        'basudevpur' => ['district' => 'Bhadrak', 'state' => 'Odisha'],
        'chandbali' => ['district' => 'Bhadrak', 'state' => 'Odisha'],
        'dhamnagar' => ['district' => 'Bhadrak', 'state' => 'Odisha'],
        'tihidi' => ['district' => 'Bhadrak', 'state' => 'Odisha'],
        'bonth' => ['district' => 'Bhadrak', 'state' => 'Odisha'],
        'bhandaripokhari' => ['district' => 'Bhadrak', 'state' => 'Odisha'],
    ];

    /**
     * Alternative spellings and codes for state names.
     *
     * @var array<string, string>
     */
    public const STATE_ALIASES = [
        'orissa' => 'Odisha',
        'odisha' => 'Odisha',
        'od' => 'Odisha',
        'or' => 'Odisha',
        'rj' => 'Rajasthan',
    ];

    /**
     * Backfill every zone that has no district yet, then copy each zone's
     * State/District onto its vendors and outlets.
     *
     * Zones that still have no district afterwards are listed in `unmapped`
     * (by code) and logged: the vendor State -> District -> Zone picker
     * cannot reach them until an admin sets their district.
     *
     * @return array{zones: int, vendors: int, restaurants: int, stores: int, unmapped: list<string>}
     */
    public function run(): array
    {
        $zonesUpdated = 0;

        $zones = DB::table('zones')
            ->whereNull('district_id')
            ->get(['id', 'name', 'code', 'state', 'city', 'country', 'state_id']);

        foreach ($zones as $zone) {
            $geography = $this->resolve($zone->state, $zone->city, $zone->name, $zone->country ?: 'IN', $zone->code);

            $stateId = $geography['state_id'] ?? $zone->state_id;
            $districtId = $geography['district_id'];

            if ($stateId === $zone->state_id && $districtId === null) {
                continue;
            }

            DB::table('zones')->where('id', $zone->id)->update([
                'state_id' => $stateId,
                'district_id' => $districtId,
            ]);
            $zonesUpdated++;
        }

        $unmapped = DB::table('zones')
            ->whereNull('district_id')
            ->orderBy('id')
            ->get(['id', 'code', 'name'])
            ->map(fn (object $zone): string => (string) ($zone->code ?: $zone->name ?: '#'.$zone->id))
            ->values()
            ->all();

        if ($unmapped !== []) {
            Log::warning('District backfill: zones without a district. Set each one\'s district in Admin > Zones so vendors can pick it.', [
                'zones' => $unmapped,
            ]);
        }

        return array_merge(['zones' => $zonesUpdated], $this->fillDependents(), ['unmapped' => $unmapped]);
    }

    /**
     * Resolve free-text location into State and District ids, creating the
     * State/District rows when they do not exist yet.
     *
     * @return array{state_id: int|null, district_id: int|null}
     */
    public function resolve(?string $state, ?string $city, ?string $zoneName = null, string $countryCode = 'IN', ?string $zoneCode = null): array
    {
        $town = $this->matchTown($city) ?? $this->matchTown($zoneName) ?? $this->matchTown($zoneCode);
        $stateName = $town['state'] ?? $this->normalizeState($state);

        if ($stateName === null) {
            return ['state_id' => null, 'district_id' => null];
        }

        $stateModel = $this->findOrCreateState($stateName, $countryCode);

        $districtName = $town['district'] ?? $this->cleanName($city);

        if ($districtName === null) {
            return ['state_id' => $stateModel->id, 'district_id' => null];
        }

        $district = District::query()
            ->where('state_id', $stateModel->id)
            ->whereRaw('LOWER(name) = ?', [Str::lower($districtName)])
            ->first()
            ?? District::create(['state_id' => $stateModel->id, 'name' => $districtName, 'is_active' => true]);

        return ['state_id' => $stateModel->id, 'district_id' => $district->id];
    }

    /**
     * Overwrite the State/District on every vendor, restaurant and store that
     * sits in the given zone. Used when an admin moves a zone to another
     * district.
     */
    public function propagateZone(int $zoneId, ?int $stateId, ?int $districtId): void
    {
        $values = ['state_id' => $stateId, 'district_id' => $districtId];

        DB::table('vendors')->where('zone_id', $zoneId)->update($values);
        DB::table('restaurants')->where('zone_id', $zoneId)->update($values);
        DB::table('stores')->where('zone_id', $zoneId)->update($values);
    }

    /**
     * Give outlets their vendor's zone when they have none, then fill missing
     * State/District from the zone. Rows that already have a district are
     * never changed.
     *
     * @return array{vendors: int, restaurants: int, stores: int}
     */
    protected function fillDependents(): array
    {
        $vendorZones = DB::table('vendors')->whereNotNull('zone_id')->pluck('zone_id', 'id');

        foreach ($vendorZones as $vendorId => $zoneId) {
            foreach (['restaurants', 'stores'] as $table) {
                DB::table($table)->where('vendor_id', $vendorId)->whereNull('zone_id')->update(['zone_id' => $zoneId]);
            }
        }

        $counts = ['vendors' => 0, 'restaurants' => 0, 'stores' => 0];

        $zones = DB::table('zones')->whereNotNull('state_id')->get(['id', 'state_id', 'district_id']);

        foreach ($zones as $zone) {
            foreach (array_keys($counts) as $table) {
                $counts[$table] += DB::table($table)
                    ->where('zone_id', $zone->id)
                    ->whereNull('district_id')
                    ->update(['state_id' => $zone->state_id, 'district_id' => $zone->district_id]);
            }
        }

        return $counts;
    }

    /**
     * @return array{district: string, state: string}|null
     */
    protected function matchTown(?string $text): ?array
    {
        $normalized = Str::lower(trim((string) $text));

        if ($normalized === '') {
            return null;
        }

        if (isset(self::TOWN_DISTRICTS[$normalized])) {
            return self::TOWN_DISTRICTS[$normalized];
        }

        foreach (preg_split('/[^a-z]+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (isset(self::TOWN_DISTRICTS[$word])) {
                return self::TOWN_DISTRICTS[$word];
            }
        }

        return null;
    }

    protected function normalizeState(?string $state): ?string
    {
        $name = $this->cleanName($state);

        if ($name === null) {
            return null;
        }

        return self::STATE_ALIASES[Str::lower($name)] ?? $name;
    }

    protected function cleanName(?string $value): ?string
    {
        $value = trim(preg_replace('/\s+/', ' ', (string) $value));

        return $value === '' ? null : Str::title($value);
    }

    protected function findOrCreateState(string $name, string $countryCode): State
    {
        $existing = State::query()->whereRaw('LOWER(name) = ?', [Str::lower($name)])->first();

        if ($existing) {
            return $existing;
        }

        $code = Str::upper($countryCode ?: 'IN');
        $country = Country::query()->where('code', $code)->first()
            ?? Country::create([
                'name' => $code === 'IN' ? 'India' : $code,
                'code' => $code,
                'phone_code' => $code === 'IN' ? '+91' : '',
                'currency' => 'INR',
                'is_active' => true,
            ]);

        return State::create(['country_id' => $country->id, 'name' => $name, 'is_active' => true]);
    }
}
