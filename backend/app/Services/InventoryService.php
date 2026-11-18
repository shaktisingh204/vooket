<?php

namespace App\Services;

use App\Exceptions\InsufficientStockException;
use App\Exceptions\StaleInventoryException;
use App\Models\Inventory;
use App\Models\InventoryReservation;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Durable, row-locked inventory lifecycle.
 *
 * Every inventory row is locked (SELECT ... FOR UPDATE) before its
 * availability is read or mutated, reservation rows are keyed by a DB
 * unique constraint (order_id, inventory_id) so an order can only ever be
 * reserved once per inventory line, and state is advanced only through an
 * explicit lifecycle (reserved -> sold | released) that is validated under
 * the lock. All stock math is integer-based.
 *
 * After every mutation the owning product/variant `in_stock` flag is
 * re-derived from sellable stock (quantity - reserved_quantity), so items
 * drop out of ordering when they sell out and come back on restock.
 * Vendor edits go through setStock(), which never touches reserved_quantity.
 */
class InventoryService
{
    public function reserveForOrder(Order $order, ?int $userId = null): void
    {
        DB::transaction(function () use ($order, $userId) {
            $inventoryIds = $this->involvedInventoryIds($order)->unique()->values()->all();
            $locked = $this->lockInventoriesInOrder($inventoryIds);

            $grouped = [];

            foreach ($order->items as $item) {
                $inventory = $locked->get($this->inventoryKey($item->product_id, $item->product_variant_id));

                if (! $inventory || ! $inventory->track_inventory) {
                    continue;
                }

                $key = $this->inventoryKey($item->product_id, $item->product_variant_id);

                $grouped[$key] ??= ['inventory' => $inventory, 'first_item_id' => $item->id, 'qty' => 0];
                $grouped[$key]['first_item_id'] ??= $item->id;
                $grouped[$key]['qty'] += $item->quantity;
            }

            $unavailable = [];

            foreach ($grouped as $entry) {
                $inventory = $entry['inventory'];

                if ($inventory->reserved_quantity + $entry['qty'] > $inventory->quantity) {
                    $unavailable[] = [
                        'product_id' => $inventory->product_id,
                        'product_name' => $inventory->product?->name,
                        'requested' => $entry['qty'],
                        'available' => max(0, $inventory->quantity - $inventory->reserved_quantity),
                    ];
                }
            }

            if ($unavailable !== []) {
                throw new InsufficientStockException(
                    'One or more items are out of stock',
                    $unavailable
                );
            }

            foreach ($grouped as $key => $entry) {
                $inventory = $entry['inventory'];

                InventoryReservation::create([
                    'order_id' => $order->id,
                    'order_item_id' => $entry['first_item_id'],
                    'inventory_id' => $inventory->id,
                    'product_id' => $inventory->product_id,
                    'quantity' => $entry['qty'],
                    'state' => 'reserved',
                    'notes' => "Reserved for order #{$order->order_number}",
                ]);

                $inventory->update([
                    'reserved_quantity' => $inventory->reserved_quantity + $entry['qty'],
                ]);

                InventoryTransaction::create([
                    'inventory_id' => $inventory->id,
                    'product_id' => $inventory->product_id,
                    'type' => 'reservation',
                    'quantity_change' => $entry['qty'],
                    'quantity_after' => $inventory->fresh()->reserved_quantity,
                    'reference_type' => Order::class,
                    'reference_id' => $order->id,
                    'notes' => "Reserved for order #{$order->order_number}",
                    'created_by' => $userId,
                ]);

                $this->syncStockFlags($inventory);
            }
        });
    }

    /**
     * Commit a completed delivery: reserved stock becomes sold exactly once.
     * Idempotent — a fully-sold order is a no-op; re-entering after release
     * is rejected so released stock can never be double-sold.
     */
    public function completeSale(Order $order, ?int $userId = null): void
    {
        DB::transaction(function () use ($order, $userId) {
            $reservations = InventoryReservation::where('order_id', $order->id)
                ->lockForUpdate()
                ->orderBy('inventory_id')
                ->get();

            if ($reservations->isEmpty()) {
                return;
            }

            $touched = [];
            $toDeduct = [];

            foreach ($reservations as $reservation) {
                if ($reservation->state === 'sold') {
                    continue;
                }

                if ($reservation->state === 'released') {
                    throw new RuntimeException('Cannot complete sale: inventory was already released');
                }

                $touched[] = $reservation->inventory_id;
                $toDeduct[$reservation->inventory_id] = ($toDeduct[$reservation->inventory_id] ?? 0) + $reservation->quantity;
            }

            if ($toDeduct === []) {
                return;
            }

            $inventories = Inventory::whereIn('id', array_values(array_unique($touched)))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($reservations as $reservation) {
                if ($reservation->state !== 'reserved') {
                    continue;
                }

                $inventory = $inventories->get($reservation->inventory_id);

                if (! $inventory) {
                    throw new RuntimeException('Inventory row missing for committed sale');
                }

                if ($inventory->quantity < $reservation->quantity || $inventory->reserved_quantity < $reservation->quantity) {
                    throw new RuntimeException('Inventory balance under the committed reservation');
                }

                $inventory->update([
                    'quantity' => $inventory->quantity - $reservation->quantity,
                    'reserved_quantity' => $inventory->reserved_quantity - $reservation->quantity,
                ]);

                $reservation->update(['state' => 'sold']);

                InventoryTransaction::create([
                    'inventory_id' => $inventory->id,
                    'product_id' => $reservation->product_id,
                    'type' => 'sale',
                    'quantity_change' => -$reservation->quantity,
                    'quantity_after' => $inventory->fresh()->quantity,
                    'reference_type' => Order::class,
                    'reference_id' => $order->id,
                    'notes' => "Sale for order #{$order->order_number}",
                    'created_by' => $userId,
                ]);

                $this->syncStockFlags($inventory);
            }
        });
    }

    /**
     * Restore a cancelled order's reservation. Idempotent for an already
     * released order; a released-then-sold lifecycle is rejected.
     */
    public function releaseReservation(Order $order, ?int $userId = null): void
    {
        DB::transaction(function () use ($order, $userId) {
            $reservations = InventoryReservation::where('order_id', $order->id)
                ->lockForUpdate()
                ->orderBy('inventory_id')
                ->get();

            if ($reservations->isEmpty()) {
                return;
            }

            $inventories = Inventory::whereIn('id', $reservations->pluck('inventory_id')->unique()->all())
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($reservations as $reservation) {
                if ($reservation->state === 'released') {
                    continue;
                }

                if ($reservation->state === 'sold') {
                    throw new RuntimeException('Cannot release inventory for a sold reservation');
                }

                $inventory = $inventories->get($reservation->inventory_id);

                if (! $inventory) {
                    throw new RuntimeException('Inventory row missing for release');
                }

                if ($inventory->reserved_quantity < $reservation->quantity) {
                    throw new RuntimeException('Inventory reservation balance is inconsistent');
                }

                $inventory->update([
                    'reserved_quantity' => $inventory->reserved_quantity - $reservation->quantity,
                ]);

                $reservation->update(['state' => 'released']);

                InventoryTransaction::create([
                    'inventory_id' => $inventory->id,
                    'product_id' => $reservation->product_id,
                    'type' => 'release',
                    'quantity_change' => -$reservation->quantity,
                    'quantity_after' => $inventory->fresh()->reserved_quantity,
                    'reference_type' => Order::class,
                    'reference_id' => $order->id,
                    'notes' => "Released reservation for cancelled order #{$order->order_number}",
                    'created_by' => $userId,
                ]);

                $this->syncStockFlags($inventory);
            }
        });
    }

    public function addStock(int $productId, int $quantity, ?string $notes = null, ?int $userId = null): Inventory
    {
        return DB::transaction(function () use ($productId, $quantity, $notes, $userId) {
            $inventory = Inventory::where('product_id', $productId)
                ->whereNull('product_variant_id')
                ->lockForUpdate()
                ->first() ?? Inventory::updateOrCreate(
                    ['product_id' => $productId, 'product_variant_id' => null],
                    ['vendor_id' => Product::find($productId)?->vendor_id, 'quantity' => 0, 'low_stock_threshold' => 10, 'track_inventory' => true]
                );

            $inventory->increment('quantity', $quantity);

            InventoryTransaction::create([
                'inventory_id' => $inventory->id,
                'product_id' => $productId,
                'type' => 'adjustment',
                'quantity_change' => $quantity,
                'quantity_after' => $inventory->fresh()->quantity,
                'notes' => $notes ?? "Manual stock addition of {$quantity}",
                'created_by' => $userId,
            ]);

            $inventory = $inventory->fresh();
            $this->syncStockFlags($inventory);

            return $inventory;
        });
    }

    public function deductStock(int $productId, int $quantity, ?string $notes = null, ?int $userId = null): Inventory
    {
        return DB::transaction(function () use ($productId, $quantity, $notes, $userId) {
            $inventory = Inventory::where('product_id', $productId)
                ->whereNull('product_variant_id')
                ->lockForUpdate()
                ->first();

            if (! $inventory) {
                throw new RuntimeException('Inventory not found for product');
            }

            if ($inventory->quantity < $quantity || $inventory->reserved_quantity > $inventory->quantity - $quantity) {
                throw new RuntimeException('Insufficient inventory to deduct');
            }

            $inventory->decrement('quantity', $quantity);

            InventoryTransaction::create([
                'inventory_id' => $inventory->id,
                'product_id' => $productId,
                'type' => 'adjustment',
                'quantity_change' => -$quantity,
                'quantity_after' => $inventory->fresh()->quantity,
                'notes' => $notes ?? "Manual stock deduction of {$quantity}",
                'created_by' => $userId,
            ]);

            $inventory = $inventory->fresh();
            $this->syncStockFlags($inventory);

            return $inventory;
        });
    }

    /**
     * Vendor/admin stock edit. Sets the on-hand quantity (and optionally the
     * low-stock threshold and tracking flag) under a row lock, never touches
     * reserved_quantity, refuses to go below what open orders have reserved,
     * and records the delta as an `adjustment` transaction.
     *
     * Turning tracking off keeps the existing balances so in-flight
     * reservations can still be sold or released.
     *
     * $expectedQuantity is optimistic concurrency for edit forms: the on-hand
     * quantity the caller loaded. When it no longer matches the locked row
     * (a sale or another edit landed meanwhile) nothing is written, so a
     * stale absolute value can never resurrect sold stock.
     *
     * @throws \InvalidArgumentException when the new quantity is below the reserved stock
     * @throws StaleInventoryException when $expectedQuantity is stale
     */
    public function setStock(
        Product $product,
        ?int $quantity,
        ?int $lowStockThreshold = null,
        bool $trackInventory = true,
        ?int $userId = null,
        ?int $productVariantId = null,
        ?int $expectedQuantity = null,
    ): ?Inventory {
        return DB::transaction(function () use ($product, $quantity, $lowStockThreshold, $trackInventory, $userId, $productVariantId, $expectedQuantity) {
            $inventory = Inventory::where('product_id', $product->id)
                ->where('product_variant_id', $productVariantId)
                ->lockForUpdate()
                ->first();

            if (! $inventory && ! $trackInventory) {
                $this->applyStockFlag($product->id, $productVariantId, true);

                return null;
            }

            if (! $inventory) {
                $created = Inventory::create([
                    'vendor_id' => $product->vendor_id,
                    'product_id' => $product->id,
                    'product_variant_id' => $productVariantId,
                    'quantity' => 0,
                    'reserved_quantity' => 0,
                    'low_stock_threshold' => $lowStockThreshold ?? 10,
                    'track_inventory' => $trackInventory,
                ]);

                $inventory = Inventory::whereKey($created->id)->lockForUpdate()->firstOrFail();
            }

            $currentQuantity = (int) $inventory->quantity;
            $reserved = (int) $inventory->reserved_quantity;

            if ($expectedQuantity !== null && $quantity !== null && $expectedQuantity !== $currentQuantity) {
                throw new StaleInventoryException($expectedQuantity, $currentQuantity, $reserved);
            }
            $newQuantity = $trackInventory && $quantity !== null ? $quantity : $currentQuantity;

            if ($newQuantity < 0) {
                throw new \InvalidArgumentException('Stock quantity cannot be negative.');
            }

            if ($trackInventory && $newQuantity < $reserved) {
                throw new \InvalidArgumentException(
                    "Stock cannot be set below the {$reserved} unit(s) reserved for open orders."
                );
            }

            $inventory->update([
                'quantity' => $newQuantity,
                'low_stock_threshold' => $lowStockThreshold ?? $inventory->low_stock_threshold,
                'track_inventory' => $trackInventory,
            ]);

            $delta = $newQuantity - $currentQuantity;

            if ($delta !== 0) {
                InventoryTransaction::create([
                    'inventory_id' => $inventory->id,
                    'product_id' => $product->id,
                    'type' => 'adjustment',
                    'quantity_change' => $delta,
                    'quantity_after' => $newQuantity,
                    'reference_type' => Product::class,
                    'reference_id' => $product->id,
                    'notes' => "Stock set from {$currentQuantity} to {$newQuantity}",
                    'created_by' => $userId,
                ]);
            }

            $inventory = $inventory->fresh();
            $this->syncStockFlags($inventory);

            return $inventory;
        });
    }

    /**
     * Re-derive the product/variant in_stock flag from sellable stock.
     * Untracked inventory is always in stock.
     */
    public function syncStockFlags(Inventory $inventory): void
    {
        $inStock = ! $inventory->track_inventory
            || ((int) $inventory->quantity - (int) $inventory->reserved_quantity) > 0;

        $this->applyStockFlag((int) $inventory->product_id, $inventory->product_variant_id, $inStock);
    }

    /**
     * Writes go through the model (only when the flag actually flips) so the
     * Product saving hook recomputes the effective is_available.
     */
    private function applyStockFlag(int $productId, mixed $productVariantId, bool $inStock): void
    {
        $owner = $productVariantId !== null
            ? ProductVariant::find($productVariantId)
            : Product::find($productId);

        if (! $owner || (bool) $owner->in_stock === $inStock) {
            return;
        }

        $owner->in_stock = $inStock;
        $owner->save();
    }

    /**
     * Lock inventory rows in deterministic id order to avoid deadlocks when
     * multiple reservations/sales touch the same rows concurrently.
     */
    private function lockInventoriesInOrder(array $inventoryIds): Collection
    {
        if ($inventoryIds === []) {
            return collect();
        }

        return Inventory::whereIn('id', $inventoryIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (Inventory $inventory) => $this->inventoryKey($inventory->product_id, $inventory->product_variant_id));
    }

    private function involvedInventoryIds(Order $order): Collection
    {
        return $order->items
            ->filter(fn ($item) => $item->product_id !== null)
            ->map(fn ($item) => Inventory::where('product_id', $item->product_id)
                ->where('product_variant_id', $item->product_variant_id)
                ->value('id'))
            ->filter(fn ($id) => $id !== null)
            ->unique();
    }

    private function inventoryKey(mixed $productId, mixed $productVariantId): string
    {
        return ($productVariantId ?? 'null').':'.$productId;
    }
}
