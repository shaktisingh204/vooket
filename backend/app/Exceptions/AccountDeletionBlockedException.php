<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Self-service account deletion is not possible yet (active work, money in
 * the wallet, or an operational role that must be closed by support).
 */
class AccountDeletionBlockedException extends RuntimeException
{
    public function __construct(string $message, private readonly string $reasonCode = 'deletion_blocked')
    {
        parent::__construct($message);
    }

    public function reasonCode(): string
    {
        return $this->reasonCode;
    }
}
