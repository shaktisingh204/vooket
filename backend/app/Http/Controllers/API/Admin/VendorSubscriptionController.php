<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\VendorSubscription;
use App\Models\VendorSubscriptionPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * R4-4 subscription catalogue + active subscription list for admin.
 */
class VendorSubscriptionController extends BaseController
{
    public function plans(): JsonResponse
    {
        return $this->success(['plans' => VendorSubscriptionPlan::query()->orderBy('monthly_price')->get()]);
    }

    public function storePlan(Request $request): JsonResponse
    {
        $data = $this->validatePlan($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $data['slug'] ??= Str::slug($data['name']);
        $plan = VendorSubscriptionPlan::create($data);

        return $this->success(['plan' => $plan], 'Plan created', 201);
    }

    public function updatePlan(Request $request, int $plan): JsonResponse
    {
        $model = VendorSubscriptionPlan::find($plan);
        if (! $model) {
            return $this->error('Plan not found', null, 404);
        }

        $data = $this->validatePlan($request, $model);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $model->update($data);

        return $this->success(['plan' => $model->fresh()]);
    }

    public function destroyPlan(int $plan): JsonResponse
    {
        $model = VendorSubscriptionPlan::find($plan);
        if (! $model) {
            return $this->error('Plan not found', null, 404);
        }
        $model->update(['is_active' => false]);

        return $this->success(['plan' => $model->fresh()]);
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $query = VendorSubscription::query()->with('plan', 'vendor')->latest();
        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }

        return $this->success([
            'subscriptions' => $query->paginate((int) $request->integer('per_page', 25)),
        ]);
    }

    private function validatePlan(Request $request, ?VendorSubscriptionPlan $model = null): array|JsonResponse
    {
        $slugRule = 'nullable|string|max:60|unique:vendor_subscription_plans,slug'.($model ? ','.$model->id : '');
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:120',
            'slug' => $slugRule,
            'monthly_price' => 'required|numeric|min:0',
            'annual_price' => 'nullable|numeric|min:0',
            'features' => 'nullable|array',
            'is_active' => 'boolean',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors()->toArray(), 422);
        }

        return $validator->validated();
    }
}
