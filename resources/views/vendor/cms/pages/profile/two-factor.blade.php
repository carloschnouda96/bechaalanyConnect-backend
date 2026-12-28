@extends('cms::layouts/dashboard')

@section('breadcrumb')
    <ul class="breadcrumbs list-inline font-weight-bold text-uppercase m-0">
        <li><a href="{{ route('admin-profile') }}">Profile</a></li>
        <li>Two-factor security</li>
    </ul>
@endsection

@section('dashboard-content')
    <div class="card mx-lg-5 mx-2 py-4 px-4 mb-4">
        @if (session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if (session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

        @if ($codes)
            <div class="alert alert-warning">
                <strong>Save these recovery codes now.</strong> Each works once. They will not be shown again.
                @include('cms::pages/login/_recovery-codes')
            </div>
        @endif

        <h5 class="font-weight-bold mb-3">Two-factor authentication</h5>
        @if (! $enabled)
            <p class="text-muted">Two-factor is switched off for the CMS.</p>
        @elseif ($enrolled)
            <p>On since <strong>{{ $since?->format('Y-m-d H:i') }}</strong> &middot; recovery codes left: <strong>{{ $left }}</strong></p>
            <form method="post" action="{{ route('admin-2fa-profile') }}/recovery-codes" class="mt-2" style="max-width:360px">
                @csrf
                <input type="hidden" name="_method" value="PUT">
                <div class="form-group">
                    <label>Current authenticator code (to make new recovery codes)</label>
                    <input type="text" name="code" class="form-control" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
                </div>
                <button class="btn btn-outline-primary btn-sm">New recovery codes</button>
            </form>
        @elseif ($setup)
            <p>Scan with an authenticator app, then enter the code it shows.</p>
            <img src="{{ $setup['qr'] }}" alt="QR code" width="220" height="220" style="background:#fff;padding:8px;border-radius:8px">
            <p style="word-break:break-all">Or type this key: <code>{{ $setup['secret'] }}</code></p>
            <form method="post" action="{{ route('admin-2fa-profile') }}/enrol" style="max-width:360px">
                @csrf
                <input type="hidden" name="_method" value="PUT">
                <div class="form-group">
                    <label for="tf-enrol-code">Code from the app</label>
                    <input type="text" id="tf-enrol-code" name="code" class="form-control" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required>
                </div>
                <div class="form-group">
                    <label for="tf-enrol-password">Your current password</label>
                    <input type="password" id="tf-enrol-password" name="current_password" class="form-control" autocomplete="current-password" required>
                </div>
                <button class="btn btn-primary btn-sm">Verify and turn on</button>
            </form>
        @endif

        @if ($events->count())
            <h6 class="font-weight-bold mt-4">Recent events</h6>
            <table class="table table-sm"><tbody>
                @foreach ($events as $e)<tr><td>{{ $e->created_at }}</td><td>{{ $e->event }}</td><td>{{ $e->ip }}</td></tr>@endforeach
            </tbody></table>
        @endif
    </div>
@endsection
