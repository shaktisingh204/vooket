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
 * and drivers. Refused when the feature is off, when the customer has not
 * agreed to share it (live_location_consent) or nothing is active, so a
 * customer is never tracked without consent or outside an order.
 *
 * GET / PUT /customer/location/consent read and change that consent (the
 * first-time prompt on a tracking screen and the profile setting), and
 * DELETE /customer/location ("Stop" on the sharing indicator) forgets the
 * last reported position.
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

        if ($user->live_location_consent !== true) {
            return $this->error('Allow live location sharing first.', ['reason' => 'consent_required'], 403);
        }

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

    /**
     * GET /customer/location/consent: `consent` is null until the customer
     * has answered the prompt.
     */
    public function consent(Request $request): JsonResponse
    {
        return $this->success($this->consentPayload($request->user()));
    }

    /**
     * PUT /customer/location/consent {allow: bool}. Withdrawing consent also
     * forgets the last reported position.
     */
    public function updateConsent(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'allow' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        /** @var User $user */
        $user = $request->user();
        $allow = $request->boolean('allow');

        $user->forceFill([
            'live_location_consent' => $allow,
            'live_location_consent_at' => now(),
        ]);

        if (! $allow) {
            $this->forgetPosition($user);
        }

        $user->save();

        return $this->success(
            $this->consentPayload($user),
            $allow ? 'Live location sharing allowed' : 'Live location sharing turned off'
        );
    }

    /**
     * DELETE /customer/location: the customer stopped sharing for the current
     * order or ride; the admin map stops showing the last position.
     */
    public function destroy(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->forgetPosition($user);
        $user->save();

        return $this->success(null, 'Live location sharing stopped');
    }

    /**
     * @return array{consent: bool|null, consented_at: string|null, enabled: bool}
     */
    private function consentPayload(User $user): array
    {
        return [
            'consent' => $user->live_location_consent,
            'consented_at' => $user->live_location_consent_at?->toIso8601String(),
            'enabled' => (bool) config('tracking.customer_live_location.enabled', true),
        ];
    }

    private function forgetPosition(User $user): void
    {
        $user->forceFill([
            'live_latitude' => null,
            'live_longitude' => null,
            'live_location_accuracy' => null,
            'live_location_at' => null,
        ]);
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
