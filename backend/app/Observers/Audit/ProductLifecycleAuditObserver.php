<?php

namespace App\Observers\Audit;

use App\Models\Product;
use App\Services\AuditService;

/**
 * Records who added a product to a catalogue and who removed it (soft or
 * permanent delete, and restores), with an identifying summary of the row.
 * Routine edits such as stock and availability are deliberately not logged
 * here; availability switches have their own `catalog.product.toggled` entry.
 */
class ProductLifecycleAuditObserver
{
    /**
     * @var list<string>
     */
    public const SUMMARY_FIELDS = [
        'name', 'sku', 'type', 'vendor_id', 'restaurant_id', 'store_id', 'category_id', 'price', 'is_active',
    ];

    public function __construct(private AuditService $audit) {}

    public function created(Product $product): void
    {
        $this->record($product, 'created', [], $this->summary($product));
    }

    public function deleted(Product $product): void
    {
        $permanent = ! method_exists($product, 'isForceDeleting') || $product->isForceDeleting();

        $this->record($product, 'deleted', $this->summary($product), [], 'warning', ['permanent' => $permanent]);
    }

    public function restored(Product $product): void
    {
        $this->record($product, 'restored', [], $this->summary($product));
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $meta
     */
    private function record(Product $product, string $event, array $old, array $new, string $level = 'info', array $meta = []): void
    {
        $this->audit->log(
            action: "catalog.product.{$event}",
            entityType: Product::class,
            entityId: $product->getKey(),
            oldValues: $old,
            newValues: $new,
            description: "Product [{$product->name}] {$event}",
            level: $level,
            meta: $meta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Product $product): array
    {
        return array_intersect_key($product->getAttributes(), array_flip(self::SUMMARY_FIELDS));
    }
}
