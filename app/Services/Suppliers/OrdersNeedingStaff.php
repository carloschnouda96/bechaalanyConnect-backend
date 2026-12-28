<?php

namespace App\Services\Suppliers;

use App\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * Paid, approved orders that are pending at a supplier and will not settle by themselves, or
 * that the supplier refused and whose refund did not go through.
 *
 * Supplier health used to list only ids starting `parked-`. An order a connector flagged for a
 * person (a usharez job `stopped`, a split credit order with one part failed, a panel order left
 * `Partial`, a code order completed with no code) or one simply pending for days was on no list:
 * the only trace was one log line. This is the one definition, used by the page and by the alarm
 * the status poll raises.
 */
final class OrdersNeedingStaff
{
    public const REASON_PARKED = 'parked';
    public const REASON_FLAGGED = 'flagged';
    public const REASON_STUCK = 'stuck';
    public const REASON_UNREFUNDED = 'unrefunded';

    /** Hours after which an order still pending at its supplier is shown to staff. */
    public static function stuckAfterHours(): int
    {
        return max(1, (int) config('services.supplier_health.stuck_after_hours', 48));
    }

    public static function query(?string $source = null): Builder
    {
        return Order::query()
            ->where('orders.statuses_id', Order::STATUS_APPROVED)
            ->when($source !== null, fn (Builder $q) => $q->where('orders.external_source', $source))
            ->where(fn (Builder $q) => $q
                // Refused is refunded in the same breath, so Approved here means it was not.
                ->where('orders.external_status', SupplierOrderResult::FAILED)
                ->orWhere(fn (Builder $pending) => self::pendingTooLong($pending)));
    }

    private static function pendingTooLong(Builder $query): Builder
    {
        return $query
            ->where('orders.external_status', SupplierOrderResult::PENDING)
            ->where(function (Builder $q) {
                $q->where('orders.external_order_id', 'like', SupplierOrderResult::PARKED_ID_PREFIX . '%')
                    // From when it was sent: an order that waited days for approval is not
                    // stuck the minute it is approved. Orders sent before the column existed
                    // have no sent time and count from their order date, as before.
                    ->orWhereRaw('COALESCE(orders.supplier_sent_at, orders.created_at) < ?', [now()->subHours(self::stuckAfterHours())])
                    ->orWhere(fn (Builder $flag) => self::flagged($flag));
            });
    }

    /** Only the orders a connector (or the engine) flagged for a person. */
    public static function flagged(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            foreach (SupplierOrderResult::REVIEW_KEYS as $key) {
                $q->orWhereNotNull('orders.external_response->' . $key);
            }
        });
    }

    /** @return array{0: string, 1: string} [reason code, sentence for staff] */
    public static function reasonFor(Order $order): array
    {
        if ($order->external_status === SupplierOrderResult::FAILED) {
            return [self::REASON_UNREFUNDED, SupplierOrderFulfillment::heldForStaff($order)
                ? 'The supplier refused it and the customer has not been refunded for this order. Not done automatically, because they may have been credited by hand on the balance page. Reject the order to refund them; if they already had the money back, take the amount off again there.'
                : 'The supplier refused it and the customer has not been refunded yet. The refund is tried again every few minutes; rejecting the order also pays it.'];
        }

        $flag = SupplierOrderResult::reviewReason($order->external_response);

        if ($flag !== null) {
            return [self::REASON_FLAGGED, self::FLAG_TEXT[$flag] ?? 'The supplier\'s answer needs a person to read it.'];
        }

        if (str_starts_with((string) $order->external_order_id, SupplierOrderResult::PARKED_ID_PREFIX)) {
            return [self::REASON_PARKED, 'The request gave no definite answer, so it is not known whether the supplier has the order.'];
        }

        $since = $order->supplier_sent_at ? \Illuminate\Support\Carbon::parse($order->supplier_sent_at) : $order->created_at;
        $days = (int) floor(optional($since)->diffInHours(now()) / 24);

        return [self::REASON_STUCK, 'Still pending at the supplier after ' . ($days >= 1 ? $days . ' day(s)' : self::stuckAfterHours() . ' hours') . '.'];
    }

    private const FLAG_TEXT = [
        'completed_without_code' => 'The supplier says completed but sent no code to give the customer.',
        'partial' => 'The supplier delivered only part of the order and refunded us the rest.',
        'accepted_without_order_id' => 'The supplier accepted the purchase but named no order, so it cannot be followed.',
    ];
}
