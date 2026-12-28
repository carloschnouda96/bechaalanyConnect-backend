<?php

namespace App\Console\Commands;

use App\Order;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierOrderResult;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Pays refunds that failed when a supplier refused the order.
 *
 * Its own command, not part of the per-supplier poll: that one ends early for a supplier that is
 * switched off or has no credentials, and the customer is owed the money either way.
 */
class RetrySupplierRefundsCommand extends Command
{
    protected $signature = 'orders:retry-refunds';

    protected $description = 'Refund orders a supplier refused whose refund did not go through';

    public function handle(SupplierOrderFulfillment $fulfillment): int
    {
        $refunded = 0;
        $held = [];
        $errors = [];

        Order::withoutGlobalScope('cms_draft_flag')
            ->where('external_status', SupplierOrderResult::FAILED)
            ->where('statuses_id', Order::STATUS_APPROVED)
            ->chunkById(200, function ($orders) use ($fulfillment, &$refunded, &$held, &$errors) {
                foreach ($orders as $order) {
                    try {
                        $fulfillment->retryRefund($order) ? $refunded++ : $held[] = $order->id;
                    } catch (\Throwable $e) {
                        $errors[$order->id] = $e->getMessage();
                    }
                }
            });

        // Every five minutes for as long as it lasts, so each alarm at most once an hour.
        if ($errors && Cache::add('supplier-refund-alert:errors', 1, 3600)) {
            Log::critical('Supplier refunds still failing: these customers are charged for orders the supplier refused', [
                'orders' => array_slice($errors, 0, 50, true),
            ]);
        }
        if ($held && Cache::add('supplier-refund-alert:held', 1, 3600)) {
            Log::critical('Orders refused by the supplier were not refunded, and need a person: check them on Supplier health', [
                'order_ids' => array_slice($held, 0, 50),
            ]);
        }

        $this->info("Refunded {$refunded}, left for staff " . count($held) . ', failed ' . count($errors) . '.');

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
