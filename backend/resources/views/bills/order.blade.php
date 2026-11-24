@php
    $thermal = $layout === 'thermal';
    $money = fn (float $amount): string => ($amount < 0 ? '-' : '').$currency.number_format(abs($amount), 2);
    // Printable width of the roll: 58mm paper prints about 48mm, 80mm about 72mm.
    $rollWidth = (int) $paper === 58 ? '48mm' : '72mm';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Bill {{ $order['number'] }} - {{ $outlet['name'] }}</title>
    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { color: #111; background: #fff; }
        .muted { color: #555; }
        .right { text-align: right; }
        .center { text-align: center; }
        .bold { font-weight: bold; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; }
        .toolbar { display: flex; gap: 8px; justify-content: center; padding: 12px; background: #f4f4f5; border-bottom: 1px solid #e4e4e7; font-family: Arial, Helvetica, sans-serif; }
        .toolbar button { font-size: 15px; font-weight: bold; padding: 10px 18px; border-radius: 8px; border: 0; background: #D72022; color: #fff; cursor: pointer; }
        @media print { .toolbar { display: none !important; } }
@if ($thermal)
        @page { margin: 2mm; }
        body { font-family: 'Courier New', Courier, monospace; font-size: {{ (int) $paper === 58 ? '11px' : '12.5px' }}; line-height: 1.35; }
        .roll { width: {{ $rollWidth }}; margin: 0 auto; padding: 2mm 0; overflow-wrap: anywhere; }
        .brand { font-size: 1.5em; font-weight: bold; letter-spacing: 1px; text-align: center; }
        .outlet { font-size: 1.15em; font-weight: bold; text-align: center; }
        .rule { border-top: 1px dashed #000; margin: 5px 0; }
        .cut { border-top: 2px dashed #000; margin: 10px 0 4px; text-align: center; font-size: 0.85em; }
        .kot-title { font-size: 1.35em; font-weight: bold; text-align: center; letter-spacing: 1px; }
        .kot-order { font-size: 1.6em; font-weight: bold; text-align: center; }
        .kot-qty { font-size: 1.35em; font-weight: bold; width: 3.2em; white-space: nowrap; }
        .kot-name { font-size: 1.2em; font-weight: bold; }
        .sub { font-size: 0.92em; padding-left: 1em; }
        .note { border: 1px solid #000; padding: 3px 5px; margin-top: 4px; font-weight: bold; }
        .total td { font-size: 1.25em; font-weight: bold; padding-top: 3px; }
        .page-break { page-break-after: always; break-after: page; }
        td.qty { width: 2.6em; white-space: nowrap; }
        td.amt { width: 6.5em; text-align: right; white-space: nowrap; }
@else
        @page { size: A4; margin: 14mm; }
        body { font-family: {{ $pdf ? "'DejaVu Sans', sans-serif" : "Arial, Helvetica, sans-serif" }}; font-size: 12.5px; line-height: 1.45; }
        .sheet { max-width: 182mm; margin: 0 auto; padding: 16px 0; }
        .head { border-bottom: 3px solid #D72022; padding-bottom: 10px; margin-bottom: 14px; }
        .brand { font-size: 26px; font-weight: bold; color: #D72022; letter-spacing: 0.5px; }
        .doc-title { font-size: 18px; font-weight: bold; }
        .outlet { font-size: 17px; font-weight: bold; }
        .meta td { padding: 2px 0; }
        .items { margin-top: 16px; }
        .items th { text-align: left; font-size: 11.5px; text-transform: uppercase; color: #555; border-bottom: 1px solid #222; padding: 6px 4px; }
        .items td { border-bottom: 1px solid #e5e5e5; padding: 7px 4px; }
        .items .sub { color: #555; font-size: 11.5px; }
        .summary { width: 50%; margin-left: 50%; margin-top: 12px; }
        .summary td { padding: 4px 4px; }
        .total td { border-top: 2px solid #222; font-size: 16px; font-weight: bold; padding-top: 8px; }
        .badge { display: inline-block; padding: 3px 10px; border: 1.5px solid #111; border-radius: 4px; font-weight: bold; }
        .note { margin-top: 12px; padding: 8px 10px; border: 1px solid #ddd; background: #fafafa; }
        .foot { margin-top: 26px; text-align: center; color: #666; font-size: 11px; }
@endif
    </style>
</head>
<body>
@unless ($pdf)
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print</button>
    </div>
@endunless

@if ($thermal)
    <div class="roll">
    @if ($kot)
        {{-- Kitchen order ticket: quantities and items only, large and easy to read. --}}
        <div class="kot-title">KITCHEN ORDER TICKET</div>
        <div class="center">{{ $outlet['name'] }}</div>
        <div class="rule"></div>
        <div class="kot-order">#{{ $order['number'] }}</div>
        <div class="center">{{ $order['placed_at'] }}</div>
        @if ($order['scheduled_for'])
            <div class="center bold">Scheduled for {{ $order['scheduled_for'] }}</div>
        @endif
        <div class="rule"></div>
        <table>
            @foreach ($items as $item)
                <tr>
                    <td class="kot-qty">{{ $item['quantity'] }} x</td>
                    <td class="kot-name">{{ $item['name'] }}@if ($item['variant']) ({{ $item['variant'] }})@endif</td>
                </tr>
                @foreach ($item['customizations'] as $line)
                    <tr><td></td><td class="sub">+ {{ $line }}</td></tr>
                @endforeach
                @if ($item['instructions'])
                    <tr><td></td><td class="sub bold">Note: {{ $item['instructions'] }}</td></tr>
                @endif
            @endforeach
        </table>
        <div class="rule"></div>
        <div class="bold">Total items: {{ $item_count }}</div>
        @if ($order['customer_note'])
            <div class="note">Customer note: {{ $order['customer_note'] }}</div>
        @endif
        <div class="cut">- - - cut here - - -</div>
        <div class="page-break"></div>
    @endif

        <div class="brand">VOOKET</div>
        <div class="rule"></div>
        <div class="outlet">{{ $outlet['name'] }}</div>
        @if ($outlet['address'])
            <div class="center">{{ $outlet['address'] }}</div>
        @endif
        @if ($outlet['gstin'])
            <div class="center">GSTIN: {{ $outlet['gstin'] }}</div>
        @endif
        @if ($outlet['fssai'])
            <div class="center">FSSAI: {{ $outlet['fssai'] }}</div>
        @endif
        <div class="rule"></div>
        <table>
            <tr><td>Order</td><td class="right bold">#{{ $order['number'] }}</td></tr>
            <tr><td>Order ID</td><td class="right">{{ $order['id'] }}</td></tr>
            <tr><td>Date</td><td class="right">{{ $order['placed_at'] }}</td></tr>
            @if ($order['scheduled_for'])
                <tr><td>Scheduled</td><td class="right">{{ $order['scheduled_for'] }}</td></tr>
            @endif
            <tr><td>Customer</td><td class="right">{{ $customer['name'] }}</td></tr>
            @if ($customer['phone'])
                <tr><td>Phone</td><td class="right">{{ $customer['phone'] }}</td></tr>
            @endif
        </table>
        <div class="rule"></div>
        <table>
            @foreach ($items as $item)
                <tr>
                    <td class="qty">{{ $item['quantity'] }}x</td>
                    <td class="bold">{{ $item['name'] }}@if ($item['variant']) ({{ $item['variant'] }})@endif</td>
                    <td class="amt">{{ $money($item['line_total']) }}</td>
                </tr>
                @foreach ($item['customizations'] as $line)
                    <tr><td></td><td class="sub" colspan="2">+ {{ $line }}</td></tr>
                @endforeach
                @if ($item['instructions'])
                    <tr><td></td><td class="sub" colspan="2">Note: {{ $item['instructions'] }}</td></tr>
                @endif
            @endforeach
        </table>
        <div class="rule"></div>
        <table>
            @foreach ($charges as $charge)
                <tr><td>{{ $charge['label'] }}</td><td class="amt">{{ $money($charge['amount']) }}</td></tr>
            @endforeach
            <tr class="total"><td>GRAND TOTAL</td><td class="amt">{{ $money($grand_total) }}</td></tr>
        </table>
        @if ($taxes_included > 0)
            <div class="muted">Taxes included in item prices: {{ $money($taxes_included) }}</div>
        @endif
        <div class="rule"></div>
        <table>
            <tr><td>Payment</td><td class="right bold">{{ $payment['mode'] }}</td></tr>
            <tr><td>Status</td><td class="right bold">{{ strtoupper($payment['status']) }}</td></tr>
            @if (! $payment['paid'] && $payment['due'] > 0)
                <tr><td class="bold">Amount due</td><td class="right bold">{{ $money($payment['due']) }}</td></tr>
            @endif
        </table>
        @if ($order['customer_note'] && ! $kot)
            <div class="note">Customer note: {{ $order['customer_note'] }}</div>
        @endif
        <div class="rule"></div>
        <div class="center">Thank you for ordering on Vooket</div>
    </div>
@else
    <div class="sheet">
        <table class="head">
            <tr>
                <td>
                    <div class="brand">Vooket</div>
                    <div class="muted">{{ $order['type'] }} order bill</div>
                </td>
                <td class="right">
                    <div class="doc-title">BILL</div>
                    <div>Order #{{ $order['number'] }}</div>
                    <div class="muted">Order ID {{ $order['id'] }}</div>
                </td>
            </tr>
        </table>

        <table class="meta">
            <tr>
                <td style="width: 55%;">
                    <div class="outlet">{{ $outlet['name'] }}</div>
                    @if ($outlet['address'])
                        <div>{{ $outlet['address'] }}</div>
                    @endif
                    @if ($outlet['gstin'])
                        <div>GSTIN: <span class="bold">{{ $outlet['gstin'] }}</span></div>
                    @endif
                    @if ($outlet['fssai'])
                        <div>FSSAI Lic. No.: {{ $outlet['fssai'] }}</div>
                    @endif
                </td>
                <td class="right">
                    <div><span class="muted">Date:</span> {{ $order['placed_at'] }}</div>
                    @if ($order['scheduled_for'])
                        <div><span class="muted">Scheduled for:</span> {{ $order['scheduled_for'] }}</div>
                    @endif
                    <div><span class="muted">Customer:</span> {{ $customer['name'] }}</div>
                    @if ($customer['phone'])
                        <div><span class="muted">Phone:</span> {{ $customer['phone'] }}</div>
                    @endif
                </td>
            </tr>
        </table>

        <table class="items">
            <thead>
                <tr>
                    <th style="width: 6%;">#</th>
                    <th>Item</th>
                    <th class="right" style="width: 10%;">Qty</th>
                    <th class="right" style="width: 16%;">Price</th>
                    <th class="right" style="width: 18%;">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($items as $index => $item)
                    <tr>
                        <td>{{ $index + 1 }}</td>
                        <td>
                            <div class="bold">{{ $item['name'] }}@if ($item['variant']) ({{ $item['variant'] }})@endif</div>
                            @foreach ($item['customizations'] as $line)
                                <div class="sub">+ {{ $line }}</div>
                            @endforeach
                            @if ($item['instructions'])
                                <div class="sub">Note: {{ $item['instructions'] }}</div>
                            @endif
                        </td>
                        <td class="right">{{ $item['quantity'] }}</td>
                        <td class="right">{{ $money($item['unit_price']) }}</td>
                        <td class="right">{{ $money($item['line_total']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <table class="summary">
            @foreach ($charges as $charge)
                <tr><td>{{ $charge['label'] }}</td><td class="right">{{ $money($charge['amount']) }}</td></tr>
            @endforeach
            <tr class="total"><td>Grand total</td><td class="right">{{ $money($grand_total) }}</td></tr>
            @if ($taxes_included > 0)
                <tr><td class="muted" colspan="2">Taxes included in item prices: {{ $money($taxes_included) }}</td></tr>
            @endif
        </table>

        <p>
            Payment mode: <span class="badge">{{ $payment['mode'] }}</span>
            &nbsp; Status: <span class="badge">{{ $payment['status'] }}</span>
            @if (! $payment['paid'] && $payment['due'] > 0)
                &nbsp; Amount due: <span class="bold">{{ $money($payment['due']) }}</span>
            @endif
        </p>

        @if ($order['customer_note'])
            <div class="note"><span class="bold">Customer note:</span> {{ $order['customer_note'] }}</div>
        @endif

        <div class="foot">Thank you for ordering on Vooket. This bill was generated by the Vooket store panel.</div>
    </div>
@endif

@if ($autoprint)
    <script>
        window.addEventListener('load', function () { setTimeout(function () { window.print(); }, 300); });
    </script>
@endif
</body>
</html>
