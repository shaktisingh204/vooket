<?php

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * A Vooket Gold purchase, grant or cancellation that cannot go ahead. The
 * message is safe to show the customer or admin; `reason` is a stable code
 * the apps branch on (e.g. insufficient_wallet_balance opens "Add money").
 */
class MembershipException extends InvalidArgumentException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(string $message, public readonly string $reason = 'membership_rule', public readonly array $context = [])
    {
        parent::__construct($message);
    }
}
