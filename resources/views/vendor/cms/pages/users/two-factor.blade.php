@extends('cms::layouts/dashboard')

@php $prefix = config('hellotree.cms_route_prefix'); @endphp

@section('breadcrumb')
    <ul class="breadcrumbs list-inline font-weight-bold text-uppercase m-0">
        <li><a href="{{ url($prefix . '/users') }}">Users</a></li>
        <li>{{ $user->username }}</li>
        <li>Two-factor</li>
    </ul>
@endsection

@section('dashboard-content')
    <div class="card mx-lg-5 mx-2 py-4 px-4 mb-4">
        @if (session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if ($errors->any())
            <div class="alert alert-danger"><ul class="mb-0 pl-3">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
        @endif

        <h5 class="font-weight-bold mb-3">Two-factor authentication</h5>
        @if ($enabled)
            <p>On since <strong>{{ $since?->format('Y-m-d H:i') }}</strong> &middot; recovery codes left: <strong>{{ $codesLeft }}</strong> &middot; remembered browsers: <strong>{{ $devices }}</strong></p>
            <p class="text-muted">Reset only after you have checked the customer's identity (they lost both their phone and their recovery codes). It turns two-factor off, signs the customer out everywhere and tells them by email. They can turn it on again from Account settings.</p>
            <form method="post" action="{{ url($prefix . '/users/' . $user->id . '/two-factor') }}" onsubmit="return confirm('Reset two-factor for this customer?')">
                @csrf
                <input type="hidden" name="_method" value="PUT">
                <div class="form-group">
                    <label>Reason (kept in the log)</label>
                    <input type="text" name="reason" class="form-control" maxlength="500" required>
                </div>
                <button type="submit" class="btn btn-danger btn-sm">Reset two-factor</button>
            </form>
        @else
            <p class="text-muted mb-0">Two-factor is not on for this customer.</p>
        @endif
    </div>
@endsection
