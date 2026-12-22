<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per "this order is finished" message owed to a customer (and a reseller's
 * webhook), so each outcome is sent once however many code paths report it.
 *
 * Before this the customer's "approved" email was tied to the admin's status change,
 * which for a supplier order is only the hand-over to the supplier, not delivery.
 * App\Services\Orders\OrderOutcomeNotifier now claims a row here and fans out.
 *
 * - NOT a CMS-managed table (no cms_pages row), so a CMS schema save cannot touch it.
 * - `order_id` is a soft reference with no FK, like credit_ledger_entries.source_id:
 *   purging an order from Deleted records must not be blocked by its message history.
 * - `idempotency_key` UNIQUE is the guard: `order:{id}:delivered:{n}` /
 *   `order:{id}:rejected:{n}`, where n counts the rejections already recorded, so
 *   approve -> reject -> approve tells the customer each real change exactly once.
 * - Each channel (webhook, in-app, mail) has its own claim column, taken with a
 *   conditional UPDATE ... WHERE col IS NULL, so a retry never repeats a channel.
 */
return new class extends Migration
{
    public function up(): void
    {
        // schema.sql already carries this table on a fresh bootstrap.
        if (Schema::hasTable('order_customer_notifications')) {
            return;
        }

        Schema::create('order_customer_notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('order_id')->index();
            $table->string('kind', 20);
            $table->string('idempotency_key', 191)->unique();
            $table->string('trigger', 40);
            $table->boolean('notify_customer')->default(true);
            $table->timestamp('webhook_queued_at')->nullable();
            $table->timestamp('in_app_at')->nullable();
            $table->timestamp('mail_queued_at')->nullable();
            $table->timestamp('mailed_at')->nullable();
            $table->timestamp('sending_until')->nullable();
            $table->unsignedSmallInteger('mail_attempts')->default(0);
            $table->string('mail_error', 191)->nullable();
            $table->unsignedInteger('actor_admin_id')->nullable();
            $table->timestamps();
        });

        // Orders that were already approved (soft-deleted ones too, so a restore followed
        // by a completion does not mail again) were told under the old rule. Record that,
        // so nothing is re-sent. webhook_queued_at stays NULL while the supplier has not
        // finished, so a reseller still gets order.completed when it does.
        DB::statement(<<<'SQL'
            INSERT INTO order_customer_notifications
                (order_id, kind, idempotency_key, `trigger`, notify_customer,
                 webhook_queued_at, in_app_at, mail_queued_at, mailed_at, created_at, updated_at)
            SELECT o.id, 'delivered', CONCAT('order:', o.id, ':delivered:0'), 'legacy_backfill', 1,
                   CASE WHEN o.external_status = 'pending' THEN NULL ELSE NOW() END,
                   NOW(), NOW(), NOW(), NOW(), NOW()
            FROM orders o
            WHERE o.statuses_id = 1
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_customer_notifications');
    }
};
