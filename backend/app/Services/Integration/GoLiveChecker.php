<?php

namespace App\Services\Integration;

use RuntimeException;

/**
 * Go-live readiness checks.
 *
 * The integration resolver falls back to a provider's mock implementation
 * whenever its credentials are missing, which is what makes demos work before
 * the client adds keys. For payments that fallback must never be silent in
 * production: a mock gateway there means no customer can pay online. This
 * class is the single place that decides:
 *
 *  - whether online payment can be offered at all (apps and order placement),
 *  - which go-live problems are critical (fail the /up health check,
 *    `php artisan go-live:check` and the admin Integrations go-live panel):
 *    a mock payment gateway, THIRD_PARTY_MODE=mock, APP_DEBUG=true, and any
 *    of SMS/OTP, push, email (SMTP) or maps running without keys.
 *
 * Problems are only "critical" in production; elsewhere they are warnings.
 */
class GoLiveChecker
{
    public const STATUS_OK = 'ok';

    public const STATUS_WARNING = 'warning';

    public const STATUS_CRITICAL = 'critical';

    /**
     * Integrations the platform cannot run without in production. Each one
     * silently falls back to its mock (OTP codes only in the log, no push,
     * no email, straight-line distances) when its keys are missing, so a
     * missing key fails go-live instead of degrading quietly.
     *
     * Keys are integration service slugs (IntegrationConfigResolver).
     *
     * @var array<string, array{label: string, impact: string, fix: string}>
     */
    public const REQUIRED_SERVICES = [
        'otp' => [
            'label' => 'SMS / OTP (MSG91)',
            'impact' => 'Login and delivery OTP codes are not sent to phones (the mock only writes them to the log)',
            'fix' => 'Add the MSG91 Auth Key and OTP Template ID under Admin → Integrations → MSG91 OTP / SMS (or MSG91_AUTH_KEY / MSG91_TEMPLATE_ID with OTP_PROVIDER=msg91).',
        ],
        'push' => [
            'label' => 'Push notifications (Firebase)',
            'impact' => 'No push notifications reach customers, vendors, partners or drivers',
            'fix' => 'Add the Firebase project ID, service account email and private key under Admin → Integrations → Push Notifications (or FIREBASE_PROJECT_ID / FIREBASE_CLIENT_EMAIL / FIREBASE_PRIVATE_KEY with PUSH_PROVIDER=firebase).',
        ],
        'smtp' => [
            'label' => 'Email (SMTP)',
            'impact' => 'Password reset and other emails are not sent',
            'fix' => 'Add the SMTP host, port, username, password and sender under Admin → Integrations → SMTP / Email (or the SMTP_* variables).',
        ],
        'maps' => [
            'label' => 'Maps (Google)',
            'impact' => 'Distances, fares and ETAs fall back to straight-line estimates and addresses cannot be searched',
            'fix' => 'Add the Google Maps server key under Admin → Integrations → Google Maps (or GOOGLE_MAPS_API_KEY with MAPS_PROVIDER=google).',
        ],
    ];

    public function __construct(
        private IntegrationConfigResolver $resolver,
    ) {}

    /**
     * The mock payment gateway is only ever usable in local/testing.
     */
    public function mockPaymentsAllowed(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    /**
     * True when payments currently resolve to the mock gateway (no keys,
     * THIRD_PARTY_MODE=mock, provider set to mock or the integration disabled).
     */
    public function paymentsUseMock(): bool
    {
        $resolved = $this->resolver->resolve('payments');

        return $resolved['provider'] === $this->resolver->definition('payments')['mock_provider'];
    }

    /**
     * Whether card / UPI / net banking checkout and wallet top-ups can be
     * offered to users right now.
     */
    public function onlinePaymentsAvailable(): bool
    {
        return ! $this->paymentsUseMock() || $this->mockPaymentsAllowed();
    }

    /**
     * Every go-live check with its status. Severity escalates to critical only
     * in production.
     *
     * @return list<array{key: string, label: string, status: string, message: string}>
     */
    public function checks(): array
    {
        $production = app()->isProduction();
        $failing = $production ? self::STATUS_CRITICAL : self::STATUS_WARNING;

        $checks = [
            $this->paymentsCheck($production, $failing),
            $this->thirdPartyModeCheck($failing),
            $this->debugCheck($production),
        ];

        foreach (array_keys(self::REQUIRED_SERVICES) as $service) {
            $checks[] = $this->requiredServiceCheck($service, $failing);
        }

        return $checks;
    }

    /**
     * Go-live blocker per integration service (the admin Integrations cards):
     * the critical check's message, keyed by service slug. Empty outside
     * production.
     *
     * @return array<string, string>
     */
    public function blockersByService(): array
    {
        return collect($this->checks())
            ->where('status', self::STATUS_CRITICAL)
            ->filter(fn (array $check) => $check['key'] === 'payments' || array_key_exists($check['key'], self::REQUIRED_SERVICES))
            ->mapWithKeys(fn (array $check) => [$check['key'] => $check['message']])
            ->all();
    }

    /**
     * @return array{environment: string, production: bool, ready: bool, online_payments_available: bool, allow_cash_only: bool, checks: list<array{key: string, label: string, status: string, message: string}>}
     */
    public function report(): array
    {
        $checks = $this->checks();

        return [
            'environment' => (string) app()->environment(),
            'production' => app()->isProduction(),
            'ready' => collect($checks)->every(fn (array $check) => $check['status'] !== self::STATUS_CRITICAL),
            'online_payments_available' => $this->onlinePaymentsAvailable(),
            'allow_cash_only' => $this->allowCashOnly(),
            'checks' => $checks,
        ];
    }

    /**
     * Messages of the checks that block go-live (production only).
     *
     * @return list<string>
     */
    public function criticalMessages(): array
    {
        return collect($this->checks())
            ->where('status', self::STATUS_CRITICAL)
            ->map(fn (array $check) => $check['label'].': '.$check['message'])
            ->values()
            ->all();
    }

    /**
     * Throw when any check is critical. Wired to Laravel's DiagnosingHealth
     * event so GET /up returns HTTP 500 instead of a misleading "up".
     */
    public function assertReady(): void
    {
        $critical = $this->criticalMessages();

        if ($critical !== []) {
            throw new RuntimeException('Go-live check failed: '.implode(' | ', $critical));
        }
    }

    /**
     * Human-readable explanation for the admin panel and the per-service row:
     * null when the payments integration is not blocking go-live.
     */
    public function paymentsBlocker(): ?string
    {
        $check = $this->paymentsCheck(app()->isProduction(), self::STATUS_CRITICAL);

        return $check['status'] === self::STATUS_CRITICAL ? $check['message'] : null;
    }

    public function allowCashOnly(): bool
    {
        return (bool) config('integrations.go_live.allow_cash_only', false);
    }

    /**
     * @return array{key: string, label: string, status: string, message: string}
     */
    private function paymentsCheck(bool $production, string $failing): array
    {
        $check = ['key' => 'payments', 'label' => 'Online payments'];

        if (! $this->paymentsUseMock()) {
            return $check + ['status' => self::STATUS_OK, 'message' => 'A real payment gateway (Razorpay) is configured.'];
        }

        $reasons = $this->resolver->resolve('payments')['reasons'] ?? [];
        $why = $reasons === [] ? '' : ' ('.rtrim(implode(' ', $reasons), '.').')';

        if ($this->mockPaymentsAllowed()) {
            return $check + [
                'status' => self::STATUS_WARNING,
                'message' => 'The mock payment gateway is in use'.$why.'. It is accepted only in local/testing.',
            ];
        }

        if ($production && $this->allowCashOnly()) {
            return $check + [
                'status' => self::STATUS_WARNING,
                'message' => 'No payment gateway is configured'.$why.'. Cash/wallet-only launch acknowledged (GO_LIVE_ALLOW_CASH_ONLY=true): online payment is switched off in every app.',
            ];
        }

        return $check + [
            'status' => $failing,
            'message' => 'No payment gateway is configured'.$why.'. Online payment is refused and the apps show "online payment not configured". Add the Razorpay keys under Admin → Integrations → Payments, or set GO_LIVE_ALLOW_CASH_ONLY=true for a cash/wallet-only launch.',
        ];
    }

    /**
     * @return array{key: string, label: string, status: string, message: string}
     */
    private function thirdPartyModeCheck(string $failing): array
    {
        $check = ['key' => 'third_party_mode', 'label' => 'Third-party mode'];
        $mode = strtolower((string) config('integrations.mode', 'mock'));

        if ($mode !== 'mock') {
            return $check + ['status' => self::STATUS_OK, 'message' => "THIRD_PARTY_MODE={$mode}."];
        }

        return $check + [
            'status' => app()->environment(['local', 'testing']) ? self::STATUS_WARNING : $failing,
            'message' => 'THIRD_PARTY_MODE=mock suppresses every real provider (payments, OTP SMS, push, email). Set THIRD_PARTY_MODE=live.',
        ];
    }

    /**
     * A required integration (SMS, push, email, maps) is OK only when it
     * resolves to its real provider. The message names every missing key and
     * says where to add it.
     *
     * @return array{key: string, label: string, status: string, message: string}
     */
    private function requiredServiceCheck(string $service, string $failing): array
    {
        $spec = self::REQUIRED_SERVICES[$service];
        $check = ['key' => $service, 'label' => $spec['label']];
        $definition = $this->resolver->definition($service);
        $resolved = $this->resolver->resolve($service);

        if ($resolved['provider'] !== $definition['mock_provider']) {
            $message = "Configured ({$resolved['provider']}, {$resolved['environment']}).";

            if ($service === 'maps' && blank($resolved['credentials']['browser_key'] ?? null)) {
                return $check + [
                    'status' => self::STATUS_WARNING,
                    'message' => $message.' The browser (public) key is missing, so the admin, vendor and partner web maps cannot load. Add GOOGLE_MAPS_BROWSER_KEY.',
                ];
            }

            return $check + ['status' => self::STATUS_OK, 'message' => $message];
        }

        $required = $definition['required']['live'] ?? $definition['required']['test'] ?? [];
        $missing = collect($required)
            ->filter(fn (string $key) => blank($resolved['credentials'][$key] ?? null))
            ->map(fn (string $key) => $definition['labels'][$key] ?? $key)
            ->values()
            ->all();

        // The resolver's own reasons explain switches (THIRD_PARTY_MODE=mock,
        // integration disabled, unknown provider); missing keys are listed in
        // full above instead of only the first one it stopped at.
        $reasons = collect($resolved['reasons'] ?? [])
            ->reject(fn (string $reason) => str_ends_with($reason, 'is not configured.'))
            ->map(fn (string $reason) => rtrim($reason, '.').'.')
            ->values()
            ->all();

        $why = trim(($missing !== [] ? 'Missing: '.implode(', ', $missing).'. ' : '').implode(' ', $reasons));
        $why = $why === '' ? 'The provider is set to mock.' : $why;

        return $check + [
            'status' => app()->environment(['local', 'testing']) ? self::STATUS_WARNING : $failing,
            'message' => "Not configured, running on the mock provider. {$why} Impact: {$spec['impact']}. Fix: {$spec['fix']}",
        ];
    }

    /**
     * @return array{key: string, label: string, status: string, message: string}
     */
    private function debugCheck(bool $production): array
    {
        $check = ['key' => 'app_debug', 'label' => 'Debug mode'];

        if (! config('app.debug')) {
            return $check + ['status' => self::STATUS_OK, 'message' => 'APP_DEBUG=false.'];
        }

        return $check + [
            'status' => $production ? self::STATUS_CRITICAL : self::STATUS_WARNING,
            'message' => 'APP_DEBUG=true exposes stack traces and configuration. Set APP_DEBUG=false.',
        ];
    }
}
