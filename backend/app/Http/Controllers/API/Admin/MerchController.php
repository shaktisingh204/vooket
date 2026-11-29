<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\MerchOrder;
use App\Models\MerchProduct;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Admin CRUD for the Vooket merch catalog (R4-3): list / create / edit /
 * deactivate SKUs and list the orders placed against them.
 */
class MerchController extends BaseController
{
    public function products(): JsonResponse
    {
        $products = MerchProduct::query()->orderBy('name')->get();

        return $this->success(['products' => $products]);
    }

    public function storeProduct(Request $request): JsonResponse
    {
        $data = $this->validateProduct($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $product = MerchProduct::create($data);

        return $this->success(['product' => $product], 'Product created', 201);
    }

    public function updateProduct(Request $request, int $product): JsonResponse
    {
        $model = MerchProduct::find($product);
        if (! $model) {
            return $this->error('Product not found', null, 404);
        }

        $data = $this->validateProduct($request, $model);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $model->update($data);

        return $this->success(['product' => $model->fresh()]);
    }

    public function destroyProduct(int $product): JsonResponse
    {
        $model = MerchProduct::find($product);
        if (! $model) {
            return $this->error('Product not found', null, 404);
        }

        $model->update(['is_active' => false]);

        return $this->success(['product' => $model->fresh()], 'Product deactivated');
    }

    public function orders(Request $request): JsonResponse
    {
        $query = MerchOrder::query()->with('items')->latest();
        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }

        return $this->success([
            'orders' => $query->paginate((int) $request->integer('per_page', 25)),
        ]);
    }

    public function updateOrder(Request $request, int $order): JsonResponse
    {
        $model = MerchOrder::find($order);
        if (! $model) {
            return $this->error('Order not found', null, 404);
        }

        $data = Validator::make($request->all(), [
            'status' => 'sometimes|in:pending,paid,shipped,delivered,cancelled',
            'courier_name' => 'nullable|string|max:120',
            'courier_tracking_id' => 'nullable|string|max:120',
        ])->validate();

        if (($data['status'] ?? null) === MerchOrder::STATUS_SHIPPED && ! $model->shipped_at) {
            $data['shipped_at'] = now();
        }
        if (($data['status'] ?? null) === MerchOrder::STATUS_DELIVERED && ! $model->delivered_at) {
            $data['delivered_at'] = now();
        }

        $model->update($data);

        return $this->success(['order' => $model->fresh('items')]);
    }

    private function validateProduct(Request $request, ?MerchProduct $model = null): array|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'sku' => 'required|string|max:60|unique:merch_products,sku'.($model ? ','.$model->id : ''),
            'name' => 'required|string|max:160',
            'image_url' => 'nullable|string|max:500',
            'description' => 'nullable|string|max:2000',
            'price' => 'required|numeric|min:0',
            'stock' => 'required|integer|min:0',
            'is_first_time_free' => 'boolean',
            'for_party' => 'nullable|in:all,vendor,delivery_partner,driver',
            'is_active' => 'boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors()->toArray(), 422);
        }

        return $validator->validated();
    }
}
