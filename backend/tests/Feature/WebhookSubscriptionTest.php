<?php

namespace Tests\Feature;

use App\Jobs\WebhookDeliverRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookSubscription;
use App\Services\Integration\WebhookUrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WebhookSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    /**
     * Host => resolved addresses used by the fake resolver. Anything not
     * listed resolves to a public address.
     *
     * @var array<string, list<string>>
     */
    protected array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(WebhookUrlGuard::class, new WebhookUrlGuard(
            fn (string $host): array => $this->dns[$host] ?? ['93.184.216.34']
        ));

        $this->user = $this->makeAdmin('7777777777');
    }

    private function makeAdmin(string $phone): User
    {
        $admin = User::create([
            'name' => 'Platform Admin',
            'phone' => $phone,
            'user_type' => 'super_admin',
            'is_active' => true,
        ]);
        $role = Role::firstOrCreate(['slug' => 'super_admin'], ['name' => 'SUPER_ADMIN', 'slug' => 'super_admin']);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }

    private function headers(?User $user = null): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.($user ?? $this->user)->createToken('test')->plainTextToken];
    }

    public function test_admin_can_create_subscription_and_gets_secret_once(): void
    {
        $res = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://merchant.example.com/hook',
            'events' => ['order.created', 'payment.captured'],
        ], $this->headers());

        $res->assertCreated()
            ->assertJsonPath('success', true);

        $data = $res->json('data');
        $this->assertArrayHasKey('secret', $data);
        $this->assertArrayHasKey('id', $data);
        $this->assertSame(['order.created', 'payment.captured'], $data['events']);
    }

    public function test_non_admin_users_cannot_manage_webhooks(): void
    {
        $vendor = User::create(['name' => 'Merchant', 'phone' => '6666666661', 'user_type' => 'vendor', 'is_active' => true]);
        $customer = User::create(['name' => 'Customer', 'phone' => '6666666662', 'user_type' => 'customer', 'is_active' => true]);

        $subscription = WebhookSubscription::create([
            'user_id' => $vendor->id,
            'target_url' => 'https://merchant.example.com/hook',
            'events' => ['ping'],
            'status' => true,
        ]);

        foreach ([$vendor, $customer] as $user) {
            $this->postJson('/api/v1/webhooks/subscribe', [
                'target_url' => 'https://merchant.example.com/hook',
                'events' => ['ping'],
            ], $this->headers($user))->assertForbidden();

            $this->getJson('/api/v1/webhooks/subscriptions', $this->headers($user))->assertForbidden();
            $this->getJson('/api/v1/webhooks/health', $this->headers($user))->assertForbidden();
            $this->postJson("/api/v1/webhooks/subscriptions/{$subscription->id}/ping", [], $this->headers($user))->assertForbidden();
            $this->putJson("/api/v1/webhooks/subscriptions/{$subscription->id}", ['target_url' => 'https://169.254.169.254/'], $this->headers($user))->assertForbidden();
        }

        $this->assertSame(1, WebhookSubscription::count());
        $this->assertSame(0, WebhookDelivery::count());
        $this->assertSame('https://merchant.example.com/hook', $subscription->fresh()->target_url);
    }

    public function test_invalid_event_is_rejected(): void
    {
        $res = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://merchant.example.com/hook',
            'events' => ['not.a.real.event'],
        ], $this->headers());

        $res->assertStatus(422);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeTargetUrls(): array
    {
        return [
            'plain http' => ['http://merchant.example.com/hook'],
            'http localhost' => ['http://localhost/hook'],
            'https localhost' => ['https://localhost/hook'],
            'loopback ipv4' => ['https://127.0.0.1/hook'],
            'private 10/8' => ['https://10.0.0.5/hook'],
            'private 172.16/12' => ['https://172.20.1.1/hook'],
            'private 192.168/16' => ['https://192.168.1.10/hook'],
            'cgnat' => ['https://100.64.0.1/hook'],
            'cloud metadata' => ['https://169.254.169.254/latest/meta-data'],
            'unspecified' => ['https://0.0.0.0/hook'],
            'decimal encoded loopback' => ['https://2130706433/hook'],
            'short-form loopback' => ['https://127.1/hook'],
            'hex encoded loopback' => ['https://0x7f000001/hook'],
            'loopback ipv6' => ['https://[::1]/hook'],
            'ipv4-mapped ipv6' => ['https://[::ffff:127.0.0.1]/hook'],
            'unique local ipv6' => ['https://[fd00:ec2::254]/hook'],
            'link-local ipv6' => ['https://[fe80::1]/hook'],
            'internal tld' => ['https://metadata.google.internal/computeMetadata/v1/'],
            'embedded credentials' => ['https://user:pass@merchant.example.com/hook'],
            'ftp scheme' => ['ftp://merchant.example.com/hook'],
        ];
    }

    #[DataProvider('unsafeTargetUrls')]
    public function test_unsafe_target_urls_are_rejected_at_registration(string $url): void
    {
        $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => $url,
            'events' => ['ping'],
        ], $this->headers())
            ->assertStatus(422)
            ->assertJsonValidationErrors('target_url');

        $this->assertSame(0, WebhookSubscription::count());
    }

    public function test_hostname_resolving_to_private_ip_is_rejected(): void
    {
        $this->dns['internal.attacker.example'] = ['10.1.2.3'];
        $this->dns['mixed.attacker.example'] = ['93.184.216.34', '192.168.0.10'];
        $this->dns['v6.attacker.example'] = ['::1'];
        $this->dns['nowhere.attacker.example'] = [];

        foreach (['internal', 'mixed', 'v6', 'nowhere'] as $label) {
            $this->postJson('/api/v1/webhooks/subscribe', [
                'target_url' => "https://{$label}.attacker.example/hook",
                'events' => ['ping'],
            ], $this->headers())
                ->assertStatus(422)
                ->assertJsonValidationErrors('target_url');
        }

        $this->assertSame(0, WebhookSubscription::count());
    }

    public function test_update_cannot_point_subscription_at_private_ip(): void
    {
        $id = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://merchant.example.com/hook',
            'events' => ['ping'],
        ], $this->headers())->json('data.id');

        $this->putJson("/api/v1/webhooks/subscriptions/{$id}", [
            'target_url' => 'https://169.254.169.254/latest/meta-data',
        ], $this->headers())->assertStatus(422);

        $this->assertSame('https://merchant.example.com/hook', WebhookSubscription::find($id)->target_url);
    }

    public function test_admin_can_list_update_and_delete_own_subscription(): void
    {
        $create = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://merchant.example.com/hook',
            'events' => ['order.created'],
        ], $this->headers());

        $id = $create->json('data.id');

        $this->getJson('/api/v1/webhooks/subscriptions', $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->putJson("/api/v1/webhooks/subscriptions/{$id}", ['events' => ['order.created', 'ping']], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.events', ['order.created', 'ping']);

        $this->deleteJson("/api/v1/webhooks/subscriptions/{$id}", [], $this->headers())
            ->assertOk();

        $this->assertSoftDeleted('webhook_subscriptions', ['id' => $id]);
    }

    public function test_other_admin_cannot_touch_subscription(): void
    {
        $other = $this->makeAdmin('6666666666');

        $id = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://merchant.example.com/hook',
            'events' => ['ping'],
        ], $this->headers())->json('data.id');

        $this->getJson("/api/v1/webhooks/subscriptions/{$id}", $this->headers($other))
            ->assertStatus(404);
    }

    public function test_ping_dispatches_a_delivery_record(): void
    {
        Http::fake();

        $id = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://merchant.example.com/hook',
            'events' => ['ping'],
        ], $this->headers())->json('data.id');

        $res = $this->postJson("/api/v1/webhooks/subscriptions/{$id}/ping", [], $this->headers());

        $res->assertOk();

        $delivery = WebhookDelivery::where('event', 'ping')->first();
        $this->assertNotNull($delivery);
        $this->assertSame($id, $delivery->subscription_id);
        $this->assertSame('delivered', $delivery->status);
        Http::assertSentCount(1);

        $this->getJson("/api/v1/webhooks/subscriptions/{$id}/deliveries", $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_delivery_is_blocked_when_dns_rebinds_to_private_ip(): void
    {
        Http::fake();

        $id = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://rebind.example.com/hook',
            'events' => ['ping'],
        ], $this->headers())->assertCreated()->json('data.id');

        // DNS now answers with the cloud metadata address.
        $this->dns['rebind.example.com'] = ['169.254.169.254'];

        $this->postJson("/api/v1/webhooks/subscriptions/{$id}/ping", [], $this->headers())->assertOk();

        Http::assertNothingSent();
        $delivery = WebhookDelivery::where('subscription_id', $id)->first();
        $this->assertSame('failed', $delivery->status);
        $this->assertStringContainsString('Blocked unsafe webhook target', $delivery->last_error);
    }

    public function test_legacy_delivery_to_private_target_is_never_sent(): void
    {
        Http::fake();

        $delivery = WebhookDelivery::create([
            'subscription_id' => null,
            'url' => 'http://127.0.0.1:6379/',
            'event' => 'ping',
            'payload' => ['x' => 1],
            'headers' => [],
        ]);

        (new WebhookDeliverRequest($delivery->id))->handle(app(WebhookUrlGuard::class));

        Http::assertNothingSent();
        $this->assertSame('failed', $delivery->fresh()->status);
    }

    public function test_redirect_responses_are_not_followed(): void
    {
        Http::fake([
            'merchant.example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
            '*' => Http::response('should not be called', 200),
        ]);

        $id = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://merchant.example.com/hook',
            'events' => ['ping'],
        ], $this->headers())->json('data.id');

        $this->postJson("/api/v1/webhooks/subscriptions/{$id}/ping", [], $this->headers())->assertOk();

        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '169.254.169.254'));
        $delivery = WebhookDelivery::where('subscription_id', $id)->first();
        $this->assertSame('failed', $delivery->status);
        $this->assertStringContainsString('redirect', $delivery->last_error);
    }

    public function test_delivery_to_public_ipv6_literal_target_succeeds(): void
    {
        Http::fake();

        $id = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://[2606:4700::1111]/hook',
            'events' => ['ping'],
        ], $this->headers())->assertCreated()->json('data.id');

        $this->postJson("/api/v1/webhooks/subscriptions/{$id}/ping", [], $this->headers())->assertOk();

        Http::assertSentCount(1);
        $this->assertSame('delivered', WebhookDelivery::where('subscription_id', $id)->first()->status);
    }

    public function test_ip_literal_targets_are_not_pinned_with_curl_resolve(): void
    {
        $job = new WebhookDeliverRequest(0);

        $this->assertSame([], $job->pinnedConnectionOptions(
            ['host' => '2606:4700::1111', 'port' => 443, 'ip' => '2606:4700::1111', 'ips' => ['2606:4700::1111']]
        ));
        $this->assertSame([], $job->pinnedConnectionOptions(
            ['host' => '93.184.216.34', 'port' => 443, 'ip' => '93.184.216.34', 'ips' => ['93.184.216.34']]
        ));
    }

    public function test_hostname_targets_are_pinned_with_a_curl_resolve_entry_curl_can_parse(): void
    {
        $job = new WebhookDeliverRequest(0);

        $v4 = $job->pinnedConnectionOptions(['host' => 'hook.example.com', 'port' => 8443, 'ip' => '93.184.216.34', 'ips' => ['93.184.216.34']]);
        $v6 = $job->pinnedConnectionOptions(['host' => 'hook.example.com', 'port' => 443, 'ip' => '2606:4700::1111', 'ips' => ['2606:4700::1111']]);

        $this->assertSame(['hook.example.com:8443:93.184.216.34'], $v4['curl'][CURLOPT_RESOLVE]);
        $this->assertSame(['hook.example.com:443:[2606:4700::1111]'], $v6['curl'][CURLOPT_RESOLVE]);

        // Feed an entry of the same shape to real curl, pinned to a closed
        // loopback port: it must fail to connect, never fail to parse (49).
        $loopback = $job->pinnedConnectionOptions(['host' => 'hook.example.com', 'port' => 1, 'ip' => '::1', 'ips' => ['::1']]);
        $handle = curl_init('https://hook.example.com:1/');
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_CONNECTTIMEOUT_MS, 1000);
        curl_setopt($handle, CURLOPT_RESOLVE, $loopback['curl'][CURLOPT_RESOLVE]);
        curl_exec($handle);

        $this->assertNotSame(49, curl_errno($handle), curl_error($handle));
        $this->assertStringNotContainsString('Could not parse CURLOPT_RESOLVE', curl_error($handle));
    }

    public function test_ping_only_reaches_the_pinged_subscription(): void
    {
        Http::fake();

        $id = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://shared.example.com/hook',
            'events' => ['ping'],
        ], $this->headers())->json('data.id');
        $otherId = $this->postJson('/api/v1/webhooks/subscribe', [
            'target_url' => 'https://shared.example.com/hook',
            'events' => ['*'],
        ], $this->headers())->json('data.id');

        $this->postJson("/api/v1/webhooks/subscriptions/{$id}/ping", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.dispatched', 1);

        $this->assertSame([$id], WebhookDelivery::where('event', 'ping')->pluck('subscription_id')->all());
        $this->assertNotSame($id, $otherId);
        Http::assertSentCount(1);
    }

    public function test_health_lists_event_catalog(): void
    {
        $this->getJson('/api/v1/webhooks/health', $this->headers())
            ->assertOk()
            ->assertJsonStructure(['data' => ['events' => [['name', 'description']]]]);
    }
}
