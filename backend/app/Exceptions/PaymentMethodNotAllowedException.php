<?php

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * The customer chose a payment method an admin (or an automatic rule) has
 * disabled on their account. The message is written for the customer and is
 * returned as a 422 with `reason` = cod_disabled | online_payment_disabled.
 */
class PaymentMethodNotAllowedException extends InvalidArgumentException
{
    public function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    /**
     * @return array{reason: list<string>}
     */
    public function errors(): array
    {
        return ['reason' => [$this->reason]];
    }
}
