<?php

namespace App\Http\Controllers;

use App\Services\Suppliers\SupplierRegistry;
use App\Services\TwoFactor\RememberedDevices;
use Illuminate\Http\JsonResponse;
use App\Support\ExpiredTokens;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

/**
 * HTTP cron entrypoints for the URL-based production scheduler (the host panel
 * hits these with `wget` on a schedule, e.g. every 5 min / hourly). They run the
 * supplier sync / order-status work IN-PROCESS via Artisan::call — NOT
 * `schedule:run`, whose spawned `php artisan` subprocess uses PHP_BINARY and is
 * unreliable under PHP-FPM. Each endpoint runs every enabled supplier, so adding
 * a future supplier needs no cron change.
 *
 * REQUIRED shared-secret guard: `services.cron.token` (env CRON_TOKEN) must be set,
 * and the caller must present it as an `X-Cron-Token` header or a `?token=` query
 * parameter. With no token configured the endpoints return 503 rather than running.
 */
class CronController extends Controller
{
    public function __construct(private SupplierRegistry $registry)
    {
    }

    /** Catalog & price sync for every enabled supplier (recommended: hourly). */
    public function suppliersSync(Request $request): JsonResponse
    {
        $response = $this->runForEnabledSuppliers($request, 'sync');

        // Piggybacks on this hourly hit so production needs no extra wget line.
        // Removes storefront login tokens more than a day past their 30-day expiry.
        // A query, not `sanctum:prune-expired`: Sanctum registers that command for the console
        // only, so here it threw and every hourly sync answered 500. Never fails the sync.
        try {
            ExpiredTokens::prune(24);
        } catch (\Throwable $e) {
            Log::error('Pruning expired login tokens failed', ['exception' => $e]);
        }

        // Kernel.php schedules this daily, but nothing runs schedule:run in production.
        try {
            app(RememberedDevices::class)->pruneExpired();
        } catch (\Throwable $e) {
            Log::error('Pruning expired remembered devices failed', ['exception' => $e]);
        }

        return $response;
    }

    /** Poll pending supplier orders for every enabled supplier (recommended: every 5 min). */
    public function suppliersCheckOrders(Request $request): JsonResponse
    {
        return $this->runForEnabledSuppliers($request, 'check-orders');
    }

    /**
     * Verify every balance against the credit ledger (recommended: nightly).
     *
     * Reports rather than fixes. A mismatch means credits moved through a path that
     * did not record itself, which is the signal for a double-credit, a missed refund,
     * or a hand-edited balance — the class of bug that was previously undetectable.
     * Applying a correction is a deliberate human decision (`--fix` on the CLI).
     */
    public function reconcileCredits(Request $request): JsonResponse
    {
        $this->authorizeCron($request);

        $exitCode = Artisan::call('credits:reconcile');

        return response()->json([
            'ok' => $exitCode === 0,
            'action' => 'credits:reconcile',
            'balanced' => $exitCode === 0,
            'output' => trim(Artisan::output()),
        ], $exitCode === 0 ? 200 : 409);
    }

    /**
     * Drain the queue (recommended: every minute).
     *
     * This host has no shell crontab and no supervisor, so there is nowhere to run a
     * long-lived `queue:work`. Without this endpoint, moving QUEUE_CONNECTION off
     * `sync` would silently park every supplier fulfillment in the jobs table
     * forever — worse than running them inline.
     *
     * --stop-when-empty so the request ends as soon as there is nothing left, and
     * --max-time so a busy queue cannot hold a PHP-FPM worker indefinitely; the next
     * cron tick picks up whatever is left.
     */
    public function queueWork(Request $request): JsonResponse
    {
        $this->authorizeCron($request);

        @set_time_limit(0);
        ignore_user_abort(true);

        Artisan::call('queue:work', [
            // Fulfillment first: the worker re-checks default before each job.
            '--queue' => 'default,webhooks',
            '--stop-when-empty' => true,
            '--max-time' => 50,
            // A failing job must not be retried forever against a supplier that
            // charges per attempt; the job's own $tries still applies.
            '--tries' => 3,
        ]);

        return response()->json(['ok' => true, 'action' => 'queue:work']);
    }

    /**
     * Run `{supplierKey}:{action}` for each enabled+configured connector. The
     * underlying commands re-check enabled/configured, so this no-ops cleanly
     * until a supplier's credentials are set.
     */
    private function runForEnabledSuppliers(Request $request, string $action): JsonResponse
    {
        $this->authorizeCron($request);

        // A sync run can hit several slow supplier APIs; let it finish even if
        // the wget client disconnects.
        @set_time_limit(0);
        ignore_user_abort(true);

        // One run per action. A stalled supplier makes a run outlast the cron interval, and
        // each overlapping one pins a PHP worker with no time limit.
        $lock = Cache::lock('cron-run:' . $action, 3600);
        if (!$lock->get()) {
            // Logged: a killed worker holds this for up to an hour, and the wget still sees a 200.
            Log::warning('Cron run skipped: the previous one still holds the lock', ['action' => $action]);

            return response()->json(['ok' => true, 'action' => $action, 'skipped' => 'already_running']);
        }

        try {
            $ran = [];
            $connectors = $this->registry->enabled();

            // A switched-off supplier buys nothing new, but the orders it already holds are
            // still followed to the end.
            if ($action === 'check-orders') {
                foreach ($this->registry->switchedOffHoldingOrders() as $connector) {
                    if ($connector->isConfigured()) {
                        $connectors[] = $connector;
                    }
                }
            }

            foreach ($connectors as $connector) {
                $key = $connector->key();
                Artisan::call("{$key}:{$action}");
                $ran[] = $key;
            }

            // Purchases nothing else moves on: a parked or unproven one reaches Supplier health.
            if ($action === 'check-orders' && in_array('bycel', $ran, true)) {
                Artisan::call('bycel:reconcile', ['--auto-fail' => true]);
            }

            // Refunds that failed when the supplier refused the order, then order emails that
            // never went out. No schedule:run in production, so both ride on the five-minute poll.
            if ($action === 'check-orders') {
                Artisan::call('orders:retry-refunds');
                Artisan::call('orders:outcome-mail:retry');
            }

            if ($action === 'sync') {
                Artisan::call('cache:prune-expired');
            }
        } finally {
            $lock->release();
        }

        return response()->json(['ok' => true, 'action' => $action, 'suppliers' => $ran]);
    }

    /**
     * Require the shared secret. Fails CLOSED.
     *
     * This used to skip the check entirely when CRON_TOKEN was empty — and
     * .env.example shipped it empty, so the default deployment left both endpoints
     * fully public. Each hit runs a complete multi-supplier sync in-process with
     * set_time_limit(0) and ignore_user_abort(true), so an anonymous caller could
     * pin PHP-FPM workers indefinitely and burn the suppliers' rate-limited API
     * quotas (U-Manage allows 1000 requests/hour per key).
     *
     * 503 rather than 403 when unconfigured: the endpoint is not refusing the
     * caller, it is not ready to serve, and that distinction is what tells an
     * operator their cron is silently doing nothing.
     */
    private function authorizeCron(Request $request): void
    {
        $token = (string) config('services.cron.token');

        if ($token === '') {
            abort(503, 'Cron endpoints are disabled until CRON_TOKEN is configured.');
        }

        // Accept the token from a header as well as the query string. Query strings
        // are recorded verbatim in web-server access logs and browser history, so a
        // header is the better channel where the caller can manage it.
        // Set CRON_TOKEN_HEADER_ONLY once the panel's wget sends the header.
        $query = $request->query('token');
        $provided = (string) ($request->header('X-Cron-Token')
            ?: (config('services.cron.header_only') || !is_string($query) ? '' : $query));

        if (!hash_equals($token, $provided)) {
            abort(403);
        }
    }
}
