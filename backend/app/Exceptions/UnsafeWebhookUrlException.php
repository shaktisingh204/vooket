<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when an outbound webhook target is not a public HTTPS endpoint
 * (wrong scheme, unresolvable host, or a private/loopback/link-local/
 * metadata address). Prevents server-side request forgery.
 */
class UnsafeWebhookUrlException extends RuntimeException
{
    //
}
