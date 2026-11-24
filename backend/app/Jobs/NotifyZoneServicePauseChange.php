<?php

namespace App\Jobs;

use App\Models\ZoneServiceClosure;
use App\Services\Maps\ZoneClosureService;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the people a zone service pause affects that it started or ended:
 * vendors in the zone whose vertical is paused (owner and staff), and the
 * delivery partners / drivers working in the zone for that service. Each
 * recipient gets an in-app inbox row and a push through NotificationDispatcher.
 *
 * Queued so pausing or reopening a zone never waits on the fan-out.
 */
class NotifyZoneServicePauseChange implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const PAUSED = 'paused';

    public const RESUMED = 'resumed';

    public int $tries = 1;

    public function __construct(
        public int $closureId,
        public string $change,
    ) {}

    public function handle(ZoneClosureService $closures, NotificationDispatcher $notifications): void
    {
        $closure = ZoneServiceClosure::query()->with('zone:id,name')->find($this->closureId);

        if ($closure === null) {
            return;
        }

        // A pause reopened before this job ran is no longer news.
        if ($this->change === self::PAUSED && $closure->reopened_at !== null) {
            return;
        }

        $vars = $closures->notificationVars($closure);
        $recipients = $closures->affectedRecipients($closure);

        foreach ($recipients as $audience => $userIds) {
            $key = "{$audience}.zone_service_{$this->change}";
            $options = [
                'reference' => ['zone_service_closure', $closure->id],
                'data' => [
                    'closure_id' => $closure->id,
                    'zone_id' => $closure->zone_id,
                    'service' => $closure->service,
                    'reopens_at' => $closure->reopens_at?->toIso8601String(),
                    'audience' => $audience === 'partner' ? 'delivery_partner' : $audience,
                ],
            ];

            foreach ($userIds as $userId) {
                $notifications->notify($userId, $key, $vars, $options);
            }
        }
    }
}
