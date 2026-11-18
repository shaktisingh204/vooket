<?php

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * A customer cart / order request broke a business rule (store closed, vendor
 * not approved, invalid variant or add-on, not enough stock). The message is
 * written for the customer and is returned as a 422.
 */
class OrderRuleException extends InvalidArgumentException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(string $message, public readonly string $reason = 'order_rule', public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
