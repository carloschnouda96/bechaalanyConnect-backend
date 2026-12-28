<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Carbon\Carbon;



class Order extends Model
{
    const STATUS_APPROVED = 1;
    const STATUS_REJECTED = 2;
    const STATUS_PENDING = 3;

    protected $table = 'orders';

    protected $guarded = ['id'];

    protected static function booted()
    {
        static::addGlobalScope('cms_draft_flag', function (Builder $builder) {
            $builder->where('orders.cms_draft_flag', '!=', 1);
        });
    }
    public function users()
    {
        return $this->belongsTo('App\User');
    }
    public function product_variation()
    {
        return $this->belongsTo('App\ProductsVariation');
    }
    public function statuses()
    {
        return $this->belongsTo('App\Statuse');
    }

    /* Start custom functions */

    // Below the marker so a hellotree CMS page-schema save cannot rewrite it away.

    use \App\Concerns\HidesExtraAttributes;

    // Deleting an order must not erase the money that moved through it. The CMS
    // delete button calls $record->delete(), which this turns into an UPDATE.
    use \Illuminate\Database\Eloquent\SoftDeletes;

    protected $casts = [
        'external_response' => 'array',
        'recipient_inputs' => 'array',
    ];

    /**
     * Orders are returned to their owner by OrderController::getUserOrders, so the
     * supplier-side bookkeeping must not ride along:
     *   external_response   raw supplier payload (upstream ids, pricing, internals)
     *   external_order_uuid our fulfillment idempotency key — a customer knowing it
     *                       gains nothing, and it is pure attack surface
     */
    protected $extraHidden = [
        'external_response',
        'external_order_uuid',
        'external_source',
        'external_order_id',
        'external_status',
        'last_polled_at',
        'supplier_sent_at',
        'cms_draft_flag',
        // What the order cost us. Beside total_price it gives the margin on every order.
        'cost_total',
        'cost_source',
    ];

    /**
     * A delivered code is a bearer value, released only on an approved order. A supplier can
     * deliver after an order was rejected and refunded, and the React components were the only
     * thing hiding it from the owner's JSON. The column keeps the value for a re-approval.
     * Matches App\Services\Reseller\OrderPresenter.
     */
    public function toArray()
    {
        $array = parent::toArray();

        if (array_key_exists('code', $array) && (int) ($this->attributes['statuses_id'] ?? 0) !== self::STATUS_APPROVED) {
            $array['code'] = null;
        }

        // The column can hold a reason typed for an earlier decision.
        if (array_key_exists('rejected_reason', $array) && (int) ($this->attributes['statuses_id'] ?? 0) !== self::STATUS_REJECTED) {
            $array['rejected_reason'] = null;
        }

        // What the customer may be told. `statuses_id` alone cannot say it: an approved supplier
        // order has only been handed to the supplier, and the storefront showed it as Delivered.
        $array['delivery_status'] = $this->deliveryStatus();

        return $array;
    }

    public const DELIVERY_PENDING = 'pending';       // waiting for staff
    public const DELIVERY_PROCESSING = 'processing'; // approved, the supplier has not delivered yet
    public const DELIVERY_DELIVERED = 'delivered';
    public const DELIVERY_REJECTED = 'rejected';

    /**
     * Where the order really stands for the customer. One definition, shared by the storefront
     * payload and the reseller API (OrderPresenter), so they cannot disagree.
     */
    public function deliveryStatus(): string
    {
        $status = (int) $this->statuses_id;

        if ($status === self::STATUS_REJECTED) {
            return self::DELIVERY_REJECTED;
        }
        if ($status !== self::STATUS_APPROVED) {
            return self::DELIVERY_PENDING;
        }

        return $this->awaitsSupplier() ? self::DELIVERY_PROCESSING : self::DELIVERY_DELIVERED;
    }

    /**
     * An approved order a supplier still has to deliver. A manual product is delivered by the
     * approval itself; a supplier order when the supplier reports it, staff mark it delivered,
     * or a Bycel purchase is assigned (all of which set external_status to completed).
     */
    public function awaitsSupplier(): bool
    {
        if ((int) $this->statuses_id !== self::STATUS_APPROVED
            || $this->external_status === \App\Services\Suppliers\SupplierOrderResult::COMPLETED) {
            return false;
        }

        if (filled($this->external_source) || filled($this->external_order_id)) {
            return true;
        }

        // Approved but not sent yet: the product decides.
        $variation = $this->relationLoaded('product_variation')
            ? $this->product_variation
            : ProductsVariation::withoutGlobalScope('cms_draft_flag')->find($this->product_variation_id);

        if (!$variation || blank($variation->external_id)) {
            return false;
        }

        $source = $variation->external_source ?: (
            $variation->relationLoaded('product')
                ? optional($variation->product)->external_source
                : Product::withoutGlobalScope('cms_draft_flag')->whereKey($variation->product_id)->value('external_source')
        );

        return filled($source) && in_array($source, \App\Services\Suppliers\SupplierRegistry::keys(), true);
    }

    /** The SQL form of awaitsSupplier(): paid, approved, and the supplier has not delivered. */
    public function scopeAwaitingSupplier(Builder $query): Builder
    {
        $sources = \App\Services\Suppliers\SupplierRegistry::keys();

        return $query
            ->where('orders.statuses_id', self::STATUS_APPROVED)
            ->where(fn ($q) => $q->whereNull('orders.external_status')
                ->orWhere('orders.external_status', '!=', \App\Services\Suppliers\SupplierOrderResult::COMPLETED))
            ->where(fn ($q) => $q
                ->where(fn ($s) => $s->whereNotNull('orders.external_source')->where('orders.external_source', '!=', ''))
                ->orWhere(fn ($s) => $s->whereNotNull('orders.external_order_id')->where('orders.external_order_id', '!=', ''))
                ->orWhereExists(fn ($sub) => $sub->selectRaw('1')
                    ->from('products_variations as pv')
                    ->leftJoin('products as p', 'p.id', '=', 'pv.product_id')
                    ->whereColumn('pv.id', 'orders.product_variation_id')
                    ->whereNotNull('pv.external_id')->where('pv.external_id', '!=', '')
                    ->whereIn(\Illuminate\Support\Facades\DB::raw("COALESCE(NULLIF(pv.external_source, ''), p.external_source)"), $sources)));
    }

    /** Approved and in the customer's hands: the opposite of scopeAwaitingSupplier(). */
    public function scopeDelivered(Builder $query): Builder
    {
        return $query
            ->where('orders.statuses_id', self::STATUS_APPROVED)
            ->whereNotIn('orders.id', self::query()->withTrashed()->withoutGlobalScope('cms_draft_flag')->awaitingSupplier()->select('orders.id'));
    }

    /*
     | `coins` is intentionally NOT in $appends.
     |
     | The accessor falls back to $this->product_variation()->first() whenever the
     | relation is not already loaded, so appending it meant one extra query per
     | order on any listing that did not eager-load product_variation — and nothing
     | actually reads it (no frontend consumer, and the CMS index blade only renders
     | registered table columns).
     |
     | The accessor is kept: call ->append('coins') where a coin total is wanted.
     */

    /**
     * Coins ordered, for a Coin Recharge product; null otherwise. Since 2026-10-09
     * `quantity` IS the coin count (the customer types it). Orders placed before
     * that stored blocks of `unit_amount` coins instead.
     */
    public function getCoinsAttribute()
    {
        $variation = $this->relationLoaded('product_variation')
            ? $this->product_variation
            : $this->product_variation()->first();

        if (!$variation || !$variation->isCoin()) {
            return null;
        }

        return (int) $this->quantity;
    }

    /**
     * Approved, with no supplier order behind it and not delivered by hand. An order staff
     * marked delivered has no supplier id either, and stayed on the "never sent" list and in
     * its counts for good. One the supplier refused was sent: what it waits for is its refund
     * (OrdersNeedingStaff), never another purchase.
     */
    public function scopeNeverSentToSupplier($query)
    {
        return $query->where('statuses_id', self::STATUS_APPROVED)
            ->whereNull('external_order_id')
            ->where(fn ($q) => $q->whereNull('external_status')->orWhereNotIn('external_status', ['completed', 'failed']));
    }

    /* End custom functions */
}
