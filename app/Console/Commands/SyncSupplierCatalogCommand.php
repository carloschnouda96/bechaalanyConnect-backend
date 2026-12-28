<?php

namespace App\Console\Commands;

use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Shared body for the per-supplier `*:sync` commands. Subclasses only declare
 * their own signature/description and return their supplier key; the connector
 * is resolved from the registry and run through the generic SupplierCatalogSync.
 */
abstract class SyncSupplierCatalogCommand extends Command
{
    /**
     * How long a run may hold its lock before another may start anyway (a crashed
     * process never releases it). Well above the longest observed sync.
     */
    public const LOCK_SECONDS = 3600;

    /** Printed after the supplier's name when another run holds the lock (exit code 0). */
    public const ALREADY_RUNNING = 'sync is already running';

    public static function lockName(string $key): string
    {
        return 'supplier-sync:' . $key;
    }

    /** Connector key from the SupplierRegistry (e.g. 'yassen', 'swift'). */
    abstract protected function supplierKey(): string;

    public function handle(SupplierRegistry $registry, SupplierCatalogSync $sync): int
    {
        $key = $this->supplierKey();
        $connector = $registry->get($key);

        if (!$connector) {
            $this->error("Unknown supplier: {$key}.");
            return self::FAILURE;
        }
        if (!$connector->isEnabled()) {
            $this->warn(ucfirst($key) . ' sync is disabled (set ' . strtoupper($key) . '_SYNC_ENABLED=true to enable).');
            return self::SUCCESS;
        }
        if (!$connector->isConfigured()) {
            $this->error(ucfirst($key) . ' API is not configured (missing credentials).');
            return self::FAILURE;
        }

        // One run per supplier at a time. Three things start this command — the
        // scheduler, the HTTP cron URL (CronController, which has no overlap guard of its
        // own) and the CMS "Sync now" button — and two concurrent runs of one catalog
        // would race each other's creates and withdrawals.
        $lock = Cache::lock(self::lockName($key), self::LOCK_SECONDS);

        if (!$lock->get()) {
            $this->warn(ucfirst($key) . ' ' . self::ALREADY_RUNNING . ' — skipped.');
            return self::SUCCESS;
        }

        $categoriesOnly = (bool) $this->option('categories');
        $this->info($categoriesOnly ? "Discovering {$key} categories…" : "Syncing {$key} catalog & prices…");

        // A PHP fatal (memory, time) skips `finally`, which used to leave the lock held for
        // the full hour and every later run answering "already running". The shutdown hook
        // runs after a fatal too; releasing twice is harmless and only our own token counts.
        register_shutdown_function(fn () => $lock->release());

        try {
            $summary = $sync->sync($connector, $categoriesOnly);
        } catch (\Throwable $e) {
            $this->error('Sync failed: ' . $e->getMessage());
            $this->rememberRun($key, false, [], [], 0, $e->getMessage());

            return self::FAILURE;
        } finally {
            $lock->release();
        }

        $this->table(array_keys($summary), [array_values($summary)]);

        $issues = $sync->issues();
        $dropped = $sync->issuesDropped();
        $this->rememberRun($key, true, $summary, $issues, $dropped);

        // The table only counts errors. Say which rows and why, because the admin cannot
        // open the log, and a bare "errors 12" is what made this hard to diagnose.
        if ($issues) {
            $this->newLine();
            $this->warn(count($issues) + $dropped . ' row(s) were not imported:');

            foreach (array_slice($issues, 0, 20) as $issue) {
                $this->line("- [{$issue['code']}] {$issue['category']} · {$issue['external_id']}: {$issue['message']}");
            }

            $hints = array_unique(array_column($issues, 'hint'));
            foreach ($hints as $hint) {
                $this->line("  → {$hint}");
            }

            $more = count($issues) + $dropped - 20;
            if ($more > 0) {
                $this->line("  … and {$more} more.");
            }
        }

        return self::SUCCESS;
    }

    /**
     * Keep the last result for the Supplier health page. The flash after "Sync now" is
     * gone on the next click, and the hourly cron has no flash at all.
     *
     * @param array<string,int> $summary
     * @param array<int,array<string,string>> $issues
     */
    private function rememberRun(string $key, bool $ok, array $summary, array $issues, int $dropped, ?string $failure = null): void
    {
        Cache::put('supplier-sync:last:' . $key, [
            'at' => now()->toDateTimeString(),
            'ok' => $ok,
            'failure' => $failure ? mb_substr($failure, 0, 300) : null,
            'summary' => $summary,
            'issues' => array_slice($issues, 0, 20),
            'issue_count' => count($issues) + $dropped,
        ], now()->addDays(7));
    }
}
