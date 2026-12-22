{{-- Forced enrolment inside the pending sign-in (task 14): no full session exists yet. --}}
@extends('cms::layouts/main')

@section('main-content')
	<div id="login" class="w-100 h-100"><div class="card">
			<img src="{{ url(config('hellotree.logo')) }}" alt="{{ config('hellotree.home_title') }}">
			<h1>Set up two-factor</h1>
			<p class="bc-login-sub">Scan the code with an authenticator app (Google Authenticator, Microsoft Authenticator, Authy), then enter the 6-digit code it shows.</p>
			@if (Session::has('error'))<div class="alert alert-danger"><p class="m-0">{{ Session::get('error') }}</p></div>@endif
			@if ($errors->any())<div class="alert alert-danger">@foreach ($errors->all() as $e)<p class="m-0">{{ $e }}</p>@endforeach</div>@endif
			<img src="{{ $setup['qr'] }}" alt="QR code for your authenticator app" width="220" height="220" style="background:#fff;padding:8px;border-radius:8px;margin:0 auto 12px;display:block">
			<p class="text-center" style="word-break:break-all">Or type this key: <code>{{ $setup['secret'] }}</code></p>
			<form method="post" action="{{ $action }}">
				@csrf
				<div class="form-group">
					<label for="tf-code">Code</label>
					<input id="tf-code" class="form-control" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" autofocus required>
				</div>
				<button class="btn btn-primary mt-2">Verify and continue</button>
			</form>
			<p class="mt-3"><a href="{{ url(config('hellotree.cms_route_prefix') . '/login') }}">Back to sign in</a></p>
	</div></div>
	<div id="login-footer-wrapper">@include('cms::components/footer')</div>
@endsection
