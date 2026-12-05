<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\Commission;
use App\Models\Vendor;
use App\Models\Zone;
use App\Services\AuditService;
use App\Services\Geography\GeographySelection;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class VendorManagementController extends BaseController
{
    /**
     * KYC document types each vendor flavour must have on file before admin
     * approval. Enforced on the approve action only — rejection, suspension
     * and reactivation never ask for proof the vendor hasn't uploaded yet.
     *
     * @var array<string, list<string>>
     */
    private const REQUIRED_DOCUMENTS = [
        'restaurant' => ['pan_card', 'fssai_license'],
        'grocery' => ['pan_card'],
    ];

    public function index(Request $request)
    {
        $query = Vendor::with(['user:id,name,email,phone', 'zone:id,name', 'district:id,name', 'state:id,name'])
            ->inGeography($request->query('state_id'), $request->query('district_id'), $request->query('zone_id'))
            ->withCount([
                'restaurants',
                'stores',
                'products',
                'orders' => fn ($q) => $q->whereNotIn('status', ['CANCELLED', 'cancelled']),
            ])
            ->withSum(['orders' => fn ($q) => $q->where('payment_status', '!=', 'failed')], 'total_amount');

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        if ($type = $request->query('vendor_type')) {
            $query->where('vendor_type', $type);
        }

        if ($request->filled('zone_id')) {
            $query->where('zone_id', $request->integer('zone_id'));
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('business_name', 'like', "%{$search}%")
                    ->orWhere('owner_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('email', 'like', "%{$search}%"));
            });
        }

        $vendors = $query->latest()->paginate($request->integer('per_page', 20))
            ->through(fn ($v) => [
                'id' => $v->id,
                'business_name' => $v->business_name,
                'vendor_type' => $v->vendor_type,
                'zone_id' => $v->zone_id,
                'owner_name' => $v->owner_name,
                'email' => $v->email,
                'phone' => $v->phone,
                'status' => $v->status,
                'rejection_reason' => $v->rejection_reason,
                'commission_rate' => (float) $v->commission_rate,
                'approved_at' => $v->approved_at,
                'is_active' => $v->is_active,
                'restaurants_count' => (int) $v->restaurants_count,
                'stores_count' => (int) $v->stores_count,
                'products_count' => (int) $v->products_count,
                'orders_count' => (int) $v->orders_count,
                'gross_order_value' => (float) $v->orders_sum_total_amount,
                'commission' => (float) Commission::where('vendor_id', $v->id)
                    ->where('status', '!=', 'reversed')
                    ->sum(DB::raw(Commission::netAmountSql())),
                'logo' => $v->logo,
                'created_at' => $v->created_at,
                'user' => $v->user,
                'zone' => $v->zone,
                'district' => $v->district,
                'state' => $v->state,
            ]);

        return $this->success($vendors->items(), 'Vendors retrieved', 200, [
            'pagination' => [
                'current_page' => $vendors->currentPage(),
                'last_page' => $vendors->lastPage(),
                'per_page' => $vendors->perPage(),
                'total' => $vendors->total(),
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $vendor = Vendor::with([
            'user:id,name,email,phone,is_active,banned_at,ban_reason',
            'restaurants',
            'stores',
            'vendorDocuments',
        ])
            ->withCount(['products', 'orders', 'changeRequests as pending_change_requests_count' => fn ($query) => $query->pending()])
            ->find($id);

        if (! $vendor) {
            return $this->error('Vendor not found', null, 404);
        }

        return $this->success($vendor->revealSensitive());
    }

    public function review(Request $request, int $id)
    {
        $vendor = Vendor::find($id);
        if (! $vendor) {
            return $this->error('Vendor not found', null, 404);
        }

        $action = $request->input('action');

        $rules = [
            'action' => 'required|in:approve,reject,suspend,reactivate',
            'rejection_reason' => 'required_if:action,reject|string|max:500',
            'suspension_reason' => 'required_if:action,suspend|string|max:500',
            'commission_rate' => 'sometimes|nullable|numeric|min:0|max:100',
        ];

        if ($action === 'approve' && $vendor->vendor_type === 'restaurant') {
            $rules['commission_rate'] = 'required|numeric|min:0|max:100';
        }

        // An approve may also (re)assign the vendor's geography — the audit
        // flagged that admins need to drop a vendor into a zone before going
        // live, which the old flow didn't allow in one step.
        if ($action === 'approve') {
            $rules = array_merge($rules, GeographySelection::rules());
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if ($action === 'approve') {
            if ($mismatch = GeographySelection::mismatchErrors($validator->validated())) {
                return $this->error('Validation failed', $mismatch, 422);
            }

            // The vendor's new (or existing) zone must still offer their
            // service, or the approval would stage a vendor who cannot trade.
            $geoForGuard = GeographySelection::only($validator->validated());
            $zoneForGuard = $geoForGuard['zone_id'] ?? $vendor->zone_id;
            if ($zoneError = GeographySelection::vendorZoneErrors(
                ['zone_id' => $zoneForGuard],
                $vendor->vendor_type,
            )) {
                return $this->error('Validation failed', $zoneError, 422);
            }

            // Fail fast before the DB transaction: KYC coverage is a hard gate
            // for going live, so an approver sees "upload these docs" instead
            // of a bank-details half-save.
            if ($missing = $this->missingRequiredDocuments($vendor)) {
                return $this->error(
                    'Cannot approve: required KYC documents are missing.',
                    ['documents' => [$this->formatMissingDocuments($missing)]],
                    422,
                );
            }
        }

        $geoUpdates = $action === 'approve'
            ? GeographySelection::only($validator->validated())
            : [];

        return DB::transaction(function () use ($request, $vendor, $action, $geoUpdates) {
            $updates = ['status' => $vendor->status];

            // If the admin didn't type a rate, borrow the zone's per-service
            // default commission before falling back to whatever the vendor
            // already had (the legacy app_settings fallback kicks in only when
            // that is also null, during settlement). Honour a zone just picked
            // on this same approve so the commission matches where the vendor
            // is actually going live.
            $zoneDefault = null;
            $effectiveZoneId = array_key_exists('zone_id', $geoUpdates) ? $geoUpdates['zone_id'] : $vendor->zone_id;
            if ($action === 'approve' && ! $request->filled('commission_rate') && $effectiveZoneId) {
                $zone = Zone::find($effectiveZoneId);
                $zoneDefault = $vendor->vendor_type === 'grocery'
                    ? $zone?->default_grocery_commission_percent
                    : $zone?->default_food_commission_percent;
            }

            match ($action) {
                'approve' => $updates = [
                    'status' => 'approved',
                    'rejection_reason' => null,
                    'approved_at' => now(),
                    'is_active' => true,
                    // No explicit rate for a store puts it on the configured
                    // default (commission rules / app settings), resolved
                    // when each order is settled instead of a frozen 0%.
                    'commission_rate' => $request->filled('commission_rate')
                        ? (float) $request->input('commission_rate')
                        : ($zoneDefault !== null ? (float) $zoneDefault : ($vendor->vendor_type === 'restaurant' ? $vendor->commission_rate : null)),
                ],
                'reject' => $updates = [
                    'status' => 'rejected',
                    'rejection_reason' => $request->input('rejection_reason'),
                    'approved_at' => null,
                    'is_active' => false,
                ],
                'suspend' => $updates = [
                    'status' => 'suspended',
                    'rejection_reason' => $request->input('suspension_reason'),
                    'is_active' => false,
                ],
                'reactivate' => $updates = [
                    'status' => 'approved',
                    'rejection_reason' => null,
                    'approved_at' => now(),
                    'is_active' => true,
                ],
                default => null,
            };

            if (($action === 'approve' || $action === 'reactivate')
                && $request->has('commission_rate')
                && $vendor->vendor_type === 'restaurant') {
                $updates['commission_rate'] = (float) $request->input('commission_rate');
            }

            // Fold a zone (re)assignment the admin typed in during approve
            // straight into this same update so the vendor goes live in the
            // right geography in one shot.
            if ($action === 'approve' && $geoUpdates !== []) {
                $updates = array_merge($updates, $geoUpdates);
            }

            $oldValues = $vendor->only(['status', 'rejection_reason', 'is_active', 'commission_rate', 'state_id', 'district_id', 'zone_id']);
            $vendor->update($updates);

            app(AuditService::class)->log(
                "vendor_{$action}",
                Vendor::class,
                $vendor->id,
                $oldValues,
                collect($updates)->except(['approved_at'])->all(),
                "Vendor {$action} by admin",
                in_array($action, ['reject', 'suspend'], true) ? 'warning' : 'info',
            );

            if ($action === 'approve' || $action === 'reactivate') {
                $vendor->user()?->update(['is_active' => true, 'banned_at' => null]);
                $vendor->ensureOutlet();
            }

            // Tell the vendor on their phone — they now see the listing-fee
            // picker (prepay / EMI) and can start taking orders. For a reject
            // or suspend the app lands on the KYC screen instead.
            $dispatcher = app(NotificationDispatcher::class);
            $userId = $vendor->user_id ? (int) $vendor->user_id : null;
            $notifyKey = match ($action) {
                'approve' => 'vendor.approved',
                'reactivate' => 'vendor.reactivated',
                'reject' => 'vendor.rejected',
                'suspend' => 'vendor.suspended',
                default => null,
            };
            if ($userId !== null && $notifyKey !== null) {
                $dispatcher->notify($userId, $notifyKey, [
                    'business_name' => (string) ($vendor->business_name ?? 'Your store'),
                    'reason' => (string) ($request->input('rejection_reason') ?? $request->input('suspension_reason') ?? ''),
                ], [
                    'reference' => ['vendor', $vendor->id],
                    'data' => ['screen' => $action === 'approve' || $action === 'reactivate' ? 'onboarding-fee' : 'profile'],
                ]);
            }

            return $this->success($vendor->fresh(['restaurants', 'stores']), 'Vendor status updated');
        });
    }

    public function updateCommission(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'commission_rate' => 'required|numeric|min:0|max:100',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $vendor = Vendor::find($id);
        if (! $vendor) {
            return $this->error('Vendor not found', null, 404);
        }

        $oldRate = $vendor->commission_rate;
        $vendor->update(['commission_rate' => $request->input('commission_rate')]);

        app(AuditService::class)->log(
            'vendor_commission_updated',
            Vendor::class,
            $vendor->id,
            ['commission_rate' => $oldRate],
            ['commission_rate' => (float) $request->input('commission_rate')],
            'Vendor commission rate updated by admin',
        );

        return $this->success($vendor->fresh(), 'Commission rate updated');
    }

    /**
     * Which required KYC document types the vendor has not yet uploaded with
     * a non-rejected status. Empty array means the vendor is clear to approve.
     *
     * @return list<string>
     */
    private function missingRequiredDocuments(Vendor $vendor): array
    {
        $required = self::REQUIRED_DOCUMENTS[$vendor->vendor_type] ?? [];
        if ($required === []) {
            return [];
        }

        $uploaded = $vendor->vendorDocuments()
            ->whereIn('type', $required)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'rejected');
            })
            ->pluck('type')
            ->unique()
            ->all();

        return array_values(array_diff($required, $uploaded));
    }

    /**
     * Human-readable list of the missing document types, for the 422 response
     * the admin UI surfaces inline on the approve button.
     *
     * @param  list<string>  $types
     */
    private function formatMissingDocuments(array $types): string
    {
        $labels = [
            'pan_card' => 'PAN card',
            'fssai_license' => 'FSSAI licence',
            'gst_certificate' => 'GST certificate',
            'trade_license' => 'Trade licence',
            'cancelled_cheque' => 'Cancelled cheque',
            'id_proof' => 'ID proof',
            'address_proof' => 'Address proof',
        ];

        $labelled = array_map(fn ($t) => $labels[$t] ?? str_replace('_', ' ', $t), $types);

        return 'Missing: '.implode(', ', $labelled).'.';
    }
}
