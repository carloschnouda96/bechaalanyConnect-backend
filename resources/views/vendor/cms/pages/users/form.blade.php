{{-- The vendor form, plus the version it was opened at: an old form must not hand back a price tier or API access. --}}
@extends('cms::pages/cms-page/form')

@section('dashboard-content')
    @parent
    @if (isset($row))
        @include('cms::pages/_partials/record-version', ['model' => \App\User::class, 'id' => $row['id']])
    @endif
@endsection
