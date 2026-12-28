{{-- The report body, shared by the print view and the PDF so the two cannot drift.
     Inline styles only: mPDF reads them, and the CMS CSP allows inline CSS but no third-party asset. --}}
@php
    $c = $company;
    $lines = array_filter([
        $c->company_legal_name ?? null,
        $c->company_address ?? null,
        !empty($c->company_mof_number) ? 'Ministry of Finance no.: ' . $c->company_mof_number : null,
        !empty($c->company_vat_number) ? 'VAT no.: ' . $c->company_vat_number : null,
        !empty($c->company_commercial_register) ? 'Commercial register: ' . $c->company_commercial_register : null,
        $c->company_phone ?? null,
        $c->company_email ?? null,
    ]);
    $linesAr = array_filter([$c->company_legal_name_ar ?? null, $c->company_address_ar ?? null]);
    $withLbp = (bool) $criteria['lbp_rate'];
    $statusNames = [1 => 'Approved', 2 => 'Rejected', 3 => 'Pending'];
    $statusList = implode(', ', array_map(fn ($id) => $statusNames[$id] ?? $id, $criteria['statuses']));
    $usd = fn ($v) => $v === null ? 'n/a' : number_format((float) $v, 3, '.', ',');
@endphp
<table width="100%" style="border-collapse:collapse;margin-bottom:6px">
    <tr>
        <td width="22%" valign="top">
            {{-- mPDF reads the file from disk; a browser needs the link. --}}
            @if (is_file($logoPath))
                <img src="{{ $forPdf ? $logoPath : asset(config('hellotree.logo')) }}" style="max-height:48px;max-width:160px" alt="">
            @endif
        </td>
        <td valign="top" style="font-size:9pt">
            @foreach ($lines as $line)<div>{{ $line }}</div>@endforeach
        </td>
        <td valign="top" align="right" dir="rtl" style="font-size:9pt">
            @foreach ($linesAr as $line)<div>{{ $line }}</div>@endforeach
        </td>
    </tr>
</table>

<h2 style="margin:4px 0;font-size:13pt">Sales report / تقرير المبيعات</h2>
{{-- Arabic on a line of its own: mPDF reorders a line that mixes both directions, dates included. --}}
<div style="font-size:8pt;color:#444">Internal sales report &mdash; not a tax invoice.</div>
<div dir="rtl" style="font-size:8pt;color:#444;text-align:left">تقرير مبيعات داخلي — ليس فاتورة ضريبية. الفترة حسب تاريخ الطلب، بتوقيت بيروت.</div>
<div style="font-size:8pt;color:#444;margin-bottom:6px">
    Period (order date, Beirut time): <strong>{{ $criteria['from'] }}</strong> to <strong>{{ $criteria['to'] }}</strong>
    &middot; Statuses: {{ $statusList }}
    &middot; Currency: USD{{ $withLbp ? ' (LBP at ' . number_format($criteria['lbp_rate'], 0, '.', ',') . ' per USD)' : '' }}
    &middot; Ref {{ $reference }} ({{ $fingerprint }})
</div>

<table width="100%" cellspacing="0" cellpadding="3" style="border-collapse:collapse;font-size:7.5pt">
    <thead>
        <tr style="background:#eee">
            @foreach ([['No.', 'رقم'], ['Date', 'التاريخ'], ['Customer', 'الزبون'], ['Product / variation', 'المنتج'], ['Qty', 'الكمية'], ['Sale', 'سعر البيع'], ['Cost', 'الكلفة'], ['Profit', 'الربح'], ['%', '%'], ['Status', 'الحالة'], ['Channel', 'القناة']] as $h)
                <th align="left" style="border:1px solid #999">{{ $h[0] }}<br><span dir="rtl">{{ $h[1] }}</span></th>
            @endforeach
            @if ($withLbp)<th align="right" style="border:1px solid #999">Sale (LBP)<br><span dir="rtl">البيع (ل.ل.)</span></th>@endif
        </tr>
    </thead>
    <tbody>
        @foreach ($rows as $r)
            <tr style="page-break-inside:avoid">
                <td style="border:1px solid #ccc">#{{ $r['id'] }}</td>
                <td style="border:1px solid #ccc">{{ $r['date'] }}</td>
                <td style="border:1px solid #ccc">{{ $r['customer'] }}<br><span style="color:#666">{{ $r['email'] }} {{ $r['phone'] }} {{ $r['country'] }}</span></td>
                <td style="border:1px solid #ccc">{{ $r['product'] }}{{ $r['variation'] ? ' — ' . $r['variation'] : '' }}@if ($r['supplier'])<br><span style="color:#666">{{ $r['supplier'] }}</span>@endif</td>
                <td style="border:1px solid #ccc" align="right">{{ number_format($r['quantity']) }}</td>
                <td style="border:1px solid #ccc" align="right">{{ $usd($r['sale']) }}</td>
                <td style="border:1px solid #ccc" align="right">{{ $usd($r['cost']) }}{{ $r['cost_estimated'] ? ' est.' : '' }}</td>
                <td style="border:1px solid #ccc" align="right">{{ $usd($r['profit']) }}</td>
                <td style="border:1px solid #ccc" align="right">{{ $r['margin'] ?? 'n/a' }}</td>
                <td style="border:1px solid #ccc">{{ $r['status'] }}{{ $r['deleted'] ? ' (deleted)' : '' }}</td>
                <td style="border:1px solid #ccc">{{ $r['channel'] }}</td>
                @if ($withLbp)<td style="border:1px solid #ccc" align="right">{{ $r['sale_lbp'] }}</td>@endif
            </tr>
        @endforeach
    </tbody>
</table>

<table width="60%" cellspacing="0" cellpadding="3" style="border-collapse:collapse;font-size:9pt;margin-top:10px;page-break-inside:avoid">
    <tr><td colspan="2" style="background:#eee;border:1px solid #999"><strong>Totals — approved orders only</strong> <span dir="rtl">المجاميع — الطلبات المقبولة فقط</span></td></tr>
    <tr><td style="border:1px solid #ccc">Orders <span dir="rtl">عدد الطلبات</span></td><td align="right" style="border:1px solid #ccc">{{ number_format($totals['orders']) }}</td></tr>
    <tr><td style="border:1px solid #ccc">Total sales (USD) <span dir="rtl">إجمالي المبيعات (دولار)</span></td><td align="right" style="border:1px solid #ccc">{{ $usd($totals['sales']) }}</td></tr>
    <tr><td style="border:1px solid #ccc">Total cost (USD, where known) <span dir="rtl">إجمالي الكلفة (دولار، حيث تُعرف)</span></td><td align="right" style="border:1px solid #ccc">{{ $usd($totals['cost']) }}</td></tr>
    <tr><td style="border:1px solid #ccc">Total profit (USD, where cost is known) <span dir="rtl">إجمالي الربح (دولار، حيث تُعرف الكلفة)</span></td><td align="right" style="border:1px solid #ccc">{{ $usd($totals['profit']) }}</td></tr>
    @if ($withLbp)
        <tr><td style="border:1px solid #ccc">Total sales (LBP) <span dir="rtl">إجمالي المبيعات (ل.ل.)</span></td><td align="right" style="border:1px solid #ccc">{{ $totals['sales_lbp'] }}</td></tr>
        <tr><td style="border:1px solid #ccc">Total profit (LBP) <span dir="rtl">إجمالي الربح (ل.ل.)</span></td><td align="right" style="border:1px solid #ccc">{{ $totals['profit_lbp'] }}</td></tr>
    @endif
    <tr><td style="border:1px solid #ccc">Orders whose cost is an estimate (today's cost) <span dir="rtl">طلبات كلفتها تقديرية (كلفة اليوم)</span></td><td align="right" style="border:1px solid #ccc">{{ number_format($totals['estimated']) }}</td></tr>
    <tr><td style="border:1px solid #ccc">Orders with no known cost (left out of cost and profit) <span dir="rtl">طلبات بلا كلفة معروفة (خارج الكلفة والربح)</span></td><td align="right" style="border:1px solid #ccc">{{ number_format($totals['unknown']) }}</td></tr>
    @if (count($totals['by_status']) > 1)
        {{-- A row of this table, which is never split: on its own it could fall on an extra page. --}}
        <tr><td colspan="2" style="border:1px solid #ccc;font-size:8pt;color:#444">
            All statuses in this period:
            @foreach ($totals['by_status'] as $s){{ $s['title'] }} {{ $s['orders'] }} ({{ $usd($s['sales']) }} USD){{ $loop->last ? '' : ' · ' }}@endforeach
        </td></tr>
    @endif
</table>
{{-- The PDF says this in the footer of every page; here it could fall alone on an extra one. --}}
@unless ($forPdf)
<div style="font-size:7pt;color:#666;margin-top:8px">
    Generated by {{ $generatedBy }} at {{ $generatedAt }} <span dir="rtl">أُنشئ بواسطة</span> &middot; Ref {{ $reference }}
</div>
@endunless
