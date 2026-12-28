{{--
    The vendor form, plus the version this form was opened at: a form left open while a colleague
    approved or rejected the request is refused instead of writing the old status back.

    The receipt is shown above the form, read-only and from the private disk: staff approve here,
    and the vendor's image field can only link the public one (receipt_image is hide_edit).
--}}
@php
    // The customer list leaves deleted accounts out, so theirs showed nobody selected.
    if (isset($row) && $row->users_id && !$row->users) {
        \App\Support\DeletedCustomer::name([$row]);
        $extra_variables['users'] = $extra_variables['users']->concat(array_filter([$row->users]));
    }
@endphp
@extends('cms::pages/cms-page/form')

@section('dashboard-content')
    @if (isset($row))
        <div class="card p-4 mx-2 mx-sm-5 mb-4">
            @if (request()->get('admin')['cms_pages']['credits-transfer']['permissions']['read'])
                @include('cms::pages/credits-transfer/_receipt', ['row' => $row])
            @else
                <p class="font-weight-bold mb-3">Receipt Image</p>
                <p class="m-0">Your role needs the Read right on this page to see the receipt.</p>
            @endif
        </div>
    @endif
    @parent
    @if (isset($row))
        @include('cms::pages/_partials/record-version', ['model' => \App\CreditsTransfer::class, 'id' => $row['id']])
    @endif
@endsection
