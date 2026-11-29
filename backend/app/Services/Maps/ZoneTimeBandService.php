<?php

namespace App\Services\Maps;

use App\Exceptions\PaymentMethodNotAllowedException;
use App\Models\Zone;
use App\Models\ZoneTimeBand;
use App\Services\CustomerPaymentPermissionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Resolves which {@see ZoneTimeBand}, if any, is in force for a zone + service
 * at a moment in time, and exposes the two downstream effects callers need:
 *
 *  - {@see effectiveRadiusKm()} narrows the zone's search radius to the band's
 *    (never widens it);
 *  - {@see assertPaymentAllowed()} rejects a checkout whose payment method the
 *    band forbids, mirroring {@see CustomerPaymentPermissionService}'s shape.
 *
 * The lookup is cached per (zone, service, minute) to keep cart-level calls
 * cheap; the admin CRUD endpoints flush the bucket on write.
 */
class ZoneTimeBandService
{
    private const CACHE_TTL_SECONDS = 60;

    /**
     * The band in force right now for `$zone` + `$service`, or null when no
     * band applies and the zone's baseline rules should be used.
     */
    public function currentBand(Zone $zone, string $service, ?Carbon $at = null): ?ZoneTimeBand
    {
        $moment = ($at ?? now())->copy()->timezone(config('app.timezone', 'Asia/Kolkata'));

        $cacheKey = sprintf(
            'zone_time_band:%d:%s:%s',
            $zone->getKey(),
            $service,
            $moment->format('YmdHi')
        );

        $bandId = Cache::remember($cacheKey, self::CACHE_TTL_SECONDS, function () use ($zone, $service, $moment) {
            $weekday = (int) $moment->dayOfWeek; // 0=Sun..6=Sat, matches Carbon
            $wallClock = $moment->format('H:i:s');

            return ZoneTimeBand::query()
                ->forZoneService((int) $zone->getKey(), $service)
                ->get()
                ->first(fn (ZoneTimeBand $band) => $band->coversMoment($weekday, $wallClock))
                ?->getKey();
        });

        return $bandId === null ? null : ZoneTimeBand::query()->find($bandId);
    }

    /**
     * Narrow `$baselineKm` down to the active band's radius when a band is
     * in force; otherwise return the baseline unchanged. A null baseline
     * (the zone has no configured radius) and a null band both leave the
     * value null.
     */
    public function effectiveRadiusKm(Zone $zone, string $service, ?float $baselineKm, ?Carbon $at = null): ?float
    {
        $band = $this->currentBand($zone, $service, $at);

        if ($band === null) {
            return $baselineKm;
        }

        $bandRadius = (float) $band->radius_km;

        if ($baselineKm === null) {
            return $bandRadius;
        }

        return min($baselineKm, $bandRadius);
    }

    /**
     * Refuse `$paymentMethod` when the active band has it disabled.
     * COD includes `cash_on_delivery`, `cod`, `cash`; online means the
     * Razorpay gateway. Wallet is never blocked by a band — it is the
     * customer's own prepaid balance.
     *
     * Unknown methods fall through as allowed, matching
     * {@see CustomerPaymentPermissionService::assertAllowed}'s convention.
     */
    public function assertPaymentAllowed(Zone $zone, string $service, ?string $paymentMethod, ?Carbon $at = null): void
    {
        $band = $this->currentBand($zone, $service, $at);

        if ($band === null || $paymentMethod === null || $paymentMethod === '') {
            return;
        }

        $isCod = in_array($paymentMethod, CustomerPaymentPermissionService::COD_METHODS, true);
        $isOnline = in_array($paymentMethod, CustomerPaymentPermissionService::ONLINE_METHODS, true);

        if ($isCod && ! $band->cod_enabled) {
            throw new PaymentMethodNotAllowedException(
                $this->bandMessage($band, 'Cash on delivery is unavailable in this zone right now.'),
                'cod_blocked_by_zone_band'
            );
        }

        if ($isOnline && ! $band->online_enabled) {
            throw new PaymentMethodNotAllowedException(
                $this->bandMessage($band, 'Online payment is unavailable in this zone right now.'),
                'online_blocked_by_zone_band'
            );
        }
    }

    /**
     * The payload the serviceability APIs surface so customer apps can
     * render "Online payment only until 5:30 PM"-style banners without
     * hardcoding knowledge of the band table.
     *
     * @return array<string, mixed>|null
     */
    public function payload(Zone $zone, string $service, ?Carbon $at = null): ?array
    {
        $band = $this->currentBand($zone, $service, $at);

        if ($band === null) {
            return null;
        }

        return [
            'id' => $band->id,
            'label' => $band->label,
            'radius_km' => (float) $band->radius_km,
            'cod_enabled' => (bool) $band->cod_enabled,
            'online_enabled' => (bool) $band->online_enabled,
            'starts_at' => $band->starts_at?->format('H:i'),
            'ends_at' => $band->ends_at?->format('H:i'),
            'day_of_week' => $band->day_of_week,
        ];
    }

    private function bandMessage(ZoneTimeBand $band, string $fallback): string
    {
        if ($band->label !== null && trim((string) $band->label) !== '') {
            return (string) $band->label;
        }

        $end = $band->ends_at?->format('g:i A');

        return $end === null ? $fallback : $fallback.' ('.$fallback.' until '.$end.')';
    }
}
