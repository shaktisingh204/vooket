<?php

namespace App\Services\Integration;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Exotel number-masking driver. Needs:
 *  - EXOTEL_SID
 *  - EXOTEL_API_KEY
 *  - EXOTEL_API_TOKEN
 *  - EXOTEL_CALLER_ID  (the Exotel-provisioned virtual number customers see)
 *
 * The configuration is deliberately kept to env vars so the integration can
 * be toggled on per environment without a code change. `connect()` makes a
 * single Connect API call; the returned Sid is persisted as our
 * `provider_session_id`.
 */
class ExotelMaskedCallDriver implements MaskedCallDriver
{
    public function connect(string $callerNumber, string $calleeNumber): array
    {
        $sid = config('services.exotel.sid');
        $apiKey = config('services.exotel.api_key');
        $apiToken = config('services.exotel.api_token');
        $callerId = config('services.exotel.caller_id');

        if (! $sid || ! $apiKey || ! $apiToken || ! $callerId) {
            throw new RuntimeException('Exotel is not configured. Set EXOTEL_SID/API_KEY/API_TOKEN/CALLER_ID.');
        }

        $response = Http::withBasicAuth((string) $apiKey, (string) $apiToken)
            ->asForm()
            ->post("https://api.exotel.com/v1/Accounts/{$sid}/Calls/connect", [
                'From' => $callerNumber,
                'To' => $calleeNumber,
                'CallerId' => $callerId,
                'CallType' => 'trans',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Exotel connect call failed: '.$response->body());
        }

        $data = $response->json('Call') ?? [];

        return [
            'session_id' => $data['Sid'] ?? null,
            'proxy_number' => (string) $callerId,
        ];
    }
}
