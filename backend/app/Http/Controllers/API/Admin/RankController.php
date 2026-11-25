<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Services\CustomerLevelService;
use App\Services\DeliveryPartnerRankService;
use App\Services\DriverRankService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Admin "Ranks" section: customer ranks (customer_level_tiers), delivery
 * partner ranks and rider (ride driver) ranks, plus pinning a partner's or
 * driver's rank. Ranks are a loyalty feature (loyalty.view /
 * loyalty.update); pinning a partner or driver rank is an account change
 * (delivery_partners.update / drivers.update).
 */
class RankController extends BaseController
{
    public function __construct(
        private CustomerLevelService $customerLevels,
        private DeliveryPartnerRankService $partnerRanks,
        private DriverRankService $driverRanks,
    ) {}

    public function index(): JsonResponse
    {
        return $this->success([
            'customer' => [
                'tiers' => $this->customerLevels->tiers()->values(),
            ],
            'delivery_partner' => [
                'tiers' => $this->partnerRanks->tiers()->values(),
                'on_time_minutes' => $this->partnerRanks->onTimeMinutes(),
            ],
            'driver' => [
                'tiers' => $this->driverRanks->tiers()->values(),
            ],
        ]);
    }

    public function updateCustomer(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tiers' => 'required|array|min:1|max:'.CustomerLevelService::MAX_TIERS,
            'tiers.*.slug' => 'required|string|max:30|regex:/^[a-z0-9_]+$/',
            'tiers.*.name' => 'required|string|max:50',
            'tiers.*.min_completed' => 'required|integer|min:0|max:1000000',
            'tiers.*.min_spend' => 'required|numeric|min:0|max:100000000',
            'tiers.*.benefits' => 'sometimes|nullable|array|max:10',
            'tiers.*.benefits.*' => 'nullable|string|max:120',
            'tiers.*.color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            // Rank benefits applied in pricing and support.
            'tiers.*.discount_percent' => 'sometimes|numeric|min:0|max:50',
            'tiers.*.max_discount' => 'sometimes|nullable|numeric|min:0|max:100000',
            'tiers.*.free_delivery_min_order' => 'sometimes|nullable|numeric|min:0|max:1000000',
            'tiers.*.priority_support' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $tiers = $this->customerLevels->replaceTiers(array_values($request->input('tiers')), $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success($tiers->values(), 'Customer ranks updated');
    }

    public function updateDeliveryPartner(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tiers' => 'required|array|min:1|max:'.DeliveryPartnerRankService::MAX_TIERS,
            'tiers.*.slug' => 'required|string|max:30|regex:/^[a-z0-9_]+$/',
            'tiers.*.name' => 'required|string|max:50',
            'tiers.*.min_deliveries' => 'required|integer|min:0|max:1000000',
            'tiers.*.min_rating' => 'required|numeric|min:0|max:5',
            'tiers.*.min_on_time_percent' => 'required|numeric|min:0|max:100',
            'tiers.*.incentive_percent' => 'sometimes|numeric|min:0|max:50',
            'tiers.*.dispatch_priority' => 'sometimes|integer|min:0|max:100',
            'tiers.*.benefits' => 'sometimes|nullable|array|max:10',
            'tiers.*.benefits.*' => 'nullable|string|max:120',
            'tiers.*.color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'on_time_minutes' => 'sometimes|nullable|integer|min:5|max:240',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $tiers = $this->partnerRanks->replaceTiers(
                array_values($request->input('tiers')),
                $request->filled('on_time_minutes') ? $request->integer('on_time_minutes') : null,
                $request->user(),
            );
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success([
            'tiers' => $tiers->values(),
            'on_time_minutes' => $this->partnerRanks->onTimeMinutes(),
        ], 'Delivery partner ranks updated');
    }

    public function overrideDeliveryPartner(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'rank' => ['present', 'nullable', 'string', Rule::exists('delivery_partner_rank_tiers', 'slug')],
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $partner = DeliveryPartner::find($id);
        if (! $partner) {
            return $this->error('Delivery partner not found', null, 404);
        }

        try {
            $this->partnerRanks->override($partner, $request->input('rank'), $request->user(), (string) $request->input('reason'));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success($this->partnerRanks->rankOf($partner->fresh()), 'Delivery partner rank updated');
    }

    public function updateDriver(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'tiers' => 'required|array|min:1|max:'.DriverRankService::MAX_TIERS,
            'tiers.*.slug' => 'required|string|max:30|regex:/^[a-z0-9_]+$/',
            'tiers.*.name' => 'required|string|max:50',
            'tiers.*.min_rides' => 'required|integer|min:0|max:1000000',
            'tiers.*.min_rating' => 'required|numeric|min:0|max:5',
            'tiers.*.min_acceptance_percent' => 'required|numeric|min:0|max:100',
            'tiers.*.max_cancellation_percent' => 'required|numeric|min:0|max:100',
            'tiers.*.incentive_percent' => 'sometimes|numeric|min:0|max:50',
            'tiers.*.dispatch_priority' => 'sometimes|integer|min:0|max:100',
            'tiers.*.benefits' => 'sometimes|nullable|array|max:10',
            'tiers.*.benefits.*' => 'nullable|string|max:120',
            'tiers.*.color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        try {
            $tiers = $this->driverRanks->replaceTiers(array_values($request->input('tiers')), $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success(['tiers' => $tiers->values()], 'Rider ranks updated');
    }

    public function overrideDriver(Request $request, int $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'rank' => ['present', 'nullable', 'string', Rule::exists('driver_rank_tiers', 'slug')],
            'reason' => 'required|string|min:5|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $driver = Driver::find($id);
        if (! $driver) {
            return $this->error('Driver not found', null, 404);
        }

        try {
            $this->driverRanks->override($driver, $request->input('rank'), $request->user(), (string) $request->input('reason'));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), null, 422);
        }

        return $this->success($this->driverRanks->rankOf($driver->fresh()), 'Driver rank updated');
    }
}
