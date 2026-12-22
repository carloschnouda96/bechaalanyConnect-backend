<?php

namespace App;

use Illuminate\Database\Eloquent\Model;

/**
 * One finished-order message owed to a customer. Written only by
 * App\Services\Orders\OrderOutcomeNotifier. Not a CMS model: the table has no
 * cms_pages row, so nothing here is regenerated.
 */
class OrderCustomerNotification extends Model
{
    public const KIND_DELIVERED = 'delivered';
    public const KIND_REJECTED = 'rejected';

    protected $table = 'order_customer_notifications';

    protected $guarded = [];

    protected $casts = [
        'notify_customer' => 'boolean',
    ];
}
