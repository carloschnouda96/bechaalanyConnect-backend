<?php

namespace App\Jobs;

use App\Order;
use App\Services\Suppliers\SupplierOrderFulfillment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Places the supplier order for a local order once an admin approves it.
 * Dispatched from Cms\OrdersController on the PENDING→APPROVED transition,
 * for any supplier (the connector is resolved from the order's external_source).
 *
 * With QUEUE_CONNECTION=sync (the current default) this runs inline during the
 * approve request; set a real queue driver in production so the supplier HTTP
 * call doesn't block the CMS response.
 */
class FulfillSupplierOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    /**
     * Beats the worker's default 60 s: usharez asks for a 60 s client timeout on
     * allocate, so a slow POST must not be killed mid-request. Kept under the
     * queue's retry_after (90) so a running job is never handed to a second worker.
     */
    public int $timeout = 85;

    /** Seconds before attempts 2..6. A rate-limited supplier asks for up to an hour. */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600];
    }

    public function __construct(public int $orderId)
    {
        /*
         * Never run before the transaction that dispatched this job has committed.
         *
         * Cms\OrdersController approves the order and moves credits inside a
         * DB::transaction. Without this, the job can start while that transaction is
         * still open, read the pre-approval row, decide there is nothing to do and
         * exit — leaving an order the customer paid for that is never placed with the
         * supplier.
         *
         * Set through Queueable::afterCommit() rather than by declaring a property:
         * the trait already declares `public $afterCommit;` with no default, and PHP
         * treats any redeclaration with a different default as an incompatible
         * composition — a fatal error the moment the class is autoloaded.
         */
        $this->afterCommit();
    }

    public function handle(SupplierOrderFulfillment $fulfillment): void
    {
        $order = Order::withoutGlobalScope('cms_draft_flag')->find($this->orderId);
        if (!$order || (int) $order->statuses_id !== Order::STATUS_APPROVED) {
            return;
        }

        $fulfillment->fulfill($order);
    }

    /** The customer has paid and nothing was placed. Supplier health lists it for staff. */
    public function failed(\Throwable $e): void
    {
        Log::critical('Supplier order was never placed after every retry', [
            'order_id' => $this->orderId,
            'error' => $e->getMessage(),
        ]);
    }
}
