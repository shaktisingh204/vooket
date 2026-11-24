<?php

namespace App\Http\Controllers\API;

use App\Exceptions\MembershipException;
use App\Models\MembershipPlan;
use App\Services\GoldMembershipService;
use App\Services\Maps\ZoneService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Customer Vooket Gold: the home strip, the Membership screen (rank, rank
 * chart, plans) and buying a plan with the wallet. Online payment goes
 * through the existing wallet top-up flow first.
 */
class MembershipController extends BaseController
{
    public function __construct(
        private GoldMembershipService $gold,
        private ZoneService $zones,
    ) {}

    /**
     * Public: "FREE delivery with Gold above ₹49 at your location" when a
     * plan with free delivery runs in the zone at the given point.
     */
    public function strip(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), $this->locationRules());
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        return $this->success($this->gold->stripForZone($this->zoneId($request)));
    }

    public function show(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), $this->locationRules());
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        return $this->success($this->gold->overview($request->user(), $this->zoneId($request)));
    }

    public function purchase(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'plan_id' => 'required|integer',
            'payment_method' => 'sometimes|in:wallet',
            'idempotency_key' => 'sometimes|nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $plan = MembershipPlan::query()->where('is_active', true)->find($request->integer('plan_id'));
        if (! $plan) {
            return $this->error('This plan is not available.', null, 404);
        }

        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');

        try {
            $membership = $this->gold->purchase($request->user(), $plan, $key ? (string) $key : null);
        } catch (MembershipException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => null,
                'reason' => $e->reason,
                'context' => $e->context,
            ], 422);
        }

        return $this->success([
            'membership' => $this->gold->membershipPayload($membership),
        ], GoldMembershipService::BRAND.' is active', 201);
    }

    /**
     * @return array<string, string>
     */
    private function locationRules(): array
    {
        return [
            'latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180',
            'service' => 'sometimes|nullable|in:food,grocery',
        ];
    }

    private function zoneId(Request $request): ?int
    {
        if (! $request->filled('latitude') || ! $request->filled('longitude')) {
            return null;
        }

        return $this->zones->resolve(
            (float) $request->query('latitude'),
            (float) $request->query('longitude'),
            (string) ($request->query('service') ?: 'food'),
        )?->id;
    }
}
