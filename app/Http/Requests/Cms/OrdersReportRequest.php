<?php

namespace App\Http\Requests\Cms;

use App\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Typed, bounded inputs for the sales report. The vendor list filters (custom_validation /
 * custom_search) are refused outright: SanitizeCmsListFilters does not look at custom pages'
 * fields, and the vendor search ORs past every filter, so neither could be trusted here.
 */
class OrdersReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'custom_validation' => ['prohibited'],
            'custom_search' => ['prohibited'],
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'statuses' => ['nullable', 'array', 'max:3'],
            'statuses.*' => ['integer', Rule::in([Order::STATUS_APPROVED, Order::STATUS_REJECTED, Order::STATUS_PENDING])],
            'users' => ['nullable', 'array', 'max:200'],
            'users.*' => ['integer', 'min:1'],
            'variations' => ['nullable', 'array', 'max:500'],
            'variations.*' => ['integer', 'min:1'],
            'sources' => ['nullable', 'array', 'max:2'],
            'sources.*' => [Rule::in(['storefront', 'api'])],
            'include_deleted' => ['nullable', 'boolean'],
            'lbp_rate' => ['nullable', 'numeric', 'gt:0', 'max:100000000'],
        ];
    }

    /** Also run by the on-page preview, which validates its own input. */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->has('from') || $validator->errors()->has('to')) {
                return;
            }
            $period = $validator->getData();
            $days = \Carbon\Carbon::parse($period['from'])->diffInDays(\Carbon\Carbon::parse($period['to'])) + 1;
            $max = (int) config('reports.orders.max_days', 366);
            if ($days > $max) {
                $validator->errors()->add('to', "A report can cover at most {$max} days; pick a shorter period.");
            }
        });
    }

    /**
     * An Orders-list query string → report parameters. Only the three id filters the list offers
     * are carried; the search box is not (its OR semantics cannot be reproduced honestly).
     */
    public static function fromListFilters(array $query): array
    {
        $map = ['statuses_id' => 'statuses', 'users_id' => 'users', 'product_variation_id' => 'variations'];
        $out = [];
        foreach ((array) ($query['custom_validation'] ?? []) as $filter) {
            $value = is_array($filter) ? ($filter['value'] ?? null) : null;
            $field = is_array($value) ? ($value[0] ?? null) : null;
            if (!is_string($field) || !isset($map[$field])) {
                continue;
            }
            foreach ((array) ($value[1] ?? []) as $id) {
                if (is_scalar($id) && ctype_digit((string) $id) && (int) $id > 0) {
                    $out[$map[$field]][] = (int) $id;
                }
            }
        }

        return $out;
    }
}
