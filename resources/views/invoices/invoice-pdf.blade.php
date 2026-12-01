@php
    // Layout follows the client's paper invoice (IC-0019A, UAT 1 Dec 2026).
    $longDate = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('jS F, Y') : '';
    $shortDate = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : '';
    $isDays = $invoice->invoice_type === 'standing_time';

    // Header "Dated" next to Loading Con No: the loading date when every line shares it.
    $loadingDates = $invoice->lines->pluck('loading_date')->filter()->map(fn ($d) => \Illuminate\Support\Carbon::parse($d)->toDateString())->unique();
    $headerLoadingDate = $loadingDates->count() === 1 ? $longDate($loadingDates->first()) : ($loadingDates->count() > 1 ? 'See lines' : '');

    $consigneeName = $invoice->consignee_name ?: $invoice->client?->company_name ?: $invoice->booking->client->company_name;
    $remarks = $invoice->remarks;
    if (blank($remarks)) {
        $routes = $invoice->lines
            ->map(fn ($l) => [$l->bookingTruck?->loading_point ?? $invoice->booking->loading_point, $l->bookingTruck?->offloading_point ?? $invoice->booking->offloading_point])
            ->unique(fn ($r) => implode('|', $r));
        $route = $routes->count() === 1 ? $routes->first() : null;
        $remarks = $routes->count() > 1
            ? 'Being the freight charges for multiple routes.'
            : 'Being the freight charges cost from ' . ($route[0] ?? $invoice->booking->loading_point ?? '—') . ' to ' . ($invoice->destination ?: ($route[1] ?? $invoice->booking->offloading_point ?? '—'));
    }
    $money = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $qty = fn ($v) => number_format((float) $v, 2);
    $minRows = 8;
@endphp
<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 26px 30px; }
        body { font-family: 'Helvetica', sans-serif; color: #111; font-size: 12.5px; }
        .title { text-align: center; font-size: 15px; font-weight: bold; letter-spacing: 2px; margin-bottom: 4px; }
        table.grid { width: 100%; border-collapse: collapse; }
        table.grid td { border: 1px solid #555; padding: 4px 6px; vertical-align: top; }
        .lbl { color: #333; display: block; }
        .val { font-weight: bold; }
        .company { font-size: 13px; line-height: 1.45; }
        .company .name { font-weight: bold; font-size: 14px; }
        .logo { height: 34px; float: right; margin-top: 2px; }
        .consignee { font-size: 13px; line-height: 1.45; }
        .consignee .name { font-weight: bold; font-size: 14px; }
        table.lines { width: 100%; border-collapse: collapse; }
        table.lines th { border: 1px solid #555; padding: 5px 6px; text-align: left; font-size: 12.5px; }
        table.lines td { border-left: 1px solid #555; border-right: 1px solid #555; padding: 5px 6px; font-size: 13px; vertical-align: top; }
        table.lines tr.filler td { height: 22px; }
        table.lines tr.total td { border: 1px solid #555; font-weight: bold; font-size: 13.5px; }
        .num { text-align: right; }
        table.footer { width: 100%; border-collapse: collapse; }
        table.footer td { border: 1px solid #555; padding: 6px; vertical-align: top; font-size: 12.5px; }
        .bank { line-height: 1.5; }
        .eoe { text-align: right; font-style: italic; }
    </style>
</head>

<body>
    <div class="title">INVOICE</div>

    <table class="grid">
        <tr>
            <td rowspan="4" class="company" style="width:40%;">
                <span class="name">MAKURUMA LOGISTICS LIMITED</span><br>
                <img src="{{ $logoBase64 }}" class="logo" alt="Makuruma Logistics">
                P.O.BOX 31902,<br>
                DAR ES SALAAM,<br>
                TANZANIA.<br>
                Tel: +255 754 383022<br>
                TIN: 167 144 672<br>
                VRN: 4-0314467Z<br>
                E-mail: info@makurumalogisticsltd.co.tz
            </td>
            <td style="width:28%;"><span class="lbl">Invoice No:</span><span class="val">{{ $invoice->invoice_number }}</span></td>
            <td style="width:32%;"><span class="lbl">Dated</span><span class="val">{{ $longDate($invoice->invoice_date) }}</span></td>
        </tr>
        <tr>
            <td><span class="lbl">Delivery Note.</span>{{ $invoice->delivery_note_no }}</td>
            <td><span class="lbl">Mode/Terms of payments</span><span class="val">{{ $invoice->mode_of_payment }}</span></td>
        </tr>
        <tr>
            <td><span class="lbl">Supplier's Ref:</span>{{ $invoice->supplier_ref }}</td>
            <td><span class="lbl">Other Reference(s)</span><span class="val">{{ $invoice->other_ref }}</span></td>
        </tr>
        <tr>
            <td><span class="lbl">Loading Con No:</span>{{ $invoice->loading_con_no }}</td>
            <td><span class="lbl">Dated</span><span class="val">{{ $headerLoadingDate }}</span></td>
        </tr>
        <tr>
            <td rowspan="{{ ($invoice->deal_no || $invoice->bivac_no || $invoice->purchase_order_no) ? 4 : 3 }}" class="consignee">
                <span class="lbl">Consignee.</span>
                <span class="name">{{ $consigneeName }}</span><br>
                {!! nl2br(e($invoice->consignee_address)) !!}
                @if ($invoice->consignee_tin)<br><strong>TIN: {{ $invoice->consignee_tin }}</strong>@endif
                @if ($invoice->consignee_vrn)<br><strong>VRN: {{ $invoice->consignee_vrn }}</strong>@endif
            </td>
            <td style="height:70px;"><span class="lbl">Settlement No:</span>{{ $invoice->settlement_no }}</td>
            <td><span class="lbl">Delivery Note Date.</span>{{ $longDate($invoice->delivery_note_date) }}</td>
        </tr>
        @if ($invoice->deal_no || $invoice->bivac_no || $invoice->purchase_order_no)
            <tr>
                <td><span class="lbl">Deal No{{ $invoice->purchase_order_no ? ' / PO No' : '' }}:</span>{{ collect([$invoice->deal_no, $invoice->purchase_order_no])->filter()->implode(' / ') }}</td>
                <td><span class="lbl">Bivac No:</span>{{ $invoice->bivac_no }}</td>
            </tr>
        @endif
        <tr>
            <td><span class="lbl">Despatched through</span>{{ $invoice->dispatched_through }}</td>
            <td><span class="lbl">Destination:</span><span class="val">{{ $invoice->destination }}</span></td>
        </tr>
        <tr>
            <td colspan="2"><span class="lbl">Terms of Delivery:</span>{{ $invoice->terms_of_delivery }}</td>
        </tr>
    </table>

    <table class="lines">
        <thead>
            <tr>
                <th style="width:6%;">S/No</th>
                <th style="width:34%;">Description of Goods / Services</th>
                <th style="width:14%;">Loading Date</th>
                <th style="width:14%;">{{ $isDays ? 'Days' : 'Quantity (Ton)' }}</th>
                <th style="width:12%;">Rate ($)</th>
                <th style="width:20%;">Amount($)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($invoice->lines as $i => $line)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $line->description }}</td>
                    <td>{{ $shortDate($line->loading_date) }}</td>
                    <td>{{ $isDays ? $line->days : $qty($line->quantity) }}</td>
                    <td>{{ number_format((float) $line->rate, 2) }}</td>
                    <td>{{ $money($line->amount) }}</td>
                </tr>
            @endforeach
            @for ($r = $invoice->lines->count(); $r < $minRows; $r++)
                <tr class="filler"><td></td><td></td><td></td><td></td><td></td><td></td></tr>
            @endfor
            <tr class="total">
                <td></td>
                <td>Total Amount</td>
                <td></td>
                <td></td>
                <td></td>
                <td>$ {{ $money($invoice->total_amount) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="footer">
        <tr>
            <td style="border-bottom:none; width:55%;"></td>
            <td style="border-bottom:none; width:45%;" class="eoe">E.&amp;O.E</td>
        </tr>
        <tr>
            <td style="border-top:none; padding-top:30px;">
                <strong><u>Remarks:</u></strong><br>
                {{ $remarks }}
            </td>
            <td style="border-top:none;" class="bank">
                <strong>Company's Bank Details</strong><br>
                Account Name: <strong>MAKURUMA LOGISTICS LTD</strong><br>
                Account No: <strong>24710025991 USD A/C</strong><br>
                Swift code: <strong>NMIBTZTZ</strong><br>
                Branch: <strong>SINZA</strong>
                <div style="text-align:center; margin-top:14px;">
                    <strong>For MAKURUMA LOGISTICS LTD</strong><br><br><br>
                    Authorised Signatory
                </div>
            </td>
        </tr>
    </table>
</body>

</html>
