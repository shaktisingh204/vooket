<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a customer, driver or partner tries to pay online (card / UPI /
 * net banking, or a wallet top-up) while no real payment gateway is
 * configured. The mock gateway is only usable in local/testing, so in every
 * other environment the request is refused instead of being "paid" by the
 * mock provider. Clients key their "online payment not configured" state off
 * the REASON code in the error envelope.
 */
class OnlinePaymentUnavailableException extends RuntimeException
{
    public const REASON = 'online_payment_unavailable';

    public function __construct(string $message = 'Online payment is not configured yet. Please pay with cash or your wallet.')
    {
        parent::__construct($message);
    }

    /**
     * Error-envelope `errors` block shared by every endpoint that refuses an
     * online payment.
     *
     * @return array{reason: list<string>}
     */
    public static function errors(): array
    {
        return ['reason' => [self::REASON]];
    }
}
