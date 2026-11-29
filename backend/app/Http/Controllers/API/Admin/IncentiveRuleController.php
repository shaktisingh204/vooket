<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\IncentiveRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * R4-9c: partner incentive rules (admin). Create / edit the rules the
 * incentive award worker evaluates per partner per day.
 */
class IncentiveRuleController extends BaseController
{
    public function index(): JsonResponse
    {
        return $this->success(['rules' => IncentiveRule::query()->orderByDesc('effective_from')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $rule = IncentiveRule::create($data);

        return $this->success(['rule' => $rule], 'Rule created', 201);
    }

    public function update(Request $request, int $rule): JsonResponse
    {
        $model = IncentiveRule::find($rule);
        if (! $model) {
            return $this->error('Rule not found', null, 404);
        }
        $data = $this->validateData($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $model->update($data);

        return $this->success(['rule' => $model->fresh()]);
    }

    public function destroy(int $rule): JsonResponse
    {
        $model = IncentiveRule::find($rule);
        if (! $model) {
            return $this->error('Rule not found', null, 404);
        }
        $model->update(['is_active' => false]);

        return $this->success(['rule' => $model->fresh()]);
    }

    private function validateData(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:120',
            'effective_from' => 'required|date',
            'effective_until' => 'nullable|date|after_or_equal:effective_from',
            'zone_id' => 'nullable|integer|exists:zones,id',
            'service' => 'nullable|in:food,grocery,ride,all',
            'trigger' => 'required|in:'.implode(',', IncentiveRule::TRIGGERS),
            'threshold' => 'required|numeric|min:0',
            'bonus_amount' => 'required|numeric|min:0',
            'weather_multiplier' => 'nullable|numeric|min:0',
            'festival_multiplier' => 'nullable|numeric|min:0',
            'is_active' => 'boolean',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors()->toArray(), 422);
        }

        return $validator->validated();
    }
}
