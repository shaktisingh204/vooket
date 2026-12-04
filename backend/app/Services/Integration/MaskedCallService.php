<?php

namespace App\Services\Integration;

use App\Models\MaskedCallSession;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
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

        // Guard against runaway calling: every POST /orders/{order}/call is
        // counted against a per-order bucket so neither customer nor partner
        // can hammer the provider (and rack up charges).
        $this->enforceRateLimit($order);

        $provider = config('services.masked_call.provider', 'stub');
        $driver = $this->driver($provider);

        $session = $driver->connect($callerNumber, $calleeNumber);

        $ttl = (int) config('exotel.proxy_ttl_seconds', 600);
        $expiresAt = Carbon::now()->addSeconds($ttl);

        $model = MaskedCallSession::create([
            'order_id' => $order->id,
            'caller_user_id' => $caller->id,
            'callee_user_id' => $callee->id,
            'provider' => $provider,
            'provider_session_id' => $session['session_id'] ?? null,
            'proxy_number' => $session['proxy_number'] ?? null,
            // Real numbers are persisted server-side only and $hidden on the
            // model, so API responses can never echo them back to clients.
            'caller_number' => $callerNumber,
            'callee_number' => $calleeNumber,
            'status' => MaskedCallSession::STATUS_INITIATED,
        ]);

        // Transient attribute: the proxy number's validity window is reported
        // back to the caller without needing a new schema column.
        $model->expires_at = $expiresAt;

        return $model;
    }

    /**
     * Throttle masked-call initiations per order to a small burst per window.
     * The 6th initiate within the window fails with HTTP 429, matching the
     * API contract documented in the MaskedCallController.
     */
    private function enforceRateLimit(Order $order): void
    {
        $max = (int) config('exotel.rate_limit.max_attempts', 5);
        $decay = (int) config('exotel.rate_limit.decay_seconds', 600);
        $key = 'masked-call:order:'.$order->getKey();

        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new ThrottleRequestsException(
                'Too many call attempts for this order; please wait before trying again.'
            );
        }

        RateLimiter::hit($key, $decay);
    }

    private function driver(string $provider): MaskedCallDriver
    {
        return match ($provider) {
            'exotel' => app(ExotelMaskedCallDriver::class),
            default => app(StubMaskedCallDriver::class),
        };
    }
}
