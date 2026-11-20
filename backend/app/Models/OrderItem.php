<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'product_id',
        'product_variant_id',
        'product_name',
        'product_image',
        'sku',
        'unit_price',
        'vendor_unit_price',
        'customer_unit_price',
        'markup_amount',
        'markup_rate',
        'price_snapshot',
        'quantity',
        'adjusted_quantity',
        'refunded_amount',
        'line_total',
        'selected_options',
        'selected_addons',
        'special_instructions',
        'status',
        'meta',
    ];

    /**
     * Display-ready fields every order screen (vendor, admin, delivery,
     * customer) reads, so no client has to understand the stored JSON shapes.
     *
     * @var list<string>
     */
    protected $appends = [
        'customizations',
        'variant_name',
    ];

    /**
     * The vendor's own price and the platform markup on the line are not
     * shown to customers; vendor and admin endpoints opt in.
     *
     * @var list<string>
     */
    protected $hidden = [
        'vendor_unit_price',
        'markup_amount',
        'markup_rate',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'vendor_unit_price' => 'decimal:2',
            'customer_unit_price' => 'decimal:2',
            'markup_amount' => 'decimal:2',
            'markup_rate' => 'decimal:2',
            'price_snapshot' => 'decimal:2',
            'line_total' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'selected_options' => 'array',
            'selected_addons' => 'array',
            'meta' => 'array',
        ];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function productVariant()
    {
        return $this->belongsTo(ProductVariant::class);
    }

    /**
     * The customer's chosen options and add-ons as a flat list of
     * {group_name, option_name, price, kind}.
     *
     * Orders placed through checkout store the enriched snapshot
     * ({group_name, option_name, price}); older or imported rows may hold
     * {name, price}, {group, option|value}, {label} or plain strings, and
     * legacy free-form `selected_addons`. All of them are normalised here.
     * Rows that carry only ids (no readable name) are skipped rather than
     * shown as numbers.
     */
    protected function customizations(): Attribute
    {
        return Attribute::get(function (): array {
            $lines = [];

            foreach ([['selected_options', 'option'], ['selected_addons', 'addon']] as [$column, $kind]) {
                $entries = $this->decodeJsonColumn($column);

                foreach ($entries as $entry) {
                    $line = self::customizationLine($entry, $kind);
                    if ($line !== null) {
                        $lines[] = $line;
                    }
                }
            }

            return $lines;
        });
    }

    /**
     * The chosen variant's name: the snapshot taken at checkout, falling back
     * to the variant row when the caller eager-loaded it.
     */
    protected function variantName(): Attribute
    {
        return Attribute::get(function (): ?string {
            $meta = $this->decodeJsonColumn('meta');
            $snapshot = $meta['variant_name'] ?? null;

            if (is_string($snapshot) && trim($snapshot) !== '') {
                return trim($snapshot);
            }

            if ($this->relationLoaded('productVariant')) {
                $name = $this->getRelation('productVariant')?->name;

                return is_string($name) && trim($name) !== '' ? trim($name) : null;
            }

            return null;
        });
    }

    /**
     * Read a JSON column without assuming it was selected or well-formed.
     *
     * @return array<int|string, mixed>
     */
    private function decodeJsonColumn(string $column): array
    {
        if (! array_key_exists($column, $this->attributes)) {
            return [];
        }

        $value = $this->getAttribute($column);

        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? $value : [];
    }

    /**
     * @return array{group_name: ?string, option_name: string, price: float, kind: string}|null
     */
    private static function customizationLine(mixed $entry, string $kind): ?array
    {
        if (is_string($entry) || is_numeric($entry)) {
            $name = trim((string) $entry);

            return $name === '' || is_numeric($entry)
                ? null
                : ['group_name' => null, 'option_name' => $name, 'price' => 0.0, 'kind' => $kind];
        }

        if (! is_array($entry)) {
            return null;
        }

        $optionName = self::firstString($entry, ['option_name', 'name', 'value_name', 'label', 'title', 'option', 'value']);
        if ($optionName === null) {
            return null;
        }

        $groupName = self::firstString($entry, ['group_name', 'group', 'group_label', 'option_group']);

        // Key/value pairs ({name: "Size", value: "Large"}): `name` is the
        // group, `value`/`option` the choice — never show only "Size".
        if ($groupName === null && self::firstString($entry, ['option_name', 'value_name']) === null) {
            $choice = self::firstString($entry, ['value', 'option']);
            $label = self::firstString($entry, ['name', 'label', 'title']);
            if ($choice !== null && $label !== null && $choice !== $label) {
                $groupName = $label;
                $optionName = $choice;
            }
        }

        $price = 0.0;
        foreach (['price', 'price_adjustment', 'additional_price', 'extra_price', 'amount'] as $priceKey) {
            if (isset($entry[$priceKey]) && is_numeric($entry[$priceKey])) {
                $price = round((float) $entry[$priceKey], 2);
                break;
            }
        }

        return [
            'group_name' => $groupName,
            'option_name' => $optionName,
            'price' => $price,
            'kind' => $kind,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $entry
     * @param  list<string>  $keys
     */
    private static function firstString(array $entry, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $entry[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
