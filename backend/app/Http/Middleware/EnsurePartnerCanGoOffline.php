<?php

namespace App\Http\Middleware;

use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\PartnerShiftBooking;
use App\Services\PartnerShiftService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * R4-9b: block a booked partner / driver from going offline during their
 * shift window unless an admin has approved the request. Going online is
 * always allowed.
 */
class EnsurePartnerCanGoOffline
{
    public function __construct(private readonly PartnerShiftService $shifts) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Short-circuit: any request that asks to go online (or omits the
        // field but the toggle will land on online) passes through. The
        // offline gate only fires when the client explicitly asks for
        // online=false.
        if (! $request->has('online') || $request->boolean('online') === true) {
            return $next($request);
        }

        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $partner = DeliveryPartner::where('user_id', $user->id)->first();

        if ($partner !== null) {
            if (! $this->shifts->canGoOffline($partner, PartnerShiftBooking::PARTY_DELIVERY_PARTNER)) {
                abort(403, 'offline_requires_admin_approval');
            }

            return $next($request);
        }

        $driver = Driver::where('user_id', $user->id)->first();

        if ($driver !== null) {
            if (! $this->shifts->canGoOffline($driver, PartnerShiftBooking::PARTY_DRIVER)) {
                abort(403, 'offline_requires_admin_approval');
            }
        }

        return $next($request);
    }
}
