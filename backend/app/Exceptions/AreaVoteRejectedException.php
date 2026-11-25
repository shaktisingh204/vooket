<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A "bring Vooket to my area" vote that cannot be recorded (the area is
 * already served, or a guest network hit its cap). The message is safe to
 * show the customer; `reason` is a stable code and `status` the HTTP status.
 */
class AreaVoteRejectedException extends RuntimeException
{
    public function __construct(string $message, public readonly string $reason, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
