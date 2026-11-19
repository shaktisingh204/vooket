<?php

namespace App\Observers\Audit;

use App\Models\Restaurant;
use App\Models\Store;
use App\Services\AuditService;
use Illuminate\Database\Eloquent\Model;

/**
 * Records changes to a restaurant's or store's operating hours (the weekly
 * schedule and the legacy single open/close window) with who changed them
 * and the before/after values.
 */
class OutletHoursAuditObserver
{
    /**
     * @var list<string>
     */
    public const FIELDS = ['opening_hours', 'opens_at', 'closes_at'];

    public function __construct(private AuditService $audit) {}

    public function updated(Restaurant|Store $outlet): void
    {
        $changed = array_values(array_filter(self::FIELDS, fn (string $field) => $outlet->wasChanged($field)));

        if ($changed === []) {
            return;
        }

        $old = [];
        $new = [];

        foreach ($changed as $field) {
            $old[$field] = $outlet->getOriginal($field);
            $new[$field] = $outlet->getAttribute($field);
        }

        $this->audit->log(
            action: 'catalog.outlet.hours_updated',
            entityType: $outlet::class,
            entityId: $outlet->getKey(),
            oldValues: $old,
            newValues: $new,
            description: class_basename($outlet).' ['.$this->name($outlet).'] operating hours changed',
            meta: ['vendor_id' => $outlet->getAttribute('vendor_id')],
        );
    }

    private function name(Model $outlet): string
    {
        return (string) ($outlet->getAttribute('name') ?? $outlet->getKey());
    }
}
