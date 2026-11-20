<?php

namespace App\Http\Controllers\API;

use App\Services\CodCancellationRuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in customer's own payment options, so checkout and ride booking
 * can hide cash on delivery / cash rides (with the reason) before the server
 * refuses them.
 */
class PaymentPermissionController extends BaseController
{
    public function show(Request $request, CodCancellationRuleService $rule): JsonResponse
    {
        return $this->success($rule->statusFor($request->user()));
    }
}
