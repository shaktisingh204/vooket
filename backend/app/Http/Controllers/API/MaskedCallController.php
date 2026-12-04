<?php

namespace App\Http\Controllers\API;

use App\Models\Order;
use App\Models\User;
use App\Services\Integration\MaskedCallService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * R4-11: initiate an anonymised Exotel masked IVR call between the two
 * parties of an order (customer / vendor / assigned delivery partner). Only
 * the proxy number, provider session id and TTL are returned — the real
 * phone numbers are never echoed back to clients.
 */
class MaskedCallController extends BaseController
{
    /**
     * POST /api/v1/orders/{order}/call
     *
     * The caller is the authenticated user; `$request->target` names which
     * party to dial (vendor / customer / delivery_partner). The response is
     * deliberately small and never includes the real phone numbers.
     */
    public function initiate(Order $order, Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            throw new HttpException(401, 'Authentication required.');
        }

        $data = $request->validate([
            'target' => ['required', 'string', 'in:vendor,customer,delivery_partner'],
        ]);

        $target = $data['target'];

        $customer = $order->user;
        $vendorUser = $order->vendor?->user;
        $partnerUser = $order->deliveryPartner?->user;

        // Only the three order participants may initiate a call — everyone
        // else, including other partners or customers, is rejected with 403.
        if (! $this->isParticipant($user, $customer, $vendorUser, $partnerUser)) {
            throw new HttpException(403, 'You are not a participant of this order.');
        }

        $callee = $this->resolveCallee($target, $customer, $vendorUser, $partnerUser);

        if ($callee === null) {
            throw new HttpException(404, 'That party is not available on this order.');
        }

        if ($callee->is($user)) {
            throw new HttpException(422, 'Cannot initiate a call to yourself.');
        }

        $session = app(MaskedCallService::class)->initiateForOrder($order, $user, $callee);

        return $this->success([
            'proxy_number' => $session->proxy_number,
            'session_id' => $session->provider_session_id,
            'expires_at' => optional($session->expires_at)->toIso8601String(),
        ]);
    }

    private function isParticipant(User $user, ?User $customer, ?User $vendorUser, ?User $partnerUser): bool
    {
        return ($customer !== null && $user->is($customer))
            || ($vendorUser !== null && $user->is($vendorUser))
            || ($partnerUser !== null && $user->is($partnerUser));
    }

    private function resolveCallee(string $target, ?User $customer, ?User $vendorUser, ?User $partnerUser): ?User
    {
        return match ($target) {
            'customer' => $customer,
            'vendor' => $vendorUser,
            'delivery_partner' => $partnerUser,
            default => null,
        };
    }
}
