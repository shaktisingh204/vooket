<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a registration does not carry a valid, unused OTP proving
 * control of the phone number being registered.
 */
class PhoneVerificationException extends RuntimeException {}
