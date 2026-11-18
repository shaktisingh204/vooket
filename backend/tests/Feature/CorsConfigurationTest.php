<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsConfigurationTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originalEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            $this->writeEnv($key, $value === false ? null : $value);
        }

        parent::tearDown();
    }

    public function test_allowed_origins_come_from_comma_separated_env(): void
    {
        $config = $this->loadCorsConfig('production', ' https://admin.example.com, https://vendor.example.com ,,');

        $this->assertSame(['https://admin.example.com', 'https://vendor.example.com'], $config['allowed_origins']);
    }

    public function test_local_environment_defaults_to_vite_dev_servers(): void
    {
        $config = $this->loadCorsConfig('local', null);

        $this->assertContains('http://localhost:5173', $config['allowed_origins']);
        $this->assertContains('http://127.0.0.1:5177', $config['allowed_origins']);
    }

    public function test_non_local_environment_without_env_trusts_no_origins(): void
    {
        foreach (['production', 'staging', 'testing'] as $environment) {
            $config = $this->loadCorsConfig($environment, null);

            $this->assertSame([], $config['allowed_origins'], $environment);
        }
    }

    public function test_explicit_env_overrides_local_defaults(): void
    {
        $config = $this->loadCorsConfig('local', 'https://app.example.com');

        $this->assertSame(['https://app.example.com'], $config['allowed_origins']);
    }

    public function test_preflight_is_only_allowed_for_configured_origins(): void
    {
        config(['cors.allowed_origins' => ['https://admin.example.com', 'https://vendor.example.com']]);

        $this->call('OPTIONS', '/api/v1/auth/login', server: [
            'HTTP_ORIGIN' => 'https://admin.example.com',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertHeader('Access-Control-Allow-Origin', 'https://admin.example.com');

        $this->call('OPTIONS', '/api/v1/auth/login', server: [
            'HTTP_ORIGIN' => 'https://evil.example.net',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');

        $this->call('OPTIONS', '/api/v1/auth/login', server: [
            'HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    /**
     * Evaluate config/cors.php against the given environment variables.
     *
     * @return array<string, mixed>
     */
    private function loadCorsConfig(string $appEnv, ?string $origins): array
    {
        $this->rememberEnv('APP_ENV');
        $this->rememberEnv('CORS_ALLOWED_ORIGINS');
        $this->writeEnv('APP_ENV', $appEnv);
        $this->writeEnv('CORS_ALLOWED_ORIGINS', $origins);

        return require config_path('cors.php');
    }

    private function rememberEnv(string $key): void
    {
        if (! array_key_exists($key, $this->originalEnv)) {
            $this->originalEnv[$key] = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        }
    }

    private function writeEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);

            return;
        }

        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv("{$key}={$value}");
    }
}
