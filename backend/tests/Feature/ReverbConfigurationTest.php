<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ReverbConfigurationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string|false> */
    private array $originalEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            $this->writeEnv($key, $value === false ? null : $value);
        }

        parent::tearDown();
    }

    public function test_allowed_origins_add_the_api_host_so_mobile_sockets_are_accepted(): void
    {
        $origins = $this->loadAllowedOrigins(
            'vooket.sabnode.com, vooket-vendor.sabnode.com',
            appUrl: 'https://vooket-api.sabnode.com',
        );

        $this->assertSame(['vooket.sabnode.com', 'vooket-vendor.sabnode.com', 'vooket-api.sabnode.com'], $origins);
    }

    public function test_full_origins_are_reduced_to_the_hosts_reverb_compares(): void
    {
        $origins = $this->loadAllowedOrigins(
            'https://Admin.example.com, http://vendor.example.com:8443/path,*.example.org,,',
            appUrl: 'https://api.example.com',
            publicHost: 'ws.example.com',
        );

        $this->assertSame(['admin.example.com', 'vendor.example.com', '*.example.org', 'api.example.com', 'ws.example.com'], $origins);
    }

    public function test_api_host_is_not_duplicated_and_localhost_is_not_added(): void
    {
        $this->assertSame(
            ['api.example.com'],
            $this->loadAllowedOrigins('https://api.example.com', appUrl: 'https://api.example.com'),
        );
        $this->assertSame(
            ['admin.example.com'],
            $this->loadAllowedOrigins('admin.example.com', appUrl: 'http://localhost:8000'),
        );
    }

    public function test_wildcard_or_empty_setting_allows_every_origin(): void
    {
        $this->assertSame(['*'], $this->loadAllowedOrigins('*', appUrl: 'https://api.example.com'));
        $this->assertSame(['*'], $this->loadAllowedOrigins('admin.example.com,*', appUrl: 'https://api.example.com'));
        $this->assertSame(['*'], $this->loadAllowedOrigins(null, appUrl: 'https://api.example.com'));
    }

    public function test_unlisted_origin_is_still_refused(): void
    {
        $origins = $this->loadAllowedOrigins('vooket.sabnode.com', appUrl: 'https://vooket-api.sabnode.com');

        $this->assertNotContains('evil.example.net', $origins);
        $this->assertNotContains('*', $origins);
    }

    public function test_app_config_publishes_the_public_socket_address_not_the_internal_hop(): void
    {
        $this->setInternalReverbHop();
        config([
            'app.url' => 'https://vooket-api.sabnode.com',
            'reverb.public' => ['host' => null, 'port' => null, 'scheme' => null],
        ]);
        Cache::flush();

        $this->getJson('/api/v1/app-config')
            ->assertOk()
            ->assertJsonPath('data.realtime.host', 'vooket-api.sabnode.com')
            ->assertJsonPath('data.realtime.port', 443)
            ->assertJsonPath('data.realtime.scheme', 'https');
    }

    public function test_app_config_prefers_explicit_public_reverb_settings(): void
    {
        $this->setInternalReverbHop();
        config([
            'app.url' => 'https://api.example.com',
            'reverb.public' => ['host' => 'ws.example.com', 'port' => '8443', 'scheme' => 'https'],
        ]);
        Cache::flush();

        $this->getJson('/api/v1/app-config')
            ->assertOk()
            ->assertJsonPath('data.realtime.host', 'ws.example.com')
            ->assertJsonPath('data.realtime.port', 8443)
            ->assertJsonPath('data.realtime.scheme', 'https');
    }

    public function test_app_config_keeps_the_local_reverb_address_for_http_development(): void
    {
        $this->rememberEnv('REVERB_HOST');
        $this->rememberEnv('REVERB_PORT');
        $this->rememberEnv('REVERB_SCHEME');
        $this->writeEnv('REVERB_HOST', 'localhost');
        $this->writeEnv('REVERB_PORT', '8080');
        $this->writeEnv('REVERB_SCHEME', 'http');
        config([
            'app.url' => 'http://localhost:8000',
            'reverb.public' => ['host' => null, 'port' => null, 'scheme' => null],
        ]);
        Cache::flush();

        $this->getJson('/api/v1/app-config')
            ->assertOk()
            ->assertJsonPath('data.realtime.host', 'localhost')
            ->assertJsonPath('data.realtime.port', 8080)
            ->assertJsonPath('data.realtime.scheme', 'http');
    }

    /**
     * Evaluate config/reverb.php and return the app's allowed origins.
     *
     * @return list<string>
     */
    private function loadAllowedOrigins(?string $allowedOrigins, string $appUrl, ?string $publicHost = null): array
    {
        $this->rememberEnv('REVERB_ALLOWED_ORIGINS');
        $this->rememberEnv('APP_URL');
        $this->rememberEnv('REVERB_PUBLIC_HOST');
        $this->writeEnv('REVERB_ALLOWED_ORIGINS', $allowedOrigins);
        $this->writeEnv('APP_URL', $appUrl);
        $this->writeEnv('REVERB_PUBLIC_HOST', $publicHost);

        $config = require config_path('reverb.php');

        return $config['apps']['apps'][0]['allowed_origins'];
    }

    /** Docker Compose wiring: the API reaches Reverb at reverb:8080 over http. */
    private function setInternalReverbHop(): void
    {
        $this->rememberEnv('REVERB_HOST');
        $this->rememberEnv('REVERB_PORT');
        $this->rememberEnv('REVERB_SCHEME');
        $this->writeEnv('REVERB_HOST', 'reverb');
        $this->writeEnv('REVERB_PORT', '8080');
        $this->writeEnv('REVERB_SCHEME', 'http');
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
