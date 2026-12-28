<h2>{{ __('emails.order_rejected.greeting', ['name' => $user['username'] ? $user['username'] : 'User']) }}</h2>
<br>
{{ !empty($supplierFailed) ? __('emails.order_rejected.supplier_body') : __('emails.order_rejected.body') }}
<br><br>
{{ __('emails.order_rejected.order_label') }} #{{ $order['id'] }}
<br>
{{ __('emails.order_rejected.total_label') }} ${{ \App\Support\Money::format($order['total_price']) }}
<br><br>
@if (empty($supplierFailed) && filled($order['rejected_reason'] ?? null))
{{ __('emails.order_rejected.reason_label') }} {{ $order['rejected_reason'] }}
<br><br>
@endif
{{ __('emails.order_rejected.refund') }}
<br><br>
{{ __('emails.order_rejected.closing') }}
