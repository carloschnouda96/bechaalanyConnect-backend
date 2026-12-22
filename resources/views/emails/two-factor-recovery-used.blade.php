<h2>{{ __('emails.two_factor.greeting', ['name' => $user['username'] ?: 'User']) }}</h2>
<b>{{ __('emails.two_factor.recovery_used', ['left' => $left ?? 0]) }}</b><br>
<br>
{{ __('emails.two_factor.closing') }}
