<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Explicit grocery fulfilment steps (picking -> packing -> packed) for the
 * vendor panel and dark store staff.
 *
 * Each action runs through the regular vendor status endpoint, so the same
 * locking, state-machine validation, stage timestamps (picking_at,
 * packing_at, packed_at) and status history apply.
 */
class OrderFulfilmentController extends BaseController
{
    public function picking(Request $request, int $id): JsonResponse
    {
        return $this->advance($request, $id, 'picking');
    }

    public function packing(Request $request, int $id): JsonResponse
    {
        return $this->advance($request, $id, 'packing');
    }

    public function packed(Request $request, int $id): JsonResponse
    {
        return $this->advance($request, $id, 'packed');
    }

    private function advance(Request $request, int $id, string $status): JsonResponse
    {
        $vendor = $request->user()->vendor;
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $order = Order::where('vendor_id', $vendor->id)->find($id);
        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        if ($order->order_type !== 'grocery') {
            return $this->error('Picking and packing apply to grocery orders only.', null, 422);
        }

        $request->merge(['status' => $status]);

        return app(OrderController::class)->updateStatus($request, $id);
    }
}
