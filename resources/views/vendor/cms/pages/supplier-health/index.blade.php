@extends('cms::layouts/dashboard')

@php $prefix = config('hellotree.cms_route_prefix'); @endphp

@section('breadcrumb')
    <ul class="breadcrumbs list-inline font-weight-bold text-uppercase m-0">
        <li>Supplier health</li>
    </ul>
@endsection

@section('dashboard-content')
    @include('cms::pages/supplier-health/_sync-output')

    <div class="card mx-lg-5 mx-2 py-4 px-3 mb-4">
        <h5 class="font-weight-bold mb-3">Suppliers</h5>

        @if (empty($suppliers))
            <p class="text-muted mb-0">
                No suppliers are enabled. Each one is switched on with its own
                <code>*_SYNC_ENABLED</code> environment variable plus credentials.
            </p>
        @else
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Supplier</th>
                            <th>Credentials</th>
                            <th class="text-right">Wallet balance</th>
                            <th class="text-right">Awaiting supplier</th>
                            <th class="text-right">Never sent</th>
                            <th class="text-right">Failed</th>
                            <th class="text-right">Catalog</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($suppliers as $s)
                            <tr>
                                <td class="font-weight-bold">
                                    {{ $s['key'] }}
                                    @if (empty($s['enabled']))
                                        <div><span class="badge badge-secondary" title="Nothing new is bought from this supplier. It is shown because it still holds open orders, which are followed until they settle.">Switched off</span></div>
                                    @endif
                                </td>
                                <td>
                                    @if ($s['configured'])
                                        <span class="badge badge-success">configured</span>
                                    @else
                                        <span class="badge badge-warning">missing credentials</span>
                                    @endif
                                </td>
                                <td class="text-right">
                                    @if (empty($s['enabled']))
                                        <span class="text-muted" title="Not asked for while the supplier is switched off.">not checked</span>
                                    @elseif (is_null($s['balance']))
                                        {{-- Never render 0.00 for an unreachable API: that reads as a
                                             real answer and would send someone topping up an account
                                             that is actually fine. --}}
                                        <span class="text-muted" title="The supplier API did not answer. See storage/logs/laravel.log">unavailable</span>
                                    @else
                                        {{-- A balance below zero is fine while it stays inside the
                                             supplier's debt allowance (usharez), so red means "no
                                             headroom left", not "negative". --}}
                                        <span class="{{ $s['balance'] + ($s['credit_line'] ?? 0) <= 0 ? 'text-danger font-weight-bold' : '' }}">
                                            {{ number_format($s['balance'], 2) }}
                                        </span>
                                        @php $effective = $s['balance'] + ($s['credit_line'] ?? 0); @endphp
                                        @if (!empty($s['low_balance_threshold']) && $effective > 0 && $effective < $s['low_balance_threshold'])
                                            <div class="small text-warning font-weight-bold">below {{ number_format($s['low_balance_threshold'], 0) }}: top up soon</div>
                                        @endif
                                        @if (!is_null($s['credit_line']) && $s['credit_line'] > 0)
                                            <div class="small text-muted">+ {{ number_format($s['credit_line'], 2) }} credit line</div>
                                        @endif
                                    @endif
                                </td>
                                <td class="text-right">{{ number_format($s['orders_pending']) }}</td>
                                <td class="text-right {{ $s['orders_unplaced'] > 0 ? 'text-danger font-weight-bold' : 'text-muted' }}">
                                    {{ number_format($s['orders_unplaced']) }}
                                </td>
                                <td class="text-right {{ $s['orders_failed'] > 0 ? 'text-warning' : 'text-muted' }}">
                                    {{ number_format($s['orders_failed']) }}
                                </td>
                                <td class="text-right">
                                    @include('cms::pages/supplier-health/_sync-button', ['key' => $s['key']])
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @foreach ($suppliers as $s)
                @php $last = $s['last_sync'] ?? null; @endphp
                @if ($last)
                    <div class="mt-3">
                        <strong>{{ $s['key'] }}</strong> last catalog sync: {{ $last['at'] }}
                        @if (!$last['ok'])
                            <span class="badge badge-danger">failed</span>
                            <div class="small text-danger">{{ $last['failure'] }}</div>
                        @elseif (($last['issue_count'] ?? 0) > 0)
                            <span class="badge badge-warning">{{ $last['issue_count'] }} row(s) not imported</span>
                        @else
                            <span class="badge badge-success">no problems</span>
                        @endif
                        @if (!empty($last['summary']))
                            <span class="small text-muted">
                                created {{ $last['summary']['created'] ?? 0 }},
                                updated {{ $last['summary']['updated'] ?? 0 }},
                                errors {{ $last['summary']['errors'] ?? 0 }}
                            </span>
                        @endif
                        @if (!empty($last['issues']))
                            <details class="mt-1">
                                <summary class="small">Why were rows not imported?</summary>
                                <ul class="small mb-1">
                                    @foreach ($last['issues'] as $issue)
                                        <li>
                                            <code>{{ $issue['code'] }}</code> {{ $issue['category'] }} · {{ $issue['external_id'] }}: {{ $issue['message'] }}
                                        </li>
                                    @endforeach
                                </ul>
                                @foreach (array_unique(array_column($last['issues'], 'hint')) as $hint)
                                    <div class="small text-muted">→ {{ $hint }}</div>
                                @endforeach
                            </details>
                        @endif
                    </div>
                @endif
            @endforeach
            <small class="text-muted">
                Balances are cached for 5 minutes. <strong>Sync now</strong> imports the categories ticked on
                Supplier imports and refreshes costs and stock right away, instead of at the next hourly run.
            </small>
        @endif
    </div>

    <div class="card mx-lg-5 mx-2 py-4 px-3">
        <h5 class="font-weight-bold mb-1">Approved but never sent to the supplier</h5>
        <p class="text-muted" style="font-size:.9rem;">
            The customer has been charged and the order was approved, but it never reached the
            supplier — most often because the supplier rate-limited us and the job ran out of
            retries. Retrying is safe: fulfillment is idempotent on the order's internal uuid,
            so an order that did get through will not be placed twice.
        </p>

        @if ($unplaced->isEmpty())
            <p class="text-success mb-0">Nothing outstanding — every approved supplier order has been placed.</p>
        @else
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Customer</th>
                            <th>Supplier</th>
                            <th class="text-right">Total</th>
                            <th>Placed</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($unplaced as $order)
                            <tr>
                                <td>#{{ $order->id }}</td>
                                <td>{{ optional($order->users)->username ?? '—' }}</td>
                                <td>{{ $order->external_source }}</td>
                                <td class="text-right">{{ \App\Support\Money::format($order->total_price) }}</td>
                                <td>{{ optional($order->created_at)->format('Y-m-d H:i') }}</td>
                                <td class="text-right">
                                    <form method="post" action="{{ url($prefix . '/supplier-health/retry/' . $order->id) }}"
                                          onsubmit="return confirm('Send order #{{ $order->id }} to {{ $order->external_source }} now?')">
                                        @csrf
                                        <input type="hidden" name="_method" value="PUT">
                                        <button class="btn btn-sm btn-primary">Retry</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h5 class="mt-4">Parked orders and others waiting on a person</h5>
        <p class="text-muted">
            Paid and approved, and not going to settle by themselves: the request gave no definite
            answer, the supplier's answer needs someone to read it, or the order has been pending
            for more than {{ \App\Services\Suppliers\OrdersNeedingStaff::stuckAfterHours() }} hours.
            None of these is sent again or refunded automatically. An order the supplier refused is
            also here while its refund is still owed. Check the supplier's panel: if there is no
            order, or it was not delivered, reject it on the order page to refund the customer. If it
            was delivered, mark it delivered here.
        </p>
        @if ($parked->isEmpty())
            <p class="text-success mb-0">None.</p>
        @else
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr><th>Order</th><th>Customer</th><th>Supplier</th><th>Why it is here</th><th class="text-right">Total</th><th>Placed</th><th>If the supplier did deliver</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($parked as $order)
                            <tr>
                                <td><a href="{{ url($prefix . '/orders/' . $order->id . '/edit') }}">#{{ $order->id }}</a></td>
                                <td>{{ optional($order->users)->username ?? '—' }}</td>
                                <td>{{ $order->external_source }}</td>
                                <td style="max-width:260px;">{{ \App\Services\Suppliers\OrdersNeedingStaff::reasonFor($order)[1] }}</td>
                                <td class="text-right">{{ \App\Support\Money::format($order->total_price) }}</td>
                                <td>{{ optional($order->created_at)->format('Y-m-d H:i') }}</td>
                                <td style="min-width:260px;">
                                    @if ($order->external_status === 'failed')
                                        <span class="text-muted">Refused by the supplier.</span>
                                    @else
                                    <form method="post" action="{{ url($prefix . '/supplier-health/orders/' . $order->id . '/mark-delivered') }}"
                                          onsubmit="return confirm('Mark order #{{ $order->id }} as delivered? It can no longer be rejected and refunded afterwards.')">
                                        @csrf
                                        <input type="hidden" name="_method" value="PUT">
                                        <input type="text" name="reason" class="form-control form-control-sm mb-1" maxlength="500" required
                                               placeholder="Reason (kept in the log)">
                                        <textarea name="code" class="form-control form-control-sm mb-1" rows="2" maxlength="5000"
                                                  placeholder="Code, if any (one per line)"></textarea>
                                        <input type="hidden" name="notify_customer" value="0">
                                        <label class="d-block mb-1" style="font-size:.85rem;">
                                            <input type="checkbox" name="notify_customer" value="1" checked> Notify customer
                                        </label>
                                        <button class="btn btn-sm btn-primary">Mark delivered</button>
                                    </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="card mx-lg-5 mx-2 py-4 px-3">
        <h5 class="font-weight-bold mb-1">Bycel purchases awaiting a decision</h5>
        <p class="text-muted" style="font-size:.9rem;">
            Bycel's <code>buy_voucher</code> returns no order id, so a purchase is matched to its
            PIN by narrowing down the purchase report. When more than one card could plausibly be
            the customer's — usually because someone also bought in the Bycel app at that moment —
            it refuses to guess rather than risk handing over the wrong code. Check the Bycel app,
            then assign the right row or abandon the purchase to refund the customer.
        </p>

        @if ($bycelReview->isEmpty())
            <p class="text-success mb-0">Nothing waiting — every Bycel purchase resolved on its own.</p>
        @else
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Product</th>
                            <th>Bought</th>
                            <th>Candidate rows</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($bycelReview as $purchase)
                            @php $candidates = data_get($purchase->report_row, 'candidates', []); @endphp
                            <tr>
                                <td>#{{ $purchase->order_id }}</td>
                                <td>
                                    {{ data_get($purchase->snapshot, 'ProductName', $purchase->product_id) }}
                                    <br><small class="text-muted">{{ $purchase->family }}</small>
                                </td>
                                <td>{{ optional($purchase->request_at ?? $purchase->created_at)->format('Y-m-d H:i') }}</td>
                                <td>
                                    @forelse ($candidates as $candidate)
                                        <div class="d-flex align-items-center mb-1">
                                            <code class="mr-2">#{{ data_get($candidate, 'MerchantPurchaseId') }}</code>
                                            <small class="text-muted mr-2">
                                                {{ data_get($candidate, 'ProductName') }} ·
                                                PIN ····{{ data_get($candidate, 'PinLast4', '????') }} ·
                                                serial {{ data_get($candidate, 'Serial', '—') }}
                                            </small>
                                            <form method="post"
                                                  action="{{ url($prefix . '/supplier-health/bycel/' . $purchase->id . '/claim/' . data_get($candidate, 'MerchantPurchaseId')) }}"
                                                  onsubmit="return confirm('Give row #{{ data_get($candidate, 'MerchantPurchaseId') }} to order #{{ $purchase->order_id }}? The customer will see this code immediately.')">
                                                @csrf
                                                <input type="hidden" name="_method" value="PUT">
                                                <button class="btn btn-sm btn-outline-primary">Assign</button>
                                            </form>
                                        </div>
                                    @empty
                                        <small class="text-muted">
                                            @if ($purchase->state === \App\BycelPurchase::STATE_SENT)
                                                Sent over an hour ago and no row of the purchase report has been matched to it.
                                                Check the Bycel app before deciding.
                                            @else
                                                {{ $purchase->resolver_reason ?: 'no candidates recorded' }}
                                            @endif
                                        </small>
                                    @endforelse
                                </td>
                                <td class="text-right">
                                    <form method="post" action="{{ url($prefix . '/supplier-health/bycel/' . $purchase->id . '/abandon') }}"
                                          onsubmit="return confirm('Confirm nothing was bought for order #{{ $purchase->order_id }}? This refunds the customer.')">
                                        @csrf
                                        <input type="hidden" name="_method" value="PUT">
                                        <button class="btn btn-sm btn-outline-danger">Abandon &amp; refund</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
