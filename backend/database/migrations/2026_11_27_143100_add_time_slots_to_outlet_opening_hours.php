<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly opening hours now allow up to three time slots per day. Saved
 * schedules only had one `open` / `close` window per day; this copies that
 * window into the new `slots` list so every stored row has the same shape.
 * The `open` / `close` keys are kept (they mirror the first slot).
 *
 * Rows that already have `slots` are left alone, so re-running is safe.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['restaurants', 'stores'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'opening_hours')) {
                continue;
            }

            DB::table($table)
                ->whereNotNull('opening_hours')
                ->select(['id', 'opening_hours'])
                ->chunkById(200, function ($rows) use ($table): void {
                    foreach ($rows as $row) {
                        $converted = $this->convert($row->opening_hours);

                        if ($converted !== null) {
                            DB::table($table)->where('id', $row->id)->update(['opening_hours' => json_encode($converted)]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        // Additive: the `slots` key is ignored by code that predates it.
    }

    /**
     * The schedule with a `slots` list on every day, or null when nothing
     * needs to change.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function convert(mixed $raw): ?array
    {
        $hours = is_string($raw) ? json_decode($raw, true) : $raw;

        if (is_array($hours) && isset($hours['hours']) && is_array($hours['hours'])) {
            $hours = $hours['hours'];
        }

        if (! is_array($hours) || $hours === []) {
            return null;
        }

        $changed = false;

        foreach ($hours as $index => $day) {
            if (! is_array($day) || array_key_exists('slots', $day)) {
                continue;
            }

            $closed = filter_var($day['closed'] ?? false, FILTER_VALIDATE_BOOL);
            $open = $this->time($day['open'] ?? null);
            $close = $this->time($day['close'] ?? null);

            $hours[$index]['slots'] = (! $closed && $open !== null && $close !== null)
                ? [['open' => $open, 'close' => $close]]
                : [];
            $changed = true;
        }

        return $changed ? array_values($hours) : null;
    }

    private function time(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^(\d{1,2}):(\d{2})/', $value, $match)) {
            return null;
        }

        $hours = (int) $match[1];
        $minutes = (int) $match[2];

        return $hours <= 23 && $minutes <= 59 ? sprintf('%02d:%02d', $hours, $minutes) : null;
    }
};
