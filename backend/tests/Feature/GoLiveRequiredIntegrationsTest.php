<?php

namespace Tests\Feature;

use App\Models\IntegrationSetting;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Integration\GoLiveChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ConfiguresGoLiveIntegrations;
use Tests\TestCase;

/**
 * Production must never run silently on mock SMS, push, email or maps: the
 * go-live check, GET /up and the admin panel all fail with a report naming
 * the missing keys.
 */
class GoLiveRequiredIntegrationsTest extends TestCase
{
    use ConfiguresGoLiveIntegrations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    public function test_production_without_sms_push_email_or_maps_keys_fails_with_a_clear_report(): void
    {
        $this->goProduction();
        $this->clearGoLiveIntegrationEnvKeys();

        $this->get('/up')->assertStatus(500);

        $this->artisan('go-live:check')
            ->expectsOutputToContain('Blocking go-live:')
            ->expectsOutputToContain('SMS / OTP (MSG91): Not configured, running on the mock provider. Missing: Auth Key, OTP Template ID.')
            ->expectsOutputToContain('Push notifications (Firebase): Not configured')
            ->expectsOutputToContain('Email (SMTP): Not configured')
            ->expectsOutputToContain('Maps (Google): Not configured, running on the mock provider. Missing: Server/backend API key.')
            ->expectsOutputToContain('Go-live check FAILED')
            ->assertFailed();

        $checks = collect(app(GoLiveChecker::class)->checks())->keyBy('key');
        foreach (['otp', 'push', 'smtp', 'maps'] as $service) {
            $this->assertSame(GoLiveChecker::STATUS_CRITICAL, $checks[$service]['status'], $service);
            $this->assertStringContainsString('Fix:', $checks[$service]['message']);
        }
        $this->assertStringContainsString('Missing: Project ID, Service account email, Service account private key.', $checks['push']['message']);
        $this->assertStringContainsString('Missing: SMTP Host, SMTP Port, SMTP Username, SMTP Password, From Email, From Name.', $checks['smtp']['message']);
    }

    public function test_production_passes_once_every_required_integration_is_configured(): void
    {
        $this->goProduction();
        $this->configureGoLiveIntegrations();

        $this->get('/up')->assertOk();
        $this->artisan('go-live:check', ['--strict' => true])->assertSuccessful();

        $statuses = collect(app(GoLiveChecker::class)->checks())->pluck('status', 'key');
        foreach (['otp', 'push', 'smtp', 'maps'] as $service) {
            $this->assertSame(GoLiveChecker::STATUS_OK, $statuses[$service], $service);
        }
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function requiredServices(): array
    {
        return [
            'sms' => ['otp', 'SMS / OTP (MSG91)'],
            'push' => ['push', 'Push notifications (Firebase)'],
            'email' => ['smtp', 'Email (SMTP)'],
            'maps' => ['maps', 'Maps (Google)'],
        ];
    }

    #[DataProvider('requiredServices')]
    public function test_any_single_missing_integration_blocks_go_live(string $service, string $label): void
    {
        $this->goProduction();
        $this->configureGoLiveIntegrations(except: [$service]);

        $this->get('/up')->assertStatus(500);
        $this->artisan('go-live:check')
            ->expectsOutputToContain("{$label}: Not configured")
            ->assertFailed();

        $critical = collect(app(GoLiveChecker::class)->checks())->where('status', GoLiveChecker::STATUS_CRITICAL)->pluck('key')->all();
        $this->assertSame([$service], $critical);
    }

    public function test_keys_saved_but_integration_switched_off_still_blocks_go_live(): void
    {
        $this->goProduction();
        $this->configureGoLiveIntegrations();
        IntegrationSetting::where('service', 'otp')->update(['is_enabled' => false]);
        Cache::flush();

        $check = collect(app(GoLiveChecker::class)->checks())->firstWhere('key', 'otp');

        $this->assertSame(GoLiveChecker::STATUS_CRITICAL, $check['status']);
        $this->assertStringContainsString('Integration is disabled in settings.', $check['message']);
        $this->get('/up')->assertStatus(500);
    }

    public function test_a_blank_key_does_not_count_as_configured(): void
    {
        $this->goProduction();
        $this->configureGoLiveIntegrations();
        IntegrationSetting::where('service', 'push')->first()->update([
            'credentials' => ['project_id' => 'vooket-prod', 'client_email' => '   ', 'private_key' => 'fake-private-key'],
        ]);
        Cache::flush();

        $check = collect(app(GoLiveChecker::class)->checks())->firstWhere('key', 'push');

        $this->assertSame(GoLiveChecker::STATUS_CRITICAL, $check['status']);
        $this->assertStringContainsString('Missing: Service account email.', $check['message']);
    }

    public function test_a_missing_maps_browser_key_is_a_warning_that_fails_only_strict_mode(): void
    {
        $this->goProduction();
        $this->configureGoLiveIntegrations();
        IntegrationSetting::where('service', 'maps')->first()->update(['credentials' => ['server_key' => 'maps-server-key']]);
        Cache::flush();

        $check = collect(app(GoLiveChecker::class)->checks())->firstWhere('key', 'maps');
        $this->assertSame(GoLiveChecker::STATUS_WARNING, $check['status']);
        $this->assertStringContainsString('browser (public) key is missing', $check['message']);

        $this->get('/up')->assertOk();
        $this->artisan('go-live:check')->assertSuccessful();
        $this->artisan('go-live:check', ['--strict' => true])->assertFailed();
    }

    public function test_missing_keys_are_only_warnings_outside_production(): void
    {
        config(['integrations.mode' => 'live']);
        $this->clearGoLiveIntegrationEnvKeys();

        $statuses = collect(app(GoLiveChecker::class)->checks())->pluck('status', 'key');
        foreach (['otp', 'push', 'smtp', 'maps'] as $service) {
            $this->assertSame(GoLiveChecker::STATUS_WARNING, $statuses[$service], $service);
        }

        $this->get('/up')->assertOk();
    }

    public function test_json_report_lists_the_failing_integrations(): void
    {
        $this->goProduction();
        $this->configureGoLiveIntegrations(except: ['smtp']);

        $exitCode = Artisan::call('go-live:check', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertSame(1, $exitCode);
        $this->assertFalse($report['ready']);
        $this->assertSame('critical', collect($report['checks'])->firstWhere('key', 'smtp')['status']);
    }

    public function test_admin_integration_cards_flag_each_missing_integration(): void
    {
        $this->goProduction();
        $this->configureGoLiveIntegrations(except: ['otp', 'maps']);

        $rows = collect($this->actingAs($this->admin(['integrations.view']), 'sanctum')
            ->getJson('/api/v1/admin/integrations')
            ->assertOk()
            ->json('data'))->keyBy('service');

        $this->assertStringContainsString('Missing: Auth Key', (string) $rows['otp']['go_live_blocker']);
        $this->assertStringContainsString('Missing: Server/backend API key', (string) $rows['maps']['go_live_blocker']);
        $this->assertNull($rows['push']['go_live_blocker']);
        $this->assertNull($rows['smtp']['go_live_blocker']);

        $report = $this->getJson('/api/v1/admin/integrations/go-live')->assertOk()->json('data');
        $this->assertFalse($report['ready']);
        $this->assertSame(['otp', 'maps'], collect($report['checks'])->where('status', 'critical')->pluck('key')->values()->all());
    }

    public function test_the_report_never_exposes_the_saved_secrets(): void
    {
        $this->goProduction();
        $this->configureGoLiveIntegrations();

        $json = json_encode(app(GoLiveChecker::class)->report());

        foreach (['msg91-auth-key', 'fake-private-key', 'mail-secret', 'maps-server-key'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $json);
        }
    }

    private function goProduction(): void
    {
        $this->app['env'] = 'production';
        config(['integrations.mode' => 'live']);

        // Payments are covered by GoLiveHygieneTest; configure them so only
        // the integrations under test decide the outcome here.
        IntegrationSetting::create([
            'service' => 'payments',
            'provider' => 'razorpay',
            'environment' => 'test',
            'is_enabled' => true,
            'credentials' => ['key_id' => 'rzp_test_PublicKeyId', 'key_secret' => 'rzp_test_SecretKey'],
        ]);

        Cache::flush();
    }

    /**
     * @param  list<string>  $permissions
     */
    private function admin(array $permissions): User
    {
        $role = Role::updateOrCreate(['slug' => 'operations_admin'], ['name' => 'Operations Admin', 'is_system' => true]);
        foreach ($permissions as $slug) {
            Permission::updateOrCreate(['slug' => $slug], ['name' => $slug, 'module' => 'integrations']);
        }
        $role->permissions()->sync(Permission::whereIn('slug', $permissions)->pluck('id'));

        $admin = User::factory()->create(['user_type' => 'admin', 'is_active' => true]);
        $admin->roles()->sync([$role->id]);

        return $admin;
    }
}
