{{--
    The vendor form, plus the version this form was opened at: a form left open while a colleague
    approved or rejected the request is refused instead of writing the old status back.
--}}
@extends('cms::pages/cms-page/form')

@section('dashboard-content')
    @parent
    @if (isset($row))
        @include('cms::pages/_partials/record-version', ['model' => \App\CreditsTransfer::class, 'id' => $row['id']])
    @endif
@endsection
