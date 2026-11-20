<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * An admin credential action (reset link / temporary password) that cannot
 * be carried out for this account. The HTTP status travels with it.
 */
class AccountCredentialException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
