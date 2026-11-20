<?php

namespace App\Services\Reports;

use Carbon\CarbonImmutable;

/**
 * Validated filters shared by every admin report query.
 *
 * Dates are inclusive calendar days in the application timezone. A vendor
 * filter narrows the report to that vendor's food/grocery orders, so rides
 * (which have no vendor) drop out of a vendor-filtered report.
 */
final readonly class ReportFilters
{
    public const SERVICES = ['food', 'grocery', 'ride'];

    /**
     * The vendor type that serves each vendor-backed service. Rides have no
     * vendor, so they are absent: a ride report takes no vendor filter.
     */
    public const SERVICE_VENDOR_TYPES = ['food' => 'restaurant', 'grocery' => 'grocery'];

    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public ?string $service = null,
        public ?int $vendorId = null,
        public ?int $zoneId = null,
    ) {}

    /**
     * @param  array{from?: string|null, to?: string|null, service?: string|null, vendor_id?: int|string|null, zone_id?: int|string|null}  $input
     */
    public static function fromArray(array $input): self
    {
        $to = ! empty($input['to']) ? CarbonImmutable::parse($input['to']) : CarbonImmutable::today();
        $from = ! empty($input['from']) ? CarbonImmutable::parse($input['from']) : $to->subDays(29);
        $service = ! empty($input['service']) && $input['service'] !== 'all' ? (string) $input['service'] : null;

        return new self(
            from: $from->startOfDay(),
            to: $to->endOfDay(),
            service: $service,
            vendorId: ! empty($input['vendor_id']) ? (int) $input['vendor_id'] : null,
            zoneId: ! empty($input['zone_id']) ? (int) $input['zone_id'] : null,
        );
    }

    public function includesOrders(): bool
    {
        return $this->service === null || $this->service === 'food' || $this->service === 'grocery';
    }

    public function includesRides(): bool
    {
        return ($this->service === null || $this->service === 'ride') && $this->vendorId === null;
    }

    /**
     * @return array{from: string, to: string, service: string|null, vendor_id: int|null, zone_id: int|null}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from->toDateString(),
            'to' => $this->to->toDateString(),
            'service' => $this->service,
            'vendor_id' => $this->vendorId,
            'zone_id' => $this->zoneId,
        ];
    }
}
