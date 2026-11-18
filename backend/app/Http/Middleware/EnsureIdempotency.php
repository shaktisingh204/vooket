<?php

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Honour an `Idempotency-Key` header on mutating endpoints (C7).
 *
 * The first request with a given key (per user + route) runs normally and a
 * successful (2xx) response is stored. Replays with the same key and payload
 * get the stored response back without re-running the action; the same key
 * with a different payload is rejected, and a replay while the first request
 * is still running gets a 409. Failed (non-2xx) responses are not stored, so a
 * client can safely retry after fixing the problem.
 *
 * When the request body has no `idempotency_key`, the header value is copied
 * into it so service-level idempotency (orders, payments) also applies.
 */
class EnsureIdempotency
{
    public const HEADER = 'Idempotency-Key';

    private const TTL_HOURS = 24;

    /** A lock older than this is treated as abandoned (crashed request). */
    private const STALE_PROCESSING_SECONDS = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header(self::HEADER, ''));
        $user = $request->user();

        if ($key === '' || ! $user || $request->isMethodSafe()) {
            return $next($request);
        }

        if (strlen($key) > 100 || ! preg_match('/^[A-Za-z0-9._:\-]+$/', $key)) {
            return $this->json(422, 'Invalid Idempotency-Key header');
        }

        $scope = $request->method().' '.($request->route()?->uri() ?? $request->path());
        $fingerprint = hash('sha256', json_encode($this->normalise($request->all())));

        $record = $this->claim((int) $user->id, $scope, $key, $fingerprint);

        if ($record instanceof Response) {
            return $record;
        }

        if (! $request->has('idempotency_key')) {
            $request->merge(['idempotency_key' => $key]);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            $record->delete();

            throw $e;
        }

        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            $record->update([
                'status' => 'completed',
                'response_status' => $status,
                'response_body' => (string) $response->getContent(),
            ]);
        } else {
            $record->delete();
        }

        return $response;
    }

    /**
     * Claim the key for this request, or return the response to send instead.
     */
    private function claim(int $userId, string $scope, string $key, string $fingerprint): IdempotencyKey|Response
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $existing = IdempotencyKey::where('user_id', $userId)
                ->where('scope', $scope)
                ->where('key', $key)
                ->first();

            if ($existing && $existing->expires_at && $existing->expires_at->isPast()) {
                $existing->delete();
                $existing = null;
            }

            if ($existing && $existing->status === 'processing'
                && $existing->updated_at && $existing->updated_at->lt(now()->subSeconds(self::STALE_PROCESSING_SECONDS))) {
                $existing->delete();
                $existing = null;
            }

            if ($existing) {
                if (! hash_equals($existing->fingerprint, $fingerprint)) {
                    return $this->json(422, 'Idempotency key already used with a different payload');
                }

                if ($existing->status !== 'completed') {
                    return $this->json(409, 'A request with this Idempotency-Key is still being processed');
                }

                return response((string) $existing->response_body, (int) $existing->response_status, [
                    'Content-Type' => 'application/json',
                    'Idempotent-Replayed' => 'true',
                ]);
            }

            try {
                return IdempotencyKey::create([
                    'user_id' => $userId,
                    'scope' => $scope,
                    'key' => $key,
                    'fingerprint' => $fingerprint,
                    'status' => 'processing',
                    'expires_at' => now()->addHours(self::TTL_HOURS),
                ]);
            } catch (QueryException $e) {
                if (! $this->isUniqueViolation($e)) {
                    throw $e;
                }
                // Lost the race: loop once more and read the winner's row.
            }
        }

        return $this->json(409, 'A request with this Idempotency-Key is still being processed');
    }

    private function normalise(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($v) => $this->normalise($v), $value);
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000'
            || (string) $e->getCode() === '23505'
            || str_contains($e->getMessage(), 'UNIQUE constraint failed')
            || str_contains(strtolower($e->getMessage()), 'duplicate');
    }

    private function json(int $status, string $message): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
