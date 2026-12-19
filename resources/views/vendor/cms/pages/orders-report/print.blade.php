<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Sales report {{ $criteria['from'] }} to {{ $criteria['to'] }}</title>
    <style>
        @page { size: A4 landscape; margin: 12mm; }
        body { font-family: Arial, Helvetica, sans-serif; color: #111; margin: 12px; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        .noprint { margin-bottom: 12px; }
        @media print { .noprint { display: none; } }
    </style>
</head>
<body>
    <div class="noprint">
        <button type="button" onclick="window.print()">Print</button>
        <span style="color:#555;font-size:12px">For page numbers on every page, use the PDF; some browsers ignore print footers.</span>
    </div>
    @include('cms::pages/orders-report/_report')
</body>
</html>
