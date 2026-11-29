<?php

namespace App\Services\Integration;

/**
 * Tiny contract both masked-call drivers (Exotel, stub) satisfy.
 *
 *     ['session_id' => string|null, 'proxy_number' => string|null]
 */
interface MaskedCallDriver
{
    /**
     * @return array{session_id: ?string, proxy_number: ?string}
     */
    public function connect(string $callerNumber, string $calleeNumber): array;
}
