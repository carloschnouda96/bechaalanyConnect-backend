{{--
    Posts the version of the record this form was opened at (App\Support\CmsRecordVersion).
    The vendor form has no slot inside its <form>, so the field is added once the page has
    loaded. Usage: @include('cms::pages/_partials/record-version', ['model' => \App\Order::class, 'id' => $row['id']])
--}}
@php
    $versioned = $model::withoutGlobalScope('cms_draft_flag')->find($id);
@endphp
@if ($versioned)
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            var form = document.querySelector('#content form[ajax], form[ajax]');
            if (!form || form.querySelector('input[name="{{ \App\Support\CmsRecordVersion::FIELD }}"]')) {
                return;
            }
            var field = document.createElement('input');
            field.type = 'hidden';
            field.name = @json(\App\Support\CmsRecordVersion::FIELD);
            field.value = @json(\App\Support\CmsRecordVersion::of($versioned));
            form.appendChild(field);
        });
    </script>
@endif
