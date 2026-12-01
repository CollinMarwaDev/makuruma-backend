@php
    // Fuel ("Mafuta") order sent to the vendor / given to the driver; the price columns are optional (req. 7, 11).
    // UAT 2 Dec: Swahili title with the vendor location ("MAFUTA MABENA KIBAHA"), amounts paid in TSh (or USD when
    // every line is USD), and a breakdown: fuel amount, cash withdrawal / transaction fee, total.
    $lines = $expense->lines;
    $truckOf = fn ($l) => $l->bookingTruck?->truck?->reg_no ?? $l->truck?->reg_no ?? $expense->truck?->reg_no ?? '—';
    $placeOf = fn ($l) => trim(($l->vendor?->company_name ?? '') . ' ' . ($l->vendorLocation?->name ?? ''));
    $currency = $lines->pluck('currency')->unique()->count() === 1 ? $lines->first()?->currency : null;
    $cur = fn ($c) => $c === 'TZS' ? 'TSh' : $c;
    $money = fn ($v) => $v === null ? '' : number_format((float) $v, 2);
    $date = optional($expense->payment_date ? \Illuminate\Support\Carbon::parse($expense->payment_date) : $expense->created_at)->format('d/m/Y');
    $places = $fuel['places'];
    $showPlaceColumn = $places->count() > 1;
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: 'Helvetica', sans-serif; color: #111827; font-size: 12px; }
        .header { display: table; width: 100%; margin-bottom: 6px; }
        .logo-box { display: table-cell; width: 90px; vertical-align: middle; }
        .logo-img { height: 50px; }
        .company-info { display: table-cell; vertical-align: middle; padding-left: 10px; }
        .company-name { font-size: 19px; font-weight: bold; }
        .number { text-align: center; font-size: 14.5px; font-weight: bold; margin-top: 12px; }
        .title { text-align: center; font-size: 14.5px; font-weight: bold; margin: 4px 0 12px; text-transform: uppercase; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #9ca3af; padding: 5px 6px; font-size: 12px; }
        th { background: #f3f4f6; text-align: left; text-transform: uppercase; font-size: 11px; }
        .num { text-align: right; }
        .total td { font-weight: bold; background: #f9fafb; }
        table.summary { width: 60%; margin-top: 12px; margin-left: 40%; }
        table.summary td { font-size: 12.5px; }
        table.summary .grand td { font-weight: bold; font-size: 13.5px; background: #f3f4f6; }
        .note { font-size: 10.5px; color: #4b5563; }
        .sign { margin-top: 30px; display: table; width: 100%; font-size: 12px; }
        .sign div { display: table-cell; width: 50%; }
    </style>
</head>
<body>
    <div class="header">
        <div class="logo-box"><img src="{{ $logoBase64 }}" class="logo-img" alt="Makuruma Logistics"></div>
        <div class="company-info">
            <div class="company-name">MAKURUMA LOGISTICS LIMITED</div>
            <div>P.O.Box 31902 Dar es salaam-Tanzania, Tel:+255 710 001100, +255 713 013132.</div>
        </div>
    </div>

    <div class="number">NO: {{ $expense->form_number }}</div>
    <div class="title">
        MAFUTA{{ $places->isNotEmpty() ? ' ' . $places->join(', ') : '' }} - GARI {{ $lines->map($truckOf)->unique()->count() }} - {{ $date }}
        @if ($expense->bookings->isNotEmpty())
            ({{ $expense->bookings->pluck('client.company_name')->unique()->join(', ') }})
        @endif
    </div>

    <table>
        <thead>
            <tr>
                <th style="width: 30px">S/N</th>
                <th>Gari (Truck)</th>
                <th>Jina la dereva (Driver)</th>
                @if ($showPlaceColumn)<th>Sheli (Station)</th>@endif
                <th class="num">Lita (Litres)</th>
                @if ($showPrice)
                    <th class="num">Bei{{ $currency ? ' (' . $cur($currency) . ')' : '' }}</th>
                    <th class="num">Kiasi{{ $currency ? ' (' . $cur($currency) . ')' : '' }}</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $i => $line)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $truckOf($line) }}</td>
                    <td>{{ $line->driver_name ?? $line->bookingTruck?->driver?->full_name ?? '' }}</td>
                    @if ($showPlaceColumn)<td>{{ $placeOf($line) }}</td>@endif
                    <td class="num">{{ number_format((float) $line->quantity, 2) }}</td>
                    @if ($showPrice)
                        <td class="num">{{ $line->unit_rate === null ? 'Pending' : ($currency ? '' : $cur($line->currency) . ' ') . $money($line->unit_rate) }}</td>
                        <td class="num">{{ $line->original_amount === null ? '' : ($currency ? '' : $cur($line->currency) . ' ') . $money($line->original_amount) }}</td>
                    @endif
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="{{ $showPlaceColumn ? 4 : 3 }}">JUMLA (TOTAL)</td>
                <td class="num">{{ number_format((float) $lines->sum('quantity'), 2) }}</td>
                @if ($showPrice)
                    <td></td>
                    <td class="num">{{ $currency ? $money($fuel['byCurrency']->first()['amount'] ?? 0) : '' }}</td>
                @endif
            </tr>
        </tbody>
    </table>

    @if ($showPrice)
        <table class="summary">
            @foreach ($fuel['byCurrency'] as $row)
                @if ($row['currency'] !== $fuel['payout'])
                    <tr>
                        <td>Mafuta {{ $cur($row['currency']) }} {{ $money($row['amount']) }} × {{ rtrim(rtrim(number_format($row['rate'], 4), '0'), '.') }}</td>
                        <td class="num">{{ $cur($fuel['payout']) }} {{ $money($row['converted']) }}</td>
                    </tr>
                @endif
            @endforeach
            <tr>
                <td>Pesa ya mafuta (Fuel amount)</td>
                <td class="num">{{ $fuel['priced'] ? $cur($fuel['payout']) . ' ' . $money($fuel['fuel']) : 'Price pending' }}</td>
            </tr>
            @if ($fuel['fee'] > 0)
                <tr>
                    <td>Pesa ya kutolea (Transaction fee)</td>
                    <td class="num">{{ $cur($fuel['payout']) }} {{ $money($fuel['fee']) }}</td>
                </tr>
            @endif
            <tr class="grand">
                <td>JUMLA (TOTAL)</td>
                <td class="num">{{ $fuel['priced'] ? $cur($fuel['payout']) . ' ' . $money($fuel['total']) : 'Price pending' }}</td>
            </tr>
        </table>
    @endif

    <div class="sign">
        <div>Prepared by: {{ $expense->initiated_by }}</div>
        <div>Approved by: {{ $expense->approver?->name ?? '________________' }}</div>
    </div>
</body>
</html>
