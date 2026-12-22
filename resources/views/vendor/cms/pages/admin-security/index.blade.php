@extends('cms::layouts/dashboard')

@php $prefix = config('hellotree.cms_route_prefix'); @endphp

@section('breadcrumb')
    <ul class="breadcrumbs list-inline font-weight-bold text-uppercase m-0"><li>Admin security</li></ul>
@endsection

@section('dashboard-content')
    <div class="card mx-lg-5 mx-2 py-4 px-4 mb-4">
        @if (session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if (session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif
        @if ($errors->any())<div class="alert alert-danger">@foreach ($errors->all() as $e)<p class="m-0">{{ $e }}</p>@endforeach</div>@endif

        <h5 class="font-weight-bold mb-1">Two-factor by admin</h5>
        <p class="text-muted">Enforcement is <strong>{{ $enforced ? 'on' : 'off' }}</strong>. Reset only for an admin who lost their phone and recovery codes; it needs a reason and a current code from your own authenticator, ends their sessions and emails them.</p>
        <div class="table-responsive">
        <table class="table table-sm">
            <thead><tr><th>Admin</th><th>Role</th><th>Two-factor</th><th>Codes left</th><th></th></tr></thead>
            <tbody>
            @foreach ($admins as $a)
                <tr>
                    <td>{{ $a['name'] }}<br><small class="text-muted">{{ $a['email'] }}</small></td>
                    <td>{{ $a['super'] ? 'Super admin' : 'Role admin' }}</td>
                    <td>{{ $a['enrolled'] ? 'On since ' . $a['since']?->format('Y-m-d') : 'Not set up' }}</td>
                    <td>{{ $a['enrolled'] ? $a['left'] : '-' }}</td>
                    <td>
                        @if ($a['enrolled'] && $a['id'] !== request()->get('admin')['id'])
                            <form method="post" action="{{ url($prefix . '/admin-security/' . $a['id'] . '/reset-two-factor') }}" class="form-inline" onsubmit="return confirm('Reset two-factor for {{ $a['email'] }}?')">
                                @csrf
                                <input type="hidden" name="_method" value="PUT">
                                <input type="text" name="reason" class="form-control form-control-sm mr-1 mb-1" placeholder="Reason" required minlength="5">
                                <input type="text" name="code" class="form-control form-control-sm mr-1 mb-1" placeholder="Your code" inputmode="numeric" maxlength="6" required style="width:110px">
                                <button class="btn btn-danger btn-sm mb-1">Reset</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
        </div>

        <h6 class="font-weight-bold mt-4">Latest events</h6>
        <div class="table-responsive"><table class="table table-sm"><tbody>
            @foreach ($events as $e)
                <tr><td>{{ $e->created_at }}</td><td>{{ $e->admin_email }}</td><td>{{ $e->event }}</td><td>{{ $e->actor_type }}</td><td>{{ $e->ip }}</td></tr>
            @endforeach
        </tbody></table></div>
    </div>
@endsection
