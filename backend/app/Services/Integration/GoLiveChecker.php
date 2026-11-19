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
 *    `php artisan go-live:check` and the admin Integrations go-live panel).
 *
 * Problems are only "critical" in production; elsewhere they are warnings.
 */
class GoLiveChecker
{
    public const STATUS_OK = 'ok';

    public const STATUS_WARNING = 'warning';

    public const STATUS_CRITICAL = 'critical';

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

        return [
            $this->paymentsCheck($production, $failing),
            $this->thirdPartyModeCheck($failing),
            $this->debugCheck($production),
        ];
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
