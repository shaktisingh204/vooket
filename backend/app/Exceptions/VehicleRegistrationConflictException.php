<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The vehicle registration number is already owned by another driver
 * (detected up front or by the vehicles.registration_number unique index
 * when two saves race).
 */
class VehicleRegistrationConflictException extends RuntimeException
{
    public function __construct(public readonly string $registrationNumber)
    {
        parent::__construct('This vehicle number is already registered to another driver.', 422);
    }
}
