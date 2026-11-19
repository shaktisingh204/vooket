<?php

namespace App\Models\Concerns;

use App\Exceptions\ImmutableRecordException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Query builder for guarded financial records (payments, refunds, payouts,
 * settlements). Bulk query-builder writes bypass model events, so a bulk
 * write that touches a recorded amount or the status is refused here; only
 * the single-row UPDATE issued by a model save, already vetted by
 * GuardsFinancialRecord, may change them. Deletes are always refused.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class FinancialRecordBuilder extends Builder
{
    private bool $guardedSaveApproved = false;

    public function approveGuardedSave(): static
    {
        $this->guardedSaveApproved = true;

        return $this;
    }

    public function update(array $values)
    {
        if (! $this->guardedSaveApproved && $this->touchesGuardedColumns(array_keys($values))) {
            throw ImmutableRecordException::forBulkWrite($this->model::class, 'update of amount or status');
        }

        return parent::update($values);
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if ($update !== []) {
            throw ImmutableRecordException::forBulkWrite($this->model::class, 'upsert');
        }

        return parent::upsert($values, $uniqueBy, $update);
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        if ($this->touchesGuardedColumns([$column, ...array_keys($extra)])) {
            throw ImmutableRecordException::forBulkWrite($this->model::class, 'increment');
        }

        return parent::increment($column, $amount, $extra);
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        if ($this->touchesGuardedColumns([$column, ...array_keys($extra)])) {
            throw ImmutableRecordException::forBulkWrite($this->model::class, 'decrement');
        }

        return parent::decrement($column, $amount, $extra);
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        throw ImmutableRecordException::forBulkWrite($this->model::class, 'increment');
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        throw ImmutableRecordException::forBulkWrite($this->model::class, 'decrement');
    }

    public function delete()
    {
        throw ImmutableRecordException::forDelete($this->model::class);
    }

    public function forceDelete()
    {
        throw ImmutableRecordException::forDelete($this->model::class);
    }

    /**
     * @param  list<string>  $columns
     */
    private function touchesGuardedColumns(array $columns): bool
    {
        $guarded = [...$this->model->writeOnceAmountColumns(), 'status'];

        foreach ($columns as $column) {
            $bare = str_contains((string) $column, '.') ? substr((string) $column, strrpos((string) $column, '.') + 1) : (string) $column;

            if (in_array($bare, $guarded, true)) {
                return true;
            }
        }

        return false;
    }
}
