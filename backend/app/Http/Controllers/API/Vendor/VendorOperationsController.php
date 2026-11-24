<?php

namespace App\Http\Controllers\API\Vendor;

use App\Http\Controllers\API\BaseController;
use App\Models\Commission;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\SettlementItem;
use App\Models\Store;
use App\Models\Vendor;
use App\Models\VendorChangeRequest;
use App\Models\VendorDocument;
use App\Services\AuditService;
use App\Services\CommissionService;
use App\Services\KycDocumentService;
use App\Services\VendorChangeRequestService;
use App\Services\WeeklyOperatingHours;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/**
 * Day-to-day vendor operations shared by restaurants AND grocery / dark
 * stores: open/close toggle, weekly operating hours, per-order earnings and
 * KYC document uploads.
 */
class VendorOperationsController extends BaseController
{
    /**
     * KYC document types a vendor can upload.
     *
     * @var list<string>
     */
    public const DOCUMENT_TYPES = ['gst_certificate', 'pan_card', 'fssai_license', 'trade_license', 'cancelled_cheque', 'id_proof', 'address_proof', 'other'];

    public function __construct(
        private KycDocumentService $kyc,
        private VendorChangeRequestService $changeRequests,
    ) {}

    private function vendorFor(Request $request): ?Vendor
    {
        $user = $request->user();

        return method_exists($user, 'currentVendor') ? $user->currentVendor() : $user->vendor;
    }

    /**
     * @return list<Restaurant|Store>
     */
    private function outlets(Vendor $vendor): array
    {
        $outlets = [...$vendor->restaurants()->get()->all(), ...$vendor->stores()->get()->all()];

        if ($outlets === [] && ($outlet = $vendor->ensureOutlet())) {
            $outlets = [$outlet];
        }

        return $outlets;
    }

    // ---------------------------------------------------------------- status

    public function status(Request $request): JsonResponse
    {
        $vendor = $this->vendorFor($request);
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $outlets = $this->outlets($vendor);

        return $this->success([
            'is_open' => collect($outlets)->contains(fn ($o) => (bool) $o->is_open),
            'vendor_status' => $vendor->status,
        ]);
    }

    public function updateStatus(Request $request): JsonResponse
    {
        $vendor = $this->vendorFor($request);
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $validator = Validator::make($request->all(), ['is_open' => 'required|boolean']);
        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        if ($vendor->status !== 'approved' || ! $vendor->is_active) {
            return $this->error('Your store cannot be opened until the account is approved and active.', null, 403);
        }

        $isOpen = (bool) $validator->validated()['is_open'];

        foreach ($this->outlets($vendor) as $outlet) {
            $wasOpen = (bool) $outlet->is_open;
            $outlet->update(['is_open' => $isOpen]);

            if ($wasOpen !== $isOpen) {
                app(AuditService::class)->log(
                    action: 'catalog.outlet.toggled',
                    entityType: $outlet::class,
                    entityId: $outlet->id,
                    oldValues: ['is_open' => $wasOpen],
                    newValues: ['is_open' => $isOpen],
                    description: class_basename($outlet)." [{$outlet->name}] ".($isOpen ? 'opened' : 'closed').' by vendor',
                    meta: ['vendor_id' => $vendor->id],
                );
            }
        }

        return $this->success(['is_open' => $isOpen], $isOpen ? 'Store is now open' : 'Store is now closed');
    }

    // ----------------------------------------------------------------- hours

    public function hours(Request $request): JsonResponse
    {
        $vendor = $this->vendorFor($request);
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        return $this->success($this->hoursPayload($vendor));
    }

    /**
     * New weekly hours (up to three slots per day, or a holiday) are not
     * applied straight away: they become a change request that an admin
     * approves. Customers keep seeing the approved hours until then.
     */
    public function updateHours(Request $request): JsonResponse
    {
        $vendor = $this->vendorFor($request);
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $validator = Validator::make($request->all(), WeeklyOperatingHours::rules());
        WeeklyOperatingHours::afterValidation($validator);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $pending = $this->changeRequests->requestHours($vendor, $validator->validated()['hours'], $request->user());

        return $this->success(
            $this->hoursPayload($vendor),
            $pending ? 'New hours sent for admin approval' : 'Your hours are unchanged',
        );
    }

    /**
     * Approved hours plus the change waiting for an admin, if any.
     *
     * @return array<string, mixed>
     */
    private function hoursPayload(Vendor $vendor): array
    {
        $summary = $this->changeRequests->vendorSummary($vendor, VendorChangeRequest::TYPE_OPENING_HOURS);

        return [
            'vendor_type' => $vendor->vendor_type,
            'hours' => $this->changeRequests->currentHours($vendor),
            'max_slots_per_day' => WeeklyOperatingHours::MAX_SLOTS_PER_DAY,
            'pending_change' => $summary['pending'],
            'last_rejected_change' => $summary['last_rejected'],
        ];
    }

    // -------------------------------------------------------------- earnings

    public function orderEarnings(Request $request): JsonResponse
    {
        $vendor = $this->vendorFor($request);
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        $rate = (float) ($vendor->commission_rate ?? 0);

        $orders = Order::query()
            ->where('vendor_id', $vendor->id)
            ->where('status', 'DELIVERED')
            ->withExists(['items as has_markup_lines' => fn ($q) => $q->whereNotNull('markup_rate')])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));

        $markupBreakdowns = $this->markupBreakdowns($orders->getCollection());

        $settlementStatuses = SettlementItem::query()
            ->join('settlements', 'settlements.id', '=', 'settlement_items.settlement_id')
            ->where('settlement_items.source_type', 'order')
            ->whereIn('settlement_items.source_id', $orders->getCollection()->pluck('id'))
            ->pluck('settlements.status', 'settlement_items.source_id');

        $rows = $orders->getCollection()->map(function (Order $order) use ($rate, $settlementStatuses, $markupBreakdowns) {
            /*
             * Same rule as CommissionService: payout = subtotal - coupon
             * discount - commission. Prices are tax-inclusive, so the tax is
             * part of the subtotal and is never deducted from the payout.
             */
            $subtotal = round((float) $order->subtotal, 2);
            $discount = round((float) ($order->discount_amount ?? 0), 2);
            $breakdown = $markupBreakdowns[$order->id] ?? null;
            $commission = $order->commission_fee !== null
                ? round((float) $order->commission_fee, 2)
                : ($breakdown !== null
                    ? round((float) $breakdown['commission_amount'], 2)
                    : round(max($subtotal - $discount, 0) * $rate / 100, 2));
            $payout = $order->net_vendor_payout !== null
                ? round((float) $order->net_vendor_payout, 2)
                : ($breakdown !== null
                    ? round((float) $breakdown['net_amount'], 2)
                    : round($subtotal - $discount - $commission, 2));

            // Markup-priced lines: the platform funds the coupon out of its
            // markup first, so the commission shown is the full markup (plus
            // any configured commission) and that coupon share is the
            // platform's, never the vendor's.
            if ($breakdown !== null) {
                $platformFunded = max(0, (int) ($breakdown['markup_discount_paise'] ?? 0) - (int) ($breakdown['vendor_discount_share_paise'] ?? 0));
                $commission = round($commission + $platformFunded / 100, 2);
            }

            // The share of the coupon the payout actually absorbed is the
            // vendor's; whatever is left was funded by the platform.
            $vendorDiscount = round(min(max($subtotal - $commission - $payout, 0), $discount), 2);
            $platformDiscount = round($discount - $vendorDiscount, 2);
            $adjustment = round($payout - ($subtotal - $vendorDiscount - $commission), 2);

            $settlement = $settlementStatuses[$order->id] ?? null;

            return [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'created_at' => $order->created_at?->toIso8601String(),
                'subtotal' => $subtotal,
                'coupon_code' => $order->coupon_code,
                'discount' => $discount,
                'vendor_discount' => $vendorDiscount,
                'platform_discount' => $platformDiscount,
                'commission' => $commission,
                'tax' => round((float) $order->tax_amount, 2),
                'tax_included' => true,
                'adjustment' => $adjustment,
                'payout' => $payout,
                'settlement_status' => strtolower((string) ($settlement ?? $order->vendor_payout_status ?? 'pending')),
            ];
        })->values();

        return $this->success($rows, 'Order earnings retrieved', 200, [
            'pagination' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    /**
     * Commission breakdowns of the page's orders that have markup-priced
     * lines: the stored commission record when the order was finalized,
     * otherwise a fresh calculation.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<int, array<string, mixed>>
     */
    private function markupBreakdowns(Collection $orders): array
    {
        $markupOrders = $orders->filter(fn (Order $order) => (bool) $order->has_markup_lines);
        if ($markupOrders->isEmpty()) {
            return [];
        }

        $stored = Commission::query()
            ->where('party_type', 'vendor')
            ->where('source_type', 'order')
            ->whereIn('source_id', $markupOrders->pluck('id'))
            ->get()
            ->keyBy('source_id');

        $breakdowns = [];
        foreach ($markupOrders as $order) {
            $commission = $stored->get($order->id);
            $result = $commission !== null
                ? ['commission_amount' => $commission->commission_amount, 'net_amount' => $commission->net_amount] + (array) $commission->breakdown
                : (function () use ($order) {
                    $calculated = app(CommissionService::class)->calculateForOrder($order);

                    return ['commission_amount' => $calculated['commission_amount'], 'net_amount' => $calculated['net_amount']] + $calculated['breakdown'];
                })();

            if (($result['pricing_model'] ?? null) === 'vendor_price_markup') {
                $breakdowns[$order->id] = $result;
            }
        }

        return $breakdowns;
    }

    // ------------------------------------------------------------- documents

    public function documents(Request $request): JsonResponse
    {
        $vendor = $this->vendorFor($request);
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        return $this->success([
            'types' => self::DOCUMENT_TYPES,
            'documents' => $vendor->vendorDocuments()->latest('id')->get()->map(fn (VendorDocument $d) => $this->presentDocument($vendor, $d))->values(),
        ]);
    }

    public function uploadDocuments(Request $request): JsonResponse
    {
        $vendor = $this->vendorFor($request);
        if (! $vendor) {
            return $this->error('Vendor profile not found', null, 404);
        }

        // Staff of a dark store never manage the business KYC.
        if ((int) $vendor->user_id !== (int) $request->user()->id) {
            return $this->error('Only the vendor owner can upload KYC documents.', null, 403);
        }

        $validator = Validator::make($request->all(), $this->kyc->uploadRules(self::DOCUMENT_TYPES));

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $created = [];

        foreach ($request->input('documents', []) as $index => $document) {
            $file = $request->file("documents.{$index}.file");
            $stored = $this->kyc->store($file, $document['type'], "vendor-documents/{$vendor->id}");

            $created[] = $vendor->vendorDocuments()->create([
                'type' => $document['type'],
                'file_path' => $stored['path'],
                'filename' => $file->getClientOriginalName(),
                'status' => 'pending',
                'meta' => ['disk' => $stored['disk'], 'size' => $file->getSize(), 'mime' => $file->getMimeType()],
            ]);
        }

        return $this->success(
            collect($created)->map(fn (VendorDocument $d) => $this->presentDocument($vendor, $d))->values(),
            'Documents uploaded',
            201
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function presentDocument(Vendor $vendor, VendorDocument $document): array
    {
        return [
            'id' => $document->id,
            'type' => $document->type,
            'filename' => $document->filename,
            'status' => $document->status,
            'rejection_reason' => $document->rejection_reason,
            'created_at' => $document->created_at?->toIso8601String(),
            // Private file: only reachable through the authenticated download route.
            'download_path' => "/kyc-documents/vendor/{$vendor->id}/{$document->id}",
        ];
    }
}
