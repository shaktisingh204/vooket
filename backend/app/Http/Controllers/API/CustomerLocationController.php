<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\API\Admin\LiveMapController;
use App\Http\Controllers\API\Admin\RideManagementController;
use App\Models\Order;
use App\Models\Ride;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * POST /customer/location: the ordering customer's device position, sent by
 * the customer apps from the tracking screens while an order or ride is
 * active, so operations can see it on the admin live map next to partners
 * and drivers. Refused when the feature is off or nothing is active, so a
 * customer is never tracked outside an order.
 */
class CustomerLocationController extends BaseController
{
    public function update(Request $request): JsonResponse
    {
        if (! config('tracking.customer_live_location.enabled', true)) {
            return $this->error('Live location sharing is switched off.', ['reason' => 'disabled'], 403);
        }

        $validator = Validator::make($request->all(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0|max:100000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        /** @var User $user */
        $user = $request->user();

        if (! $this->hasActiveOrderOrRide($user)) {
            return $this->error('Location is shared only while an order or ride is active.', ['reason' => 'no_active_order'], 409);
        }

        $data = $validator->validated();
        $user->forceFill([
            'live_latitude' => round((float) $data['latitude'], 7),
            'live_longitude' => round((float) $data['longitude'], 7),
            'live_location_accuracy' => isset($data['accuracy']) ? round((float) $data['accuracy'], 2) : null,
            'live_location_at' => now(),
        ])->save();

        return $this->success(['recorded_at' => $user->live_location_at?->toIso8601String()], 'Location updated');
    }

    private function hasActiveOrderOrRide(User $user): bool
    {
        $orderStatuses = LiveMapController::ACTIVE_ORDER_STATUSES;

        return Order::query()
            ->where('user_id', $user->id)
            ->whereIn('status', [...$orderStatuses, ...array_map('strtolower', $orderStatuses)])
            ->exists()
            || Ride::query()
                ->where('user_id', $user->id)
                ->whereIn('status', RideManagementController::ACTIVE_STATUSES)
                ->exists();
    }
}
