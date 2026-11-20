<?php

namespace App\Http\Controllers\API\Admin;

use App\Http\Controllers\API\BaseController;
use App\Models\AppSetting;
use App\Models\Product;
use App\Models\Vendor;
use App\Services\AuditService;
use App\Services\Pricing\PlatformMarkupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Admin settings for vendor pricing with an automatic platform markup.
 *
 * Permissions (EnsureAdminAccess, module `pricing`): view to read and use
 * the preview calculator, update to change the markup or a vendor override,
 * create/update to re-price the catalogue. Every change is audited.
 *
 * Automatic: saving a change to a rate, the markup switch or the MRP cap
 * re-prices the whole catalogue at once (a vendor override re-prices that
 * vendor), so every existing product follows the current markup. `apply`
 * (or `php artisan pricing:apply-markup`) stays available to preview with a
 * dry run or to re-run the re-pricing by hand.
 */
class PricingMarkupController extends BaseController
{
    /**
     * @var list<string>
     */
    private const SETTING_KEYS = [
        'markup_enabled',
        'markup_percent',
        'food_markup_percent',
        'grocery_markup_percent',
        'markup_stack_commission',
        'markup_cap_at_mrp',
    ];

    /**
     * Settings whose change moves customer prices (commission stacking only
     * changes the vendor / platform split).
     *
     * @var list<string>
     */
    private const PRICE_KEYS = [
        'markup_enabled',
        'markup_percent',
        'food_markup_percent',
        'grocery_markup_percent',
        'markup_cap_at_mrp',
    ];

    private const SWITCH_KEYS = ['markup_enabled', 'markup_stack_commission', 'markup_cap_at_mrp'];

    public function __construct(
        private PlatformMarkupService $markup,
        private AuditService $audit,
    ) {}

    public function show(): JsonResponse
    {
        return $this->success($this->payload());
    }

    public function update(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'markup_enabled' => 'sometimes|boolean',
            'markup_percent' => ['sometimes', 'required', 'numeric', 'min:0', 'max:'.PlatformMarkupService::MAX_RATE, 'decimal:0,2'],
            'food_markup_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:'.PlatformMarkupService::MAX_RATE, 'decimal:0,2'],
            'grocery_markup_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:'.PlatformMarkupService::MAX_RATE, 'decimal:0,2'],
            'markup_stack_commission' => 'sometimes|boolean',
            'markup_cap_at_mrp' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $input = $validator->validated();
        if ($input === []) {
            return $this->error('Nothing to update.', null, 422);
        }

        $before = $this->settings();

        DB::transaction(function () use ($input) {
            foreach ($input as $key => $value) {
                $isSwitch = in_array($key, self::SWITCH_KEYS, true);
                $stored = match (true) {
                    $isSwitch => filter_var($value, FILTER_VALIDATE_BOOL) ? '1' : '0',
                    $value === null || $value === '' => null,
                    default => PlatformMarkupService::normaliseRate($value),
                };

                AppSetting::updateOrCreate(
                    ['key' => $key],
                    ['group' => PlatformMarkupService::GROUP, 'value' => $stored, 'type' => $isSwitch ? 'boolean' : 'number', 'is_public' => false],
                );
            }
        });

        $after = $this->settings();

        $this->audit->log(
            action: 'pricing.markup.settings_updated',
            entityType: AppSetting::class,
            oldValues: array_intersect_key($before, $input),
            newValues: array_intersect_key($after, $input),
            description: 'Platform markup settings updated',
        );

        // Automatic: a change that moves customer prices re-prices the
        // existing catalogue straight away.
        $priceKeysChanged = array_filter(self::PRICE_KEYS, fn (string $key) => array_key_exists($key, $input) && ($before[$key] ?? null) !== ($after[$key] ?? null));
        $repriced = $priceKeysChanged !== [] ? $this->markup->applyToCatalogue('admin_settings') : null;

        return $this->success($this->payload() + ['repriced' => $repriced], $repriced
            ? "Pricing settings saved. {$repriced['changed']} product price(s) updated."
            : 'Pricing settings saved');
    }

    /**
     * Preview calculator: customer price for a vendor price at a rate (or
     * the rate the vendor/service would get), with the optional MRP cap.
     */
    public function preview(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'vendor_price' => 'required|numeric|min:0|max:1000000',
            'rate' => ['nullable', 'numeric', 'min:0', 'max:'.PlatformMarkupService::MAX_RATE],
            'mrp' => 'nullable|numeric|min:0|max:1000000',
            'service' => 'nullable|in:food,grocery',
            'vendor_id' => 'nullable|integer|exists:vendors,id',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $service = $data['service'] ?? 'food';
        $vendor = isset($data['vendor_id']) ? Vendor::find($data['vendor_id']) : null;

        $resolved = isset($data['rate']) && $data['rate'] !== null && $data['rate'] !== ''
            ? ['rate' => PlatformMarkupService::normaliseRate($data['rate']), 'source' => 'preview']
            : $this->markup->resolveRate($vendor, $service);

        $quote = $this->markup->quote($data['vendor_price'], $resolved['rate'], $service === 'grocery' ? ($data['mrp'] ?? null) : null);

        return $this->success($quote + ['rate' => $resolved['rate'], 'rate_source' => $resolved['source'], 'service' => $service]);
    }

    /**
     * Vendors for the override picker (search by name), with their override.
     */
    public function vendors(Request $request): JsonResponse
    {
        $query = Vendor::query()
            ->where(fn ($q) => $q->where('is_dark_store', false)->orWhereNull('is_dark_store'))
            ->orderBy('business_name');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where('business_name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%');
        }

        if ($request->boolean('overrides_only')) {
            $query->whereNotNull('price_markup_rate');
        }

        return $this->success($query->limit(50)->get()->map(fn (Vendor $vendor) => $this->vendorRow($vendor))->values());
    }

    public function updateVendor(Request $request, int $id): JsonResponse
    {
        $vendor = Vendor::find($id);
        if (! $vendor) {
            return $this->error('Vendor not found', null, 404);
        }

        if ($vendor->is_dark_store) {
            return $this->error('Dark stores are platform-operated and have no markup.', ['price_markup_rate' => ['Dark stores have no markup.']], 422);
        }

        $validator = Validator::make($request->all(), [
            'price_markup_rate' => ['present', 'nullable', 'numeric', 'min:0', 'max:'.PlatformMarkupService::MAX_RATE, 'decimal:0,2'],
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $rate = $validator->validated()['price_markup_rate'];
        $old = $vendor->price_markup_rate;
        $vendor->forceFill(['price_markup_rate' => $rate === null ? null : PlatformMarkupService::normaliseRate($rate)])->save();

        $this->audit->log(
            action: 'pricing.markup.vendor_override',
            entityType: Vendor::class,
            entityId: $vendor->id,
            oldValues: ['price_markup_rate' => $old === null ? null : (string) $old],
            newValues: ['price_markup_rate' => $vendor->price_markup_rate === null ? null : (string) $vendor->price_markup_rate],
            description: "Markup override for vendor [{$vendor->business_name}] ".($rate === null ? 'removed' : 'set'),
        );

        $repriced = (string) ($old ?? '') !== (string) ($vendor->price_markup_rate ?? '')
            ? $this->markup->applyToCatalogue('admin_vendor_override', $vendor->id)
            : null;

        return $this->success($this->vendorRow($vendor->fresh()) + ['repriced' => $repriced], 'Vendor markup saved');
    }

    /**
     * Re-price the catalogue from vendor prices with the current markup.
     * `dry_run` (default true) only reports what would change.
     */
    public function apply(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'dry_run' => 'sometimes|boolean',
            'vendor_id' => 'sometimes|nullable|integer|exists:vendors,id',
            'service' => 'sometimes|nullable|in:food,grocery',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', $validator->errors(), 422);
        }

        $data = $validator->validated();
        $dryRun = (bool) ($data['dry_run'] ?? true);
        $vendorId = isset($data['vendor_id']) ? (int) $data['vendor_id'] : null;
        $service = $data['service'] ?? null;

        $summary = $this->markup->repriceCatalogue(! $dryRun, $vendorId, $service, 25);

        if (! $dryRun && $summary['changed'] > 0) {
            $this->audit->log(
                action: 'pricing.markup.applied',
                entityType: Product::class,
                newValues: ['scanned' => $summary['scanned'], 'changed' => $summary['changed']],
                description: 'Customer prices recomputed from vendor prices',
                meta: ['vendor_id' => $vendorId, 'service' => $service, 'via' => 'admin'],
            );
        }

        return $this->success($summary, $dryRun ? 'Dry run: nothing was saved' : 'Customer prices updated');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        $settings = $this->settings();

        return [
            'settings' => $settings,
            'effective' => [
                'food' => $this->markup->resolveRate(null, 'food'),
                'grocery' => $this->markup->resolveRate(null, 'grocery'),
            ],
            'default_rate' => PlatformMarkupService::DEFAULT_RATE,
            'rounding_examples' => PlatformMarkupService::roundingExamples(),
            'vendor_overrides' => Vendor::whereNotNull('price_markup_rate')
                ->orderBy('business_name')
                ->get()
                ->map(fn (Vendor $vendor) => $this->vendorRow($vendor))
                ->values(),
            'catalogue' => [
                'markup_priced' => Product::whereNotNull('markup_rate')->count(),
                'legacy_priced' => Product::whereNull('markup_rate')
                    ->whereHas('vendor', fn ($q) => $q->where(fn ($w) => $w->where('is_dark_store', false)->orWhereNull('is_dark_store')))
                    ->count(),
                'capped_at_mrp' => Product::where('markup_capped_at_mrp', true)->count(),
            ],
        ];
    }

    /**
     * @return array<string, bool|string|null>
     */
    private function settings(): array
    {
        $rows = AppSetting::where('group', PlatformMarkupService::GROUP)
            ->whereIn('key', self::SETTING_KEYS)
            ->pluck('value', 'key');

        return [
            'markup_enabled' => $this->markup->isEnabled(),
            'markup_percent' => $this->rateOrNull($rows['markup_percent'] ?? null) ?? PlatformMarkupService::DEFAULT_RATE,
            'food_markup_percent' => $this->rateOrNull($rows['food_markup_percent'] ?? null),
            'grocery_markup_percent' => $this->rateOrNull($rows['grocery_markup_percent'] ?? null),
            'markup_stack_commission' => $this->markup->stacksCommission(),
            'markup_cap_at_mrp' => $this->markup->capsAtMrp(),
        ];
    }

    private function rateOrNull(mixed $value): ?string
    {
        return PlatformMarkupService::validRateOrNull($value);
    }

    /**
     * @return array<string, mixed>
     */
    private function vendorRow(Vendor $vendor): array
    {
        $service = $vendor->vendor_type === 'grocery' ? 'grocery' : 'food';

        return [
            'vendor_id' => $vendor->id,
            'business_name' => $vendor->business_name,
            'vendor_type' => $vendor->vendor_type,
            'service' => $service,
            'price_markup_rate' => $vendor->price_markup_rate === null ? null : (string) $vendor->price_markup_rate,
            'effective' => $this->markup->resolveRate($vendor, $service),
        ];
    }
}
