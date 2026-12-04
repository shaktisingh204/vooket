<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\MaskedCallSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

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

        // Narrow by call participant: `caller_user_id` and `callee_user_id`
        // map straight onto their columns; both may be combined with the
        // date range below to scope an audit search.
        if ($callerUserId = $request->integer('caller_user_id')) {
            $query->where('caller_user_id', $callerUserId);
        }
        if ($calleeUserId = $request->integer('callee_user_id')) {
            $query->where('callee_user_id', $calleeUserId);
        }

        $from = $this->parseDate($request->input('from'));
        $to = $this->parseDate($request->input('to'));

        if ($from !== null && $to !== null) {
            $query->whereBetween('started_at', [$from->startOfDay(), $to->copy()->endOfDay()]);
        } elseif ($from !== null) {
            $query->where('started_at', '>=', $from->startOfDay());
        } elseif ($to !== null) {
            $query->where('started_at', '<=', $to->copy()->endOfDay());
        }

        return $this->success([
            'sessions' => $query->paginate((int) $request->integer('per_page', 25)),
        ]);
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
