{{--
    "Who can see this" card on the product edit page: which user types may see the product and
    each of its variations. Data: $editor['visibility'] from Cms\ProductEditorController::edit().
    Saves with PUT /products/{id}/visibility through App\Services\Catalog\CatalogVisibility.

    No restriction = everyone (the default). A restriction is an allow-list: tick "Guests & no
    type" for visitors who are not signed in and customers without a user type, and each user
    type that may see it. To hide something from everyone, switch it off with Active instead.

    Rendered after the product <form>, never inside it: HTML forms cannot nest.
--}}
@php
    $prefix = config('hellotree.cms_route_prefix');
    $product = $editor['product'];
    $vis = $editor['visibility'];
    $typeNames = $vis['type_names'];
    $userTypes = $editor['user_types'];

    $subjects = collect([['key' => 'product', 'label' => 'This product', 'audience' => $vis['product'], 'name' => 'audience[product]']])
        ->merge($editor['rows']->map(fn ($r) => [
            'key' => 'variation-' . $r['id'],
            'label' => $r['name'],
            'audience' => $vis['variations'][$r['id']] ?? null,
            'name' => 'audience[variation][' . $r['id'] . ']',
        ]));
@endphp

<div class="card mx-2 mx-sm-5 py-4 px-4 mb-4" id="visibility">
    <p class="font-weight-bold text-uppercase mb-2">Who can see this</p>
    <p class="text-muted">
        By default everyone sees every product and variation. Restrict one to the user types that should
        see it (for example shop owners only). A variation is only as visible as its product. The storefront
        and the reseller API both follow this, and an order for something hidden from a customer is refused.
    </p>

    @if ($errors->has('audience'))
        <div class="alert alert-danger">{{ $errors->first('audience') }}</div>
    @endif

    <form method="post" action="{{ url($prefix . '/products/' . $product->id . '/visibility') }}">
        @csrf
        <input type="hidden" name="_method" value="PUT">
        <input type="hidden" name="audience[_]" value="1">

        <div class="table-responsive">
            <table class="table table-sm mb-2">
                <thead>
                    <tr>
                        <th>Applies to</th>
                        <th>Visible to</th>
                        <th>Only these</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($subjects as $subject)
                        @php $audience = $subject['audience']; $only = $audience !== null; @endphp
                        <tr class="vis-row">
                            <td class="align-middle">
                                <strong>{{ $subject['label'] }}</strong>
                                @if ($only && empty($audience['public']) && empty($audience['types']))
                                    <span class="badge badge-danger">nobody</span>
                                @endif
                            </td>
                            <td class="align-middle" style="min-width: 160px;">
                                <select class="form-control form-control-sm regular-select vis-mode" name="{{ $subject['name'] }}[mode]">
                                    <option value="everyone" @selected(!$only)>Everyone</option>
                                    <option value="only" @selected($only)>Only…</option>
                                </select>
                            </td>
                            <td class="align-middle">
                                <div class="vis-choices" @if (!$only) style="display:none" @endif>
                                    <label class="mr-3 mb-0">
                                        <input type="checkbox" name="{{ $subject['name'] }}[public]" value="1" @checked($only && !empty($audience['public']))>
                                        Guests &amp; no user type
                                    </label>
                                    @foreach ($userTypes as $type)
                                        <label class="mr-3 mb-0">
                                            <input type="checkbox" name="{{ $subject['name'] }}[types][]" value="{{ $type['id'] }}" @checked($only && in_array($type['id'], $audience['types'] ?? [], true))>
                                            {{ $type['title'] }}
                                        </label>
                                    @endforeach
                                </div>
                                @unless ($only)
                                    <span class="text-muted vis-everyone">Everyone</span>
                                @endunless
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <button type="submit" class="btn btn-primary">Save visibility</button>
    </form>
</div>

<script>
    document.querySelectorAll('#visibility .vis-row').forEach(function (row) {
        var mode = row.querySelector('.vis-mode');
        var choices = row.querySelector('.vis-choices');
        var everyone = row.querySelector('.vis-everyone');
        function sync() {
            var only = mode.value === 'only';
            choices.style.display = only ? '' : 'none';
            if (everyone) everyone.style.display = only ? 'none' : '';
        }
        mode.addEventListener('change', sync);
        sync();
    });
</script>
