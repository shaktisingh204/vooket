<?php

namespace Tests\Unit;

use Composer\Semver\Semver;
use PHPUnit\Framework\TestCase;

/**
 * Guards against the deploy images drifting below the PHP version the lock
 * file needs (Symfony 8 requires PHP >= 8.4.1). A mismatch makes the Docker
 * build fail in platform_check.php and CI fail at composer install.
 */
class DeploymentPlatformTest extends TestCase
{
    private function backendPath(string $path): string
    {
        return dirname(__DIR__, 2).'/'.$path;
    }

    /**
     * @return array<string, string> package name => php constraint
     */
    private function lockedPhpConstraints(): array
    {
        $lock = json_decode((string) file_get_contents($this->backendPath('composer.lock')), true);
        $constraints = [];

        foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $package) {
            if (isset($package['require']['php'])) {
                $constraints[$package['name']] = $package['require']['php'];
            }
        }

        $composer = json_decode((string) file_get_contents($this->backendPath('composer.json')), true);
        $constraints['composer.json'] = $composer['require']['php'];

        return $constraints;
    }

    /**
     * Latest patch of a minor line, e.g. "8.4" -> "8.4.99", since the
     * php:X.Y images and setup-php X.Y always ship the newest patch release.
     */
    private function latestPatch(string $minor): string
    {
        return $minor.'.99';
    }

    private function assertMinorSatisfiesLock(string $minor, string $where): void
    {
        foreach ($this->lockedPhpConstraints() as $name => $constraint) {
            $this->assertTrue(
                Semver::satisfies($this->latestPatch($minor), $constraint),
                "{$where} runs PHP {$minor}, but {$name} requires php {$constraint}."
            );
        }

        // The lowest patch of that line must also pass composer.json, so the
        // declared constraint is never looser than what the lock really needs.
        $composer = json_decode((string) file_get_contents($this->backendPath('composer.json')), true);
        $this->assertTrue(
            Semver::satisfies($minor.'.1', $composer['require']['php']),
            "{$where} runs PHP {$minor}, outside composer.json's php constraint."
        );
    }

    public function test_dockerfile_runtime_php_satisfies_the_lock_file(): void
    {
        $dockerfile = (string) file_get_contents($this->backendPath('Dockerfile'));

        $this->assertMatchesRegularExpression('/^FROM php:(\d+\.\d+)-fpm/m', $dockerfile);
        preg_match('/^FROM php:(\d+\.\d+)-fpm/m', $dockerfile, $m);

        $this->assertMinorSatisfiesLock($m[1], 'backend/Dockerfile');
    }

    public function test_dockerfile_does_not_ignore_the_php_platform_requirement(): void
    {
        $dockerfile = (string) file_get_contents($this->backendPath('Dockerfile'));

        $this->assertStringNotContainsString('--ignore-platform-reqs', $dockerfile);
    }

    public function test_ci_php_version_satisfies_the_lock_file(): void
    {
        $ci = $this->backendPath('../.github/workflows/ci.yml');
        if (! is_file($ci)) {
            $this->markTestSkipped('CI workflow not present in this checkout.');
        }

        preg_match_all("/php-version:\s*'?(\d+\.\d+)'?/", (string) file_get_contents($ci), $m);
        $this->assertNotEmpty($m[1], 'No php-version found in ci.yml.');

        foreach ($m[1] as $minor) {
            $this->assertMinorSatisfiesLock($minor, '.github/workflows/ci.yml');
        }
    }
}
