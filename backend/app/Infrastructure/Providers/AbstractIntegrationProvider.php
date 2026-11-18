<?php

namespace App\Infrastructure\Providers;

abstract class AbstractIntegrationProvider
{
    protected string $service;

    protected array $config = [];

    /** @var callable[]|array */
    protected array $callbacks = [];

    public function __construct(array $config = [])
    {
        $this->config = $config;
        $this->service = (string) ($config['service'] ?? 'unknown');
    }

    /**
     * Read a credential. Never call this from unreachable code paths.
     */
    protected function cred(string $key, mixed $default = null): mixed
    {
        return $this->config['credentials'][$key] ?? $default;
    }

    /**
     * Read a non-secret option.
     */
    protected function opt(string $key, mixed $default = null): mixed
    {
        return $this->config['settings'][$key] ?? $default;
    }

    /**
     * Turn a connection-test failure into a fixed, credential-free message.
     *
     * HTTP client exceptions embed the full request URL (including `?key=`
     * query credentials) and provider payloads, and the test result is both
     * returned to the admin client and stored in last_test_message, so the
     * raw text is only reported to the log.
     */
    protected function connectionFailureMessage(string $providerLabel, \Throwable $e): string
    {
        report($e);

        $raw = $e->getMessage();

        if (str_contains($raw, 'cURL error 60') || stripos($raw, 'SSL certificate problem') !== false || stripos($raw, 'certificate verify failed') !== false) {
            return "{$providerLabel} connection failed: TLS certificate validation failed. Check the server CA bundle.";
        }

        if (str_contains($raw, 'cURL error 28') || stripos($raw, 'timed out') !== false) {
            return "{$providerLabel} connection failed: the request timed out. Check outbound network access.";
        }

        if (str_contains($raw, 'cURL error 6') || stripos($raw, 'Could not resolve host') !== false) {
            return "{$providerLabel} connection failed: the host could not be resolved. Check DNS/network connectivity.";
        }

        return "{$providerLabel} connection failed. See the application log for details.";
    }

    /**
     * Return resolved config for test-connection / status purposes.
     */
    public function configState(): array
    {
        return [
            'service' => $this->service,
            'provider' => $this->config['provider'] ?? get_class($this),
            'environment' => $this->config['environment'] ?? 'test',
            'enabled' => (bool) ($this->config['enabled'] ?? true),
        ];
    }
}
