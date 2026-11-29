<?php

namespace App\Services\Integration;

/**
 * Deterministic no-op driver for dev / CI. Returns a fake proxy number so
 * the caller UX can be exercised without external billing.
 */
class StubMaskedCallDriver implements MaskedCallDriver
{
    public function connect(string $callerNumber, string $calleeNumber): array
    {
        return [
            'session_id' => 'stub-'.substr(sha1($callerNumber.$calleeNumber.microtime(true)), 0, 16),
            'proxy_number' => '+91080-STUB-'.substr(sha1($callerNumber), 0, 4),
        ];
    }
}
