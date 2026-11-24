<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Database\Seeders\ConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The product is called Vooket: user-visible branding (platform name, wallet
 * label, emails) must never fall back to the retired "SuperApp" or
 * "SuperBasket" names.
 */
class VooketBrandingTest extends TestCase
{
    use RefreshDatabase;

    private function setPlatformName(?string $value): void
    {
        AppSetting::updateOrCreate(
            ['key' => 'platform_name'],
            ['group' => 'general', 'label' => 'Platform Name', 'value' => $value, 'type' => 'string', 'is_public' => true]
        );
    }

    private function runRenameMigration(): void
    {
        $migration = require database_path('migrations/2026_12_01_090000_rename_platform_name_to_vooket.php');
        $migration->up();
    }

    public function test_the_default_platform_name_is_vooket(): void
    {
        $setting = collect(ConfigurationSeeder::defaultSettings())->firstWhere('key', 'platform_name');

        $this->assertSame('Vooket', $setting['value']);
    }

    public function test_app_config_falls_back_to_vooket_when_no_name_is_configured(): void
    {
        AppSetting::where('key', 'platform_name')->delete();

        $this->getJson('/api/v1/app-config')->assertOk()
            ->assertJsonPath('data.branding.name', 'Vooket');
    }

    public function test_the_migration_renames_an_old_superapp_platform_name(): void
    {
        $this->setPlatformName('SuperApp');

        $this->runRenameMigration();

        $this->assertSame('Vooket', AppSetting::where('key', 'platform_name')->value('value'));
        $this->getJson('/api/v1/app-config')->assertOk()
            ->assertJsonPath('data.branding.name', 'Vooket');
    }

    public function test_the_migration_renames_an_old_superbasket_platform_name(): void
    {
        $this->setPlatformName('SuperBasket');

        $this->runRenameMigration();

        $this->assertSame('Vooket', AppSetting::where('key', 'platform_name')->value('value'));
    }

    public function test_the_migration_keeps_a_name_an_admin_chose(): void
    {
        $this->setPlatformName('Vooket Balasore');

        $this->runRenameMigration();

        $this->assertSame('Vooket Balasore', AppSetting::where('key', 'platform_name')->value('value'));
    }

    public function test_the_password_reset_email_names_vooket(): void
    {
        config(['app.name' => 'Vooket']);
        $user = User::factory()->create(['name' => 'Asha']);

        $mail = (new ResetPasswordNotification('raw-token'))->toMail($user);

        $this->assertSame('Reset your Vooket password', $mail->subject);
        $this->assertStringContainsString('Vooket account', implode(' ', $mail->introLines));
        $this->assertStringNotContainsStringIgnoringCase('superapp', $mail->subject.implode(' ', $mail->introLines));
    }
}
