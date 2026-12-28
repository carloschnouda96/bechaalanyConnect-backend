{{-- Result of the last "Sync now" (SupplierHealthController::sync), shown once. --}}
@if (session('supplier_sync_output'))
    @php $sync = session('supplier_sync_output'); @endphp
    <div class="alert {{ !$sync['ok'] ? 'alert-danger' : (!empty($sync['warn']) || !empty($sync['skipped']) ? 'alert-warning' : 'alert-success') }} mx-lg-5 mx-2">
        @if (!empty($sync['skipped']))
        <strong>{{ ucfirst($sync['key']) }} sync is already running, so nothing was synced now.</strong> Wait for that run to finish.
        @else
        <strong>{{ ucfirst($sync['key']) }} sync {{ $sync['ok'] ? (!empty($sync['warn']) ? 'finished, but some rows were not imported' : 'finished') : 'failed' }}.</strong>
        @if ($sync['text'] !== '')
            <pre class="mb-0 mt-2" style="white-space: pre-wrap; font-size: 12px;">{{ $sync['text'] }}</pre>
        @endif
        @endif
    </div>
@endif
@if ($errors->has('sync'))
    <div class="alert alert-danger mx-lg-5 mx-2">{{ $errors->first('sync') }}</div>
@endif
