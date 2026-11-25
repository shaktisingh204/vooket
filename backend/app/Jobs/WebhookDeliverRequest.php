<?php

namespace App\Jobs;

use App\Exceptions\UnsafeWebhookUrlException;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Services\Integration\WebhookUrlGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WebhookDeliverRequest extends BaseRequest
{
    public string $service = 'webhook';

    public string $operation = 'deliver';

    public int $deliveryId;

    public function __construct(int $deliveryId)
    {
        $this->deliveryId = $deliveryId;
    }

    public function handle(WebhookUrlGuard $guard): void
    {
        $delivery = WebhookDelivery::query()->find($this->deliveryId);

        if (! $delivery || $delivery->status === 'delivered') {
            return;
        }

        // Re-validate at delivery time: DNS may have changed since the
        // subscription was registered (rebinding) and old rows may predate
        // the registration guard. A blocked target is never retried.
        try {
            $target = $guard->inspect((string) $delivery->url);
        } catch (UnsafeWebhookUrlException $e) {
            $delivery->update([
                'status' => 'failed',
                'last_error' => mb_substr('Blocked unsafe webhook target: '.$e->getMessage(), 0, 255),
                'attempts' => $delivery->attempts + 1,
            ]);
            Log::warning('WEBHOOK webhook:deliver blocked unsafe target', [
                'delivery_id' => $delivery->id,
                'reason' => $e->getMessage(),
            ]);

            return;
        }

        try {
            $this->deliver($delivery, $target);
            $delivery->update(['status' => 'delivered', 'delivered_at' => now()]);
        } catch (\Throwable $e) {
            $delivery->update([
                'status' => 'failed',
                'last_error' => mb_substr($e->getMessage(), 0, 255),
                'attempts' => $delivery->attempts + 1,
            ]);
            $this->release(2 * $this->attempts());
        }
    }

    /**
     * POST the signed payload with redirects disabled and the connection
     * pinned (CURLOPT_RESOLVE) to the address the guard just validated, so a
     * second DNS lookup cannot swap in an internal address.
     *
     * @param  array{host: string, port: int, ip: string, ips: list<string>}  $target
     */
    private function deliver(WebhookDelivery $delivery, array $target): void
    {
        $this->guardHttp(['url' => $delivery->url]);

        $headers = is_array($delivery->headers)
            ? $delivery->headers
            : (json_decode((string) $delivery->headers, true) ?: []);
        $payload = is_array($delivery->payload)
            ? $delivery->payload
            : (json_decode((string) $delivery->payload, true) ?: []);
        $body = (string) json_encode($payload);

        // Sign the exact bytes being sent. The payload comes back from a JSON
        // column, and MySQL does not keep the key order it was written with,
        // so a signature taken when the delivery was queued would not match
        // this body and the receiver would reject it.
        $secret = $delivery->subscription_id
            ? WebhookSubscription::withTrashed()->whereKey($delivery->subscription_id)->value('secret')
            : null;
        if (is_string($secret) && $secret !== '') {
            $headers['X-SuperApp-Signature'] = hash_hmac('sha256', $body, $secret);
        }

        $response = Http::connectTimeout(10)
            ->timeout(30)
            ->withoutRedirecting()
            ->withOptions($this->pinnedConnectionOptions($target))
            ->withHeaders(array_merge($headers, ['Content-Type' => 'application/json', 'Accept' => 'application/json']))
            ->withBody($body, 'application/json')
            ->post($delivery->url);

        Log::info("WEBHOOK {$this->service}:{$this->operation}", [
            'url' => $delivery->url,
            'status' => $response->status(),
            'response' => $response->successful() ? null : mb_substr($response->body(), 0, 400),
        ]);

        if ($response->redirect()) {
            throw new \RuntimeException("WEBHOOK {$this->service}:{$this->operation} target responded with a redirect ({$response->status()}); redirects are not followed");
        }

        if (! $response->successful()) {
            throw new \RuntimeException(
                "WEBHOOK {$this->service}:{$this->operation} failed with status {$response->status()}",
                (int) $response->status(),
            );
        }
    }

    /**
     * Guzzle options that pin the connection to the validated address.
     *
     * An IP-literal host has no DNS lookup to pin, so no CURLOPT_RESOLVE
     * entry is added (curl cannot parse an unbracketed IPv6 host there).
     * For hostnames the entry is "host:port:address", with an IPv6 address
     * wrapped in brackets.
     *
     * @param  array{host: string, port: int, ip: string, ips: list<string>}  $target
     * @return array<string, mixed>
     */
    public function pinnedConnectionOptions(array $target): array
    {
        if (filter_var($target['host'], FILTER_VALIDATE_IP)) {
            return [];
        }

        $address = filter_var($target['ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? '['.$target['ip'].']'
            : $target['ip'];

        return ['curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$address}"]]];
    }

    public function getRateKey(): string
    {
        return "webhook:{$this->deliveryId}";
    }

    public function getRateAttempts(): int
    {
        return 10;
    }
}
