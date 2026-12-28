@php
    $filters = [];
    foreach ($page_fields as $field) {
        if ($field['form_field'] == 'select' || $field['form_field'] == 'select multiple') {
            $filters[] = $field;
        }
    }
@endphp

@php
    \App\Support\DeletedCustomer::name($rows);
@endphp
@extends('cms::layouts/dashboard')

@section('breadcrumb')
    <ul class="breadcrumbs list-inline font-weight-bold text-uppercase m-0">
        <li>{{ $page['display_name_plural'] }}</li>
    </ul>
@endsection

@section('dashboard-content')
    <div class="card mx-lg-5 mx-2 py-4">
        <div class="actions">
            {{-- No super-admin bypass here: orders are never created in the CMS (routes/cms.php
                 refuses /orders/create — an order made here has no payment behind it). --}}
            @if ($page['add'])
                @if (request()->get('admin')['cms_pages'][$page['route']]['permissions']['add'])
                    <a href="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route'] . '/create') }}"
                        class="btn btn-primary btn-sm {{ $page['add'] ? '' : 'opacity-half' }}">Add</a>
                @endif
            @endif
            @if ($page['order_display'])
                <a href="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route'] . '/order') }}"
                    class="btn btn-secondary btn-sm">Order</a>
            @endif
            @if ($page['delete'] || !request()->get('admin')['admin_role_id'])
                @if (request()->get('admin')['cms_pages'][$page['route']]['permissions']['delete'])
                    <form method="post" action="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route'] . '/') }}"
                        class="d-block d-md-inline-block bulk-delete {{ $page['delete'] ? '' : 'opacity-half' }}"
                        onsubmit="return confirm('Are you sure?')">
                        @csrf
                        <input type="hidden" name="_method" value="DELETE">
                        <button type="submit" class="btn btn-danger btn-sm w-100">Bulk Delete</button>
                    </form>
                @endif
            @endif

            {{-- Deleting here only marks the row deleted and hides it — the money that moved
                 through it stays on record, and it keeps holding the foreign keys that stop a
                 product variation from being deleted. This is where it went. --}}
            @if (isset(request()->get('admin')['cms_pages']['deleted-records']))
                <a href="{{ url(config('hellotree.cms_route_prefix') . '/deleted-records') }}"
                    class="btn btn-outline-secondary btn-sm">Deleted records</a>
            @endif

            {{-- Sales report (print / PDF / CSV). Carries only the id filters; the report validates them itself. --}}
            @if (!empty(request()->get('admin')['cms_pages']['orders-report']['permissions']['browse']) || !request()->get('admin')['admin_role_id'])
                <a href="{{ url(config('hellotree.cms_route_prefix') . '/orders-report?' . http_build_query(\App\Http\Requests\Cms\OrdersReportRequest::fromListFilters(request()->query()))) }}"
                    class="btn btn-outline-primary btn-sm">Print / export</a>
            @endif

            {{-- Bulk approve/reject. Routes through the same credit logic as editing a
                 single order, so refunds, re-debits and supplier fulfillment all still
                 happen. --}}
            @include('cms::pages/_partials/bulk-status', [
                'bulkStatusUrl' => url(config('hellotree.cms_route_prefix') . '/orders/bulk-status'),
                'bulkNotifyToggle' => true,
                'bulkReasonField' => true,
                'bulkStatuses' => [
                    \App\Order::STATUS_APPROVED => 'Approved',
                    \App\Order::STATUS_REJECTED => 'Rejected',
                    \App\Order::STATUS_PENDING => 'Pending',
                ],
            ])
        </div>
        @if ($page['server_side_pagination'])
            <div class="row no-gutters">
                <div class="col-md">
                    <div class="server-showing-number-wrapper">
                        <form>
                            @if (request('custom_validation'))
                                @foreach (request('custom_validation') as $i => $validation)
                                    @if (isset($validation['value'][1]) && $validation['value'][1])
                                        <input type="hidden" name="custom_validation[{{ $i }}][constraint]"
                                            value="{{ $validation['constraint'] }}">
                                        <input type="hidden" name="custom_validation[{{ $i }}][value][0]"
                                            value="{{ $validation['value'][0] }}">
                                        @foreach ($validation['value'][1] as $value)
                                            <input type="hidden" name="custom_validation[{{ $i }}][value][1][]"
                                                value="{{ $value }}">
                                        @endforeach
                                    @endif
                                @endforeach
                            @endif
                            <label>
                                Show
                                <select name="per_page" class="select2-width-auto px-4">
                                    <option value="10" {{ request('per_page') == 10 ? 'selected' : '' }}>10</option>
                                    <option value="25" {{ request('per_page') == 25 ? 'selected' : '' }}>25</option>
                                    <option value="50" {{ request('per_page') == 50 ? 'selected' : '' }}>50</option>
                                    <option value="100" {{ request('per_page') == 100 ? 'selected' : '' }}>100</option>
                                </select>
                                entries
                            </label>
                        </form>
                    </div>
                </div>
                <div class="col-md-auto px-md-0">
                    <form class="server-search-wrapper">
                        <label>
                            Search:
                            <input type="search" name="custom_search" value="{{ request('custom_search') }}">
                        </label>
                    </form>
                </div>
                <div class="col-md-auto">
                    <label class="filter-wrapper">
                        @if (count($filters))
                            <i class="fa fa-filter ml-3"></i>
                        @endif
                    </label>
                </div>
            </div>
        @endif

        <div class="col-md-auto" style="padding-left:30px;">
            <label style="font-weight:700">
                <?php $total_profit = \App\Http\Controllers\Cms\OrdersController::calculateTotalProfit(); ?>
                {{-- null means the figure could not be computed. Showing "0.00" there
                     would be indistinguishable from a real zero and is worse than
                     admitting the number is missing (the cause is in laravel.log). --}}
                Total Profit :
                @if (is_null($total_profit))
                    <span class="text-danger" style="font-weight:700" title="See storage/logs/laravel.log">unavailable</span>
                @else
                    <span class="text-success" style="font-weight:700">{{ number_format($total_profit, 2) }} $</span>
                @endif
            </label>
        </div>
        <div
            class="datatable-wrapper {{ $page['server_side_pagination'] ? 'table-responsive' : '' }} {{ count($filters) ? 'has-filters' : '' }}">
            <table
                class="{{ $page['server_side_pagination'] ? 'table' : 'datatable' }} {{ $page['with_export'] ? '' : 'no-export' }}">
                <thead>
                    <tr>
                        <th>
                            <label class="checkbox-wrapper check-all">
                                <input type="checkbox">
                                <div></div>
                            </label>
                        </th>
                        <th>#</th>
                        @foreach ($page_fields as $field)
                            @if (
                                $field['form_field'] == 'password' ||
                                    $field['form_field'] == 'password with confirmation' ||
                                    (isset($field['hide_index']) && $field['hide_index']))
                                @continue
                            @else
                                @php
                                    $appends_to_sort_query = '?';

                                    if (request('per_page')) {
                                        $appends_to_sort_query .= 'per_page=' . (int) request('per_page') . '&';
                                    }
                                    if (request('custom_search')) {
                                        $appends_to_sort_query .= 'custom_search=' . rawurlencode(request('custom_search')) . '&';
                                    }

                                    $appends_to_sort_query .= 'sort_by=' . $field['name'] . '&';

                                    if (request('sort_by') == $field['name']) {
                                        $appends_to_sort_query .=
                                            'sort_by_direction=' .
                                            (request('sort_by_direction') == 'asc' ? 'desc' : 'asc') .
                                            '&';
                                    } else {
                                        $appends_to_sort_query .= 'sort_by_direction=asc&';
                                    }
                                @endphp
                                <th>
                                    <a
                                        {!! $page['server_side_pagination'] && \App\Support\CmsListSort::offers($field)
                                            ? 'href="' . url(config('hellotree.cms_route_prefix') . '/' . $page['route'] . $appends_to_sort_query) . '"'
                                            : '' !!}>{{ str_replace(['_id', '_'], ['', ' '], $field['name']) }}</a>
                                    @if ($page['server_side_pagination'])
                                        <div
                                            class="{{ \App\Support\CmsListSort::offers($field) ? 'sort-arrows' : '' }} position-relative d-inline {{ request('sort_by') == $field['name'] ? request('sort_by_direction') : '' }}">
                                        </div>
                                    @endif
                                </th>
                            @endif
                        @endforeach
                        @if (isset($rows[0]) && isset($rows[0]['cms_draft_flag']))
                            <th>
                                Record Status
                            </th>
                        @endif
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td>
                                <label class="checkbox-wrapper delete-checkbox">
                                    <input type="checkbox" value="{{ $row['id'] }}">
                                    <div></div>
                                </label>
                            </td>
                            <td>
                                {{ $row['id'] }}
                            </td>
                            @foreach ($page_fields as $field)
                                @if (
                                    $field['form_field'] == 'password' ||
                                        $field['form_field'] == 'password with confirmation' ||
                                        (isset($field['hide_index']) && $field['hide_index']))
                                    @continue
                                @elseif ($field['form_field'] == 'image')
                                    <td>
                                        @if ($row[$field['name']])
                                            <img src="{{ Storage::url($row[$field['name']]) }}" class="img-thumbnail">
                                        @endif
                                    </td>
                                @elseif ($field['form_field'] == 'multiple images')
                                    <td>
                                        @if ($row[$field['name']])
                                            @php
                                                $files = json_decode($row[$field['name']]);
                                            @endphp
                                            @foreach ($files as $file)
                                                <img src="{{ Storage::url($file) }}" class="img-thumbnail multiple-image">
                                            @endforeach
                                        @endif
                                    </td>
                                @elseif ($field['form_field'] == 'file')
                                    <td>
                                        @if ($row[$field['name']])
                                            <a href="{{ Storage::url($row[$field['name']]) }}" target="_blank"><i
                                                    class="fa fa-file" aria-hidden="true"></i></a>
                                            <p style="font-size: 0;">{{ Storage::url($row[$field['name']]) }}</p>
                                        @endif
                                    </td>
                                @elseif ($field['form_field'] == 'textarea')
                                    <td>
                                        <div class="max-lines">{{ $row[$field['name']] }}</div>
                                    </td>
                                @elseif ($field['form_field'] == 'rich-textbox')
                                    <td>
                                        <div class="max-lines">{{ strip_tags($row[$field['name']]) }}</div>
                                    </td>
                                @elseif ($field['form_field'] == 'select')
                                    <td>
                                        @if ($row[str_replace('_id', '', $field['name'])])
                                            @if ($field['name'] == 'statuses_id' && $row['statuses_id'] == 1)
                                                <div class="d-flex align-items-center">
                                                    <span>
                                                        <i class="fa fa-check text-success" style="font-size: 1.5em;"></i>
                                                    </span>
                                                </div>
                                            @elseif ($field['name'] == 'statuses_id' && $row['statuses_id'] == 2)
                                                <div class="d-flex align-items-center">
                                                    <span>
                                                        <i class="fa fa-times text-danger" style="font-size: 1.5em;"></i>
                                                    </span>
                                                </div>
                                            @elseif ($field['name'] == 'statuses_id' && $row['statuses_id'] == 3)
                                                <div class="d-flex align-items-center">
                                                    <span>
                                                        <i class="fa fa-exclamation-circle text-warning"
                                                            style="font-size: 1.5em;"></i>
                                                    </span>
                                                </div>
                                            @else
                                                <a
                                                    href="{{ url(config('hellotree.cms_route_prefix') . '/' . str_replace('_', '-', $field['form_field_additionals_1']) . '/' . $row[$field['name']]) }}">
                                                    {{ strip_tags($row[str_replace('_id', '', $field['name'])][$field['form_field_additionals_2']]) }}
                                                </a>
                                                @if ($field['name'] === 'product_variation_id' && ($cents = \App\Services\Orders\RecipientInputs::amountCents($row->recipient_inputs)))
                                                    {{-- A custom credit amount: the variation name alone does not say how much. --}}
                                                    <div class="text-muted">Amount: ${{ \App\Services\Orders\AmountPricing::format($cents) }}</div>
                                                @endif
                                            @endif
                                        @endif

                                    </td>
                                @elseif ($field['form_field'] == 'select multiple')
                                    <td>
                                        @foreach ($row[str_replace('_id', '', $field['name'])] as $i => $pivot)
                                            {{ $i ? ', ' : '' }}
                                            <a
                                                href="{{ url(config('hellotree.cms_route_prefix') . '/' . str_replace('_', '-', $field['form_field_additionals_1']) . '/' . $pivot->id) }}">
                                                {{ $pivot[$field['form_field_additionals_2']] }}
                                            </a>
                                        @endforeach
                                    </td>
                                @elseif ($field['form_field'] == 'checkbox')
                                    <td>
                                        @if ($row[$field['name']])
                                            <i class="fa fa-check" aria-hidden="true"></i>
                                        @else
                                            <i class="fa fa-times" aria-hidden="true"></i>
                                        @endif
                                    </td>
                                @elseif ($field['form_field'] == 'time')
                                    <td>
                                        {{ date('h:i A', strtotime($row[$field['name']])) }}
                                    </td>
                                @elseif ($field['form_field'] == 'map coordinates')
                                    <td>
                                        @if ($row[$field['name']])
                                            <a target="_blank"
                                                href="https://www.google.com/maps/search/?api=1&query={{ $row[$field['name']] }}"><i
                                                    class="fa fa-map-marker" aria-hidden="true"></i></a>
                                        @endif
                                    </td>
                                @elseif ($field['form_field'] == 'color picker')
                                    <td>
                                        <div class="d-flex align-items-center">
                                            <div class="mr-1 rounded"
                                                style="width: 22px; height: 22px; background-color: {{ $row[$field['name']] }}">
                                            </div>
                                            <span>{{ $row[$field['name']] }}</span>
                                        </div>
                                    </td>
                                @else
                                    <td>{{ $row[$field['name']] }}</td>
                                @endif
                            @endforeach
                            @if (isset($rows[0]) && isset($rows[0]['cms_draft_flag']))
                                <td>
                                    {{ $row->cms_draft_flag == 1 ? 'Draft' : 'Active' }}
                                </td>
                            @endif
                            <td class="actions-wrapper text-right">
                                @if ($page['show'] || !request()->get('admin')['admin_role_id'])
                                    @if (request()->get('admin')['cms_pages'][$page['route']]['permissions']['read'])
                                        <a href="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route'] . '/' . $row['id']) }}"
                                            class="btn btn-secondary btn-sm {{ $page['show'] ? '' : 'opacity-half' }} mb-2">View</a>
                                    @endif
                                @endif
                                @if ($page['edit'] || !request()->get('admin')['admin_role_id'])
                                    @if (request()->get('admin')['cms_pages'][$page['route']]['permissions']['edit'])
                                        <a href="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route'] . '/' . $row['id'] . '/edit' . $appends_to_query) }}"
                                            class="btn btn-primary btn-sm {{ $page['edit'] ? '' : 'opacity-half' }} mb-2">Edit</a>
                                    @endif
                                @endif
                                @if ($page['delete'] || !request()->get('admin')['admin_role_id'])
                                    @if (request()->get('admin')['cms_pages'][$page['route']]['permissions']['delete'])
                                        <form class="row-delete d-inline-block {{ $page['delete'] ? '' : 'opacity-half' }}"
                                            method="post"
                                            action="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route'] . '/' . $row['id'] . $appends_to_query) }}"
                                            onsubmit="return confirm('Are you sure?')">
                                            @csrf
                                            <input type="hidden" name="_method" value="DELETE">
                                            <button class="btn btn-danger btn-sm mb-2">Delete</button>
                                        </form>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if ($page['server_side_pagination'])
                <div class="row no-gutters">
                    <div class="col-lg-6">
                        <div class="server-pagination-numbers">
                            @php
                                $last_item_in_page = $rows->perPage() * $rows->currentPage();
                                $first_item_in_page = $last_item_in_page - ($rows->perPage() - 1);
                            @endphp
                            Showing {{ $first_item_in_page }} to
                            {{ $last_item_in_page > $rows->total() ? $rows->total() : $last_item_in_page }} of
                            {{ $rows->total() }} entries
                        </div>
                    </div>
                    <div class="col-lg-6">
                        {{ $rows->onEachSide(1)->appends($_GET)->links() }}
                    </div>
                </div>
            @endif

        </div>
    </div>

    <div class="popup filter-popup overflow-auto">
        <div class="h-100 container">
            <div class="row justify-content-center align-items-center h-100">
                <div class="col-lg-6">
                    <div class="card my-0 px-4 py-3">
                        <div class="d-flex mb-3">
                            <p class="font-weight-bold flex-grow-1">FILTER:</p>
                            <i class="fa fa-times close-popup"></i>
                        </div>
                        <form>
                            <input type="hidden" name="per_page" value="{{ request('per_page') }}">
                            @foreach ($filters as $i => $filter)
                                <input type="hidden" name="custom_validation[{{ $i }}][constraint]"
                                    value="{{ $filter['form_field'] == 'select multiple' ? 'whereHas' : 'whereIn' }}">
                                <input type="hidden" name="custom_validation[{{ $i }}][table]"
                                    value="{{ $filter['form_field_additionals_1'] }}">
                                <input type="hidden" name="custom_validation[{{ $i }}][value][0]"
                                    value="{{ $filter['name'] }}">
                                @include('cms::/components/form-fields/select-multiple', [
                                    'label' => ucwords(str_replace('_', ' ', $filter['form_field_additionals_1'])),
                                    'name' => 'custom_validation[' . $i . '][value][1]',
                                    'options' => $extra_variables[$filter['form_field_additionals_1']],
                                    'store_column' => 'id',
                                    'display_column' => $filter['form_field_additionals_2'],
                                    'value' =>
                                        isset(request('custom_validation')[$i]['value'][1]) &&
                                        request('custom_validation')[$i]['value'][1]
                                            ? request('custom_validation')[$i]['value'][1]
                                            : '',
                                    'required' => false,
                                    'description' => '',
                                    'locale' => 'en',
                                ])
                            @endforeach
                            <div class="text-right">
                                <a href="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route']) }}"
                                    class="btn btn-secondary btn-sm">Clear</a>
                                <button class="btn btn-primary btn-sm">Submit</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>

@endsection
