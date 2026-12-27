<?php

namespace App\Services\Bycel;

use App\BycelPurchase;
use App\Order;
use App\Services\Suppliers\SupplierApiException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Durable record of every intent to buy from Bycel, and the sole writer of claims.
 *
 * The entire crash-safety argument for this connector rests on openIntent()
 * committing BEFORE any money-moving POST leaves the process. See the
 * create_bycel_purchases migration for the reasoning.
 */
class BycelPurchaseLedger
{
    public function findByOrderUuid(?string $uuid): ?BycelPurchase
    {
        if (!$uuid) {
            return null;
        }

        return BycelPurchase::where('order_uuid', $uuid)->first();
    }

    public function findOpenOlderThan(int $minutes, int $limit = 50)
    {
        return BycelPurchase::where('state', BycelPurchase::STATE_SENT)
            // From the last try: a retry keeps its row, and may be in flight right now.
            ->whereRaw('COALESCE(request_at, created_at) <= ?', [Carbon::now()->subMinutes($minutes)])
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Record the intent AND pre-write the order, in one committed transaction,
     * before the POST.
     *
     * Why the order pre-write lives here rather than in SupplierOrderFulfillment:
     * fulfill() only writes external_order_id AFTER placeOrder() returns
     * (SupplierOrderFulfillment.php:91). If the process dies between a successful
     * buy_voucher and that write, the order is left with external_order_id NULL —
     * and then
     *   - CheckSupplierOrdersCommand never polls it (it filters on
     *     external_status = 'pending'), so it is never reconciled; and
     *   - SupplierHealthController::retry() happily re-dispatches it, because it
     *     only refuses when external_order_id is filled — buying a SECOND voucher.
     * Writing both columns up front closes that window.
     */
    public function openIntent(
        Order $order,
        string $family,
        string $productId,
        array $snapshot,
        int $watermark,
        ?string $recipient = null
    ): BycelPurchase {
        // If a caller ever wraps fulfillment in a transaction, the intent row would
        // not be committed before the POST and this whole protection would silently
        // evaporate. Fail loudly instead, the way CreditLedger::record() does.
        if (DB::transactionLevel() !== 0) {
            throw new SupplierApiException(
                'Bycel purchases must not run inside a database transaction: the intent row '
                . 'must be committed before the supplier POST.'
            );
        }

        $uuid = (string) $order->external_order_uuid;
        if ($uuid === '') {
            throw new SupplierApiException('Bycel purchase requires orders.external_order_uuid to be set.');
        }

        return DB::transaction(fn () => $this->writeIntent($order, $family, $productId, $snapshot, $watermark, $recipient, $uuid));
    }

    protected function writeIntent(
        Order $order,
        string $family,
        string $productId,
        array $snapshot,
        int $watermark,
        ?string $recipient,
        string $uuid
    ): BycelPurchase {
        // Reading the catalog and the report took seconds since fulfill() checked the order, and
        // staff can have marked it delivered or rejected it meanwhile. Nothing is sent yet, so
        // stop here: the job's next try finds the order settled and ends.
        $stored = Order::withoutGlobalScope('cms_draft_flag')->whereKey($order->id)->lockForUpdate()
            ->first(['id', 'statuses_id', 'external_order_id', 'external_status']);
        if (!$stored
            || (int) $stored->statuses_id !== Order::STATUS_APPROVED
            || $stored->external_status === \App\Services\Suppliers\SupplierOrderResult::COMPLETED
            || !in_array($stored->external_order_id, [null, '', $family . ':' . $uuid], true)) {
            throw new SupplierApiException("Order #{$order->id} was settled while its Bycel purchase was being prepared: nothing was sent.");
        }

        // order_uuid is UNIQUE: a retry after a gate rejection re-opens that dead intent.
        $purchase = BycelPurchase::updateOrCreate(['order_uuid' => $uuid], [
            'order_id' => $order->id,
            'family' => $family,
            'product_id' => $productId,
            'recipient' => $recipient,
            'watermark_id' => $watermark,
            'state' => BycelPurchase::STATE_SENT,
            'snapshot' => $snapshot,
            'resolver_reason' => null,
            'request_at' => now(),
        ]);

        Order::withoutGlobalScope('cms_draft_flag')
            ->where('id', $order->id)
            ->update([
                'external_source' => 'bycel',
                'external_order_id' => $family . ':' . $uuid,
                'external_status' => \App\Services\Suppliers\SupplierOrderResult::PENDING,
            ]);

        // Keep the in-memory model consistent with what we just persisted.
        $order->external_source = 'bycel';
        $order->external_order_id = $family . ':' . $uuid;
        $order->external_status = \App\Services\Suppliers\SupplierOrderResult::PENDING;

        return $purchase;
    }

    /**
     * Undo openIntent()'s pre-write after a proven refusal, so a retry may send the order.
     * Only while the row still says what openIntent() wrote: staff can have marked the order
     * delivered during the request, and clearing that made the retry buy it again.
     */
    public function releaseOrder(Order $order, string $family): void
    {
        Order::withoutGlobalScope('cms_draft_flag')->withTrashed()
            ->whereKey($order->id)
            ->where('external_order_id', $family . ':' . $order->external_order_uuid)
            ->where('external_status', \App\Services\Suppliers\SupplierOrderResult::PENDING)
            ->update(['external_order_id' => null, 'external_status' => null]);

        $current = Order::withoutGlobalScope('cms_draft_flag')->withTrashed()->find($order->id);
        if ($current) {
            $order->setRawAttributes($current->getAttributes(), true);
        } else {
            $order->external_order_id = null;
            $order->external_status = null;
        }
    }

    /**
     * Bycel refused the request, so nothing was bought: close the purchase and release its order
     * for the next try, together. A poll between the two saw a dead purchase whose order was
     * still held, which reads as "refused for good", and refunded it. Order row first, as
     * everywhere.
     */
    public function refuse(Order $order, BycelPurchase $purchase, string $family, string $reason): void
    {
        DB::transaction(function () use ($order, $purchase, $family, $reason) {
            $this->releaseOrder($order, $family);
            $this->markFailed($purchase, $reason);
        });
    }

    public function recordResponse(BycelPurchase $purchase, string $result): void
    {
        $purchase->response_result = mb_substr($result, 0, 255);
        $purchase->response_at = now();
        $purchase->save();
    }

    /**
     * Attach a last_pin_report row to this intent.
     *
     * The UNIQUE index on merchant_purchase_id is the real guard: if the mutex
     * failed and two intents raced for the same row, the database rejects the
     * second. Degrading to "one order needs review" beats handing two customers the
     * same card.
     */
    public function claim(BycelPurchase $purchase, int $merchantPurchaseId, array $row): void
    {
        $pin = (string) ($row['PinCode'] ?? '');

        $payload = [
            'merchant_purchase_id' => $merchantPurchaseId,
            'state' => BycelPurchase::STATE_CLAIMED,
            'claimed_at' => now(),
            'report_row' => $this->redact($row),
            'serial' => isset($row['Serial']) ? mb_substr((string) $row['Serial'], 0, 64) : null,
            'pin_last4' => $pin !== '' ? mb_substr($pin, -4) : null,
            'pin_hash' => $pin !== '' ? hash('sha256', $pin) : null,
            'cost_lbp' => isset($row['PriceAfterDiscount_LBP']) && is_numeric($row['PriceAfterDiscount_LBP'])
                ? (float) $row['PriceAfterDiscount_LBP'] : null,
            'discount_percentage' => isset($row['DiscountPercentage']) && is_numeric($row['DiscountPercentage'])
                ? (float) $row['DiscountPercentage'] : null,
            'resolver_reason' => null,
        ];

        try {
            $affected = BycelPurchase::where('id', $purchase->id)
                ->whereNull('merchant_purchase_id')
                ->update($payload);
        } catch (QueryException $e) {
            // 23000 = integrity constraint violation (the UNIQUE index fired).
            if ((string) $e->getCode() === '23000') {
                throw new BycelClaimConflictException($merchantPurchaseId);
            }
            throw $e;
        }

        if ($affected === 0) {
            throw new BycelClaimConflictException($merchantPurchaseId);
        }

        $purchase->forceFill($payload);
    }

    public function markFailed(BycelPurchase $purchase, string $reason): void
    {
        $this->markState($purchase, BycelPurchase::STATE_FAILED, $reason);
    }

    /**
     * Park the intent for human review, keeping the candidate rows (PINs redacted)
     * so the CMS can show an admin what it could not decide between.
     */
    public function markDelivered(BycelPurchase $purchase): void
    {
        BycelPurchase::where('id', $purchase->id)
            ->where('state', BycelPurchase::STATE_SENT)
            ->update(['state' => BycelPurchase::STATE_DELIVERED]);
        $purchase->state = BycelPurchase::STATE_DELIVERED;
    }

    public function holdsClaim(BycelPurchase $purchase): bool
    {
        return BycelPurchase::whereKey($purchase->id)->whereNotNull('merchant_purchase_id')->exists();
    }

    public function markAmbiguous(BycelPurchase $purchase, array $candidates): void
    {
        $rows = [];
        $ids = [];
        foreach ($candidates as $row) {
            if (!is_array($row)) {
                continue;
            }
            $ids[] = $row['MerchantPurchaseId'] ?? null;
            $redacted = $this->redact($row);
            // Enough to recognise the card without exposing it.
            $redacted['PinLast4'] = isset($row['PinCode']) ? mb_substr((string) $row['PinCode'], -4) : null;
            $rows[] = $redacted;
        }

        // Conditional in SQL: a poll holding a stale copy must not undo a claim made meanwhile.
        BycelPurchase::whereKey($purchase->id)
            ->whereNull('merchant_purchase_id')
            ->whereIn('state', [BycelPurchase::STATE_SENT, BycelPurchase::STATE_AMBIGUOUS])
            ->update([
                'state' => BycelPurchase::STATE_AMBIGUOUS,
                'report_row' => json_encode(['candidates' => $rows]),
                'resolver_reason' => mb_substr('candidates: ' . implode(',', array_filter($ids)), 0, 191),
            ]);
        $purchase->refresh();
    }

    /** The candidate rows recorded when the claim was refused. */
    public function candidatesFor(BycelPurchase $purchase): array
    {
        $stored = is_array($purchase->report_row) ? $purchase->report_row : [];

        return is_array($stored['candidates'] ?? null) ? $stored['candidates'] : [];
    }

    public function markAbandoned(BycelPurchase $purchase, string $reason = 'abandoned by admin'): void
    {
        $this->markState($purchase, BycelPurchase::STATE_ABANDONED, $reason);
    }

    public function noteReason(BycelPurchase $purchase, string $reason): void
    {
        $purchase->resolver_reason = mb_substr($reason, 0, 191);
        $purchase->save();
    }

    /**
     * The watermark of the next intent recorded after this one. It closes the
     * search window: our purchase, if any, sits in (watermark_id, thisValue].
     * Null means no later intent exists yet, so the window is still open-ended.
     */
    public function hasAnyPurchase(): bool
    {
        // A refused purchase bought nothing, so it says nothing about the report being empty.
        return BycelPurchase::where('state', '!=', BycelPurchase::STATE_FAILED)->exists();
    }

    /**
     * An earlier purchase still waiting for its row. Report rows can lag, so a row above our
     * watermark may be that purchase's, and it cannot be told apart from ours.
     */
    public function hasOlderOpenIntent(BycelPurchase $purchase): bool
    {
        return BycelPurchase::where('id', '!=', $purchase->id)
            ->whereIn('state', [BycelPurchase::STATE_SENT, BycelPurchase::STATE_AMBIGUOUS])
            ->whereNull('merchant_purchase_id')
            // Not narrowed by product: rows are matched on price and face value, so another
            // product at the same price can own this row.
            ->where(function ($q) use ($purchase) {
                $q->where('request_at', '<', $purchase->request_at)
                    ->orWhere(function ($q) use ($purchase) {
                        $q->where('request_at', $purchase->request_at)->where('id', '<', $purchase->id);
                    });
            })
            ->exists();
    }

    public function nextWatermarkAfter(BycelPurchase $purchase): ?int
    {
        // Ordered by when the POST was made, not by id: a retried intent keeps its row
        // but moves later in the sequence. Equal timestamps fall back to id.
        $next = BycelPurchase::where('id', '!=', $purchase->id)
            ->where(function ($q) use ($purchase) {
                $q->where('request_at', '>', $purchase->request_at)
                    ->orWhere(function ($q) use ($purchase) {
                        $q->where('request_at', $purchase->request_at)->where('id', '>', $purchase->id);
                    });
            })
            ->orderBy('request_at')
            ->orderBy('id')
            ->value('watermark_id');

        return $next === null ? null : (int) $next;
    }

    /** @return int[] report rows already claimed by some intent. */
    public function claimedIds(int $above = 0): array
    {
        return BycelPurchase::whereNotNull('merchant_purchase_id')
            ->where('merchant_purchase_id', '>', $above)
            ->pluck('merchant_purchase_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * How many units of this product WE have bought today. Bycel's
     * MaxSalesQtyPerDay is shared with the merchant's own app, so this can
     * undercount — an upstream rejection is still handled cleanly as a refund.
     */
    public function soldToday(string $productId): int
    {
        return BycelPurchase::where('product_id', $productId)
            ->whereIn('state', [BycelPurchase::STATE_SENT, BycelPurchase::STATE_CLAIMED, BycelPurchase::STATE_AMBIGUOUS])
            ->where('created_at', '>=', Carbon::today())
            ->count();
    }

    private function markState(BycelPurchase $purchase, string $state, string $reason): void
    {
        $purchase->state = $state;
        $purchase->resolver_reason = mb_substr($reason, 0, 191);
        $purchase->save();
    }

    /** Never persist a second plaintext copy of a bearer instrument. */
    private function redact(array $row): array
    {
        if (isset($row['PinCode'])) {
            $row['PinCode'] = '***redacted***';
        }

        return $row;
    }
}
