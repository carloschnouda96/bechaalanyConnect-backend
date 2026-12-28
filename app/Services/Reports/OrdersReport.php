<?php

namespace App\Services\Reports;

use App\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * The one query behind the sales report's preview, print, PDF and CSV, so the four cannot drift.
 *
 * - The period is by order date (`created_at`), in Beirut time, converted to UTC bounds.
 * - Money is summed in SQL (DECIMAL) and rounded once at output; PHP never accumulates floats.
 * - Totals count APPROVED orders only (rejected ones were refunded, pending ones are not sales).
 * - Profit is sales minus cost over the orders whose cost is KNOWN; the rest are counted apart,
 *   never folded in as 100% margin.
 * - Outer joins, so an order survives a hard-deleted variation or user.
 */
class OrdersReport
{
    public function __construct(public readonly array $criteria)
    {
    }

    /**
     * @param array $input validated: from, to (Y-m-d), statuses[], users[], variations[],
     *                     sources[], include_deleted, lbp_rate
     */
    public static function criteria(array $input): array
    {
        $ids = fn ($key) => array_values(array_unique(array_map('intval', (array) ($input[$key] ?? []))));

        return [
            'from' => (string) $input['from'],
            'to' => (string) $input['to'],
            'statuses' => $ids('statuses') ?: [Order::STATUS_APPROVED],
            'users' => $ids('users'),
            'variations' => $ids('variations'),
            'sources' => array_values(array_intersect((array) ($input['sources'] ?? []), ['storefront', 'api'])),
            'include_deleted' => (bool) ($input['include_deleted'] ?? false),
            'lbp_rate' => isset($input['lbp_rate']) && (float) $input['lbp_rate'] > 0 ? (float) $input['lbp_rate'] : null,
        ];
    }

    /**
     * UTC [start, end] of the period, taken as whole days in the reporting timezone. The end is
     * the second before the next day starts: endOfDay() stops an hour early on the night the
     * clocks go back, and the orders of that hour were in no report.
     */
    public function bounds(): array
    {
        $tz = config('reports.orders.timezone', 'Asia/Beirut');

        return [
            CarbonImmutable::parse($this->criteria['from'], $tz)->startOfDay()->utc(),
            CarbonImmutable::parse($this->criteria['to'], $tz)->addDay()->startOfDay()->utc()->subSecond(),
        ];
    }

    public function reference(int $adminId): string
    {
        return 'SR-' . now(config('reports.orders.timezone'))->format('Ymd-His') . '-' . $adminId;
    }

    /** Short fingerprint of the criteria, so two printouts of the same report can be matched. */
    public function fingerprint(): string
    {
        $c = $this->criteria;
        ksort($c);

        return substr(hash('sha256', json_encode($c)), 0, 12);
    }

    private function base(): Builder
    {
        [$start, $end] = $this->bounds();
        $c = $this->criteria;

        $q = DB::table('orders as o')
            ->leftJoin('users as u', 'u.id', '=', 'o.users_id')
            ->leftJoin('products_variations as pv', 'pv.id', '=', 'o.product_variation_id')
            ->leftJoin('statuses as s', 's.id', '=', 'o.statuses_id')
            ->where('o.cms_draft_flag', '!=', 1)
            ->whereBetween('o.created_at', [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')])
            ->whereIn('o.statuses_id', $c['statuses']);

        if (!$c['include_deleted']) {
            $q->whereNull('o.deleted_at');
        }
        if ($c['users']) {
            $q->whereIn('o.users_id', $c['users']);
        }
        if ($c['variations']) {
            $q->whereIn('o.product_variation_id', $c['variations']);
        }
        if ($c['sources']) {
            $q->whereIn('o.source', $c['sources']);
        }

        return $q;
    }

    /** Every matching order, oldest first, streamed so a long period never loads whole. */
    public function rows(): LazyCollection
    {
        return $this->base()
            ->leftJoin('products_translations as pt', fn ($j) => $j->on('pt.product_id', '=', 'pv.product_id')->where('pt.locale', '=', 'en'))
            ->leftJoin('products_variations_translations as pvt', fn ($j) => $j->on('pvt.products_variation_id', '=', 'pv.id')->where('pvt.locale', '=', 'en'))
            ->select([
                'o.id', 'o.created_at', 'o.quantity', 'o.total_price', 'o.cost_total', 'o.cost_source',
                'o.statuses_id', 'o.source', 'o.deleted_at', 'o.product_variation_id',
                's.title as status', 'u.username', 'u.business_name', 'u.email', 'u.phone_number', 'u.country',
                'pv.external_source as supplier', 'pv.unit_amount',
                'pt.name as product_name', 'pvt.name as variation_name',
            ])
            ->lazyById(500, 'o.id', 'id')
            ->map(fn ($r) => $this->present($r));
    }

    public function count(): int
    {
        return (int) $this->base()->count('o.id');
    }

    /**
     * Totals over APPROVED orders in the period, plus per-status counts for context.
     *
     * @return array<string, mixed> money as 3-dp strings
     */
    public function totals(): array
    {
        $approved = (clone $this->base())->where('o.statuses_id', Order::STATUS_APPROVED);

        $row = $approved->selectRaw(
            "COUNT(*) AS orders,
             COALESCE(SUM(o.total_price), 0) AS sales,
             COALESCE(SUM(o.cost_total), 0) AS cost,
             COALESCE(SUM(CASE WHEN o.cost_total IS NOT NULL THEN o.total_price - o.cost_total END), 0) AS profit,
             COALESCE(SUM(CASE WHEN o.cost_total IS NOT NULL THEN o.total_price END), 0) AS sales_with_cost,
             SUM(o.cost_source = 'estimated') AS estimated,
             SUM(o.cost_total IS NULL) AS unknown"
        )->first();

        $byStatus = $this->base()->groupBy('o.statuses_id', 's.title')
            ->selectRaw('o.statuses_id AS id, s.title AS title, COUNT(*) AS orders, COALESCE(SUM(o.total_price), 0) AS sales')
            ->orderBy('o.statuses_id')->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'title' => $r->title, 'orders' => (int) $r->orders, 'sales' => $this->money($r->sales)])
            ->all();

        $rate = $this->criteria['lbp_rate'];
        $totals = [
            'orders' => (int) $row->orders,
            'sales' => $this->money($row->sales),
            'cost' => $this->money($row->cost),
            'profit' => $this->money($row->profit),
            'sales_with_cost' => $this->money($row->sales_with_cost),
            'estimated' => (int) $row->estimated,
            'unknown' => (int) $row->unknown,
            'by_status' => $byStatus,
        ];
        if ($rate) {
            foreach (['sales', 'cost', 'profit'] as $k) {
                $totals[$k . '_lbp'] = number_format(round((float) $totals[$k] * $rate), 0, '.', ',');
            }
        }

        return $totals;
    }

    private function present(object $r): array
    {
        $created = CarbonImmutable::parse($r->created_at, 'UTC')->setTimezone(config('reports.orders.timezone'));
        $hasCost = $r->cost_total !== null;
        $profit = $hasCost ? bcsub((string) $r->total_price, (string) $r->cost_total, 6) : null;
        $rate = $this->criteria['lbp_rate'];

        return [
            'id' => (int) $r->id,
            'date' => $created->format('Y-m-d H:i'),
            'customer' => $r->business_name ?: ($r->username ?? ('(deleted user)')),
            'email' => $r->email,
            'phone' => $r->phone_number ? '+' . $r->phone_number : null,
            'country' => $r->country,
            'product' => $r->product_name ?: ($r->product_variation_id ? '(variation #' . $r->product_variation_id . ')' : '—'),
            'variation' => $r->variation_name ?: ($r->variation_name === null && $r->product_name === null && $r->product_variation_id ? '(deleted variation #' . $r->product_variation_id . ')' : ''),
            'supplier' => $r->supplier,
            'quantity' => (int) $r->quantity,
            'sale' => $this->money($r->total_price),
            'cost' => $hasCost ? $this->money($r->cost_total) : null,
            'cost_estimated' => $r->cost_source === 'estimated',
            'profit' => $profit === null ? null : $this->money($profit),
            'margin' => $hasCost && (float) $r->total_price > 0 ? number_format((float) $profit / (float) $r->total_price * 100, 1) : null,
            'status' => $r->status,
            'status_id' => (int) $r->statuses_id,
            'channel' => $r->source,
            'deleted' => $r->deleted_at !== null,
            'sale_lbp' => $rate ? number_format(round((float) $r->total_price * $rate), 0, '.', ',') : null,
        ];
    }

    /** A 3-dp money string. Display only: nothing here is ever written back. */
    private function money($value): string
    {
        return number_format((float) $value, 3, '.', '');
    }
}
