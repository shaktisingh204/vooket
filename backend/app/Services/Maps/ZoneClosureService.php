<?php

namespace App\Services\Maps;

use App\Exceptions\ZoneServiceClosedException;
use App\Jobs\NotifyZoneServicePauseChange;
use App\Models\AppSetting;
use App\Models\DeliveryPartner;
use App\Models\Driver;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Zone;
use App\Models\ZoneServiceClosure;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Temporary, admin-initiated service pauses per zone.
 *
 * An admin can switch Food, Grocery, Ride (or all three) off for one zone with
 * a preset reason, an optional custom message and a planned reopen time (or
 * "until further notice"). While a pause is active the backend refuses that
 * service for the zone everywhere it matters — serviceability, listings, cart,
 * checkout, order placement, ride requests and partner/driver dispatch — and
 * customer/vendor surfaces show the reason and the expected reopen time.
 *
 * Pauses end when an admin reopens them early or when their reopen time
 * passes (the scheduler then stamps them as reopened).
 *
 * Starting and ending a pause also notifies (push + in-app inbox, queued) the
 * vendors in the zone whose vertical is paused and the delivery partners /
 * drivers working there for that service (NotifyZoneServicePauseChange).
 */
class ZoneClosureService
{
    public const REASONS_SETTING_KEY = 'zone_closure_reasons';

    public const OTHER_REASON = 'other';

    /** Fleet / vendor accounts that are not live and are not told about pauses. */
    private const INACTIVE_ACCOUNT_STATUSES = ['pending', 'rejected', 'suspended'];

    /** Services a pause may target. */
    public const SERVICES = [
        ZoneService::SERVICE_FOOD,
        ZoneService::SERVICE_GROCERY,
        ZoneService::SERVICE_RIDE,
        ZoneServiceClosure::SERVICE_ALL,
    ];

    public function __construct(private ZoneService $zones) {}

    /**
     * The preset reasons offered in the pause dialog. "Other" is always
     * included (last) so a free-text reason is always possible.
     *
     * @return list<array{code: string, label: string}>
     */
    public function reasons(): array
    {
        $stored = AppSetting::query()->where('key', self::REASONS_SETTING_KEY)->value('value');
        $decoded = is_string($stored) ? json_decode($stored, true) : null;

        $reasons = $this->normalizeReasons(is_array($decoded) && $decoded !== []
            ? $decoded
            : (array) config('zone_closures.default_reasons', []));

        return $reasons;
    }

    /**
     * Replace the preset reason list. Accepts labels (strings) or
     * `{code?, label}` rows; codes are derived from labels when missing.
     *
     * @param  array<int, mixed>  $reasons
     * @return list<array{code: string, label: string}>
     */
    public function updateReasons(array $reasons): array
    {
        $normalized = $this->normalizeReasons($reasons);

        $setting = AppSetting::query()->firstOrNew(['key' => self::REASONS_SETTING_KEY]);
        $setting->fill([
            'group' => $setting->group ?? 'operations',
            'label' => $setting->label ?? 'Zone pause reasons',
            'type' => 'json',
            'is_public' => false,
            'sort_order' => $setting->sort_order ?? 50,
            'value' => json_encode($normalized),
        ])->save();

        return $normalized;
    }

    /**
     * The pause currently in force for a zone + service, or null.
     */
    public function activeClosure(Zone|int|null $zone, string $service): ?ZoneServiceClosure
    {
        $zoneId = $zone instanceof Zone ? $zone->id : $zone;

        if ($zoneId === null) {
            return null;
        }

        return ZoneServiceClosure::query()
            ->with('zone:id,name')
            ->where('zone_id', $zoneId)
            ->active()
            ->coveringService($service)
            ->latest('closed_at')
            ->latest('id')
            ->first();
    }

    /**
     * Every active pause for a zone (any service), newest first.
     *
     * @return Collection<int, ZoneServiceClosure>
     */
    public function activeClosuresForZone(Zone|int $zone): Collection
    {
        $zoneId = $zone instanceof Zone ? $zone->id : $zone;

        return ZoneServiceClosure::query()
            ->with(['zone:id,name', 'closer:id,name'])
            ->where('zone_id', $zoneId)
            ->active()
            ->latest('closed_at')
            ->latest('id')
            ->get();
    }

    /**
     * Active pauses for many zones at once, grouped by zone id (admin grid).
     *
     * @param  iterable<int>  $zoneIds
     * @return Collection<int, Collection<int, ZoneServiceClosure>>
     */
    public function activeClosuresByZone(iterable $zoneIds): Collection
    {
        return ZoneServiceClosure::query()
            ->with(['zone:id,name', 'closer:id,name'])
            ->whereIn('zone_id', collect($zoneIds)->all())
            ->active()
            ->latest('closed_at')
            ->latest('id')
            ->get()
            ->groupBy('zone_id');
    }

    /**
     * Ids of the zones where the service is paused right now.
     *
     * @return list<int>
     */
    public function closedZoneIds(string $service): array
    {
        return ZoneServiceClosure::query()
            ->active()
            ->coveringService($service)
            ->distinct()
            ->pluck('zone_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Throw the customer-facing closure error when the service is paused in
     * the zone. A null zone (bootstrap mode / unzoned) is never closed.
     *
     * @throws ZoneServiceClosedException
     */
    public function assertOpen(Zone|int|null $zone, string $service): void
    {
        $closure = $this->activeClosure($zone, $service);

        if ($closure !== null) {
            throw ZoneServiceClosedException::for($closure);
        }
    }

    /**
     * The pause affecting a vendor's own zone for its vertical, if any.
     */
    public function activeClosureForVendor(Vendor $vendor): ?ZoneServiceClosure
    {
        return $this->activeClosure($vendor->zone_id, $this->vendorService($vendor));
    }

    public function vendorService(Vendor $vendor): string
    {
        return $vendor->vendor_type === 'grocery' ? ZoneService::SERVICE_GROCERY : ZoneService::SERVICE_FOOD;
    }

    /**
     * Pause a service in a zone.
     *
     * @param  array{service: string, reason_code: string, message?: string|null, reopens_at?: CarbonInterface|string|null, until_further_notice?: bool}  $data
     *
     * @throws ValidationException when the reason is unknown or the service is already paused
     */
    public function close(Zone $zone, array $data, ?User $admin = null): ZoneServiceClosure
    {
        $service = $data['service'];
        $reason = collect($this->reasons())->firstWhere('code', $data['reason_code']);

        if ($reason === null) {
            throw ValidationException::withMessages(['reason_code' => 'Choose one of the listed reasons.']);
        }

        $message = trim((string) ($data['message'] ?? '')) ?: null;

        if ($reason['code'] === self::OTHER_REASON && $message === null) {
            throw ValidationException::withMessages(['message' => 'Describe the reason when you choose "Other".']);
        }

        $untilFurtherNotice = (bool) ($data['until_further_notice'] ?? false);
        $reopensAt = $untilFurtherNotice || empty($data['reopens_at'])
            ? null
            : Carbon::parse($data['reopens_at']);

        if (! $untilFurtherNotice && $reopensAt === null) {
            throw ValidationException::withMessages(['reopens_at' => 'Pick a reopen time or choose "Until further notice".']);
        }

        if ($reopensAt !== null && ! $reopensAt->isFuture()) {
            throw ValidationException::withMessages(['reopens_at' => 'The reopen time must be in the future.']);
        }

        $closure = DB::transaction(function () use ($zone, $service, $reason, $message, $reopensAt, $admin) {
            Zone::query()->whereKey($zone->id)->lockForUpdate()->first();

            $overlapping = ZoneServiceClosure::query()
                ->where('zone_id', $zone->id)
                ->active()
                ->when($service !== ZoneServiceClosure::SERVICE_ALL, fn ($q) => $q->coveringService($service))
                ->exists();

            if ($overlapping) {
                throw ValidationException::withMessages([
                    'service' => $service === ZoneServiceClosure::SERVICE_ALL
                        ? 'A service is already paused in this zone. Reopen it first, then pause all services.'
                        : Str::ucfirst($service).' is already paused in this zone. Reopen it first to change the pause.',
                ]);
            }

            return ZoneServiceClosure::create([
                'zone_id' => $zone->id,
                'service' => $service,
                'reason_code' => $reason['code'],
                'reason_label' => $reason['label'],
                'message' => $message,
                'closed_at' => now(),
                'reopens_at' => $reopensAt,
                'closed_by' => $admin?->id,
            ]);
        });

        $this->zones->bumpConfigurationVersion();
        $this->queueNotification($closure, NotifyZoneServicePauseChange::PAUSED);

        return $closure->load(['zone:id,name', 'closer:id,name']);
    }

    /**
     * End a pause now. `$type` records whether an admin reopened it early or
     * the scheduler reopened it at its planned time.
     */
    public function reopen(ZoneServiceClosure $closure, ?User $admin = null, string $type = ZoneServiceClosure::REOPEN_MANUAL): ZoneServiceClosure
    {
        if ($closure->reopened_at !== null) {
            return $closure;
        }

        $closure->update([
            'reopened_at' => $type === ZoneServiceClosure::REOPEN_SCHEDULED && $closure->reopens_at !== null
                ? $closure->reopens_at
                : now(),
            'reopen_type' => $type,
            'reopened_by' => $admin?->id,
        ]);

        $this->zones->bumpConfigurationVersion();
        $this->queueNotification($closure, NotifyZoneServicePauseChange::RESUMED);

        return $closure->fresh(['zone:id,name', 'closer:id,name', 'reopener:id,name']);
    }

    /**
     * Stamp every pause whose planned reopen time has passed as reopened by
     * the scheduler. Returns how many pauses were reopened.
     */
    public function reopenDue(): int
    {
        $due = ZoneServiceClosure::query()
            ->whereNull('reopened_at')
            ->whereNotNull('reopens_at')
            ->where('reopens_at', '<=', now())
            ->get();

        foreach ($due as $closure) {
            $this->reopen($closure, null, ZoneServiceClosure::REOPEN_SCHEDULED);
        }

        return $due->count();
    }

    /**
     * Client-facing description of a pause (customer, vendor and partner
     * apps). Never exposes who closed it.
     *
     * @return array<string, mixed>
     */
    public function payload(ZoneServiceClosure $closure): array
    {
        $reason = $this->reasonText($closure);
        $reopensLabel = $this->reopensLabel($closure->reopens_at);
        $untilFurtherNotice = $closure->reopens_at === null;

        return [
            'id' => $closure->id,
            'zone_id' => $closure->zone_id,
            'zone_name' => $closure->zone?->name,
            'service' => $closure->service,
            'reason_code' => $closure->reason_code,
            'reason_label' => $closure->reason_label,
            'reason' => $reason,
            'message' => $closure->message,
            'closed_at' => $closure->closed_at?->toIso8601String(),
            'reopens_at' => $closure->reopens_at?->toIso8601String(),
            'reopens_at_label' => $reopensLabel,
            'until_further_notice' => $untilFurtherNotice,
            'customer_message' => $untilFurtherNotice
                ? "Temporarily unavailable in your area: {$reason}. Expected back: until further notice."
                : "Temporarily unavailable in your area: {$reason}. Expected back {$reopensLabel}.",
            'vendor_message' => $untilFurtherNotice
                ? "Temporarily closed by Vooket: {$reason}. Reopens: until further notice."
                : "Temporarily closed by Vooket: {$reason}. Reopens {$reopensLabel}.",
            'partner_message' => $untilFurtherNotice
                ? "{$this->serviceLabel($closure->service)} paused in your zone by Vooket: {$reason}. You will not get new jobs here until further notice."
                : "{$this->serviceLabel($closure->service)} paused in your zone by Vooket: {$reason}. You will not get new jobs here until {$reopensLabel}.",
        ];
    }

    /**
     * Admin view of a pause: the client payload plus the log fields.
     *
     * @return array<string, mixed>
     */
    public function adminPayload(ZoneServiceClosure $closure): array
    {
        return $this->payload($closure) + [
            'is_active' => $closure->isActive(),
            'closed_by' => $closure->closed_by,
            'closed_by_name' => $closure->closer?->name,
            'reopened_at' => $closure->reopened_at?->toIso8601String(),
            'reopen_type' => $closure->reopen_type,
            'reopened_by' => $closure->reopened_by,
            'reopened_by_name' => $closure->reopener?->name,
        ];
    }

    /**
     * Template variables for the pause / resume notifications.
     *
     * @return array{zone_name: string, service_label: string, service_name: string, reason: string, reopens_label: string, reopens_text: string}
     */
    public function notificationVars(ZoneServiceClosure $closure): array
    {
        $reopensLabel = $this->reopensLabel($closure->reopens_at);

        return [
            'zone_name' => (string) ($closure->zone?->name ?? 'your zone'),
            'service_label' => $this->serviceLabel($closure->service),
            'service_name' => Str::lower($this->serviceLabel($closure->service)),
            'reason' => $this->reasonText($closure),
            'reopens_label' => $reopensLabel ?? 'until further notice',
            'reopens_text' => $reopensLabel === null
                ? 'Expected back: until further notice.'
                : "Expected back {$reopensLabel}.",
        ];
    }

    /**
     * User ids to notify about a pause, by audience:
     *   vendor   owners and staff of approved vendors in the zone whose
     *            vertical (food / grocery) the pause covers
     *   partner  delivery partners working in the zone (current_zone_id) who
     *            deliver a paused vertical
     *   driver   drivers working in the zone when Ride is paused
     *
     * @return array{vendor: list<int>, partner: list<int>, driver: list<int>}
     */
    public function affectedRecipients(ZoneServiceClosure $closure): array
    {
        $service = $closure->service;
        $all = $service === ZoneServiceClosure::SERVICE_ALL;
        $deliveryServices = $all
            ? [ZoneService::SERVICE_FOOD, ZoneService::SERVICE_GROCERY]
            : array_values(array_intersect([$service], [ZoneService::SERVICE_FOOD, ZoneService::SERVICE_GROCERY]));

        $vendorIds = [];
        $partnerIds = [];
        $driverIds = [];

        if ($deliveryServices !== []) {
            Vendor::query()
                ->with('staff:users.id')
                ->where('zone_id', $closure->zone_id)
                ->whereNotIn('status', self::INACTIVE_ACCOUNT_STATUSES)
                ->get(['id', 'user_id', 'vendor_type'])
                ->filter(fn (Vendor $vendor) => in_array($this->vendorService($vendor), $deliveryServices, true))
                ->each(function (Vendor $vendor) use (&$vendorIds): void {
                    if ($vendor->user_id) {
                        $vendorIds[] = (int) $vendor->user_id;
                    }
                    foreach ($vendor->staff as $staff) {
                        $vendorIds[] = (int) $staff->id;
                    }
                });

            $partnerIds = DeliveryPartner::query()
                ->where('current_zone_id', $closure->zone_id)
                ->whereNotIn('status', self::INACTIVE_ACCOUNT_STATUSES)
                ->where(function ($query) use ($deliveryServices): void {
                    foreach ($deliveryServices as $deliveryService) {
                        $query->orWhere(fn ($q) => $q->servingService($deliveryService));
                    }
                })
                ->pluck('user_id')
                ->all();
        }

        if ($all || $service === ZoneService::SERVICE_RIDE) {
            $driverIds = Driver::query()
                ->where('current_zone_id', $closure->zone_id)
                ->whereNotIn('status', self::INACTIVE_ACCOUNT_STATUSES)
                ->pluck('user_id')
                ->all();
        }

        $unique = fn (array $ids): array => array_values(array_unique(array_filter(array_map('intval', $ids))));

        return [
            'vendor' => $unique($vendorIds),
            'partner' => $unique($partnerIds),
            'driver' => $unique($driverIds),
        ];
    }

    /**
     * The reason shown to customers and vendors: the preset label, or the
     * admin's own text when the reason is "Other".
     */
    public function reasonText(ZoneServiceClosure $closure): string
    {
        if ($closure->reason_code === self::OTHER_REASON && filled($closure->message)) {
            return (string) $closure->message;
        }

        return $closure->reason_label;
    }

    private function queueNotification(ZoneServiceClosure $closure, string $change): void
    {
        if (! config('notifications.enabled', true)) {
            return;
        }

        $pending = NotifyZoneServicePauseChange::dispatch($closure->id, $change)->afterCommit();

        if ($queue = config('notifications.queue')) {
            $pending->onQueue($queue);
        }
    }

    private function serviceLabel(string $service): string
    {
        return match ($service) {
            ZoneService::SERVICE_FOOD => 'Food deliveries',
            ZoneService::SERVICE_GROCERY => 'Grocery deliveries',
            ZoneService::SERVICE_RIDE => 'Rides',
            default => 'All services',
        };
    }

    private function reopensLabel(?CarbonInterface $reopensAt): ?string
    {
        if ($reopensAt === null) {
            return null;
        }

        $local = $reopensAt->copy()->setTimezone((string) config('zone_closures.timezone', 'Asia/Kolkata'));
        $today = now()->setTimezone($local->getTimezone());

        if ($local->isSameDay($today)) {
            return 'today, '.$local->format('g:i A');
        }

        if ($local->isSameDay($today->copy()->addDay())) {
            return 'tomorrow, '.$local->format('g:i A');
        }

        return $local->format('j M, g:i A');
    }

    /**
     * @param  array<int, mixed>  $reasons
     * @return list<array{code: string, label: string}>
     */
    private function normalizeReasons(array $reasons): array
    {
        $normalized = [];
        $other = null;

        foreach ($reasons as $reason) {
            $label = is_array($reason) ? trim((string) ($reason['label'] ?? '')) : trim((string) $reason);

            if ($label === '') {
                continue;
            }

            $code = is_array($reason) && filled($reason['code'] ?? null)
                ? Str::slug((string) $reason['code'], '_')
                : Str::slug($label, '_');

            if ($code === '') {
                $code = 'reason_'.(count($normalized) + 1);
            }

            if ($code === self::OTHER_REASON) {
                $other = ['code' => self::OTHER_REASON, 'label' => $label];

                continue;
            }

            if (collect($normalized)->contains('code', $code)) {
                continue;
            }

            $normalized[] = ['code' => $code, 'label' => Str::limit($label, 120, '')];
        }

        $normalized[] = $other ?? ['code' => self::OTHER_REASON, 'label' => 'Other'];

        return $normalized;
    }
}
