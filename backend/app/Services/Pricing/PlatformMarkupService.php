<?php

namespace App\Services\Pricing;

use App\Models\AppSetting;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Vendor;
use App\Services\AuditService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Vendor pricing with an automatic platform markup.
 *
 * Vendors enter their actual price (the "vendor price"), which is stored
 * unchanged. The customer price is derived from it:
 *
 *     customer = vendor x (1 + markup%)  rounded to a whole rupee
 *
 * Rounding (client rule): a fractional part ABOVE ₹0.50 rounds up, ₹0.50 or
 * below rounds down (100.30 -> 100, 100.50 -> 100, 100.51 -> 101). All math
 * is exact integer paise / basis-point arithmetic, never floats.
 *
 * Legal Metrology: a grocery item with an MRP is never sold above it; the
 * customer price is capped at the whole rupee at or below the MRP and the
 * reduced markup is what the platform earns on that line (setting
 * `pricing.markup_cap_at_mrp`, on by default).
 *
 * No decimals reach customers: every customer price this service produces
 * (marked up, legacy, markup switched off, dark store) is a whole rupee.
 *
 * Automatic: the whole catalogue follows the current configuration. A change
 * of rate, switch or vendor override re-prices the affected products at once
 * (applyToCatalogue), and saving a product always prices it with the current
 * configuration.
 *
 * Markup rate resolution (first match wins):
 *   1. the vendor's own `price_markup_rate` override;
 *   2. the per-service setting `pricing.{food|grocery}_markup_percent`;
 *   3. the platform setting `pricing.markup_percent`;
 *   4. the default of 20%.
 *
 * Finance: on markup-priced lines the vendor is paid the vendor price and the
 * markup is the platform's commission revenue (see CommissionService). The
 * configured commission rules are charged on top only when
 * `pricing.markup_stack_commission` is on.
 */
class PlatformMarkupService
{
    public const GROUP = 'pricing';

    public const DEFAULT_RATE = '20.00';

    public const MAX_RATE = 100;

    /**
     * Per-instance memo of resolved rates, keyed "{vendorId}:{service}".
     *
     * @var array<string, string>
     */
    private array $rateMemo = [];

    /**
     * Round a calculated price (in paise) to a whole rupee with the client
     * rule: fraction > 50 paise rounds up, otherwise down.
     */
    public static function roundToRupeePaise(int $paise): int
    {
        if ($paise < 0) {
            return -self::roundToRupeePaise(-$paise);
        }

        $rupees = intdiv($paise, 100);

        return ($paise % 100 > 50 ? $rupees + 1 : $rupees) * 100;
    }

    /**
     * A customer-facing money amount (bill line, fee, discount) as whole
     * rupees under the client rounding rule. The client rule is "do not
     * display decimal values to customers", so every line the customer sees
     * on the cart and the order is priced in whole rupees, and the lines and
     * the grand total add up exactly.
     */
    public static function roundCustomerAmount(mixed $amount): float
    {
        return self::roundToRupeePaise(Money::fromMajor($amount ?? 0)->paise()) / 100;
    }

    /**
     * Customer price in paise for a vendor price in paise at a markup rate.
     *
     * The rounding decision is taken on the EXACT product (paise x basis
     * points), so a value such as 100.505 can never be mis-rounded by an
     * intermediate rounding to paise.
     */
    public static function customerPaise(int $vendorPaise, string $rate): int
    {
        if ($vendorPaise < 0) {
            return -self::customerPaise(-$vendorPaise, $rate);
        }

        $basisPoints = self::basisPoints($rate);

        // vendorPaise x (10000 + bp) is the price in units of 1/10000 paise;
        // one rupee is 100 x 10000 of those units.
        $scaled = $vendorPaise * (10000 + $basisPoints);
        $rupees = intdiv($scaled, 1_000_000);
        $remainder = $scaled % 1_000_000;

        return ($remainder > 500_000 ? $rupees + 1 : $rupees) * 100;
    }

    /**
     * Customer price for a vendor price, with the optional MRP cap.
     *
     * The cap is the whole rupee at or below the MRP, so the customer price
     * never shows paise and never exceeds the MRP. When the MRP and the
     * vendor price both carry paise inside the same rupee (vendor 99.50,
     * MRP 99.75) that whole rupee is below the vendor price; the line then
     * has a small negative markup and the vendor is paid the customer price
     * (see orderMarkupTotals), never more than the customer paid.
     *
     * @return array{vendor_price: string, customer_price: string, markup_amount: string, capped_at_mrp: bool, effective_rate: string}
     */
    public function quote(mixed $vendorPrice, string $rate, mixed $mrp = null): array
    {
        $vendor = Money::fromMajor($vendorPrice ?? 0);
        $customerPaise = self::customerPaise($vendor->paise(), $rate);
        $capped = false;

        if (($mrpPaise = $this->mrpCapPaise($mrp)) !== null && $customerPaise > $mrpPaise) {
            $capped = true;
            $customerPaise = $mrpPaise;
        }

        $markupPaise = $customerPaise - $vendor->paise();

        return [
            'vendor_price' => $vendor->major(),
            'customer_price' => Money::fromPaise($customerPaise)->major(),
            'markup_amount' => Money::fromPaise($markupPaise)->major(),
            'capped_at_mrp' => $capped,
            'effective_rate' => $vendor->paise() > 0
                ? number_format($markupPaise * 100 / $vendor->paise(), 2, '.', '')
                : number_format((float) $rate, 2, '.', ''),
        ];
    }

    public function isEnabled(): bool
    {
        $value = $this->setting('markup_enabled');

        return $value === null ? true : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    public function stacksCommission(): bool
    {
        return filter_var($this->setting('markup_stack_commission') ?? false, FILTER_VALIDATE_BOOL);
    }

    /**
     * Whether a grocery customer price is capped at the item's MRP (Legal
     * Metrology). On unless an admin switches it off.
     */
    public function capsAtMrp(): bool
    {
        $value = $this->setting('markup_cap_at_mrp');

        return $value === null ? true : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /**
     * The whole-rupee customer price for an amount that is not marked up
     * (markup off, a dark store, a legacy option value): the client rounding
     * rule, and for a grocery item never above the whole rupee under its MRP.
     */
    public function wholeRupeePrice(mixed $amount, mixed $mrp = null): string
    {
        $paise = self::roundToRupeePaise(Money::fromMajor($amount ?? 0)->paise());

        if (($mrpPaise = $this->mrpCapPaise($mrp)) !== null && $paise > $mrpPaise) {
            $paise = $mrpPaise;
        }

        return Money::fromPaise($paise)->major();
    }

    /**
     * The cap in paise for an MRP (the whole rupee at or below it), or null
     * when there is no usable MRP or the cap is switched off.
     */
    private function mrpCapPaise(mixed $mrp): ?int
    {
        if ($mrp === null || $mrp === '' || ! is_numeric($mrp) || (float) $mrp <= 0 || ! $this->capsAtMrp()) {
            return null;
        }

        return intdiv(Money::fromMajor($mrp)->paise(), 100) * 100;
    }

    /**
     * Resolve the markup rate (as a 2-dp string) for a vendor and service.
     *
     * @return array{rate: string, source: string}
     */
    public function resolveRate(?Vendor $vendor, string $service): array
    {
        if ($vendor && ($rate = self::validRateOrNull($vendor->price_markup_rate)) !== null) {
            return ['rate' => $rate, 'source' => 'vendor'];
        }

        // A stored value that is not a valid 0..100 rate (e.g. written through
        // the generic settings editor) is skipped, never a 500 on a product
        // save or a checkout.
        $service = $service === 'grocery' ? 'grocery' : 'food';
        if (($rate = self::validRateOrNull($this->setting($service.'_markup_percent'))) !== null) {
            return ['rate' => $rate, 'source' => $service];
        }

        if (($rate = self::validRateOrNull($this->setting('markup_percent'))) !== null) {
            return ['rate' => $rate, 'source' => 'platform'];
        }

        return ['rate' => self::DEFAULT_RATE, 'source' => 'default'];
    }

    /**
     * A normalised 2-dp rate, or null when the value is empty or not a valid
     * markup percentage (0..MAX_RATE).
     */
    public static function validRateOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        try {
            return self::normaliseRate($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function rateFor(?Vendor $vendor, string $service): string
    {
        $key = ($vendor?->id ?? 0).':'.$service;

        return $this->rateMemo[$key] ??= $this->resolveRate($vendor, $service)['rate'];
    }

    /**
     * Product attributes for a vendor-entered price: the vendor price is
     * stored unchanged and the customer price derived from it. With the
     * markup switched off the vendor price is the customer price and the
     * product stays on the legacy commission model (markup_rate NULL).
     *
     * @return array{vendor_price: string, price: string, markup_rate: string|null, markup_capped_at_mrp: bool}
     */
    public function productAttributes(?Vendor $vendor, string $service, mixed $vendorPrice, mixed $mrp = null): array
    {
        $vendorMajor = Money::fromMajor($vendorPrice ?? 0)->major();

        // Dark stores are platform-operated: their admin-set price already
        // is the customer price, so there is nobody to mark up for. It is
        // still shown to customers as a whole rupee.
        if (! $this->isEnabled() || ($vendor && $vendor->is_dark_store)) {
            $price = $this->wholeRupeePrice($vendorMajor, $service === 'grocery' ? $mrp : null);

            // A dark store has no vendor to pay: its vendor price is simply
            // the (whole-rupee) price it sells at.
            return [
                'vendor_price' => ($vendor && $vendor->is_dark_store) ? $price : $vendorMajor,
                'price' => $price,
                'markup_rate' => null,
                'markup_capped_at_mrp' => false,
            ];
        }

        $rate = $this->rateFor($vendor, $service);
        $quote = $this->quote($vendorMajor, $rate, $service === 'grocery' ? $mrp : null);

        return [
            'vendor_price' => $vendorMajor,
            'price' => $quote['customer_price'],
            'markup_rate' => $rate,
            'markup_capped_at_mrp' => $quote['capped_at_mrp'],
        ];
    }

    /**
     * Customer price of an option value on a product: marked up with the
     * product's own markup rate, unchanged on a legacy-priced product.
     */
    public function optionCustomerPrice(Product $product, mixed $vendorAmount): string
    {
        $vendorMajor = Money::fromMajor($vendorAmount ?? 0)->major();

        if ($product->markup_rate === null) {
            return $this->wholeRupeePrice($vendorMajor);
        }

        return $this->quote($vendorMajor, self::normaliseRate($product->markup_rate))['customer_price'];
    }

    /**
     * Re-derive the customer price of every option value of a product from
     * its stored vendor amount with the product's own markup rate.
     */
    public function repriceOptionValues(Product $product): void
    {
        foreach ($product->variationOptions()->with('values')->get() as $group) {
            foreach ($group->values as $value) {
                $vendorAmount = $value->vendor_price_adjustment ?? $value->price_adjustment;
                $value->forceFill([
                    'vendor_price_adjustment' => Money::fromMajor($vendorAmount ?? 0)->major(),
                    'price_adjustment' => $this->optionCustomerPrice($product, $vendorAmount),
                ])->save();
            }
        }
    }

    /**
     * Recompute a product's customer prices (base, variants, option values)
     * from its stored vendor prices with the CURRENT markup configuration.
     * Used by `pricing:apply-markup`; with $persist false nothing is saved.
     *
     * @return array{product_id: int, name: string, vendor_price: string, old_price: string, new_price: string, markup_rate: string|null, capped_at_mrp: bool, changed: bool, variants_changed: int, options_changed: int}
     */
    public function repriceProduct(Product $product, bool $persist): array
    {
        $vendor = $product->vendor_id ? ($product->relationLoaded('vendor') ? $product->vendor : Vendor::find($product->vendor_id)) : null;
        $service = $product->type === 'grocery' ? 'grocery' : 'food';
        // A dark store's admin sets the customer price directly, so that (not
        // a possibly stale vendor_price) is the base it is rounded from.
        $isDarkStore = (bool) $vendor?->is_dark_store;
        $vendorPrice = $isDarkStore ? ($product->price ?? $product->vendor_price) : ($product->vendor_price ?? $product->price);

        $attributes = $this->productAttributes($vendor, $service, $vendorPrice, $product->compare_at_price);
        $oldPrice = Money::fromMajor($product->price ?? 0)->major();
        $changed = $oldPrice !== $attributes['price']
            || self::nullableRate($product->markup_rate) !== $attributes['markup_rate']
            || (bool) $product->markup_capped_at_mrp !== $attributes['markup_capped_at_mrp']
            || $product->vendor_price === null
            || Money::fromMajor($product->vendor_price)->major() !== $attributes['vendor_price'];

        $variantsChanged = 0;
        $optionsChanged = 0;

        $product->forceFill($attributes);

        foreach ($product->variants()->get() as $variant) {
            /** @var ProductVariant $variant */
            $variantVendor = $isDarkStore ? ($variant->price ?? $variant->vendor_price) : ($variant->vendor_price ?? $variant->price);
            $variantPrice = $attributes['markup_rate'] === null
                ? $this->wholeRupeePrice($variantVendor, $service === 'grocery' ? $variant->compare_at_price : null)
                : $this->quote($variantVendor, $attributes['markup_rate'], $service === 'grocery' ? $variant->compare_at_price : null)['customer_price'];

            // A dark store's vendor price simply follows its (whole-rupee) price.
            $variantVendorToStore = $isDarkStore ? $variantPrice : Money::fromMajor($variantVendor ?? 0)->major();

            if (Money::fromMajor($variant->price ?? 0)->major() !== $variantPrice
                || $variant->vendor_price === null
                || Money::fromMajor($variant->vendor_price)->major() !== $variantVendorToStore) {
                $variantsChanged++;
                if ($persist) {
                    $variant->forceFill(['vendor_price' => $variantVendorToStore, 'price' => $variantPrice])->save();
                }
            }
        }

        foreach ($product->variationOptions()->with('values')->get() as $group) {
            foreach ($group->values as $value) {
                $optionVendor = $value->vendor_price_adjustment ?? $value->price_adjustment;
                $optionPrice = $this->optionCustomerPrice($product, $optionVendor);

                if (Money::fromMajor($value->price_adjustment ?? 0)->major() !== $optionPrice || $value->vendor_price_adjustment === null) {
                    $optionsChanged++;
                    if ($persist) {
                        $value->forceFill(['vendor_price_adjustment' => Money::fromMajor($optionVendor ?? 0)->major(), 'price_adjustment' => $optionPrice])->save();
                    }
                }
            }
        }

        if ($persist && $product->isDirty()) {
            $product->save();
        } elseif (! $persist) {
            $product->syncOriginal();
        }

        return [
            'product_id' => $product->id,
            'name' => (string) $product->name,
            'vendor_price' => Money::fromMajor($vendorPrice ?? 0)->major(),
            'old_price' => $oldPrice,
            'new_price' => $attributes['price'],
            'markup_rate' => $attributes['markup_rate'],
            'capped_at_mrp' => $attributes['markup_capped_at_mrp'],
            'changed' => $changed,
            'variants_changed' => $variantsChanged,
            'options_changed' => $optionsChanged,
        ];
    }

    /**
     * Re-price the catalogue (optionally one vendor and/or one service) from
     * the stored vendor prices with the current markup configuration. Dark
     * stores are never marked up; their admin-set prices are only brought to
     * a whole rupee. With $persist false it is a dry run.
     *
     * @return array{scanned: int, changed: int, persisted: bool, sample: list<array<string, mixed>>}
     */
    public function repriceCatalogue(bool $persist, ?int $vendorId = null, ?string $service = null, int $sampleLimit = 50, ?callable $onRow = null): array
    {
        $query = Product::query()
            ->whereNotNull('vendor_id')
            ->whereHas('vendor')
            ->with('vendor')
            ->orderBy('id');

        if ($vendorId !== null) {
            $query->where('vendor_id', $vendorId);
        }

        if ($service !== null) {
            $query->where('type', $service === 'grocery' ? 'grocery' : 'food');
        }

        $scanned = 0;
        $changed = 0;
        $sample = [];

        $query->chunkById(200, function ($products) use ($persist, $sampleLimit, $onRow, &$scanned, &$changed, &$sample) {
            foreach ($products as $product) {
                $scanned++;
                $row = $persist
                    ? DB::transaction(fn () => $this->repriceProduct($product, true))
                    : $this->repriceProduct($product, false);

                $rowChanged = $row['changed'] || $row['variants_changed'] > 0 || $row['options_changed'] > 0;
                if ($rowChanged) {
                    $changed++;
                    if (count($sample) < $sampleLimit) {
                        $sample[] = $row;
                    }
                }

                if ($onRow !== null) {
                    $onRow($row, $rowChanged);
                }
            }
        });

        return ['scanned' => $scanned, 'changed' => $changed, 'persisted' => $persist, 'sample' => $sample];
    }

    /**
     * Re-price the catalogue now and audit it: the automatic step run after
     * a markup setting or vendor override changes, and once on deploy.
     *
     * @return array{scanned: int, changed: int, persisted: bool, sample: list<array<string, mixed>>}
     */
    public function applyToCatalogue(string $via, ?int $vendorId = null, ?string $service = null, int $sampleLimit = 25): array
    {
        $this->rateMemo = [];

        $summary = $this->repriceCatalogue(true, $vendorId, $service, $sampleLimit);

        if ($summary['changed'] > 0) {
            app(AuditService::class)->log(
                action: 'pricing.markup.applied',
                entityType: Product::class,
                newValues: ['scanned' => $summary['scanned'], 'changed' => $summary['changed']],
                description: 'Customer prices recomputed from vendor prices',
                meta: ['vendor_id' => $vendorId, 'service' => $service, 'via' => $via],
            );
        }

        return $summary;
    }

    /**
     * Markup totals of an order's markup-priced lines (vendor_unit_price set
     * and markup_rate recorded). Null when the order has none, so legacy
     * orders keep the commission model untouched.
     *
     * @return array{customer_paise: int, vendor_paise: int, markup_paise: int, lines: int}|null
     */
    public function orderMarkupTotals(Order $order): ?array
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();

        $customer = 0;
        $vendor = 0;
        $lines = 0;

        foreach ($items as $item) {
            if ($item->markup_rate === null || $item->vendor_unit_price === null) {
                continue;
            }

            $quantity = (int) $item->quantity;
            $lineCustomer = Money::fromMajor($item->line_total ?? 0)->paise();
            $lineVendor = Money::fromMajor($item->vendor_unit_price)->paise() * $quantity;

            $customer += $lineCustomer;
            $vendor += min($lineVendor, $lineCustomer);
            $lines++;
        }

        if ($lines === 0) {
            return null;
        }

        return [
            'customer_paise' => $customer,
            'vendor_paise' => $vendor,
            'markup_paise' => $customer - $vendor,
            'lines' => $lines,
        ];
    }

    /**
     * Make the vendor-price fields visible on products (and their loaded
     * variants and option values) for vendor and admin responses. They are
     * hidden by default so no customer endpoint can leak them.
     *
     * @template T of Product|iterable<Product>|null
     *
     * @param  T  $products
     * @return T
     */
    public static function exposeVendorPricing(mixed $products): mixed
    {
        if ($products === null) {
            return null;
        }

        foreach ($products instanceof Product ? [$products] : $products as $product) {
            if (! $product instanceof Product) {
                continue;
            }

            $product->makeVisible(['vendor_price', 'markup_rate', 'markup_capped_at_mrp']);

            if ($product->relationLoaded('variants')) {
                $product->variants->each->makeVisible(['vendor_price']);
            }

            if ($product->relationLoaded('variationOptions')) {
                foreach ($product->variationOptions as $group) {
                    if ($group->relationLoaded('values')) {
                        $group->values->each->makeVisible(['vendor_price_adjustment']);
                    }
                }
            }
        }

        return $products;
    }

    /**
     * Rounding examples for the admin preview calculator.
     *
     * @return list<array{calculated: string, customer_price: string}>
     */
    public static function roundingExamples(): array
    {
        return array_map(fn (string $value) => [
            'calculated' => $value,
            'customer_price' => Money::fromPaise(self::roundToRupeePaise(Money::fromMajor($value)->paise()))->major(),
        ], ['100.30', '100.50', '100.51', '100.75', '101.20']);
    }

    /**
     * Normalise a rate to a 2-dp string within 0..MAX_RATE.
     */
    public static function normaliseRate(mixed $rate): string
    {
        if (! is_numeric($rate)) {
            throw new InvalidArgumentException('Invalid markup rate.');
        }

        $basisPoints = self::basisPoints((string) $rate);

        return intdiv($basisPoints, 100).'.'.str_pad((string) ($basisPoints % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function nullableRate(mixed $rate): ?string
    {
        return $rate === null || $rate === '' ? null : self::normaliseRate($rate);
    }

    /**
     * Parse a percentage ("20", "12.5", "7.25") to integer basis points.
     */
    private static function basisPoints(string $rate): int
    {
        $rate = trim($rate);

        if (! preg_match('/^(\d{1,3})(?:\.(\d{1,6}))?$/', $rate, $matches)) {
            throw new InvalidArgumentException('Invalid markup rate: '.$rate);
        }

        $fraction = str_pad(substr($matches[2] ?? '', 0, 2), 2, '0');
        $basisPoints = ((int) $matches[1]) * 100 + (int) $fraction;

        if ($basisPoints > self::MAX_RATE * 100) {
            throw new InvalidArgumentException('Markup rate cannot exceed '.self::MAX_RATE.'%.');
        }

        return $basisPoints;
    }

    private function setting(string $key): ?string
    {
        $value = AppSetting::where('group', self::GROUP)->where('key', $key)->value('value');

        return $value === null ? null : (string) $value;
    }
}
