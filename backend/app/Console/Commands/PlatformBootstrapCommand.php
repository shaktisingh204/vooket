<?php

namespace App\Console\Commands;

use App\Services\Integration\GoLiveChecker;
use App\Services\PlatformBootstrapService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Schema;

class PlatformBootstrapCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'platform:bootstrap
                            {--skip-categories : Do not create the default platform category tree}
                            {--force : Run in production without confirmation}';

    protected $description = 'Load production defaults (roles & permissions, bootstrap admin, settings, feature flags, tax/loyalty/referral rules, vehicle types with zone-independent fares, categories). Idempotent: only creates what is missing, never overwrites admin changes, never creates zones or demo data.';

    public function handle(PlatformBootstrapService $bootstrapper, GoLiveChecker $goLive): int
    {
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        foreach (['roles', 'permissions', 'app_settings', 'categories', 'vehicle_types', 'fare_rules'] as $table) {
            if (! Schema::hasTable($table)) {
                $this->error("Table '{$table}' is missing. Run `php artisan migrate --force` first.");

                return self::FAILURE;
            }
        }

        $roles = [];
        $this->components->task('Roles, permissions and bootstrap admin', function () use ($bootstrapper, &$roles) {
            // Re-runs keep admin role edits: a permission an admin revoked is
            // never re-granted (see PlatformBootstrapService::rolesAndPermissions).
            $roles = $bootstrapper->rolesAndPermissions(
                fn () => $this->callSilent('db:seed', ['--class' => RolePermissionSeeder::class, '--force' => true])
            );
        });

        $summary = ['roles' => $roles] + $bootstrapper->run(withCategories: ! $this->option('skip-categories'));

        $this->table(
            ['Section', 'Created', 'Already present'],
            collect($summary)->map(fn (array $counts, string $section) => [
                str_replace('_', ' ', $section),
                $counts['created'],
                $counts['existing'],
            ])->values()->all()
        );

        $this->line('No zones or demo data were created. Draw zones in Admin → Zones before taking orders.');

        if (! app()->environment(['local', 'testing']) && blank(config('app.bootstrap_admin.email'))) {
            $this->warn('SEED_ADMIN_EMAIL / SEED_ADMIN_PASSWORD are not set, so no super admin was created.');
        }

        $critical = $goLive->criticalMessages();

        if ($critical !== []) {
            $this->newLine();
            $this->warn('Go-live is still blocked (see `php artisan go-live:check`):');
            foreach ($critical as $message) {
                $this->line('  - '.$message);
            }
        }

        $this->info('Platform bootstrap complete.');

        return self::SUCCESS;
    }
}
