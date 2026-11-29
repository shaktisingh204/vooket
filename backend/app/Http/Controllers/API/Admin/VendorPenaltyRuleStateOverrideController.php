<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\VendorPenaltyRule;
use App\Models\VendorPenaltyRuleStateOverride;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * R4-2b: admin manages per-state overrides of a vendor penalty rule's
 * amount, so a single rule can carry different penalty values across
 * Indian states.
 */
class VendorPenaltyRuleStateOverrideController extends BaseController
{
    public function index(int $rule): JsonResponse
    {
        if (! VendorPenaltyRule::query()->whereKey($rule)->exists()) {
            return $this->error('Rule not found', null, 404);
        }

        return $this->success([
            'overrides' => VendorPenaltyRuleStateOverride::query()
                ->with('state')
                ->where('rule_id', $rule)
                ->orderBy('state_id')
                ->get(),
        ]);
    }

    public function upsert(Request $request, int $rule): JsonResponse
    {
        if (! VendorPenaltyRule::query()->whereKey($rule)->exists()) {
            return $this->error('Rule not found', null, 404);
        }

        $validator = Validator::make($request->all(), [
            'state_id' => 'required|integer|exists:states,id',
            'amount' => 'required|numeric|min:0',
            'is_active' => 'boolean',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors()->toArray(), 422);
        }
        $data = $validator->validated();

        $row = VendorPenaltyRuleStateOverride::updateOrCreate(
            ['rule_id' => $rule, 'state_id' => $data['state_id']],
            [
                'amount' => $data['amount'],
                'is_active' => $data['is_active'] ?? true,
                'updated_by' => $request->user()?->id,
            ],
        );

        return $this->success(['override' => $row->fresh('state')]);
    }

    public function destroy(int $rule, int $override): JsonResponse
    {
        $row = VendorPenaltyRuleStateOverride::query()
            ->where('rule_id', $rule)
            ->whereKey($override)
            ->first();
        if (! $row) {
            return $this->error('Override not found', null, 404);
        }
        $row->delete();

        return $this->success(null, 'Override removed');
    }
}
