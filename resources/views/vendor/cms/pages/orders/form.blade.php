{{--
    The vendor form, plus what the customer asked for: `recipient_inputs` is read-only and hidden
    on the form, but for a custom credit amount it decides what the supplier is asked to send, so
    staff must see it before approving.
--}}
@extends('cms::pages/cms-page/form')

@section('dashboard-content')
    @if (isset($row) && !empty($row->recipient_inputs))
        <div class="alert alert-info mx-lg-5 mx-2 mt-4 mb-0">
            <strong>Customer's request:</strong>
            @foreach (\App\Services\Orders\RecipientInputs::displayLines($row) as $line)
                <span class="mr-3">{{ $line['label'] }}: {{ $line['value'] }}</span>
            @endforeach
        </div>
    @endif
    @parent
@endsection
