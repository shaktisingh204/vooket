<?php

namespace App\Support;

use ErrorException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\ValidationException;
use PDOException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Decides whether an exception's message is safe to show to an API client.
 *
 * Messages are user-facing only for the application's own exception classes
 * (InsufficientStockException, ...), validation exceptions, generic exceptions raised by the
 * application's own code (a service's `throw new RuntimeException('Ride not
 * found')`) and HTTP exceptions. Anything raised inside the framework, a vendor SDK, the database
 * driver or the PHP engine (QueryException SQL, TypeError, file paths,
 * provider responses, ...) is replaced by a generic message.
 */
class SafeExceptionMessage
{
    public const GENERIC = 'Something went wrong. Please try again later.';

    public static function isUserFacing(Throwable $e): bool
    {
        if ($e instanceof HttpExceptionInterface) {
            return true;
        }

        // A ValidationException's message is the first validation error, which
        // is written for the end user. It is built inside the framework
        // (ValidationException::withMessages(), Validator::validate()), so the
        // file-based check below would wrongly treat it as internal.
        if ($e instanceof ValidationException) {
            return true;
        }

        if ($e instanceof \Error || $e instanceof PDOException || $e instanceof ErrorException) {
            return false;
        }

        if ($e->getMessage() === '') {
            return false;
        }

        // The application's own exception classes are intentionally user-facing.
        if (str_starts_with($e::class, 'App\\')) {
            return true;
        }

        // Generic SPL/base exceptions are user-facing only when our own code
        // raised them; the same classes thrown inside vendor code can carry
        // paths, hosts or provider payloads.
        return str_starts_with($e->getFile(), app_path().DIRECTORY_SEPARATOR);
    }

    /**
     * The exception's message when it is user-facing, otherwise $fallback.
     */
    public static function for(Throwable $e, string $fallback = self::GENERIC): string
    {
        if (self::isUserFacing($e)) {
            return $e->getMessage();
        }

        if ($e instanceof ModelNotFoundException) {
            return 'The requested resource was not found.';
        }

        return $fallback;
    }
}
