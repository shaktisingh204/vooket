<?php

namespace App\Services\Notifications;

use App\Models\PushToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Firebase Cloud Messaging HTTP v1 sender.
 *
 * Authenticates with a service account (signed RS256 JWT exchanged for an
 * OAuth2 access token, cached until shortly before it expires) and sends one
 * message per device token. Tokens FCM reports as unregistered are disabled.
 */
class FcmV1Sender
{
    /**
     * @param  array<string,mixed>  $credentials  project_id/client_email/private_key (integration creds)
     */
    public function __construct(protected array $credentials = []) {}

    /**
     * @return array{project_id:string,client_email:string,private_key:string,token_uri:string}|null
     */
    public function serviceAccount(): ?array
    {
        $account = [];
        $raw = config('notifications.fcm.service_account');

        if (is_string($raw) && trim($raw) !== '') {
            $json = str_starts_with(ltrim($raw), '{') ? $raw : (is_readable($raw) ? (string) file_get_contents($raw) : '');
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                $account = $decoded;
            }
        }

        if (! empty($this->credentials['service_account_json'])) {
            $decoded = json_decode((string) $this->credentials['service_account_json'], true);
            if (is_array($decoded)) {
                $account = $decoded;
            }
        }

        $projectId = $account['project_id'] ?? $this->credentials['project_id'] ?? null;
        $email = $account['client_email'] ?? $this->credentials['client_email'] ?? null;
        $key = $account['private_key'] ?? $this->credentials['private_key'] ?? null;

        if (! $projectId || ! $email || ! $key) {
            return null;
        }

        return [
            'project_id' => (string) $projectId,
            'client_email' => (string) $email,
            'private_key' => str_replace('\n', "\n", (string) $key),
            'token_uri' => (string) ($account['token_uri'] ?? config('notifications.fcm.token_uri')),
        ];
    }

    public function isConfigured(): bool
    {
        return $this->serviceAccount() !== null;
    }

    /**
     * @param  array<int,string>  $tokens
     * @return int number of messages FCM accepted
     */
    public function send(array $tokens, string $title, string $body, array $data = []): int
    {
        $account = $this->serviceAccount();
        if ($account === null || $tokens === []) {
            if ($account === null) {
                Log::info('push.fcm.not_configured', ['tokens' => count($tokens)]);
            }

            return 0;
        }

        $accessToken = $this->accessToken($account);
        if ($accessToken === null) {
            return 0;
        }

        $url = sprintf((string) config('notifications.fcm.endpoint'), $account['project_id']);
        [$data, $channel, $sound] = PushChannels::extract($data);
        $androidSound = $sound === PushChannels::DEFAULT_SOUND ? $sound : pathinfo($sound, PATHINFO_FILENAME);
        $stringData = $this->stringify($data);
        $sent = 0;
        $invalid = [];

        foreach ($tokens as $token) {
            $message = [
                'token' => $token,
                'notification' => ['title' => $title, 'body' => $body],
                'android' => [
                    'priority' => 'HIGH',
                    'notification' => ['sound' => $androidSound, 'channel_id' => $channel],
                ],
                'apns' => [
                    'headers' => ['apns-priority' => '10'],
                    'payload' => ['aps' => ['sound' => $sound]],
                ],
                'webpush' => ['notification' => ['title' => $title, 'body' => $body]],
            ];
            if ($stringData !== []) {
                $message['data'] = $stringData;
            }

            try {
                $response = Http::withToken($accessToken)
                    ->timeout((int) config('notifications.fcm.timeout', 10))
                    ->acceptJson()
                    ->post($url, ['message' => $message]);

                if ($response->successful()) {
                    $sent++;

                    continue;
                }

                $errorCode = (string) data_get($response->json(), 'error.details.0.errorCode', data_get($response->json(), 'error.status', ''));
                if ($response->status() === 404 || in_array($errorCode, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
                    $invalid[] = $token;
                }

                Log::warning('push.fcm.send_failed', ['status' => $response->status(), 'error' => $errorCode]);
            } catch (\Throwable $e) {
                Log::warning('push.fcm.exception', ['error' => $e->getMessage()]);
            }
        }

        if ($invalid !== []) {
            PushToken::query()->whereIn('token', $invalid)->update(['disabled_at' => now()]);
        }

        return $sent;
    }

    /**
     * OAuth2 access token for the service account, cached until 5 minutes
     * before expiry.
     */
    public function accessToken(array $account): ?string
    {
        $cacheKey = 'fcm_v1_access_token:'.md5($account['client_email'].'|'.$account['project_id']);

        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $assertion = $this->signedJwt($account);
        if ($assertion === null) {
            return null;
        }

        try {
            $response = Http::asForm()
                ->timeout((int) config('notifications.fcm.timeout', 10))
                ->post($account['token_uri'], [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ]);
        } catch (\Throwable $e) {
            Log::warning('push.fcm.oauth_exception', ['error' => $e->getMessage()]);

            return null;
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            Log::warning('push.fcm.oauth_failed', ['status' => $response->status()]);

            return null;
        }

        $ttl = max(60, ((int) ($response->json('expires_in') ?? 3600)) - 300);
        Cache::put($cacheKey, $token, $ttl);

        return $token;
    }

    private function signedJwt(array $account): ?string
    {
        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        $claims = [
            'iss' => $account['client_email'],
            'scope' => (string) config('notifications.fcm.scope'),
            'aud' => $account['token_uri'],
            'iat' => $now,
            'exp' => $now + 3600,
        ];

        $segments = [
            $this->base64Url((string) json_encode($header)),
            $this->base64Url((string) json_encode($claims)),
        ];
        $input = implode('.', $segments);

        $key = openssl_pkey_get_private($account['private_key']);
        if ($key === false) {
            Log::warning('push.fcm.invalid_private_key');

            return null;
        }

        $signature = '';
        if (! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            return null;
        }

        return $input.'.'.$this->base64Url($signature);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * FCM data payload values must all be strings.
     *
     * @return array<string,string>
     */
    private function stringify(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if ($value === null) {
                continue;
            }
            $out[(string) $key] = is_scalar($value) ? (string) $value : (string) json_encode($value);
        }

        return $out;
    }
}
