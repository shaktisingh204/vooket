<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\MaskedCallSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * R4-11: read-only log of masked IVR call sessions for admin (phone
 * numbers stay hidden by the model's $hidden list).
 */
class MaskedCallController extends BaseController
{
    public function index(Request $request): JsonResponse
    {
        $query = MaskedCallSession::query()->latest();
        if ($status = $request->string('status')->toString()) {
            $query->where('status', $status);
        }
        if ($provider = $request->string('provider')->toString()) {
            $query->where('provider', $provider);
        }
        if ($orderId = $request->integer('order_id')) {
            $query->where('order_id', $orderId);
        }

        return $this->success([
            'sessions' => $query->paginate((int) $request->integer('per_page', 25)),
        ]);
    }
}
