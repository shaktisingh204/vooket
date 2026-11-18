<?php

namespace App\Services\Integration;

use App\Exceptions\UnsafeWebhookUrlException;
use Closure;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * SSRF guard for outbound webhook targets.
 *
 * A target is accepted only when it is an https:// URL without embedded
 * credentials whose host resolves exclusively to public unicast addresses.
 * Loopback, private (RFC 1918 / ULA), link-local, CGNAT, documentation,
 * multicast, reserved, cloud metadata and IPv6 transition ranges (mapped,
 * NAT64, 6to4, Teredo) are rejected for both IPv4 and IPv6. The check runs
 * at registration time and again right before every delivery, and the
 * delivery connection is pinned to the address validated here.
 */
class WebhookUrlGuard
{
    /**
     * @var list<string>
     */
    public const BLOCKED_RANGES = [
        // IPv4
        '0.0.0.0/8',          // "this" network
        '10.0.0.0/8',         // RFC 1918
        '100.64.0.0/10',      // CGNAT (also Alibaba metadata 100.100.100.200)
        '127.0.0.0/8',        // loopback
        '169.254.0.0/16',     // link-local (AWS/GCP/Azure metadata 169.254.169.254)
        '172.16.0.0/12',      // RFC 1918
        '192.0.0.0/24',       // IETF protocol assignments
        '192.0.2.0/24',       // TEST-NET-1
        '192.88.99.0/24',     // 6to4 relay anycast
        '192.168.0.0/16',     // RFC 1918
        '198.18.0.0/15',      // benchmarking
        '198.51.100.0/24',    // TEST-NET-2
        '203.0.113.0/24',     // TEST-NET-3
        '168.63.129.16/32',   // Azure wireserver
        '224.0.0.0/4',        // multicast
        '240.0.0.0/4',        // reserved + broadcast
        // IPv6
        '::/96',              // unspecified, loopback, IPv4-compatible
        '::ffff:0:0/96',      // IPv4-mapped
        '64:ff9b::/96',       // NAT64
        '64:ff9b:1::/48',     // local-use NAT64
        '100::/64',           // discard-only
        '2001::/23',          // IETF protocol assignments (incl. Teredo)
        '2001:db8::/32',      // documentation
        '2002::/16',          // 6to4
        'fc00::/7',           // unique local (incl. AWS fd00:ec2::254)
        'fe80::/10',          // link-local
        'fec0::/10',          // site-local (deprecated)
        'ff00::/8',           // multicast
    ];

    /**
     * @var list<string>
     */
    private const BLOCKED_HOST_SUFFIXES = [
        'localhost',
        'local',
        'localdomain',
        'internal',
        'arpa',
    ];

    /**
     * @param  (Closure(string): list<string>)|null  $resolver  Returns every
     *                                                          A/AAAA address for a host; injectable for tests.
     */
    public function __construct(private ?Closure $resolver = null) {}

    /**
     * Validate a target URL and return the details needed to pin the
     * connection to the validated address.
     *
     * @return array{host: string, port: int, ip: string, ips: list<string>}
     *
     * @throws UnsafeWebhookUrlException
     */
    public function inspect(string $url): array
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new UnsafeWebhookUrlException('Webhook URL is malformed.');
        }

        if (strtolower($parts['scheme']) !== 'https') {
            throw new UnsafeWebhookUrlException('Webhook URLs must use HTTPS.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeWebhookUrlException('Webhook URLs must not contain credentials.');
        }

        $port = (int) ($parts['port'] ?? 443);
        if ($port < 1 || $port > 65535) {
            throw new UnsafeWebhookUrlException('Webhook URL port is invalid.');
        }

        $host = rtrim(strtolower(trim($parts['host'], '[]')), '.');
        if ($host === '') {
            throw new UnsafeWebhookUrlException('Webhook URL is malformed.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $this->assertHostnameAllowed($host);
            $ips = $this->resolve($host);
        }

        if ($ips === []) {
            throw new UnsafeWebhookUrlException('Webhook host could not be resolved.');
        }

        foreach ($ips as $ip) {
            if ($this->isBlockedIp($ip)) {
                throw new UnsafeWebhookUrlException('Webhook URL must point to a public address.');
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $ips[0], 'ips' => $ips];
    }

    public function isSafe(string $url): bool
    {
        try {
            $this->inspect($url);

            return true;
        } catch (UnsafeWebhookUrlException) {
            return false;
        }
    }

    public function isBlockedIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }

        return IpUtils::checkIp($ip, self::BLOCKED_RANGES);
    }

    private function assertHostnameAllowed(string $host): void
    {
        $labels = explode('.', $host);
        $last = end($labels);

        // Non-canonical numeric hosts (2130706433, 0x7f.1, 017700000001,
        // 127.1) are interpreted as IPs by curl/libc; refuse them outright.
        if (preg_match('/^(\d+|0x[0-9a-f]*)$/i', $last) === 1) {
            throw new UnsafeWebhookUrlException('Webhook URL must use a valid hostname or public IP.');
        }

        if (count($labels) < 2 || in_array($last, self::BLOCKED_HOST_SUFFIXES, true)) {
            throw new UnsafeWebhookUrlException('Webhook URL must point to a public host.');
        }

        if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            throw new UnsafeWebhookUrlException('Webhook URL must use a valid hostname.');
        }
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        if ($this->resolver) {
            $ips = ($this->resolver)($host);
        } else {
            $ips = @gethostbynamel($host) ?: [];

            $records = @dns_get_record($host, DNS_AAAA) ?: [];
            foreach ($records as $record) {
                if (! empty($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique(array_map('strval', $ips)));
    }
}
