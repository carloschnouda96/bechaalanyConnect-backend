@extends('cms::layouts/dashboard')

@php $prefix = config('hellotree.cms_route_prefix'); @endphp

@section('breadcrumb')
    <ul class="breadcrumbs list-inline font-weight-bold text-uppercase m-0">
        <li>Sales report</li>
    </ul>
@endsection

@section('dashboard-content')
    @php
        $q = fn ($key, $default = '') => $input[$key] ?? $default;
        $selectedStatuses = $input['statuses'] ?? [1];
        $params = http_build_query(array_filter($input, fn ($v) => $v !== null && $v !== ''));
        $canRead = request()->get('admin')['admin_role_id'] === null
            || !empty(request()->get('admin')['cms_pages']['orders-report']['permissions']['read']);
    @endphp

    <div class="card mx-lg-5 mx-2 py-4 px-3 mb-4">
        <h5 class="font-weight-bold mb-3">Sales report for the Ministry of Finance</h5>
        <p class="text-muted">
            Orders in the period (by order date, Beirut time) with cost, price and profit. Totals count approved orders only.
            Search is not applied; use the filters. An internal report, not a tax invoice.
        </p>

        @if ($formErrors)
            <div class="alert alert-danger"><ul class="mb-0 pl-3">@foreach ($formErrors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger"><ul class="mb-0 pl-3">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
        @endif

        <form method="get" action="{{ url($prefix . '/orders-report') }}">
            <input type="hidden" name="run" value="1">
            <div class="form-row">
                <div class="form-group col-md-3"><label>From</label><input type="date" name="from" class="form-control" value="{{ $q('from') }}" required></div>
                <div class="form-group col-md-3"><label>To</label><input type="date" name="to" class="form-control" value="{{ $q('to') }}" required></div>
                <div class="form-group col-md-3">
                    <label>Statuses</label>
                    <div>
                        @foreach ($statuses as $id => $label)
                            <label class="mr-2"><input type="checkbox" name="statuses[]" value="{{ $id }}" {{ in_array($id, $selectedStatuses) ? 'checked' : '' }}> {{ $label }}</label>
                        @endforeach
                    </div>
                </div>
                <div class="form-group col-md-3">
                    <label>LBP rate (optional)</label>
                    <input type="number" step="any" min="0" name="lbp_rate" class="form-control" value="{{ $q('lbp_rate') }}" placeholder="LBP per 1 USD">
                    <small class="text-muted">Empty hides the LBP columns.</small>
                </div>
            </div>
            @foreach (['users', 'variations'] as $key)
                @foreach ((array) ($input[$key] ?? []) as $id)<input type="hidden" name="{{ $key }}[]" value="{{ $id }}">@endforeach
            @endforeach
            @if (!empty($input['users']) || !empty($input['variations']))
                <p class="text-muted small mb-2">Filtered to {{ count((array) ($input['users'] ?? [])) }} customer(s) and {{ count((array) ($input['variations'] ?? [])) }} variation(s) from the Orders list.</p>
            @endif
            <div class="form-row">
                <div class="form-group col-md-3">
                    <label>Channel</label>
                    <div>
                        @foreach (['storefront', 'api'] as $channel)
                            <label class="mr-2"><input type="checkbox" name="sources[]" value="{{ $channel }}" {{ in_array($channel, (array) ($input['sources'] ?? [])) ? 'checked' : '' }}> {{ $channel }}</label>
                        @endforeach
                    </div>
                </div>
                <div class="form-group col-md-3">
                    <label>&nbsp;</label>
                    <div><label><input type="checkbox" name="include_deleted" value="1" {{ !empty($input['include_deleted']) ? 'checked' : '' }}> Include deleted orders</label></div>
                </div>
            </div>
            @if ($canRead)
                <button type="submit" class="btn btn-primary btn-sm">Preview</button>
            @else
                <p class="text-muted mb-0">Your role can open this page but not see the report. Ask a super admin for the "read" right on Sales report.</p>
            @endif
        </form>
    </div>

    @if ($preview)
        @php $t = $preview['totals']; $rangeParams = http_build_query(array_filter($input + ['run' => null], fn ($v) => $v !== null && $v !== '')); @endphp
        <div class="card mx-lg-5 mx-2 py-4 px-3 mb-4">
            <div class="d-flex flex-wrap align-items-center mb-3">
                <h5 class="font-weight-bold mb-0 mr-auto">{{ $preview['count'] }} order(s) in this report</h5>
                @if ($canRead)
                    <a class="btn btn-outline-primary btn-sm mr-1" target="_blank" href="{{ url($prefix . '/orders-report/print?' . $params) }}">Print</a>
                    <a class="btn btn-outline-primary btn-sm mr-1" href="{{ url($prefix . '/orders-report/pdf?' . $params) }}">PDF</a>
                    <a class="btn btn-outline-primary btn-sm" href="{{ url($prefix . '/orders-report/csv?' . $params) }}">CSV</a>
                @endif
            </div>
            <p class="mb-1">Total sales <strong>{{ number_format((float) $t['sales'], 3) }}</strong> USD
                &middot; cost <strong>{{ number_format((float) $t['cost'], 3) }}</strong>
                &middot; profit <strong>{{ number_format((float) $t['profit'], 3) }}</strong>
                <small class="text-muted">(approved orders; {{ $t['orders'] }} orders)</small></p>
            @if ($t['estimated'] || $t['unknown'])
                <p class="text-muted small">{{ $t['estimated'] }} order(s) use an estimated cost (today's supplier cost); {{ $t['unknown'] }} have no known cost and are left out of cost and profit.</p>
            @endif
            @if ($preview['count'] > $pdfMaxRows)
                <p class="text-warning small">Over {{ $pdfMaxRows }} orders: the PDF is disabled for this period; use the CSV or a shorter period.</p>
            @endif
            <div class="table-responsive">
                <table class="table table-sm">
                    <thead><tr><th>No.</th><th>Date</th><th>Customer</th><th>Product</th><th class="text-right">Qty</th><th class="text-right">Sale</th><th class="text-right">Cost</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($preview['rows'] as $r)
                            <tr><td>#{{ $r['id'] }}</td><td>{{ $r['date'] }}</td><td>{{ $r['customer'] }}</td>
                                <td>{{ $r['product'] }}{{ $r['variation'] ? ' — ' . $r['variation'] : '' }}</td>
                                <td class="text-right">{{ number_format($r['quantity']) }}</td>
                                <td class="text-right">{{ $r['sale'] }}</td>
                                <td class="text-right">{{ $r['cost'] ?? 'n/a' }}{{ $r['cost_estimated'] ? ' est.' : '' }}</td>
                                <td>{{ $r['status'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($preview['count'] > count($preview['rows']))
                <p class="text-muted small">Showing the first {{ count($preview['rows']) }}; print, PDF and CSV include all of them.</p>
            @endif
        </div>
    @endif
@endsection
