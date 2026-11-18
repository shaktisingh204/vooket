<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when a role-scoped OTP login (driver, delivery partner, vendor) does
 * not match an existing account with that role. Role logins never create
 * accounts.
 */
class AccountNotRegisteredException extends RuntimeException {}
