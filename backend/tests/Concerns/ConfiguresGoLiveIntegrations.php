<?php

namespace Tests\Concerns;

use App\Models\IntegrationSetting;
use Illuminate\Support\Facades\Cache;

/**
 * Integration keys the go-live check requires in production (SMS/OTP, push,
 * email, maps). Environment keys from a developer's .env are cleared first so
 * the tests never depend on the machine they run on.
 */
trait ConfiguresGoLiveIntegrations
{
    /**
     * @return array<string, array{provider: string, credentials: array<string, string>}>
     */
    protected function goLiveIntegrationRows(): array
    {
        return [
            'otp' => ['provider' => 'msg91', 'credentials' => ['auth_key' => 'msg91-auth-key', 'otp_template_id' => 'tmpl-1']],
            'push' => ['provider' => 'firebase', 'credentials' => [
                'project_id' => 'vooket-prod', 'client_email' => 'push@vooket-prod.iam.gserviceaccount.com', 'private_key' => 'fake-private-key',
            ]],
            'smtp' => ['provider' => 'smtp', 'credentials' => [
                'host' => 'smtp.example.test', 'port' => '587', 'username' => 'mailer', 'password' => 'mail-secret',
                'from_email' => 'no-reply@example.test', 'from_name' => 'Vooket',
            ]],
            'maps' => ['provider' => 'google', 'credentials' => ['server_key' => 'maps-server-key', 'browser_key' => 'maps-browser-key']],
        ];
    }

    protected function clearGoLiveIntegrationEnvKeys(): void
    {
        foreach (['otp', 'push', 'smtp', 'maps'] as $service) {
            $keys = array_keys((array) config("integrations.credentials.{$service}", []));
            config(["integrations.credentials.{$service}" => array_fill_keys($keys, null)]);
        }

        Cache::flush();
    }

    /**
     * @param  list<string>  $except  services to leave unconfigured
     */
    protected function configureGoLiveIntegrations(array $except = []): void
    {
        $this->clearGoLiveIntegrationEnvKeys();

        foreach ($this->goLiveIntegrationRows() as $service => $row) {
            if (in_array($service, $except, true)) {
                continue;
            }

            IntegrationSetting::updateOrCreate(['service' => $service], [
                'provider' => $row['provider'],
                'environment' => 'test',
                'is_enabled' => true,
                'credentials' => $row['credentials'],
            ]);
        }

        Cache::flush();
    }
}
