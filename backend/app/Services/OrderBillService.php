<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Support\VendorContactPrivacy;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Printable vendor bills for one order: an A4 bill and a 58mm / 80mm thermal
 * receipt with a kitchen order ticket (KOT) on top.
 *
 * Every figure comes from what was persisted on the order at checkout (the
 * customer's prices, fees, discounts and total); nothing is recomputed. The
 * customer's phone number is masked with the same rule used for outlet
 * numbers (VendorContactPrivacy::mask), because a printed bill travels with
 * the parcel.
 */
class OrderBillService
{
    public const LAYOUT_A4 = 'a4';

    public const LAYOUT_THERMAL = 'thermal';

    /** @var list<string> */
    public const LAYOUTS = [self::LAYOUT_A4, self::LAYOUT_THERMAL];

    /** @var list<int> */
    public const THERMAL_WIDTHS = [58, 80];

    public const FORMAT_HTML = 'html';

    public const FORMAT_PDF = 'pdf';

    /** @var list<string> */
    public const FORMATS = [self::FORMAT_HTML, self::FORMAT_PDF];

    public const SIGNED_ROUTE = 'vendor.order-bill.signed';

    /** Relations the bill reads. */
    public const RELATIONS = [
        'user:id,name,phone,country_code',
        'vendor',
        'restaurant:id,vendor_id,name,address',
        'store:id,vendor_id,name,address',
        'items' => ['productVariant:id,name'],
    ];

    /**
     * @param  array{layout: string, paper: int, kot: bool}  $options
     * @return array<string, mixed>
     */
    public function build(Order $order, array $options): array
    {
        $order->loadMissing(self::RELATIONS);

        $outlet = $order->restaurant ?? $order->store;
        $vendor = $order->vendor;
        $timezone = (string) config('orders.bills.display_timezone', 'Asia/Kolkata');

        $items = $order->items->map(fn (OrderItem $item): array => [
            'name' => (string) $item->product_name,
            'variant' => $item->variant_name,
            'quantity' => (int) $item->quantity,
            'unit_price' => (float) $item->unit_price,
            'line_total' => $item->line_total !== null
                ? (float) $item->line_total
                : round((float) $item->unit_price * (int) $item->quantity, 2),
            'customizations' => collect($item->customizations)
                ->map(fn (array $c): string => ($c['group_name'] ? $c['group_name'].': ' : '').$c['option_name']
                    .((float) $c['price'] > 0 ? ' (+'.$this->plainMoney((float) $c['price']).')' : ''))
                ->values()
                ->all(),
            'instructions' => filled($item->special_instructions) ? trim((string) $item->special_instructions) : null,
        ])->values()->all();

        $discount = (float) $order->discount_amount;
        $total = (float) $order->total_amount;

        return [
            'layout' => $options['layout'],
            'paper' => $options['paper'],
            'kot' => $options['kot'] && $options['layout'] === self::LAYOUT_THERMAL,
            'brand' => 'Vooket',
            'outlet' => [
                'name' => $outlet?->name ?: ($vendor?->business_name ?: 'Store'),
                'address' => $outlet?->address ?: $vendor?->address,
                'gstin' => filled($vendor?->gst_number) ? strtoupper(trim((string) $vendor->gst_number)) : null,
                'fssai' => $order->order_type === 'food' && filled($vendor?->fssai_number) ? trim((string) $vendor->fssai_number) : null,
            ],
            'order' => [
                'id' => $order->id,
                'number' => (string) $order->order_number,
                'type' => $order->order_type === 'grocery' ? 'Grocery' : 'Food',
                'placed_at' => $order->created_at?->copy()->setTimezone($timezone)->format('d M Y, h:i A'),
                'scheduled_for' => $order->scheduled_at?->copy()->setTimezone($timezone)->format('d M Y, h:i A'),
                'customer_note' => filled($order->customer_note) ? trim((string) $order->customer_note) : null,
            ],
            'customer' => [
                'name' => $order->user?->name ?: ($order->delivery_address_snapshot['name'] ?? 'Customer'),
                'phone' => VendorContactPrivacy::mask($order->user?->phone, $order->user?->country_code),
            ],
            'items' => $items,
            'item_count' => array_sum(array_column($items, 'quantity')),
            'charges' => $this->charges($order, $discount),
            'taxes_included' => (float) $order->tax_amount,
            'grand_total' => $total,
            'payment' => $this->payment($order, $total),
        ];
    }

    /**
     * Render the bill as an HTML page (for printing from the browser) or as
     * a PDF download.
     *
     * @param  array{layout: string, paper: int, kot: bool, format: string, autoprint: bool}  $options
     */
    public function response(Order $order, array $options): Response
    {
        $bill = $this->build($order, $options);
        $headers = [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];

        if ($options['format'] === self::FORMAT_PDF) {
            $pdf = Pdf::loadView('bills.order', $bill + ['currency' => 'Rs. ', 'pdf' => true, 'autoprint' => false])
                ->setPaper($this->pdfPaper($bill));

            return response($pdf->output(), 200, $headers + [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$this->fileName($bill).'.pdf"',
            ]);
        }

        return response()->view('bills.order', $bill + [
            'currency' => '₹',
            'pdf' => false,
            'autoprint' => $options['autoprint'],
        ], 200, $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * A short-lived link the vendor app opens in the system browser, where
     * no bearer token can be attached. The signature covers the order, the
     * vendor it belongs to and every print option.
     *
     * @param  array{layout: string, paper: int, kot: bool, format: string, autoprint: bool}  $options
     * @return array{url: string, expires_at: string}
     */
    public function signedLink(Order $order, array $options): array
    {
        $expiresAt = now()->addMinutes(max(1, (int) config('orders.bills.signed_link_minutes', 10)));

        $url = URL::temporarySignedRoute(self::SIGNED_ROUTE, $expiresAt, [
            'id' => $order->id,
            'vendor' => $order->vendor_id,
            'layout' => $options['layout'],
            'paper' => $options['paper'],
            'kot' => $options['kot'] ? 1 : 0,
            'format' => $options['format'],
            'autoprint' => $options['autoprint'] ? 1 : 0,
        ]);

        return ['url' => $url, 'expires_at' => $expiresAt->toIso8601String()];
    }

    /**
     * Bill lines between the item total and the grand total, in print order.
     * Zero lines are left out so a thermal slip stays short.
     *
     * @return list<array{label: string, amount: float}>
     */
    private function charges(Order $order, float $discount): array
    {
        $deliveryGstPercent = (float) $order->delivery_gst_percent;

        $lines = [
            ['label' => 'Item total', 'amount' => (float) $order->subtotal, 'always' => true],
            ['label' => 'Packaging charges', 'amount' => (float) $order->packaging_fee],
            ['label' => 'Delivery fee', 'amount' => (float) $order->delivery_fee],
            ['label' => 'Extra distance charge', 'amount' => (float) $order->extra_distance_fee],
            ['label' => 'Weather surcharge', 'amount' => (float) $order->weather_surcharge],
            [
                // When the admin option was on at checkout the weather
                // surcharge is part of the GST base, and the label says so.
                'label' => ($order->deliveryGstCoversWeatherSurcharge() ? 'GST on delivery & weather surcharge' : 'GST on delivery')
                    .($deliveryGstPercent > 0 ? ' ('.rtrim(rtrim(number_format($deliveryGstPercent, 2), '0'), '.').'%)' : ''),
                'amount' => (float) $order->delivery_gst_amount,
            ],
            ['label' => 'Handling fee', 'amount' => (float) $order->handling_fee],
            ['label' => 'Platform fee', 'amount' => (float) $order->platform_fee],
            ['label' => 'Delivery tip', 'amount' => (float) $order->tip_amount],
            // Vooket Gold is its own platform-funded line, kept out of
            // discount_amount (which holds only the coupon).
            ['label' => 'Gold discount', 'amount' => -abs((float) $order->gold_discount)],
            // The customer rank's member discount, also platform-funded.
            [
                'label' => CustomerRankBenefitService::label($order->meta['rank_benefit']['rank_name'] ?? null),
                'amount' => -abs((float) $order->rank_discount),
            ],
            [
                'label' => 'Discount'.(filled($order->coupon_code) ? ' ('.$order->coupon_code.')' : ''),
                'amount' => -abs($discount),
            ],
            ['label' => 'Round off', 'amount' => (float) $order->round_off],
        ];

        return array_values(array_map(
            fn (array $line): array => ['label' => $line['label'], 'amount' => round($line['amount'], 2)],
            array_filter($lines, fn (array $line): bool => ($line['always'] ?? false) || abs($line['amount']) >= 0.005),
        ));
    }

    /**
     * @return array{mode: string, status: string, paid: bool, due: float}
     */
    private function payment(Order $order, float $total): array
    {
        $method = strtolower((string) $order->payment_method);
        $status = strtolower((string) $order->payment_status);
        $paid = in_array($status, ['paid', 'refunded', 'partially_refunded'], true);

        $mode = match ($method) {
            'cash_on_delivery', 'cod', 'cash' => 'COD',
            'wallet' => 'Wallet',
            '' => 'Not set',
            default => 'Online',
        };

        $due = $paid ? 0.0 : max(0.0, round($total - (float) $order->wallet_used, 2));

        $label = match (true) {
            $paid => 'Paid',
            $mode === 'COD' => 'Cash to collect',
            default => 'Payment pending',
        };

        return ['mode' => $mode, 'status' => $label, 'paid' => $paid, 'due' => $due];
    }

    /**
     * Paper for dompdf, in points. A thermal roll has no fixed length, so the
     * page is sized from the number of printed lines.
     *
     * @param  array<string, mixed>  $bill
     * @return string|array{0: float, 1: float, 2: float, 3: float}
     */
    private function pdfPaper(array $bill): string|array
    {
        if ($bill['layout'] !== self::LAYOUT_THERMAL) {
            return 'a4';
        }

        $width = (int) $bill['paper'] * 72 / 25.4;
        $lines = 30 + count($bill['charges']);
        foreach ($bill['items'] as $item) {
            $lines += 2 + count($item['customizations']) + ($item['instructions'] ? 1 : 0);
        }
        if ($bill['kot']) {
            $lines += 12 + count($bill['items']) * 2;
        }

        return [0.0, 0.0, round($width, 2), (float) max(400, $lines * 14)];
    }

    /**
     * @param  array<string, mixed>  $bill
     */
    private function fileName(array $bill): string
    {
        $number = preg_replace('/[^A-Za-z0-9_-]+/', '', (string) $bill['order']['number']) ?: (string) $bill['order']['id'];

        return 'bill-'.$number;
    }

    private function plainMoney(float $amount): string
    {
        return number_format($amount, 2);
    }
}
