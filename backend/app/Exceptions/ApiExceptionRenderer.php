<?php

namespace App\Exceptions;

use App\Support\SafeExceptionMessage;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Last line of defence for uncaught exceptions on JSON/API requests.
 *
 * Whenever details must be hidden (APP_DEBUG=false, or ANY production
 * environment even if APP_DEBUG was left on by mistake) clients only get the
 * standard error envelope with a generic message: never the exception
 * message, class, file, line or stack trace. Validation, authentication and
 * explicit HTTP responses keep Laravel's default rendering. Reporting/logging
 * is untouched, so the real exception still reaches the logs.
 */
class ApiExceptionRenderer
{
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! ($request->is('api/*') || $request->expectsJson())) {
            return null;
        }

        if (! $this->shouldHideDetails()) {
            return null;
        }

        if ($e instanceof ValidationException
            || $e instanceof AuthenticationException
            || $e instanceof HttpResponseException) {
            return null;
        }

        if ($e instanceof HttpExceptionInterface) {
            // Route-model binding failures surface as 404s whose message
            // names the Eloquent model class and key; hide that.
            if ($e->getPrevious() instanceof ModelNotFoundException) {
                return $this->envelope('The requested resource was not found.', $e->getStatusCode(), $e->getHeaders());
            }

            // With debug off Laravel already renders only the message; a
            // production box with debug accidentally on must not get a trace.
            if (! config('app.debug')) {
                return null;
            }

            $status = $e->getStatusCode();
            $message = $e->getMessage() !== '' ? $e->getMessage() : (Response::$statusTexts[$status] ?? 'Error');

            return $this->envelope($message, $status, $e->getHeaders());
        }

        return $this->envelope(SafeExceptionMessage::GENERIC, 500);
    }

    private function shouldHideDetails(): bool
    {
        return ! config('app.debug') || app()->isProduction();
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function envelope(string $message, int $status, array $headers = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => null,
        ], $status, $headers);
    }
}
