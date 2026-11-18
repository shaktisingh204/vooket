<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A ride action (accept, start, cancel, complete) was refused because the
 * ride or the driver is not in a state that allows it. Carries the HTTP
 * status the API should answer with; the message is user-facing.
 */
class RideActionException extends RuntimeException
{
    public function __construct(string $message, private int $status = 422)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }
}
