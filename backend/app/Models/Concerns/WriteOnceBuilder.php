<?php

namespace App\Models\Concerns;

use App\Exceptions\ImmutableRecordException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Query builder for write-once models. Bulk updates, deletes and counter
 * changes bypass model events, so they are refused here outright; the only
 * UPDATE that reaches the database is the one a single model save issues
 * after its guard (see WriteOnceRecord) has approved the change.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class WriteOnceBuilder extends Builder
{
    private bool $guardedSaveApproved = false;

    /**
     * Called by WriteOnceRecord::performUpdate once the model guard has
     * approved the row's dirty attributes.
     */
    public function approveGuardedSave(): static
    {
        $this->guardedSaveApproved = true;

        return $this;
    }

    public function update(array $values)
    {
        if (! $this->guardedSaveApproved) {
            throw ImmutableRecordException::forBulkWrite($this->model::class, 'update');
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

    public function touch($column = null)
    {
        throw ImmutableRecordException::forBulkWrite($this->model::class, 'touch');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw ImmutableRecordException::forBulkWrite($this->model::class, 'increment');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw ImmutableRecordException::forBulkWrite($this->model::class, 'decrement');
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
}
