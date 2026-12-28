<h2>{{ __('emails.order_completed.greeting', ['name' => $user['username'] ? $user['username'] : 'User']) }}</h2>
<br>
{{ __('emails.order_completed.body') }}
<br><br>
{{ __('emails.order_completed.order_label') }} #{{ $order['id'] }}
<br>
{{ __('emails.order_completed.total_label') }} ${{ \App\Support\Money::format($order['total_price']) }}
<br><br>
{{-- Deliberately no code here: codes are bearer values, so the mail points to My Orders. --}}
{{ __('emails.order_completed.closing') }}
