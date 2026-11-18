<?php

namespace App\Services\Notifications;

use App\Models\PushToken;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Expo push service sender (exp.host). Works without credentials; an access
 * token is attached when EXPO_ACCESS_TOKEN is configured. Tokens Expo reports
 * as DeviceNotRegistered are disabled.
 */
class ExpoPushSender
{
    private const CHUNK = 100;

    /**
     * @param  array<int,string>  $tokens
     * @return int number of tickets Expo accepted
     */
    public function send(array $tokens, string $title, string $body, array $data = []): int
    {
        if ($tokens === []) {
            return 0;
        }

        [$data, $channel, $sound] = PushChannels::extract($data);
        $sent = 0;
        $invalid = [];

        foreach (array_chunk(array_values($tokens), self::CHUNK) as $chunk) {
            $messages = array_map(fn (string $token) => [
                'to' => $token,
                'title' => $title,
                'body' => $body,
                'data' => $data === [] ? new \stdClass : $data,
                'sound' => $sound,
                'priority' => 'high',
                'channelId' => $channel,
            ], $chunk);

            try {
                $request = Http::acceptJson()
                    ->timeout((int) config('notifications.expo.timeout', 10));

                $accessToken = config('notifications.expo.access_token');
                if (is_string($accessToken) && $accessToken !== '') {
                    $request = $request->withToken($accessToken);
                }

                $response = $request->post((string) config('notifications.expo.endpoint'), $messages);

                if (! $response->successful()) {
                    Log::warning('push.expo.send_failed', ['status' => $response->status()]);

                    continue;
                }

                foreach ((array) $response->json('data', []) as $index => $ticket) {
                    if (($ticket['status'] ?? null) === 'ok') {
                        $sent++;
                    } elseif (($ticket['details']['error'] ?? null) === 'DeviceNotRegistered' && isset($chunk[$index])) {
                        $invalid[] = $chunk[$index];
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('push.expo.exception', ['error' => $e->getMessage()]);
            }
        }

        if ($invalid !== []) {
            PushToken::query()->whereIn('token', $invalid)->update(['disabled_at' => now()]);
        }

        return $sent;
    }
}
