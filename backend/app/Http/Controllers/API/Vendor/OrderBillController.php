<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Http\Requests\API\Vendor\OrderBillRequest;
use App\Models\Order;
use App\Models\Vendor;
use App\Services\OrderBillService;
use App\Support\VendorOrderAlertSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Printable order bills (A4 and 58mm / 80mm thermal) and the new-order ring
 * settings for the vendor panel and vendor app.
 *
 * A vendor (or their dark store staff, via ResolveVendorContext) can only
 * print bills of their own orders that are visible to them: the same
 * ownership scope as the vendor order list and detail.
 */
class OrderBillController extends BaseController
{
    public function __construct(private OrderBillService $bills) {}

    /**
     * GET /vendor/orders/{id}/bill - the bill as HTML (print from the
     * browser) or as a PDF.
     */
    public function show(OrderBillRequest $request, int $id): Response
    {
        $order = $this->ownedOrder($request, $id);

        if ($order instanceof JsonResponse) {
            return $order;
        }

        return $this->bills->response($order, $request->billOptions());
    }

    /**
     * POST /vendor/orders/{id}/bill/link - a short-lived signed link to the
     * bill, for the vendor app to open in the system browser (which cannot
     * send the bearer token).
     */
    public function link(OrderBillRequest $request, int $id): JsonResponse
    {
        $order = $this->ownedOrder($request, $id);

        if ($order instanceof JsonResponse) {
            return $order;
        }

        return $this->success($this->bills->signedLink($order, $request->billOptions()), 'Bill link created');
    }

    /**
     * GET /vendor-bills/{id} (signed) - the bill behind a link issued by
     * {@see link()}. The signature covers the order and its vendor, and the
     * order must still belong to that vendor and be visible to them.
     */
    public function signed(OrderBillRequest $request, int $id): Response
    {
        $order = Order::where('vendor_id', (int) $request->query('vendor'))
            ->visibleToVendor()
            ->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        return $this->bills->response($order, $request->billOptions());
    }

    /**
     * GET /vendor/order-alerts/settings - how long a new order rings.
     */
    public function alertSettings(): JsonResponse
    {
        return $this->success([
            'ring_minutes' => VendorOrderAlertSettings::ringMinutes(),
            'thermal_widths' => OrderBillService::THERMAL_WIDTHS,
        ]);
    }

    private function ownedOrder(Request $request, int $id): Order|JsonResponse
    {
        /** @var Vendor|null $vendor */
        $vendor = $request->user()->vendor;

        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $order = Order::where('vendor_id', $vendor->id)->visibleToVendor()->find($id);

        if (! $order) {
            return $this->error('Order not found', null, 404);
        }

        return $order;
    }
}
