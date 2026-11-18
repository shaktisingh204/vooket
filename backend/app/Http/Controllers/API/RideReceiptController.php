<?php

namespace App\Http\Controllers\API;

use App\Models\Payment;
use App\Models\Ride;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * C5: customer ride receipt. Built only from values persisted on the ride
 * (fare locked at booking / finalised at completion), never recomputed.
 */
class RideReceiptController extends BaseController
{
    public function show(Request $request, int|string $id): JsonResponse
    {
        $ride = Ride::where('user_id', $request->user()->id)
            ->with(['driver.user', 'driver.vehicleType', 'vehicleType', 'payments'])
            ->find($id);

        if (! $ride) {
            return $this->error('Ride not found', null, 404);
        }

        if ($ride->status !== Ride::STATUS_COMPLETED) {
            return $this->error('A receipt is available once the ride is completed', null, 422);
        }

        return $this->success($this->receipt($ride));
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(Ride $ride): array
    {
        $locked = $ride->meta['fare'] ?? [];
        $total = round((float) ($ride->final_fare ?? $ride->estimated_fare), 2);

        $durationMin = $ride->trip_started_at && $ride->trip_completed_at
            ? max(1, (int) round($ride->trip_started_at->diffInSeconds($ride->trip_completed_at) / 60))
            : (int) $ride->duration_min;

        /** @var Payment|null $payment */
        $payment = $ride->payments
            ->sortByDesc('id')
            ->first(fn (Payment $p) => in_array(strtolower((string) $p->status), ['paid', 'captured', 'success', 'successful', 'completed'], true))
            ?? $ride->payments->sortByDesc('id')->first();

        $driver = $ride->driver;

        return [
            'ride' => [
                'id' => $ride->id,
                'ride_number' => $ride->ride_number,
                'status' => $ride->status,
                'vehicle_type' => $ride->vehicleType?->name,
                'requested_at' => $ride->created_at?->toISOString(),
                'started_at' => $ride->trip_started_at?->toISOString(),
                'completed_at' => $ride->trip_completed_at?->toISOString(),
                'currency' => config('ride.currency', 'INR'),
            ],
            'fare_breakdown' => [
                'base' => (float) $ride->base_fare,
                'distance' => (float) $ride->distance_charge,
                'time' => (float) $ride->time_charge,
                'surge' => (float) $ride->surge_amount,
                'surge_multiplier' => (float) $ride->surge_multiplier,
                'night' => (float) ($locked['night_charge'] ?? 0),
                'fees' => round((float) $ride->booking_fee + (float) $ride->platform_fee, 2),
                'waiting' => (float) $ride->waiting_charge,
                'tip' => (float) $ride->tip_amount,
                'tax' => (float) $ride->tax_amount,
                'discount' => (float) $ride->discount_amount,
                'total' => $total,
            ],
            'payment' => [
                'method' => $ride->payment_method,
                'status' => $ride->payment_status,
                'wallet_used' => (float) $ride->wallet_used,
                'payment_number' => $payment?->payment_number,
                'paid_at' => ($payment?->paid_at ?? $payment?->verified_at)?->toISOString(),
            ],
            'driver' => $driver ? [
                'name' => $driver->user?->name ?: 'Driver',
                'rating' => $driver->rating !== null ? (float) $driver->rating : null,
                'vehicle' => [
                    'type' => $driver->vehicleType?->name ?? $ride->vehicleType?->name,
                    'number' => $driver->vehicle_number,
                    'model' => $driver->vehicle_model,
                    'color' => $driver->vehicle_color,
                ],
            ] : null,
            'pickup' => [
                'address' => $ride->pickup_address,
                'latitude' => (float) $ride->pickup_latitude,
                'longitude' => (float) $ride->pickup_longitude,
            ],
            'drop' => [
                'address' => $ride->destination_address,
                'latitude' => (float) $ride->destination_latitude,
                'longitude' => (float) $ride->destination_longitude,
            ],
            'distance_km' => (float) $ride->distance_km,
            'duration_min' => $durationMin,
        ];
    }
}
