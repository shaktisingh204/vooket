<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised by InventoryService::setStock() when the caller's view of the
 * on-hand quantity (expected_quantity) no longer matches the locked row,
 * e.g. a sale completed while the vendor's edit form was open. Writing the
 * stale absolute value would resurrect stock that no longer exists.
 */
class StaleInventoryException extends RuntimeException
{
    public function __construct(
        public readonly int $expectedQuantity,
        public readonly int $currentQuantity,
        public readonly int $reservedQuantity,
    ) {
        parent::__construct(
            "Stock changed while you were editing (expected {$expectedQuantity}, now {$currentQuantity}). Reload and try again.",
            409
        );
    }
}
