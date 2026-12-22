<?php

namespace App\Console\Commands;

use App\Jobs\SendOrderOutcomeMailJob;
use App\OrderCustomerNotification;
use Illuminate\Console\Command;

/**
 * Re-queues order-outcome emails that never got sent.
 *
 * SendOrderOutcomeMailJob retries on its own, but a job that gave up (failed()), a
 * dispatch that died, or the sync queue driver (which never retries) leaves a row with
 * mail_queued_at set and mailed_at NULL. A row whose job may still be waiting on its
 * own backoff is left alone, and the job's send lease is a second guard against a
 * double send.
 */
class ResendOrderOutcomeMailCommand extends Command
{
    protected $signature = 'orders:outcome-mail:retry {--dry-run : List the emails that would be re-queued}';

    protected $description = 'Re-queue order outcome emails that were never sent';

    public function handle(): int
    {
        $tries = (new SendOrderOutcomeMailJob(0))->tries;

        $rows = OrderCustomerNotification::whereNotNull('mail_queued_at')
            ->whereNull('mailed_at')
            ->where('notify_customer', true)
            ->where(function ($q) use ($tries) {
                $q->whereNotNull('mail_error')
                    ->orWhere('mail_attempts', '>=', $tries)
                    // Dispatch itself died: never attempted and queued a while ago.
                    ->orWhere(fn ($q) => $q->where('mail_attempts', 0)->where('mail_queued_at', '<', now()->subHours(2)));
            })
            ->orderBy('id')
            ->limit(200)
            ->get();

        foreach ($rows as $row) {
            $this->line("order #{$row->order_id} {$row->kind} (notification {$row->id}, attempts {$row->mail_attempts})");

            if ($this->option('dry-run')) {
                continue;
            }

            OrderCustomerNotification::where('id', $row->id)->update(['mail_error' => null, 'mail_attempts' => 0, 'sending_until' => null]);

            try {
                SendOrderOutcomeMailJob::dispatch($row->id);
            } catch (\Throwable $e) {
                $this->warn("  could not queue: " . get_class($e));
            }
        }

        $this->info($rows->count() . ' email(s) ' . ($this->option('dry-run') ? 'would be re-queued.' : 're-queued.'));

        return self::SUCCESS;
    }
}
