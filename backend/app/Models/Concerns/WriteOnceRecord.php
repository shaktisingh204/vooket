<?php

namespace App\Models\Concerns;

use App\Exceptions\ImmutableRecordException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Write-once financial and audit records.
 *
 * A row is inserted once and its recorded values never change: corrections
 * are booked as new entries (a reversing journal entry, a wallet adjustment,
 * a commission reversal). Deletes are refused, and bulk query-builder writes
 * are refused by WriteOnceBuilder because they bypass model events.
 *
 * Some rows carry a one-way lifecycle marker next to the money they record
 * (a withdrawal reservation that later completes, an earning that is paid
 * out). A model lists those columns in writeOnceLifecycleColumns(); only they
 * may change after insert, and writeOnceLifecycleViolation() can veto the
 * transition. Every other column is frozen. On MySQL the same rules are also
 * enforced by database triggers (see the enforce_write_once_finance migration).
 */
trait WriteOnceRecord
{
    public static function bootWriteOnceRecord(): void
    {
        static::updating(function (self $model): void {
            $model->assertWriteOnceUpdateAllowed();
        });

        static::deleting(function (self $model): void {
            throw ImmutableRecordException::forDelete($model::class);
        });
    }

    /**
     * Columns that may still change after insert. Empty means fully immutable.
     *
     * @return list<string>
     */
    public function writeOnceLifecycleColumns(): array
    {
        return [];
    }

    /**
     * Reason the pending lifecycle change is not allowed, or null when it is.
     */
    protected function writeOnceLifecycleViolation(): ?string
    {
        return null;
    }

    public function assertWriteOnceUpdateAllowed(): void
    {
        $allowed = $this->writeOnceLifecycleColumns();

        if ($allowed !== [] && $this->usesTimestamps() && $this->getUpdatedAtColumn() !== null) {
            $allowed[] = $this->getUpdatedAtColumn();
        }

        $frozen = array_values(array_diff(array_keys($this->getDirty()), $allowed));

        if ($frozen !== []) {
            throw ImmutableRecordException::forUpdate(static::class, $frozen);
        }

        $violation = $this->writeOnceLifecycleViolation();

        if ($violation !== null) {
            throw ImmutableRecordException::forTransition(static::class, $violation);
        }
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return WriteOnceBuilder<static>
     */
    public function newEloquentBuilder($query): WriteOnceBuilder
    {
        return new WriteOnceBuilder($query);
    }

    /**
     * The updating event above has already vetted the dirty attributes; mark
     * this single-row save as approved so WriteOnceBuilder lets it through.
     */
    protected function performUpdate(Builder $query)
    {
        if ($query instanceof WriteOnceBuilder) {
            $query->approveGuardedSave();
        }

        return parent::performUpdate($query);
    }
}
