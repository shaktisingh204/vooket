<?php

namespace App\Support\Realtime;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Best-effort publisher for realtime broadcast events.
 *
 * Events are dispatched only after the surrounding transaction commits (so a
 * rolled-back status never reaches a client) and any failure — an unreachable
 * Reverb server under a sync queue, a serialisation error — is logged and
 * swallowed. Realtime is a convenience channel; clients keep polling as the
 * source of truth.
 */
class RealtimePublisher
{
    public static function publish(object $event): void
    {
        DB::afterCommit(static function () use ($event): void {
            try {
                event($event);
            } catch (\Throwable $e) {
                Log::warning('Realtime broadcast failed', [
                    'event' => $event::class,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }
}
