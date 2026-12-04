<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\OrderRerouteAttempt;
use App\Services\OrderRerouteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * R4-7: admin console for the auto-reroute audit trail. Lists attempts with
 * filters, and confirms a candidate reroute so the order moves to the
 * selected vendor.
 */
class RerouteAttemptController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $query = OrderRerouteAttempt::query()
            ->with(['fromVendor', 'toVendor', 'order'])
            ->latest();

        if ($orderId = $request->input('order_id')) {
            $query->where('order_id', $orderId);
        }
        if ($reason = $request->input('reason')) {
            $query->where('reason', $reason);
        }
        if ($result = $request->input('result')) {
            $query->where('result', $result);
        }

        $perPage = (int) $request->input('per_page', 25);
        $perPage = max(1, min($perPage, 100));

        return $this->success(['attempts' => $query->paginate($perPage)]);
    }

    public function confirm(int $attemptId, OrderRerouteService $reroute): JsonResponse
    {
        $attempt = OrderRerouteAttempt::query()->findOrFail($attemptId);

        if ($attempt->result === OrderRerouteAttempt::RESULT_TRANSFERRED) {
            return $this->error('This reroute has already been confirmed.', null, 422);
        }

        if ($attempt->to_vendor_id === null) {
            return $this->error('No candidate vendor on this attempt.', null, 422);
        }

        try {
            $confirmed = $reroute->confirmTransfer($attempt);
        } catch (\Throwable $e) {
            report($e);

            return $this->error('Could not transfer the order.', null, 500);
        }

        return $this->success(['attempt' => $confirmed->load(['fromVendor', 'toVendor', 'order'])]);
    }
}
