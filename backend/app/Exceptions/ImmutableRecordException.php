<?php

namespace App\Exceptions;

use LogicException;

/**
 * Raised when code tries to edit or delete a write-once record (journal,
 * wallet, commission, earning, adjustment or audit rows). Corrections are
 * booked as new entries instead.
 */
class ImmutableRecordException extends LogicException
{
    public static function forUpdate(string $model, array $columns): self
    {
        return new self(sprintf(
            '%s records are immutable; [%s] cannot be changed. Post a correcting entry instead.',
            class_basename($model),
            implode(', ', $columns)
        ));
    }

    public static function forTransition(string $model, string $reason): self
    {
        return new self(sprintf('%s records are immutable: %s', class_basename($model), $reason));
    }

    public static function forDelete(string $model): self
    {
        return new self(sprintf(
            '%s records are immutable and cannot be deleted. Post a correcting entry instead.',
            class_basename($model)
        ));
    }

    public static function forBulkWrite(string $model, string $operation): self
    {
        return new self(sprintf(
            '%s records are immutable; bulk %s is not allowed. Post a correcting entry instead.',
            class_basename($model),
            $operation
        ));
    }
}
