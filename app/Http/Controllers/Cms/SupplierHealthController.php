<?php

namespace App\Http\Controllers\Cms;

use App\BycelPurchase;
use App\Http\Controllers\Controller;
use App\Jobs\FulfillSupplierOrderJob;
use App\Order;
use App\Services\Bycel\BycelClient;
use App\Services\Bycel\BycelPurchaseLedger;
use App\Services\Suppliers\Contracts\HasCreditLine;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierOrderResult;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Operational view of the supplier integrations.
 *
 * Three things were invisible before this page existed:
 *
 * 1. Wallet balances. Every connector implements `balance(): ?float`
 *    (SwiftConnector:112, UmanageConnector:576, PerfectPanelConnector:127,
 *    UsharezConnector:356) and NOTHING called any of them — not a controller, not a
 *    command, not a view. An admin approving orders had no way to know a supplier
 *    account was empty until fulfillment started failing.
 *
 * 2. Orders that were approved and charged but never actually reached the supplier.
 *    The documented case is U-Manage answering 429: FulfillSupplierOrderJob retries
 *    3× at 30s while the API asks for an hour, so the job gives up and the order sits
 *    Approved with a null external_order_id, silently, forever.
 *
 * 3. A way to retry those without editing the database by hand.
 */
class SupplierHealthController extends Controller
{
    /** Balances are live third-party HTTP calls; cache so a page refresh is not a stampede. */
    private const BALANCE_CACHE_SECONDS = 300;

    public function index(SupplierRegistry $registry)
    {
        $suppliers = [];

        foreach ($registry->enabled() as $connector) {
            $key = $connector->key();

            $suppliers[] = [
                'key' => $key,
                'configured' => $this->safely(fn () => $connector->isConfigured(), false),
                'balance' => $this->balanceFor($connector),
                'credit_line' => $this->creditLineFor($connector),
                'low_balance_threshold' => \App\Services\Suppliers\LowBalanceAlert::threshold($key),
                'orders_pending' => Order::where('external_source', $key)->where('external_status', 'pending')->count(),
                'orders_unplaced' => Order::where('external_source', $key)
                    ->where('statuses_id', Order::STATUS_APPROVED)
                    ->whereNull('external_order_id')
                    ->count(),
                'orders_failed' => Order::where('external_source', $key)->where('external_status', 'failed')->count(),
                // Written by SyncSupplierCatalogCommand; the hourly cron has no flash of its own.
                'last_sync' => Cache::get('supplier-sync:last:' . $key),
            ];
        }

        // The actionable list: the customer has paid and the supplier never got it.
        $unplaced = Order::with('users:id,username,email')
            ->where('statuses_id', Order::STATUS_APPROVED)
            ->whereNotNull('external_source')
            ->whereNull('external_order_id')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        // The outcome at the supplier is unknown, so nothing re-sends or refunds these.
        // Pending at the supplier: they stay here until staff check and reject, or it resolves.
        $parked = Order::with('users:id,username,email')
            ->where('external_status', 'pending')
            ->where('external_order_id', 'like', \App\Services\Suppliers\SupplierOrderResult::PARKED_ID_PREFIX . '%')
            // Rejecting settles one but keeps its id, which is what stops a re-send.
            ->where('statuses_id', Order::STATUS_APPROVED)
            ->orderBy('created_at')
            ->limit(100)
            ->get();

        // Bycel purchases the resolver refused to auto-deliver. These are the only
        // orders in the system where a customer is waiting on a human decision.
        $bycelReview = BycelPurchase::with('order:id,users_id,total_price,created_at')
            ->where('state', BycelPurchase::STATE_AMBIGUOUS)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return view('cms::pages/supplier-health/index', compact('suppliers', 'unplaced', 'parked', 'bycelReview'));
    }

    /**
     * Attach one specific Bycel report row to a purchase an admin has adjudicated.
     *
     * Bycel's buy_voucher returns no order id, so when two purchases land in the
     * same window the resolver refuses to guess (BycelPinResolver). This is the
     * human override. The UNIQUE index on merchant_purchase_id still applies, so
     * the same row can never back two orders even from here.
     */
    public function claimBycelPin(Request $request, $purchase, $merchantPurchaseId, BycelPurchaseLedger $ledger)
    {
        $record = BycelPurchase::find($purchase);
        if (!$record) {
            return back()->with('success', 'Bycel purchase not found.');
        }

        // The page only offers this on ambiguous purchases, but the route takes any id.
        if ($record->state !== BycelPurchase::STATE_AMBIGUOUS) {
            return back()->with('success', "Bycel purchase #{$record->id} is not awaiting a decision.");
        }

        $chosen = null;
        foreach ($ledger->candidatesFor($record) as $candidate) {
            if ((string) ($candidate['MerchantPurchaseId'] ?? '') === (string) $merchantPurchaseId) {
                $chosen = $candidate;
                break;
            }
        }

        if (!$chosen) {
            return back()->with('success', "Row {$merchantPurchaseId} is not one of the recorded candidates.");
        }

        // The stored candidate has its PIN redacted, so re-read the live report to
        // get the real code rather than writing "***redacted***" to the order.
        try {
            $live = $this->findLiveReportRow((int) $merchantPurchaseId);
        } catch (\Throwable $e) {
            Log::error('Bycel manual claim could not read the purchase report', ['error' => $e->getMessage()]);
            return back()->with('success', 'Could not read the Bycel purchase report just now — try again.');
        }

        if (!$live) {
            return back()->with('success', "Row {$merchantPurchaseId} is no longer visible in the Bycel report.");
        }

        try {
            $ledger->claim($record, (int) $merchantPurchaseId, $live);
        } catch (\Throwable $e) {
            return back()->with('success', $e->getMessage());
        }

        $order = Order::withoutGlobalScope('cms_draft_flag')->find($record->order_id);
        if ($order) {
            $pin = trim((string) ($live['PinCode'] ?? ''));
            // orders.code must contain <li> elements or the storefront renders nothing.
            $codeHtml = $pin !== ''
                ? '<ul><li>' . e($pin) . '</li></ul>'
                    . (!empty($live['Serial']) ? '<p>Serial: ' . e((string) $live['Serial']) . '</p>' : '')
                : null;

            // Recorded as delivered, and the customer told if the order is still Approved.
            // On a Rejected order it only records the PIN and COMPLETED, so staff can
            // reconcile it and re-approve.
            app(SupplierOrderFulfillment::class)->markCompleted(
                $order,
                'bycel_claim',
                true,
                auth('admin')->id(),
                $codeHtml,
                $record->family . ':' . $merchantPurchaseId
            );
        }

        return back()->with('success', "Bycel row {$merchantPurchaseId} assigned to order #{$record->order_id}.");
    }

    /**
     * Declare that no purchase happened for this intent, so the order can be
     * refunded through the normal path. Use only after checking the Bycel app.
     */
    public function abandonBycelPurchase(Request $request, $purchase, BycelPurchaseLedger $ledger, SupplierOrderFulfillment $fulfillment)
    {
        $record = BycelPurchase::find($purchase);
        if (!$record) {
            return back()->with('success', 'Bycel purchase not found.');
        }

        // Bycel answered OK to a direct recharge, so the customer's number was credited.
        if ($record->family === 'recharge' && filled($record->response_result)) {
            return back()->with('success', "Bycel purchase #{$record->id} is a recharge Bycel confirmed, so it cannot be abandoned and refunded.");
        }

        // Conditional, so a double click or a purchase claimed meanwhile cannot refund a
        // delivered PIN: the page only offers this on ambiguous purchases, the route takes any id.
        $moved = BycelPurchase::where('id', $record->id)
            ->where('state', BycelPurchase::STATE_AMBIGUOUS)
            ->whereNull('merchant_purchase_id')
            ->update(['state' => BycelPurchase::STATE_ABANDONED, 'resolver_reason' => 'abandoned via supplier health page']);
        if ($moved === 0) {
            return back()->with('success', "Bycel purchase #{$record->id} is not awaiting a decision.");
        }

        $order = Order::withoutGlobalScope('cms_draft_flag')->find($record->order_id);
        if ($order) {
            $order->external_status = SupplierOrderResult::FAILED;
            $order->save();
            // Routes the refund through the same engine path every supplier uses.
            $fulfillment->refreshStatus($order);
        }

        return back()->with('success', "Bycel purchase #{$record->id} abandoned; order #{$record->order_id} refunded.");
    }

    /** @return array<string,mixed>|null */
    private function findLiveReportRow(int $merchantPurchaseId): ?array
    {
        $client = app(BycelClient::class);

        foreach ([20, 50, 100, 200] as $size) {
            foreach ($client->lastPinReport($size) as $row) {
                if (is_array($row) && (int) ($row['MerchantPurchaseId'] ?? 0) === $merchantPurchaseId) {
                    return $row;
                }
            }
        }

        return null;
    }

    /**
     * Re-dispatch fulfillment for one order.
     *
     * Safe to press repeatedly: SupplierOrderFulfillment::fulfill() is idempotent on
     * orders.external_order_uuid, so an order that did reach the supplier on a previous
     * attempt will not be placed twice.
     */
    /**
     * "Sync now" — run one supplier's catalog sync immediately.
     *
     * Ticking a category's Import on Supplier imports used to do nothing visible until
     * the next hourly cron. This runs the same `{key}:sync` command in-process, exactly
     * as CronController does (and for the same reason: schedule:run would spawn the FPM
     * binary under a web request). The command's own lock makes a click during a cron
     * run a harmless "already running".
     */
    public function sync(Request $request, SupplierRegistry $registry, $key)
    {
        $enabled = array_map(fn ($connector) => $connector->key(), $registry->enabled());

        if (!in_array($key, $enabled, true)) {
            return back()->withErrors(['sync' => "\"{$key}\" is not an enabled supplier."]);
        }

        set_time_limit(0);
        ignore_user_abort(true);

        // The 1xpanel feed alone is a 43 MB page to parse; the command line gets a bigger
        // limit than most FPM pools, and a fatal here is what left the lock held.
        $current = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($current > 0 && $current < 512 * 1024 * 1024) {
            @ini_set('memory_limit', '512M');
        }

        $exitCode = Artisan::call("{$key}:sync");
        $output = trim(Artisan::output());

        Log::info('Supplier sync started from the CMS', ['supplier' => $key, 'exit_code' => $exitCode]);

        // Finished, but some rows were refused: shown amber with the reasons, not green.
        $last = Cache::get('supplier-sync:last:' . $key);
        $warn = $exitCode === 0 && is_array($last) && (($last['issue_count'] ?? 0) > 0 || ($last['summary']['errors'] ?? 0) > 0);

        return back()
            ->with('success', $exitCode === 0 ? ucfirst($key) . ' sync finished.' : ucfirst($key) . ' sync failed — see the details below.')
            ->with('supplier_sync_output', ['key' => $key, 'ok' => $exitCode === 0, 'warn' => $warn, 'text' => $output]);
    }

    public function retry(Request $request, $id)
    {
        $order = Order::withoutGlobalScope('cms_draft_flag')->find($id);

        if (!$order) {
            return back()->with('success', 'Order not found.');
        }

        if ((int) $order->statuses_id !== Order::STATUS_APPROVED) {
            return back()->with('success', "Order #{$id} is not approved, so there is nothing to send.");
        }

        if (filled($order->external_order_id)) {
            return back()->with('success', "Order #{$id} has already been placed with the supplier.");
        }

        FulfillSupplierOrderJob::dispatch($order->id);

        return back()->with('success', "Order #{$id} queued for fulfillment.");
    }

    /**
     * Staff confirm the supplier delivered an order that never reports back (a parked
     * order, or one stuck pending). Records COMPLETED and an optional code, and tells the
     * customer unless "Notify customer" is switched off. Once delivered, the order can
     * no longer be rejected and refunded (StatusChangeRefusedException), so the reason
     * is required and logged with the admin.
     */
    public function markDelivered(Request $request, $id, SupplierOrderFulfillment $fulfillment)
    {
        $data = $request->validate([
            // An unchecked checkbox sends nothing, so the form posts a hidden 0 first.
            'notify_customer' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'max:500'],
            'code' => ['nullable', 'string', 'max:5000'],
        ]);

        $order = Order::withoutGlobalScope('cms_draft_flag')->find($id);

        if (!$order) {
            return back()->with('success', 'Order not found.');
        }

        if ((int) $order->statuses_id !== Order::STATUS_APPROVED
            || (int) $order->credits_applied_status !== Order::STATUS_APPROVED
            || !in_array($order->external_status, [null, '', SupplierOrderResult::PENDING], true)
            || blank($order->external_source)) {
            return back()->with('success', "Order #{$id} is not an approved supplier order waiting on its supplier, so it cannot be marked delivered.");
        }

        // orders.code must contain <li> elements or the storefront renders nothing.
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($data['code'] ?? '')))));
        $codeHtml = $lines
            ? '<ul>' . implode('', array_map(fn ($line) => '<li>' . e($line) . '</li>', $lines)) . '</ul>'
            : null;

        $adminId = auth('admin')->id();

        $fulfillment->markCompleted($order, 'admin_mark_delivered', (bool) $data['notify_customer'], $adminId, $codeHtml);

        Log::warning('Order marked delivered by hand', [
            'order_id' => $order->id,
            'admin_id' => $adminId,
            'reason' => $data['reason'],
            'notify_customer' => (bool) $data['notify_customer'],
        ]);

        return back()->with('success', "Order #{$id} marked as delivered.");
    }

    /**
     * A supplier API that is slow or down must not take the whole page with it, so
     * each balance is cached and individually guarded. `null` renders as "unavailable"
     * rather than as zero — showing $0.00 for an unreachable API would be worse than
     * showing nothing, because $0.00 looks like a real, actionable answer.
     */
    private function balanceFor($connector): ?float
    {
        return Cache::remember(
            'cms:supplier-balance:' . $connector->key(),
            self::BALANCE_CACHE_SECONDS,
            fn () => $this->safely(fn () => $connector->balance(), null)
        );
    }

    /** Same caching and guarding as balanceFor(); null for suppliers with no allowance. */
    private function creditLineFor($connector): ?float
    {
        if (!$connector instanceof HasCreditLine) {
            return null;
        }

        return Cache::remember(
            'cms:supplier-credit-line:' . $connector->key(),
            self::BALANCE_CACHE_SECONDS,
            fn () => $this->safely(fn () => $connector->creditLine(), null)
        );
    }

    private function safely(callable $callback, $fallback)
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            Log::warning('Supplier health check failed', ['exception' => $e]);

            return $fallback;
        }
    }
}
