<?php

namespace App\Infrastructure\Providers\Webhook;

use App\Infrastructure\Interfaces\WebhookProviderInterface;
use App\Infrastructure\Providers\AbstractIntegrationProvider;
use App\Jobs\WebhookDeliverRequest;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use Illuminate\Database\Eloquent\Builder;

/**
 * Outbound webhook dispatcher. Deliveries are queued and retried with an
 * HMAC signature so merchants can verify authenticity.
 *
 * Subscriptions are managed by super admins only and are platform-level:
 * only active subscriptions whose owner currently holds the super_admin
 * role ever receive events. Rows registered by vendors/customers before
 * management was locked down are ignored, as are rows of a demoted admin.
 */
class OutboundWebhookProvider extends AbstractIntegrationProvider implements WebhookProviderInterface
{
    public const PLATFORM_ROLE = 'super_admin';

    public function dispatch(string $url, string $event, array $payload, array $headers = []): array
    {
        $subscriptions = $this->deliverableSubscriptions($event)
            ->where('target_url', $url)
            ->get();

        foreach ($subscriptions as $subscription) {
            $this->dispatchToSubscription($subscription, $event, $payload, $headers);
        }

        return ['dispatched' => $subscriptions->count()];
    }

    public function dispatchAll(string $event, array $payload, array $filters = []): array
    {
        $subscriptions = $this->deliverableSubscriptions($event)->get();

        $matched = 0;
        foreach ($subscriptions as $subscription) {
            if (! $this->matchesFilters($filters, $subscription)) {
                continue;
            }

            // One delivery per matched subscription, signed with that
            // subscription's own secret. Never fan out by target_url: another
            // row sharing the URL must not inherit this subscription's events.
            $this->dispatchToSubscription($subscription, $event, $payload);
            $matched++;
        }

        return ['matched' => $matched];
    }

    /**
     * Queue a single signed delivery for exactly this subscription,
     * regardless of its event list (used for test pings and fan-out).
     */
    public function dispatchToSubscription(WebhookSubscription $subscription, string $event, array $payload, array $headers = []): WebhookDelivery
    {
        $signature = $subscription->secret
            ? hash_hmac('sha256', json_encode($payload), $subscription->secret)
            : null;

        $delivery = WebhookDelivery::create([
            'webhook_event_id' => null,
            'subscription_id' => $subscription->id,
            'url' => $subscription->target_url,
            'event' => $event,
            'payload' => $payload,
            'headers' => array_merge(
                $headers,
                ['X-SuperApp-Event' => $event],
                $signature ? ['X-SuperApp-Signature' => $signature] : [],
            ),
        ]);

        WebhookDeliverRequest::dispatch($delivery->id);

        return $delivery;
    }

    /**
     * Active, platform-owned subscriptions listening for $event (or '*').
     *
     * @return Builder<WebhookSubscription>
     */
    protected function deliverableSubscriptions(string $event): Builder
    {
        return WebhookSubscription::query()
            ->where('status', true)
            ->where(function ($q) use ($event) {
                $q->whereJsonContains('events', $event)
                    ->orWhereJsonContains('events', '*');
            })
            ->whereIn('user_id', function ($q) {
                $q->select('user_roles.user_id')
                    ->from('user_roles')
                    ->join('roles', 'roles.id', '=', 'user_roles.role_id')
                    ->where('roles.slug', self::PLATFORM_ROLE);
            });
    }

    /**
     * Platform subscriptions receive events for every owner, so the
     * per-event 'owners' scope does not narrow them; only an explicit
     * client_id filter does.
     */
    protected function matchesFilters(array $filters, WebhookSubscription $subscription): bool
    {
        if (! ($filters['client_id'] ?? null)) {
            return true;
        }

        return (int) $subscription->client_id === (int) $filters['client_id'];
    }
}
