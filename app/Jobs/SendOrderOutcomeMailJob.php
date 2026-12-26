<?php

namespace App\Jobs;

use App\Models\User;
use App\Order;
use App\OrderCustomerNotification;
use App\Services\Orders\OrderOutcomeNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends one order-outcome email (completed or rejected) from an
 * order_customer_notifications row. Queued so a slow mail server cannot hold up an
 * admin's save or a supplier poll, and retried so a transient SMTP error does not lose
 * the message.
 *
 * `mailed_at` is set only after a successful send, and a short lease (`sending_until`)
 * stops a retry and the sweep from both sending. Mail goes to the order owner's own
 * address, never to a value from a request.
 */
class SendOrderOutcomeMailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public function __construct(public int $notificationId)
    {
        // Not before the status change that produced it has committed.
        $this->afterCommit();
    }

    /** @return array<int,int> */
    public function backoff(): array
    {
        return [60, 300, 1800, 3600];
    }

    public function handle(): void
    {
        $row = OrderCustomerNotification::find($this->notificationId);

        if (!$row || $row->mailed_at) {
            return;
        }

        // The lease: only one runner at a time may send this row.
        $leased = OrderCustomerNotification::where('id', $row->id)
            ->whereNull('mailed_at')
            ->where(fn ($q) => $q->whereNull('sending_until')->orWhere('sending_until', '<', now()))
            ->update(['sending_until' => now()->addMinutes(2), 'mail_attempts' => $row->mail_attempts + 1]);

        if ($leased === 0) {
            return;
        }

        $order = Order::withTrashed()->withoutGlobalScope('cms_draft_flag')->find($row->order_id);
        $user = $order ? User::find($order->users_id) : null;

        if (!$order || !$user || blank($user->email)) {
            return;
        }

        $delivered = $row->kind === OrderCustomerNotification::KIND_DELIVERED;
        $view = $delivered ? 'emails.order-completed' : 'emails.order-rejected';
        $subjectKey = $delivered ? 'emails.subjects.order_completed' : 'emails.subjects.order_rejected';
        $supplierFailed = $row->trigger === OrderOutcomeNotifier::TRIGGER_SUPPLIER_FAILED;

        // The site's language, because customers have no saved one: the same mail
        // regardless of which request or worker happens to run this.
        $previousLocale = App::getLocale();
        App::setLocale(config('app.default_locale'));

        try {
            Mail::send($view, ['user' => $user, 'order' => $order, 'supplierFailed' => $supplierFailed],
                function ($message) use ($user, $subjectKey) {
                    $message->to($user->email)->subject(__($subjectKey));
                });
        } catch (\Throwable $e) {
            // Give the lease back before the queue retries. The first retry comes after 60 s and
            // the lease lasts two minutes, so a retry that met it returned as if the mail had
            // gone, and one temporary mail error lost the message for good.
            OrderCustomerNotification::where('id', $row->id)->whereNull('mailed_at')->update(['sending_until' => null]);

            throw $e;
        } finally {
            App::setLocale($previousLocale);
        }

        OrderCustomerNotification::where('id', $row->id)->whereNull('mailed_at')
            ->update(['mailed_at' => now(), 'sending_until' => null, 'mail_error' => null]);
    }

    public function failed(\Throwable $e): void
    {
        // Class name only: the message of a transport error can carry the address.
        OrderCustomerNotification::where('id', $this->notificationId)
            ->update(['mail_error' => substr(get_class($e), 0, 191), 'sending_until' => null]);

        Log::error('Order outcome mail failed', ['notification_id' => $this->notificationId, 'exception' => $e]);
    }
}
