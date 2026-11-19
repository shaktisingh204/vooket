<?php

namespace App\Console\Commands;

use App\Services\Integration\GoLiveChecker;
use Illuminate\Console\Command;

class GoLiveCheckCommand extends Command
{
    protected $signature = 'go-live:check
                            {--strict : Also fail on warnings}
                            {--json : Print the report as JSON}';

    protected $description = 'Check go-live readiness (payment gateway, THIRD_PARTY_MODE, APP_DEBUG, SMS/OTP, push, email and maps keys). Exits non-zero when a check blocks go-live.';

    public function handle(GoLiveChecker $checker): int
    {
        $report = $checker->report();

        $failed = ! $report['ready']
            || ($this->option('strict') && collect($report['checks'])->contains('status', GoLiveChecker::STATUS_WARNING));

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        $this->table(
            ['Check', 'Status', 'Details'],
            collect($report['checks'])->map(fn (array $check) => [
                $check['label'],
                strtoupper($check['status']),
                $check['message'],
            ])->all()
        );

        $this->line('Environment: '.$report['environment']);
        $this->line('Online payments available: '.($report['online_payments_available'] ? 'yes' : 'no'));

        $blocking = collect($report['checks'])->where('status', GoLiveChecker::STATUS_CRITICAL);

        if ($blocking->isNotEmpty()) {
            $this->newLine();
            $this->error('Blocking go-live:');

            foreach ($blocking as $check) {
                $this->line("  - {$check['label']}: {$check['message']}");
            }
        }

        if ($failed) {
            $this->error($report['ready']
                ? 'Go-live check failed (--strict): resolve the warnings above.'
                : 'Go-live check FAILED: resolve the critical items above before launch.');

            return self::FAILURE;
        }

        $this->info('Go-live check passed.');

        return self::SUCCESS;
    }
}
