<?php

namespace App\Providers;

use App\Services\Integration\GoLiveChecker;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Makes go-live misconfiguration loud instead of silent:
 *
 *  - GET /up (Laravel's health route) fails with HTTP 500 while any
 *    GoLiveChecker check is critical (production only), so uptime monitors
 *    and load balancers flag it;
 *  - every booted production process logs a CRITICAL entry (throttled to one
 *    every ten minutes) while a check is critical;
 *  - `php artisan about` shows a Go-live section.
 *
 * The app still boots: refusing to boot would also take the admin panel down,
 * which is where the payment keys are entered to fix it.
 */
class GoLiveServiceProvider extends ServiceProvider
{
    public const LOG_THROTTLE_KEY = 'go-live:critical-logged';

    public function boot(): void
    {
        Event::listen(DiagnosingHealth::class, fn () => $this->app->make(GoLiveChecker::class)->assertReady());

        AboutCommand::add('Go-live', fn () => $this->aboutRows());

        if ($this->app->isProduction()) {
            $this->app->booted(fn () => $this->logCriticalProblems());
        }
    }

    private function logCriticalProblems(): void
    {
        try {
            $critical = $this->app->make(GoLiveChecker::class)->criticalMessages();

            if ($critical !== [] && Cache::add(self::LOG_THROTTLE_KEY, true, now()->addMinutes(10))) {
                Log::critical('GO-LIVE CHECK FAILED: '.implode(' | ', $critical));
            }
        } catch (Throwable) {
            // Database or cache not ready yet (fresh install before migrate):
            // never break booting over a diagnostic.
        }
    }

    /**
     * @return array<string, string>
     */
    private function aboutRows(): array
    {
        try {
            $report = $this->app->make(GoLiveChecker::class)->report();
        } catch (Throwable) {
            return ['Status' => 'unavailable (database not ready)'];
        }

        $rows = ['Ready' => $report['ready'] ? '<fg=green;options=bold>YES</>' : '<fg=red;options=bold>NO</>'];

        foreach ($report['checks'] as $check) {
            $rows[$check['label']] = match ($check['status']) {
                GoLiveChecker::STATUS_OK => '<fg=green>OK</>',
                GoLiveChecker::STATUS_WARNING => '<fg=yellow>WARNING</>',
                default => '<fg=red;options=bold>CRITICAL</>',
            };
        }

        return $rows;
    }
}
