<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\FareRule;
use App\Models\PeakPeriod;
use App\Models\Zone;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Authoritative ride fare calculation. Both the customer estimate flow
 * (RideService) and the admin "Fare Preview" calculator run through this
 * single formula so pricing is never recomputed on a frontend client.
 *
 * Pipeline: zone fare rule (fallback to the global rule) -> base + distance +
 * time -> peak-period surge (capped by the rule's surge_multiplier_max) ->
 * night fare -> booking/platform fees -> discount -> tax -> minimum fare.
 */
class FareCalculationService
{
    /**
     * Compute the fare breakdown for the given fare-rule attributes.
     *
     * @param  array<string, mixed>  $rule  fare rule attributes (schema column names)
     * @return array{base_fare: float, distance_charge: float, time_charge: float, booking_fee: float, platform_fee: float, surge_multiplier: float, surge_amount: float, night_multiplier: float, night_charge: float, discount_amount: float, tax_amount: float, subtotal: float, estimated_fare: float, fare_breakdown: array{base: float, distance: float, time: float, surge: float, night: float, fees: float, tax: float, discount: float, total: float}}
     */
    public function calculate(
        array $rule,
        float $distanceKm,
        int $durationMin,
        float $surgeMultiplier = 1.0,
        float $nightMultiplier = 1.0,
        float $discount = 0.0,
    ): array {
        $baseFare = (float) ($rule['base_fare'] ?? 0);
        $distanceCharge = round($distanceKm * (float) ($rule['per_km'] ?? 0), 2);
        $timeCharge = round($durationMin * (float) ($rule['per_minute'] ?? 0), 2);
        $bookingFee = (float) ($rule['booking_fee'] ?? 0);
        $platformFee = (float) ($rule['platform_fee'] ?? 0);

        $surgeMultiplier = max(1.0, $surgeMultiplier);
        $nightMultiplier = max(1.0, $nightMultiplier);
        $tripCharge = $baseFare + $distanceCharge + $timeCharge;
        $surgeAmount = round($tripCharge * ($surgeMultiplier - 1), 2);
        $nightCharge = round($tripCharge * ($nightMultiplier - 1), 2);

        $gross = $tripCharge + $surgeAmount + $nightCharge + $bookingFee + $platformFee;
        $discount = round(min(max(0.0, $discount), $gross), 2);
        $subtotal = $gross - $discount;
        // A fare rule without its own tax rate uses the admin tax rule for rides.
        $taxRate = app(TaxRuleResolver::class)->effectivePercent((float) ($rule['tax_rate'] ?? 0), 'ride');
        $tax = round($subtotal * $taxRate / 100, 2);
        $estimatedFare = round($subtotal + $tax, 2);
        $estimatedFare = round(max($estimatedFare, (float) ($rule['minimum_fare'] ?? 0)), 2);

        return [
            'base_fare' => $baseFare,
            'distance_charge' => $distanceCharge,
            'time_charge' => $timeCharge,
            'booking_fee' => $bookingFee,
            'platform_fee' => $platformFee,
            'surge_multiplier' => round($surgeMultiplier, 2),
            'surge_amount' => $surgeAmount,
            'night_multiplier' => round($nightMultiplier, 2),
            'night_charge' => $nightCharge,
            'discount_amount' => $discount,
            'tax_amount' => $tax,
            'subtotal' => round($subtotal, 2),
            'estimated_fare' => $estimatedFare,
            'fare_breakdown' => [
                'base' => $baseFare,
                'distance' => $distanceCharge,
                'time' => $timeCharge,
                'surge' => $surgeAmount,
                'night' => $nightCharge,
                'fees' => round($bookingFee + $platformFee, 2),
                'tax' => $tax,
                'discount' => $discount,
                'total' => $estimatedFare,
            ],
        ];
    }

    /**
     * Full quote for a rule in a zone at a moment: surge and night fare applied.
     *
     * @return array<string, mixed>
     */
    public function quote(FareRule $rule, float $distanceKm, int $durationMin, ?Zone $zone = null, ?CarbonInterface $at = null, float $discount = 0.0): array
    {
        $at = $this->localTime($at);

        return $this->calculate(
            $rule->toArray(),
            $distanceKm,
            $durationMin,
            $this->surgeMultiplier($rule, $zone, $at),
            $this->nightMultiplier($rule, $at),
            $discount,
        );
    }

    /**
     * Active fare rule for a vehicle type: the pickup zone's rule first,
     * falling back to the global (zone-less) rule.
     */
    public function resolveRule(?int $vehicleTypeId, ?Zone $zone = null): ?FareRule
    {
        $base = FareRule::query()->where('is_active', true)
            ->when($vehicleTypeId, fn ($q) => $q->where('vehicle_type_id', $vehicleTypeId));

        if ($zone !== null) {
            $zoneRule = (clone $base)->whereIn('zone_id', $this->zoneKeys($zone))->orderByDesc('id')->first();

            if ($zoneRule) {
                return $zoneRule;
            }
        }

        $global = (clone $base)->where(fn ($q) => $q->whereNull('zone_id')->orWhere('zone_id', ''))->orderByDesc('id')->first();

        if ($global) {
            return $global;
        }

        // Legacy data with only zone-tagged rules and no zones defined at all:
        // keep booking working rather than refusing every ride.
        return $zone === null && ! Zone::query()->exists() ? $base->orderByDesc('id')->first() : null;
    }

    /**
     * Highest active peak-period multiplier for the zone (or global) at $at,
     * capped by the rule's surge_multiplier_max.
     */
    public function surgeMultiplier(FareRule $rule, ?Zone $zone, CarbonInterface $at): float
    {
        $at = $this->localTime($at);
        $time = $at->format('H:i:s');
        $day = (string) $at->dayOfWeek;

        $periods = PeakPeriod::query()
            ->where('is_active', true)
            ->whereIn('day_of_week', ['all', $day])
            ->where(function ($q) use ($zone) {
                $q->whereNull('zone_id')->orWhere('zone_id', '');

                if ($zone !== null) {
                    $q->orWhereIn('zone_id', $this->zoneKeys($zone));
                }
            })
            ->get();

        $multiplier = 1.0;

        foreach ($periods as $period) {
            if ($this->timeInWindow($time, (string) $period->start_time, (string) $period->end_time)) {
                $multiplier = max($multiplier, (float) $period->surge_multiplier);
            }
        }

        $cap = (float) ($rule->surge_multiplier_max ?? 0);

        if ($cap >= 1.0) {
            $multiplier = min($multiplier, $cap);
        }

        return round(max(1.0, $multiplier), 2);
    }

    /**
     * Night fare multiplier: rule meta (night_fare_multiplier, night_start,
     * night_end) overrides config/fares.php. 1.0 means no night fare.
     */
    public function nightMultiplier(FareRule $rule, CarbonInterface $at): float
    {
        $at = $this->localTime($at);
        $meta = is_array($rule->meta) ? $rule->meta : [];
        $multiplier = (float) ($meta['night_fare_multiplier'] ?? config('fares.night.multiplier', 1.0));

        if ($multiplier <= 1.0) {
            return 1.0;
        }

        $start = (string) ($meta['night_start'] ?? config('fares.night.start', '23:00'));
        $end = (string) ($meta['night_end'] ?? config('fares.night.end', '05:00'));

        return $this->timeInWindow($at->format('H:i:s'), $start, $end) ? round($multiplier, 2) : 1.0;
    }

    /**
     * What the ride commission percentage is charged on. The platform takes
     * this share of the trip's final fare (everything the rider pays for the
     * trip: base, distance, time, surge, night, waiting, booking and platform
     * fees and tax, after any discount and with the minimum fare applied),
     * excluding cancellation fees carried over from earlier rides, which are
     * platform revenue on their own. The driver earns the rest.
     */
    public const COMMISSION_BASE = 'final_ride_fare_excluding_carried_cancellation_fees';

    /**
     * Platform commission % for a rule, or null when the global admin
     * setting (app_settings ride_commission) applies. A zone-specific rule's
     * driver_earn_percentage overrides the global commission for that zone,
     * but only when an admin explicitly set it (a null share means "use the
     * global setting").
     */
    public function commissionPercentForRule(?FareRule $rule): ?float
    {
        if (! $rule || blank($rule->zone_id) || $rule->driver_earn_percentage === null) {
            return null;
        }

        return round(max(0.0, min(100.0, 100 - (float) $rule->driver_earn_percentage)), 2);
    }

    /**
     * The global ride commission % (app_settings group "commission", key
     * "ride_commission"), read live so an admin change applies to the next
     * ride. A missing setting is 0 (no commission), never a hardcoded value.
     */
    public function globalRideCommissionPercent(): float
    {
        $value = AppSetting::where('group', 'commission')->where('key', 'ride_commission')->value('value');

        return $value === null ? 0.0 : round(max(0.0, min(100.0, (float) $value)), 2);
    }

    /**
     * The commission that actually applies to rides priced by this rule: the
     * zone rule's own commission, else the global ride commission setting.
     * The admin screen and trip completion both read it from here.
     *
     * @return array{percent: float, source: string}
     */
    public function effectiveCommission(?FareRule $rule): array
    {
        $zoneCommission = $this->commissionPercentForRule($rule);

        if ($zoneCommission !== null) {
            return ['percent' => $zoneCommission, 'source' => 'zone_fare_rule'];
        }

        return ['percent' => $this->globalRideCommissionPercent(), 'source' => 'app_settings'];
    }

    /**
     * The service zone a fare rule's zone key points to. Rules store the
     * zone id; older rules may still hold the zone code.
     */
    public function zoneForKey(?string $zoneKey): ?Zone
    {
        if (blank($zoneKey)) {
            return null;
        }

        if (ctype_digit((string) $zoneKey)) {
            $zone = Zone::find((int) $zoneKey);

            if ($zone) {
                return $zone;
            }
        }

        return Zone::query()->whereRaw('LOWER(code) = ?', [mb_strtolower((string) $zoneKey)])->first();
    }

    /**
     * Every key a fare rule may use to point at this zone (id, legacy code).
     *
     * @return array<int, string>
     */
    public function zoneKeys(Zone $zone): array
    {
        return array_values(array_filter([(string) $zone->id, $zone->code ?? null], fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * The moment expressed in the business timezone (config fares.timezone).
     * Peak periods, night windows and day-of-week are local wall-clock
     * values, so they must never be compared against UTC.
     */
    public function localTime(?CarbonInterface $at = null): Carbon
    {
        return Carbon::instance($at ?? Carbon::now())->setTimezone((string) config('fares.timezone', 'Asia/Kolkata'));
    }

    private function timeInWindow(string $time, string $start, string $end): bool
    {
        $norm = fn (string $t): string => strlen($t) === 5 ? $t.':00' : $t;
        [$time, $start, $end] = [$norm($time), $norm($start), $norm($end)];

        if ($start === $end) {
            return false;
        }

        return $start < $end
            ? $time >= $start && $time < $end
            : $time >= $start || $time < $end;
    }
}
