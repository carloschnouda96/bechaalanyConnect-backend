{{-- Published copy of the vendor cms-page/order template. Two changes. The order is posted as one JSON field to Cms\ListOrderController instead of one input per row, because PHP drops everything after max_input_vars (1000). And the text branch prints the name with an escaped echo. It was a raw echo, and these names come from supplier feeds, so a feed could put script on this page in an admin's session. Keep both if the vendor template is ever re-copied. --}}
@extends('cms::/layouts/dashboard')

@section('breadcrumb')
	<ul class="breadcrumbs list-inline font-weight-bold text-uppercase m-0">
		<li><a href="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route']) }}">{{ $page['display_name_plural'] }}</a></li>
		<li>order</li>
	</ul>
@endsection

@section('dashboard-content')

	<div class="card p-4 mx-2 mx-sm-5">
		@if (count($rows))
			<form method="post" id="order-form" action="{{ url(config('hellotree.cms_route_prefix') . '/' . $page['route'] . '/order/positions') }}">
                @method('put')
				@csrf
				<input type="hidden" name="positions">
				@error('positions')
					<div class="alert alert-danger">{{ $message }}</div>
				@enderror
				<ul class="sortable list-inline m-0">
					@foreach($rows as $row)
						<li class="sortable-row d-block bg-white border px-3 py-2 mb-2" data-id="{{ $row['id'] }}">
                            @php
                                $order_field = null;
                                foreach($page_fields as $field) {
                                    if ($field['name'] == $page['order_display']) {
                                        $order_field = $field;
                                        break;
                                    }
                                }

                                if (!$order_field) {
                                    foreach($page_translatable_fields as $field) {
                                        if ($field['name'] == $page['order_display']) {
                                            $order_field = $field;
                                            break;
                                        }
                                    }
                                }
                            @endphp
                            @if ($order_field)
                                @if ($order_field['name'] == $page['order_display'])
                                    @if ($order_field['form_field'] == 'image')
                                        <img src="{{ Storage::url($row[$page['order_display']]) }}">
                                    @elseif ($order_field['form_field'] == 'select')
                                        {{ $row[str_replace('_id', '', $order_field['name'])][$order_field['form_field_additionals_2']] }}
                                    @elseif ($order_field['form_field'] == 'select multiple')
                                        @foreach($row[$order_field['form_field_additionals_1']] as $i => $second_table_row)
                                            @if ($i) , @endif
                                            {{ $second_table_row[$order_field['form_field_additionals_2']] }}
                                        @endforeach
                                    @else
                                        {{ $row[$page['order_display']] }}
                                    @endif
                                @endif
                            @endif
						</li>
					@endforeach
				</ul>
				<div class="text-right">
					<button class="btn btn-sm btn-primary">Submit</button>
				</div>
			</form>
			<script>
				document.getElementById('order-form').addEventListener('submit', function () {
					var ids = Array.from(this.querySelectorAll('.sortable-row')).map(function (row) { return Number(row.dataset.id); });
					this.elements.positions.value = JSON.stringify(ids);
				});
			</script>
		@else
			<h5 class="text-center m-0 py-4">No record found for sorting</h5>
		@endif
	</div>

@endsection
