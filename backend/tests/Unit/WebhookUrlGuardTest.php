<?php

namespace Tests\Unit;

use App\Exceptions\UnsafeWebhookUrlException;
use App\Services\Integration\WebhookUrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WebhookUrlGuardTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function blockedIps(): array
    {
        return [
            'this network' => ['0.1.2.3'],
            'rfc1918 10' => ['10.255.0.1'],
            'cgnat' => ['100.127.255.254'],
            'alibaba metadata' => ['100.100.100.200'],
            'loopback' => ['127.0.0.53'],
            'aws metadata' => ['169.254.169.254'],
            'rfc1918 172' => ['172.31.255.255'],
            'rfc1918 192' => ['192.168.0.1'],
            'azure wireserver' => ['168.63.129.16'],
            'multicast' => ['239.1.1.1'],
            'broadcast' => ['255.255.255.255'],
            'v6 unspecified' => ['::'],
            'v6 loopback' => ['::1'],
            'v4 mapped' => ['::ffff:10.0.0.1'],
            'nat64' => ['64:ff9b::a9fe:a9fe'],
            '6to4' => ['2002:7f00:1::1'],
            'teredo' => ['2001:0:4136:e378::1'],
            'unique local' => ['fd12:3456::1'],
            'aws v6 metadata' => ['fd00:ec2::254'],
            'link local' => ['fe80::1'],
            'multicast v6' => ['ff02::1'],
            'garbage' => ['not-an-ip'],
        ];
    }

    #[DataProvider('blockedIps')]
    public function test_blocks_non_public_addresses(string $ip): void
    {
        $this->assertTrue((new WebhookUrlGuard)->isBlockedIp($ip));
    }

    public function test_allows_public_addresses(): void
    {
        $guard = new WebhookUrlGuard;

        $this->assertFalse($guard->isBlockedIp('93.184.216.34'));
        $this->assertFalse($guard->isBlockedIp('8.8.8.8'));
        $this->assertFalse($guard->isBlockedIp('2606:4700:4700::1111'));
    }

    public function test_inspect_returns_pinning_details_for_public_target(): void
    {
        $guard = new WebhookUrlGuard(fn (string $host): array => $host === 'hooks.example.com' ? ['93.184.216.34'] : []);

        $this->assertSame(
            ['host' => 'hooks.example.com', 'port' => 8443, 'ip' => '93.184.216.34', 'ips' => ['93.184.216.34']],
            $guard->inspect('https://Hooks.Example.com.:8443/path?x=1'),
        );
    }

    public function test_inspect_rejects_host_when_any_resolved_address_is_private(): void
    {
        $guard = new WebhookUrlGuard(fn (string $host): array => ['93.184.216.34', '2606:4700::1', 'fd00::1']);

        $this->expectException(UnsafeWebhookUrlException::class);
        $guard->inspect('https://dual.example.com/hook');
    }

    public function test_inspect_rejects_unresolvable_host(): void
    {
        $guard = new WebhookUrlGuard(fn (string $host): array => []);

        $this->expectException(UnsafeWebhookUrlException::class);
        $guard->inspect('https://nx.example.com/hook');
    }

    public function test_inspect_rejects_non_https_scheme(): void
    {
        $guard = new WebhookUrlGuard(fn (string $host): array => ['93.184.216.34']);

        $this->assertFalse($guard->isSafe('http://hooks.example.com/hook'));
        $this->assertFalse($guard->isSafe('gopher://hooks.example.com/hook'));
        $this->assertFalse($guard->isSafe('file:///etc/passwd'));
        $this->assertTrue($guard->isSafe('https://hooks.example.com/hook'));
    }
}
