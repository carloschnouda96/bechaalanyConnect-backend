{{-- Recovery codes, shown once right after enrolment (task 14). --}}
@extends('cms::layouts/main')

@section('main-content')
	<div id="login" class="w-100 h-100"><div class="card">
			<img src="{{ url(config('hellotree.logo')) }}" alt="{{ config('hellotree.home_title') }}">
			<h1>Save your recovery codes</h1>
			<p class="bc-login-sub">Each code works once if you lose your phone. They will not be shown again.</p>
			<ul class="list-unstyled" style="font-family:monospace;columns:2">
				@foreach ($codes as $c)<li>{{ $c }}</li>@endforeach
			</ul>
			<form method="post" action="{{ $action }}">
				@csrf
				<label class="d-block my-3"><input type="checkbox" required> I saved them</label>
				<button class="btn btn-primary">Continue</button>
			</form>
	</div></div>
	<div id="login-footer-wrapper">@include('cms::components/footer')</div>
@endsection
