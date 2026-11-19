<?php

namespace App\Http\Controllers\API;

use App\Services\PaymentHistoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class PaymentHistoryController extends BaseController
{
    public function __construct(private PaymentHistoryService $history) {}

    /**
     * The signed-in customer's combined payment history (orders, rides and
     * wallet), newest first and paginated.
     *
     * GET /api/v1/payments/history?source=all|order|ride|wallet&page=1&per_page=20
     */
    public function index(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'source' => 'sometimes|in:all,'.implode(',', PaymentHistoryService::SOURCES),
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $page = $this->history->forUser(
            $request->user(),
            (string) $request->input('source', 'all'),
            (int) $request->input('per_page', 20),
            (int) $request->input('page', 1),
        );

        return $this->success($page);
    }
}
