<?php

namespace Database\Seeders\Concerns;

/**
 * Demo seeders create users with publicly known passwords (e.g. "password").
 * Those accounts must never exist outside a developer machine or the test
 * suite, so every such seeder calls {@see demoSeedingAllowed()} first and
 * becomes a no-op in staging/production — even when invoked directly with
 * `php artisan db:seed --class=...`.
 */
trait GuardsDemoSeeding
{
    /** Environments where demo / known-password accounts may be seeded. */
    protected function demoEnvironments(): array
    {
        return ['local', 'testing'];
    }

    protected function demoSeedingAllowed(): bool
    {
        if (app()->environment($this->demoEnvironments())) {
            return true;
        }

        $this->command?->warn(sprintf(
            'Skipping %s: demo data with known passwords is only seeded when APP_ENV is %s.',
            class_basename(static::class),
            implode(' or ', $this->demoEnvironments()),
        ));

        return false;
    }
}
