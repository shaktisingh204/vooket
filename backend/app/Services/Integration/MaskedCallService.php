<?php

namespace App\Services\Integration;

use App\Models\MaskedCallSession;
use App\Models\Order;
use App\Models\User;
use RuntimeException;

/**
 * R4-11: provider-agnostic masked-call abstraction. Returns a stubbed proxy
 * number when no provider is configured so dev/CI never fail; real traffic
 * goes through {@see ExotelMaskedCallDriver} once an Exotel account is
 * provisioned and the EXOTEL_* env vars are set.
 */
class MaskedCallService
{
    public function initiateForOrder(Order $order, User $caller, User $callee): MaskedCallSession
    {
        $callerNumber = $caller->phone;
        $calleeNumber = $callee->phone;

        if ($callerNumber === null || $calleeNumber === null) {
            throw new RuntimeException('Both parties must have a phone number to initiate a masked call.');
        }

        $provider = config('services.masked_call.provider', 'stub');
        $driver = $this->driver($provider);

        $session = $driver->connect($callerNumber, $calleeNumber);

        return MaskedCallSession::create([
            'order_id' => $order->id,
            'caller_user_id' => $caller->id,
            'callee_user_id' => $callee->id,
            'provider' => $provider,
            'provider_session_id' => $session['session_id'] ?? null,
            'proxy_number' => $session['proxy_number'] ?? null,
            'caller_number' => $callerNumber,
            'callee_number' => $calleeNumber,
            'status' => MaskedCallSession::STATUS_INITIATED,
        ]);
    }

    private function driver(string $provider): MaskedCallDriver
    {
        return match ($provider) {
            'exotel' => app(ExotelMaskedCallDriver::class),
            default => app(StubMaskedCallDriver::class),
        };
    }
}
