<?php

namespace App\Services;

use App\Models\Restaurant;
use App\Models\Store;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorChangeRequest;
use App\Observers\Audit\VendorBankDetailsAuditObserver;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Vendor changes that need an admin's approval before they apply.
 *
 * - Opening hours: every change a vendor submits becomes a pending request;
 *   customers keep seeing the approved hours (is_open_now, opens_at_label)
 *   until an admin approves it.
 * - Payout bank account: the first account is saved straight away; any later
 *   change becomes a pending request, and payouts keep using the approved
 *   account until an admin approves the new one.
 *
 * One request per vendor and type is pending at a time: a newer submission
 * supersedes the older one, and submitting the values already in force
 * withdraws it. Every step is audited with who made it.
 */
class VendorChangeRequestService
{
    /** @var list<string> */
    public const BANK_FIELDS = ['bank_account_name', 'bank_account_number', 'bank_ifsc', 'bank_name'];

    public const BANK_SAVED = 'saved';

    public const BANK_PENDING = 'pending';

    public const BANK_UNCHANGED = 'unchanged';

    public function __construct(
        private AuditService $audit,
        private NotificationDispatcher $notifications,
    ) {}

    // ------------------------------------------------------------- hours

    /**
     * The vendor's restaurant / store outlets (created on first use).
     *
     * @return list<Restaurant|Store>
     */
    public function outlets(Vendor $vendor): array
    {
        $outlets = [...$vendor->restaurants()->get()->all(), ...$vendor->stores()->get()->all()];

        if ($outlets === [] && ($outlet = $vendor->ensureOutlet())) {
            $outlets = [$outlet];
        }

        return $outlets;
    }

    /**
     * The approved weekly hours customers are held to.
     *
     * @return list<array<string, mixed>>
     */
    public function currentHours(Vendor $vendor): array
    {
        return WeeklyOperatingHours::forOutlet($this->outlets($vendor)[0] ?? null);
    }

    /**
     * Submit new weekly hours for approval. Returns the pending request, or
     * null when the hours equal the approved ones (any pending request is
     * then withdrawn).
     *
     * @param  array<int, array<string, mixed>>  $hours
     */
    public function requestHours(Vendor $vendor, array $hours, ?User $by): ?VendorChangeRequest
    {
        $hours = WeeklyOperatingHours::normalizeList($hours);
        $current = $this->currentHours($vendor);

        return $this->submit(
            $vendor,
            VendorChangeRequest::TYPE_OPENING_HOURS,
            ['hours' => $hours],
            ['hours' => $current],
            $hours === $current,
            $by,
        );
    }

    /**
     * Write approved weekly hours to every outlet of the vendor; the legacy
     * single-window columns follow the first slot.
     *
     * @param  array<int, array<string, mixed>>  $hours
     */
    public function applyHours(Vendor $vendor, array $hours): void
    {
        $hours = WeeklyOperatingHours::normalizeList($hours);
        $legacy = WeeklyOperatingHours::legacyWindow($hours);

        DB::transaction(function () use ($vendor, $hours, $legacy) {
            foreach ($this->outlets($vendor) as $outlet) {
                $outlet->update(array_merge(['opening_hours' => $hours], $legacy));
            }
        });
    }

    // -------------------------------------------------------------- bank

    public function hasBankDetails(Vendor $vendor): bool
    {
        return filled($vendor->bank_account_number);
    }

    /**
     * Whether the submitted bank fields differ from the approved account.
     *
     * @param  array<string, mixed>  $details
     */
    public function bankDiffers(Vendor $vendor, array $details): bool
    {
        $sent = array_intersect_key($this->bankValues($details), array_intersect_key($details, array_flip(self::BANK_FIELDS)));
        $current = $this->bankValues($vendor->only(self::BANK_FIELDS));

        return array_intersect_key($current, $sent) !== $sent;
    }

    /**
     * Save or request a payout bank account. The first account is saved
     * directly; a change to an existing one waits for an admin.
     *
     * @param  array<string, mixed>  $details  bank_account_name, bank_account_number, bank_ifsc, bank_name
     * @return array{status: string, request: VendorChangeRequest|null}
     */
    public function requestBankDetails(Vendor $vendor, array $details, ?User $by): array
    {
        $sent = array_intersect_key($details, array_flip(self::BANK_FIELDS));
        $details = $this->bankValues($details);

        if (! $this->hasBankDetails($vendor)) {
            $vendor->update(array_intersect_key($details, $sent));

            return ['status' => self::BANK_SAVED, 'request' => null];
        }

        $current = $this->bankValues($vendor->only(self::BANK_FIELDS));
        $merged = array_merge($current, array_filter($details, fn ($value) => $value !== null));

        $request = $this->submit(
            $vendor,
            VendorChangeRequest::TYPE_BANK_DETAILS,
            $merged,
            $current,
            $merged === $current,
            $by,
        );

        return ['status' => $request ? self::BANK_PENDING : self::BANK_UNCHANGED, 'request' => $request];
    }

    // ------------------------------------------------------------ review

    /**
     * Apply a pending request and record who approved it.
     */
    public function approve(VendorChangeRequest $request, User $admin): VendorChangeRequest
    {
        $approved = DB::transaction(function () use ($request, $admin) {
            $locked = VendorChangeRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($locked);

            $vendor = Vendor::findOrFail($locked->vendor_id);
            $payload = (array) $locked->payload;

            if ($locked->type === VendorChangeRequest::TYPE_OPENING_HOURS) {
                $this->applyHours($vendor, (array) ($payload['hours'] ?? []));
            } else {
                $vendor->update($this->bankValues($payload));
            }

            $locked->update([
                'status' => VendorChangeRequest::STATUS_APPROVED,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_note' => null,
            ]);

            $this->audit->log(
                action: 'vendor.change_request.approved',
                entityType: VendorChangeRequest::class,
                entityId: $locked->id,
                oldValues: $this->auditValues($locked, (array) $locked->previous),
                newValues: $this->auditValues($locked, $payload),
                description: "Vendor [{$vendor->business_name}] ".$this->label($locked->type).' change approved',
                level: $locked->type === VendorChangeRequest::TYPE_BANK_DETAILS ? 'warning' : 'info',
                meta: ['vendor_id' => $vendor->id, 'type' => $locked->type, 'requested_by' => $locked->requested_by],
                actor: $admin,
            );

            return $locked;
        });

        $this->notifyVendor($approved, 'vendor.change_request_approved');

        return $approved;
    }

    /**
     * Reject a pending request with a reason the vendor sees. Nothing is applied.
     */
    public function reject(VendorChangeRequest $request, User $admin, string $reason): VendorChangeRequest
    {
        $rejected = DB::transaction(function () use ($request, $admin, $reason) {
            $locked = VendorChangeRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($locked);

            $locked->update([
                'status' => VendorChangeRequest::STATUS_REJECTED,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'review_note' => $reason,
            ]);

            $this->audit->log(
                action: 'vendor.change_request.rejected',
                entityType: VendorChangeRequest::class,
                entityId: $locked->id,
                newValues: ['status' => VendorChangeRequest::STATUS_REJECTED, 'reason' => $reason],
                description: 'Vendor #'.$locked->vendor_id.' '.$this->label($locked->type).' change rejected',
                meta: ['vendor_id' => $locked->vendor_id, 'type' => $locked->type, 'requested_by' => $locked->requested_by],
                actor: $admin,
            );

            return $locked;
        });

        $this->notifyVendor($rejected, 'vendor.change_request_rejected');

        return $rejected;
    }

    // ---------------------------------------------------------- reading

    public function pending(Vendor $vendor, string $type): ?VendorChangeRequest
    {
        return VendorChangeRequest::query()
            ->where('vendor_id', $vendor->id)
            ->where('type', $type)
            ->pending()
            ->latest('id')
            ->first();
    }

    /**
     * What the vendor's screens show: the pending request (if any) and the
     * latest decision when it was a rejection, with the admin's reason.
     *
     * @return array{pending: array<string, mixed>|null, last_rejected: array<string, mixed>|null}
     */
    public function vendorSummary(Vendor $vendor, string $type): array
    {
        $latest = VendorChangeRequest::query()
            ->where('vendor_id', $vendor->id)
            ->where('type', $type)
            ->whereIn('status', [VendorChangeRequest::STATUS_PENDING, VendorChangeRequest::STATUS_APPROVED, VendorChangeRequest::STATUS_REJECTED])
            ->latest('id')
            ->first();

        return [
            'pending' => $latest?->isPending() ? $this->presentForVendor($latest) : null,
            'last_rejected' => $latest?->status === VendorChangeRequest::STATUS_REJECTED ? $this->presentForVendor($latest) : null,
        ];
    }

    /**
     * A request as the vendor sees it: bank account number masked.
     *
     * @return array<string, mixed>
     */
    public function presentForVendor(VendorChangeRequest $request): array
    {
        $payload = (array) $request->payload;

        return [
            'id' => $request->id,
            'type' => $request->type,
            'status' => $request->status,
            'submitted_at' => $request->created_at?->toIso8601String(),
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'review_note' => $request->review_note,
            'requested' => $request->type === VendorChangeRequest::TYPE_BANK_DETAILS
                ? $this->maskedBank($payload)
                : ['hours' => WeeklyOperatingHours::normalizeList((array) ($payload['hours'] ?? []))],
        ];
    }

    /**
     * A request as an admin reviewer sees it: full requested and previous values.
     *
     * @return array<string, mixed>
     */
    public function presentForAdmin(VendorChangeRequest $request): array
    {
        $isHours = $request->type === VendorChangeRequest::TYPE_OPENING_HOURS;
        $payload = (array) $request->payload;
        $previous = (array) ($request->previous ?? []);

        return [
            'id' => $request->id,
            'vendor_id' => $request->vendor_id,
            'vendor' => $request->vendor ? [
                'id' => $request->vendor->id,
                'business_name' => $request->vendor->business_name,
                'vendor_type' => $request->vendor->vendor_type,
            ] : null,
            'type' => $request->type,
            'type_label' => ucfirst($this->label($request->type)),
            'status' => $request->status,
            'requested' => $isHours ? ['hours' => WeeklyOperatingHours::normalizeList((array) ($payload['hours'] ?? []))] : $this->bankValues($payload),
            'previous' => $isHours ? ['hours' => WeeklyOperatingHours::normalizeList((array) ($previous['hours'] ?? []))] : $this->bankValues($previous),
            'requested_by' => $request->requester ? ['id' => $request->requester->id, 'name' => $request->requester->name] : null,
            'reviewed_by' => $request->reviewer ? ['id' => $request->reviewer->id, 'name' => $request->reviewer->name] : null,
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'review_note' => $request->review_note,
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }

    public function label(string $type): string
    {
        return $type === VendorChangeRequest::TYPE_BANK_DETAILS ? 'bank account' : 'opening hours';
    }

    // ---------------------------------------------------------- internals

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $previous
     */
    private function submit(Vendor $vendor, string $type, array $payload, array $previous, bool $unchanged, ?User $by): ?VendorChangeRequest
    {
        return DB::transaction(function () use ($vendor, $type, $payload, $previous, $unchanged, $by) {
            Vendor::whereKey($vendor->id)->lockForUpdate()->first();

            $pending = VendorChangeRequest::query()
                ->where('vendor_id', $vendor->id)
                ->where('type', $type)
                ->pending()
                ->get();

            if ($unchanged) {
                foreach ($pending as $old) {
                    $old->update(['status' => VendorChangeRequest::STATUS_CANCELLED]);
                }

                return null;
            }

            $same = $pending->first(fn (VendorChangeRequest $old) => (array) $old->payload === $payload);
            if ($same) {
                return $same;
            }

            foreach ($pending as $old) {
                $old->update(['status' => VendorChangeRequest::STATUS_SUPERSEDED]);
            }

            $request = VendorChangeRequest::create([
                'vendor_id' => $vendor->id,
                'type' => $type,
                'status' => VendorChangeRequest::STATUS_PENDING,
                'payload' => $payload,
                'previous' => $previous,
                'requested_by' => $by?->id,
            ]);

            $this->audit->log(
                action: 'vendor.change_request.submitted',
                entityType: VendorChangeRequest::class,
                entityId: $request->id,
                oldValues: $this->auditValues($request, $previous),
                newValues: $this->auditValues($request, $payload),
                description: "Vendor [{$vendor->business_name}] asked to change its ".$this->label($type),
                meta: ['vendor_id' => $vendor->id, 'type' => $type],
            );

            return $request;
        });
    }

    private function ensurePending(VendorChangeRequest $request): void
    {
        if (! $request->isPending()) {
            throw new RuntimeException('This change request has already been '.$request->status.'.');
        }
    }

    /**
     * Canonical bank values (spaces removed, IFSC upper-cased).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string|null>
     */
    private function bankValues(array $input): array
    {
        $clean = fn (mixed $value) => ($value === null || trim((string) $value) === '') ? null : trim((string) $value);

        $number = $clean($input['bank_account_number'] ?? null);
        $ifsc = $clean($input['bank_ifsc'] ?? null);

        return [
            'bank_account_name' => $clean($input['bank_account_name'] ?? null),
            'bank_account_number' => $number === null ? null : preg_replace('/[\s-]+/', '', $number),
            'bank_ifsc' => $ifsc === null ? null : strtoupper(preg_replace('/\s+/', '', $ifsc)),
            'bank_name' => $clean($input['bank_name'] ?? null),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string|null>
     */
    private function maskedBank(array $payload): array
    {
        $values = $this->bankValues($payload);

        return [
            'bank_account_name' => $values['bank_account_name'],
            'bank_account_number' => VendorBankDetailsAuditObserver::mask('bank_account_number', $values['bank_account_number']),
            'bank_ifsc' => $values['bank_ifsc'],
            'bank_name' => $values['bank_name'],
        ];
    }

    /**
     * Audit trail values: bank details masked the same way as the bank
     * details observer does, never the full account number.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function auditValues(VendorChangeRequest $request, array $values): array
    {
        if ($request->type !== VendorChangeRequest::TYPE_BANK_DETAILS) {
            return $values;
        }

        $bank = $this->bankValues($values);

        return array_map(
            fn (string $field) => VendorBankDetailsAuditObserver::mask($field, $bank[$field]),
            array_combine(self::BANK_FIELDS, self::BANK_FIELDS),
        );
    }

    private function notifyVendor(VendorChangeRequest $request, string $key): void
    {
        $userId = Vendor::whereKey($request->vendor_id)->value('user_id');

        $this->notifications->notify($userId ? (int) $userId : null, $key, [
            'change_label' => $this->label($request->type),
            'reason' => (string) ($request->review_note ?? ''),
        ], [
            'reference' => ['vendor_change_request', $request->id],
            'data' => [
                'screen' => $request->type === VendorChangeRequest::TYPE_BANK_DETAILS ? 'bank-details' : 'hours',
                'change_request_id' => $request->id,
            ],
        ]);
    }
}
