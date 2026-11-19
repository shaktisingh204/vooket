<?php

namespace Tests\Unit;

use Illuminate\Console\Command;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/**
 * Regression guard for deploy-time artisan runs.
 *
 * The console kernel instantiates every command when artisan boots, so a
 * command that takes services in its constructor runs their construction for
 * every artisan call. When that chain touches the database or cache (e.g.
 * WalletService -> WebhookNotifier -> IntegrationManager), these break:
 *
 *  - composer install (post-autoload-dump runs package:discover) before .env
 *    exists, as in CI and the VPS runbook;
 *  - the Docker build (backend/Dockerfile runs package:discover with no .env
 *    and no database);
 *  - `php artisan key:generate` on a fresh host.
 *
 * Commands must take their dependencies in handle() instead.
 */
class ArtisanBootWithoutDatabaseTest extends TestCase
{
    private function backendPath(string $path = ''): string
    {
        return rtrim(dirname(__DIR__, 2).'/'.$path, '/');
    }

    public function test_no_artisan_command_takes_dependencies_in_its_constructor(): void
    {
        $offenders = [];

        foreach (Finder::create()->files()->in($this->backendPath('app/Console/Commands'))->name('*.php') as $file) {
            $relative = str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            $class = 'App\\Console\\Commands\\'.$relative;

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if (! $reflection->isSubclassOf(Command::class) || $reflection->isAbstract()) {
                continue;
            }

            $constructor = $reflection->getConstructor();
            if ($constructor !== null
                && $constructor->getDeclaringClass()->getName() === $class
                && $constructor->getNumberOfParameters() > 0) {
                $offenders[] = $class;
            }
        }

        $this->assertSame([], $offenders, 'These commands inject dependencies through the constructor; move them to handle(): '.implode(', ', $offenders));
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function unreachableBackends(): array
    {
        return [
            // Docker build / composer install before .env: sqlite default with
            // no database file.
            'missing sqlite file' => [[
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => '/nonexistent-'.bin2hex(random_bytes(4)).'/database.sqlite',
                'CACHE_STORE' => 'database',
            ]],
            // CI / fresh VPS with .env.example copied: MySQL and Redis not
            // running yet.
            'mysql and redis refused' => [[
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => '127.0.0.1',
                'DB_PORT' => '1',
                'REDIS_HOST' => '127.0.0.1',
                'REDIS_PORT' => '1',
                'CACHE_STORE' => 'redis',
            ]],
        ];
    }

    /**
     * @param  array<string, string>  $backend
     */
    #[DataProvider('unreachableBackends')]
    public function test_deploy_time_artisan_commands_boot_without_a_database(array $backend): void
    {
        $scratch = sys_get_temp_dir().'/artisan-boot-'.bin2hex(random_bytes(6));
        mkdir($scratch);

        // Point every bootstrap cache at a scratch directory so this test never
        // rewrites the working tree's bootstrap/cache and no cached config
        // hides the environment below.
        $env = $backend + [
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => '',
            'APP_CONFIG_CACHE' => $scratch.'/config.php',
            'APP_PACKAGES_CACHE' => $scratch.'/packages.php',
            'APP_SERVICES_CACHE' => $scratch.'/services.php',
            'APP_ROUTES_CACHE' => $scratch.'/routes.php',
            'APP_EVENTS_CACHE' => $scratch.'/events.php',
            'DB_URL' => '',
            'QUEUE_CONNECTION' => 'database',
            'SESSION_DRIVER' => 'database',
            'BROADCAST_CONNECTION' => 'reverb',
            'LOG_CHANNEL' => 'null',
        ];

        try {
            foreach ([['package:discover'], ['list'], ['key:generate', '--show']] as $arguments) {
                $process = new Process([PHP_BINARY, 'artisan', ...$arguments, '--no-ansi', '--no-interaction'], $this->backendPath(), $env, null, 60);
                $process->run();

                $this->assertSame(
                    0,
                    $process->getExitCode(),
                    'php artisan '.implode(' ', $arguments)." failed without a reachable database:\n".$process->getOutput().$process->getErrorOutput()
                );
            }

            $this->assertFileExists($scratch.'/packages.php');
            $this->assertStringContainsString('demo:seed-zone', (new Process([PHP_BINARY, 'artisan', 'list', '--no-ansi'], $this->backendPath(), $env, null, 60))->mustRun()->getOutput());
        } finally {
            array_map('unlink', glob($scratch.'/*') ?: []);
            rmdir($scratch);
        }
    }
}
