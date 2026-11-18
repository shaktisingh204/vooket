<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when an access token cannot be rotated (unknown, revoked, past the
 * refresh window, or the account is no longer active).
 */
class TokenRefreshException extends RuntimeException {}
