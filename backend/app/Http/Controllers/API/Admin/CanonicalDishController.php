<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\CanonicalDish;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * R4-7: admin CRUD for the canonical-dish dictionary that lets the
 * reroute service recognise the same dish across different restaurants.
 */
class CanonicalDishController extends BaseController
{
    public function index(): JsonResponse
    {
        return $this->success(['dishes' => CanonicalDish::query()->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateData($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $dish = CanonicalDish::create($data);

        return $this->success(['dish' => $dish], 'Dish created', 201);
    }

    public function update(Request $request, int $dish): JsonResponse
    {
        $model = CanonicalDish::find($dish);
        if (! $model) {
            return $this->error('Dish not found', null, 404);
        }
        $data = $this->validateData($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $model->update($data);

        return $this->success(['dish' => $model->fresh()]);
    }

    public function destroy(int $dish): JsonResponse
    {
        $model = CanonicalDish::find($dish);
        if (! $model) {
            return $this->error('Dish not found', null, 404);
        }
        $model->delete();

        return $this->success(null, 'Dish removed');
    }

    private function validateData(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:160',
            'category_id' => 'nullable|integer|exists:categories,id',
            'veg_type' => 'required|in:'.implode(',', CanonicalDish::VEG_TYPES),
            'description' => 'nullable|string|max:1000',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors()->toArray(), 422);
        }

        return $validator->validated();
    }
}
