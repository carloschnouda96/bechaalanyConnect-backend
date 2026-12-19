{{-- Second step of the CMS sign-in (task 14). Same card as the login page. --}}
@extends('cms::layouts/main')

@section('main-content')
	<div id="login" class="w-100 h-100"><div class="card">
			<img src="{{ url(config('hellotree.logo')) }}" alt="{{ config('hellotree.home_title') }}">
			<h1>Two-factor verification</h1>
			<p class="bc-login-sub">Enter the 6-digit code from your authenticator app, or a recovery code.</p>
			@if (Session::has('error'))<div class="alert alert-danger"><p class="m-0">{{ Session::get('error') }}</p></div>@endif
			@if ($errors->any())<div class="alert alert-danger">@foreach ($errors->all() as $e)<p class="m-0">{{ $e }}</p>@endforeach</div>@endif
			<form method="post" action="{{ url(config('hellotree.cms_route_prefix') . '/two-factor/challenge') }}">
				@csrf
				<div class="form-group">
					<label for="tf-code">Code</label>
					<input id="tf-code" class="form-control" type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="16" autofocus required>
				</div>
				<button class="btn btn-primary mt-2">Verify</button>
			</form>
			<p class="mt-3"><a href="{{ url(config('hellotree.cms_route_prefix') . '/login') }}">Back to sign in</a></p>
	</div></div>
	<div id="login-footer-wrapper">@include('cms::components/footer')</div>
@endsection
