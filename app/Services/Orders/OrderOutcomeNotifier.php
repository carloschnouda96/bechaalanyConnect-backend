<?php

namespace App\Services\Orders;

use App\Http\Controllers\NotificationController;
use App\Jobs\SendOrderOutcomeMailJob;
use App\Models\User;
use App\CreditLedgerEntry;
use App\Order;
use App\OrderCustomerNotification;
use App\Services\Reseller\OrderWebhooks;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The one place that says "this order is finished": delivered, or rejected.
 *
 * An admin approving a supplier order only hands it to the supplier, so the customer
 * is told when the supplier delivers (SupplierOrderFulfillment) and not at approval.
 * A manual product is delivered by the approval itself. Every path that finishes an
 * order calls delivered() or rejected() and nothing else sends these messages.
 *
 * Each call claims a row in order_customer_notifications (UNIQUE idempotency key), then
 * claims each channel on that row (reseller webhook, in-app notification, email) with a
 * conditional UPDATE, so a poll that runs twice, a retry or a double click repeats
 * nothing. The row's own notify_customer decides about customer messages, not a later
 * caller's argument, so an "admin chose not to notify" stays that way.
 *
 * Call it AFTER the status change has committed. It never takes a user or order lock
 * and never throws: the money is already settled, and a mail problem must not fail an
 * admin's save or a supplier poll.
 */
class OrderOutcomeNotifier
{
    public const TRIGGER_ADMIN_APPROVE = 'admin_approve';
    public const TRIGGER_ADMIN_REJECT = 'admin_reject';
    public const TRIGGER_SUPPLIER_COMPLETED = 'supplier_completed';
    public const TRIGGER_SUPPLIER_FAILED = 'supplier_failed';

    public function delivered(int $orderId, string $trigger, bool $notifyCustomer = true, ?int $adminId = null): void
    {
        $this->outcome(OrderCustomerNotification::KIND_DELIVERED, Order::STATUS_APPROVED, $orderId, $trigger, $notifyCustomer, $adminId);
    }

    public function rejected(int $orderId, string $trigger, bool $notifyCustomer = true, ?int $adminId = null): void
    {
        $this->outcome(OrderCustomerNotification::KIND_REJECTED, Order::STATUS_REJECTED, $orderId, $trigger, $notifyCustomer, $adminId);
    }

    /** A supplier order is one whose product comes from a registered supplier. */
    public static function isSupplierOrder(Order $order): bool
    {
        return filled($order->external_source)
            || \App\Services\Suppliers\SupplierOrderFulfillment::isExternal($order);
    }

    private function outcome(string $kind, int $requiredStatus, int $orderId, string $trigger, bool $notifyCustomer, ?int $adminId): void
    {
        try {
            $order = Order::withTrashed()->withoutGlobalScope('cms_draft_flag')->find($orderId);

            // Re-read, not trusted from the caller: a status that moved on again means
            // this message would now be wrong.
            if (!$order || (int) $order->statuses_id !== $requiredStatus) {
                return;
            }

            $row = $this->claimRow($order, $kind, $trigger, $notifyCustomer, $adminId);

            $this->sendWebhook($row, $orderId);

            if (!$row->notify_customer) {
                return;
            }

            $this->sendInApp($row, $order);
            $this->queueMail($row, $order);
        } catch (\Throwable $e) {
            Log::error('Order outcome notification failed', [
                'order_id' => $orderId,
                'kind' => $kind,
                'trigger' => $trigger,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Insert the ledger row, or load the one a concurrent caller already inserted. A
     * duplicate only means "this outcome has a row": which channels are still owed is
     * decided per channel below.
     */
    private function claimRow(Order $order, string $kind, string $trigger, bool $notifyCustomer, ?int $adminId): OrderCustomerNotification
    {
        // The number of rejections so far makes a later re-approval a new occurrence.
        $rejections = OrderCustomerNotification::where('order_id', $order->id)
            ->where('kind', OrderCustomerNotification::KIND_REJECTED)
            ->count();

        $number = $rejections;

        if ($kind === OrderCustomerNotification::KIND_REJECTED) {
            // One notice per real rejection, however many times this is called for it. Each
            // rejection that gave the money back wrote one refund to the ledger, so while the
            // refunds do not outnumber the notices, this rejection already has its row.
            $refunds = CreditLedgerEntry::where('source_type', Order::class)
                ->where('source_id', $order->id)
                ->whereIn('reason', [CreditLedgerEntry::REASON_ORDER_REFUND, CreditLedgerEntry::REASON_SUPPLIER_REFUND])
                ->count();

            $number = $rejections > 0 && $refunds <= $rejections ? $rejections : $rejections + 1;
        }

        $key = "order:{$order->id}:{$kind}:{$number}";

        try {
            return OrderCustomerNotification::create([
                'order_id' => $order->id,
                'kind' => $kind,
                'idempotency_key' => $key,
                'trigger' => $trigger,
                'notify_customer' => $notifyCustomer,
                'actor_admin_id' => $adminId,
            ]);
        } catch (QueryException $e) {
            if (!$this->isDuplicate($e)) {
                throw $e;
            }

            return OrderCustomerNotification::where('idempotency_key', $key)->firstOrFail();
        }
    }

    private function isDuplicate(QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    /** True only for the caller whose UPDATE actually set the column. */
    private function claim(OrderCustomerNotification $row, string $column): bool
    {
        return OrderCustomerNotification::where('id', $row->id)->whereNull($column)->update([$column => now()]) === 1;
    }

    private function sendWebhook(OrderCustomerNotification $row, int $orderId): void
    {
        if ($this->claim($row, 'webhook_queued_at')) {
            OrderWebhooks::orderFinalized($orderId);
        }
    }

    private function sendInApp(OrderCustomerNotification $row, Order $order): void
    {
        if (!$this->claim($row, 'in_app_at')) {
            return;
        }

        try {
            if ($row->trigger === self::TRIGGER_SUPPLIER_FAILED) {
                NotificationController::createOrderNotification($order->users_id, $order->id, $order->total_price, 'supplier_cancelled');

                return;
            }

            $delivered = $row->kind === OrderCustomerNotification::KIND_DELIVERED;

            NotificationController::createOrderStatusNotification(
                $order->users_id,
                $order->id,
                $delivered ? Order::STATUS_APPROVED : Order::STATUS_REJECTED,
                null,
                $order->total_price,
                $delivered ? 'notifications.order_completed' : null
            );
        } catch (\Throwable $e) {
            Log::error('Order status notification failed', ['order_id' => $order->id, 'exception' => $e]);
        }
    }

    private function queueMail(OrderCustomerNotification $row, Order $order): void
    {
        // An API order's channel is its webhook; the reseller's customers are not ours.
        if ($order->source === 'api') {
            return;
        }

        $user = User::find($order->users_id);

        if (!$user || blank($user->email)) {
            return;
        }

        if (!$this->claim($row, 'mail_queued_at')) {
            return;
        }

        try {
            SendOrderOutcomeMailJob::dispatch($row->id);
        } catch (\Throwable $e) {
            // mail_queued_at stays set and mailed_at stays NULL, which is exactly what
            // orders:outcome-mail:retry looks for.
            Log::error('Order outcome mail failed', ['order_id' => $order->id, 'exception' => $e]);
        }
    }
}
