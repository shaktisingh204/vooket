<?php

namespace App\Models\Concerns;

use App\Exceptions\ImmutableRecordException;
use App\Models\FinancialStatusLog;
use Illuminate\Database\Eloquent\Builder;

/**
 * Guards for payments, refunds, payouts and settlements.
 *
 * - The money a record carries (writeOnceAmountColumns) is written once: a
 *   column may go from NULL to a value, never from one value to another.
 *   Corrections are booked as new entries (an adjustment item, a refund, a
 *   reversing journal) instead. A model may name derivedAmountColumns that
 *   are aggregates of its own immutable entries (a settlement's totals); those
 *   move only through the model's own recalculation, never by a direct edit.
 * - The status moves only through transitionStatus(), which the finance
 *   services call. It checks the model's statusTransitions() map and the
 *   change is logged to financial_status_logs together with the save; a plain
 *   update() of the status is refused.
 * - The initial status of every new record is logged too, so the log holds
 *   the full lifecycle.
 * - Records are never deleted, and bulk query-builder writes that touch the
 *   amount or status are refused (FinancialRecordBuilder).
 *
 * On MySQL the amount and delete rules are also enforced by triggers (see the
 * guard_financial_records migration).
 */
trait GuardsFinancialRecord
{
    /**
     * Set by transitionStatus() for the duration of one save.
     *
     * @var array{reason: ?string, actor_id: ?int, context: array<string, mixed>}|null
     */
    private ?array $authorizedStatusTransition = null;

    /** Set by authorizeDerivedAmounts() for the duration of one save. */
    private bool $derivedAmountsAuthorized = false;

    /** @var array{from: ?string, to: ?string}|null */
    private ?array $pendingStatusLog = null;

    public static function bootGuardsFinancialRecord(): void
    {
        static::updating(function (self $model): void {
            $model->assertFinancialUpdateAllowed();
        });

        static::created(function (self $model): void {
            $model->logFinancialStatus(null, $model->getAttribute('status'), 'created', null, []);
        });

        static::updated(function (self $model): void {
            $model->flushPendingStatusLog();
        });

        static::deleting(function (self $model): void {
            throw ImmutableRecordException::forDelete($model::class);
        });
    }

    /**
     * Money columns that are written once.
     *
     * @return list<string>
     */
    abstract public function writeOnceAmountColumns(): array;

    /**
     * Aggregate money columns the model recomputes from its own immutable
     * entries. Empty for records that carry a single recorded amount.
     *
     * @return list<string>
     */
    public function derivedAmountColumns(): array
    {
        return [];
    }

    /**
     * Allowed status transitions, keyed by upper-case current status.
     *
     * @return array<string, list<string>>
     */
    abstract public function statusTransitions(): array;

    /**
     * Move the record to a new status, saving any accompanying attributes in
     * the same write. Refuses a transition the map does not allow and logs
     * the change with its reason and actor.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $context
     */
    public function transitionStatus(string $to, array $attributes = [], ?string $reason = null, ?int $actorId = null, array $context = []): bool
    {
        $from = $this->getAttribute('status');

        if ($from !== $to && ! $this->canTransitionTo($to)) {
            throw ImmutableRecordException::forTransition(
                static::class,
                sprintf('status cannot move from %s to %s', $from ?? 'none', $to)
            );
        }

        $this->authorizedStatusTransition = [
            'reason' => $reason,
            'actor_id' => $actorId,
            'context' => $context,
        ];

        try {
            $this->fill($attributes);
            $this->setAttribute('status', $to);

            return $this->save();
        } finally {
            $this->authorizedStatusTransition = null;
        }
    }

    public function canTransitionTo(string $to): bool
    {
        $from = strtoupper((string) $this->getAttribute('status'));

        if ($from === strtoupper($to)) {
            return true;
        }

        return in_array(strtoupper($to), $this->statusTransitions()[$from] ?? [], true);
    }

    /**
     * Run a save that rewrites derived aggregate columns. Only the model's own
     * recalculation (from its immutable entries) calls this.
     */
    protected function saveDerivedAmounts(): bool
    {
        $this->derivedAmountsAuthorized = true;

        try {
            return $this->save();
        } finally {
            $this->derivedAmountsAuthorized = false;
        }
    }

    public function assertFinancialUpdateAllowed(): void
    {
        $dirty = array_keys($this->getDirty());
        $derived = $this->derivedAmountsAuthorized ? $this->derivedAmountColumns() : [];

        $frozen = [];

        foreach ($this->writeOnceAmountColumns() as $column) {
            if (! in_array($column, $dirty, true) || in_array($column, $derived, true)) {
                continue;
            }

            // First write: a column recorded as NULL may be filled in once.
            if ($this->getRawOriginal($column) === null) {
                continue;
            }

            $frozen[] = $column;
        }

        if ($frozen !== []) {
            throw ImmutableRecordException::forUpdate(static::class, $frozen);
        }

        if (! in_array('status', $dirty, true)) {
            return;
        }

        if ($this->authorizedStatusTransition === null) {
            throw ImmutableRecordException::forTransition(
                static::class,
                'status changes must go through transitionStatus() so they are validated and logged'
            );
        }

        $this->pendingStatusLog = [
            'from' => $this->getRawOriginal('status'),
            'to' => $this->getAttribute('status'),
        ];
    }

    private function flushPendingStatusLog(): void
    {
        if ($this->pendingStatusLog === null) {
            return;
        }

        $log = $this->pendingStatusLog;
        $this->pendingStatusLog = null;
        $transition = $this->authorizedStatusTransition ?? ['reason' => null, 'actor_id' => null, 'context' => []];

        $this->logFinancialStatus($log['from'], $log['to'], $transition['reason'], $transition['actor_id'], $transition['context']);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logFinancialStatus(?string $from, ?string $to, ?string $reason, ?int $actorId, array $context): void
    {
        if ($to === null) {
            return;
        }

        FinancialStatusLog::create([
            'subject_type' => $this->getMorphClass(),
            'subject_id' => $this->getKey(),
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'actor_id' => $actorId ?? $this->resolveStatusActorId(),
            'context' => $context === [] ? null : $context,
        ]);
    }

    private function resolveStatusActorId(): ?int
    {
        try {
            $id = auth()->id();
        } catch (\Throwable) {
            return null;
        }

        return is_numeric($id) ? (int) $id : null;
    }

    public function financialStatusLogs()
    {
        return $this->morphMany(FinancialStatusLog::class, 'subject')->orderBy('id');
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return FinancialRecordBuilder<static>
     */
    public function newEloquentBuilder($query): FinancialRecordBuilder
    {
        return new FinancialRecordBuilder($query);
    }

    /**
     * The updating event has already vetted the dirty attributes; approve this
     * single-row save so FinancialRecordBuilder lets it through.
     */
    protected function performUpdate(Builder $query)
    {
        if ($query instanceof FinancialRecordBuilder) {
            $query->approveGuardedSave();
        }

        return parent::performUpdate($query);
    }
}
