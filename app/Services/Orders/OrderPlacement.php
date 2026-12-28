<?php

namespace App\Services\Orders;

use App\CreditLedgerEntry;
use App\FixedSetting;
use App\Http\Controllers\OrderController;
use App\Jobs\FulfillSupplierOrderJob;
use App\Models\User;
use App\Order;
use App\Product;
use App\ProductsVariation;
use App\Services\Catalog\CatalogAudience;
use App\Services\Credits\CreditLedger;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Support\AfterResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The one way an order is placed — by the storefront (OrderController::saveOrder)
 * and by the reseller API (Reseller\OrdersController). Everything that decides
 * whether an order is allowed and what it costs lives here, so the two entry
 * points cannot drift apart on KYC, stock, recipient rules, quantity bounds or
 * tier pricing.
 *
 * Input is already shape-validated by the caller:
 *   product_variation_id, quantity, recipient_user?, recipient_phone_number?
 *
 * Options:
 *   source                 'storefront' (default) | 'api'
 *   client_order_id        reseller reference; a repeat returns the first order
 *   auto_approve_supplier  approve a supplier-fulfilled order straight away and
 *                          dispatch it to the supplier (reseller API). Manual
 *                          products still wait for an admin.
 */
class OrderPlacement
{
    public function place(User $user, array $input, array $options = []): PlacedOrder
    {
        $source = $options['source'] ?? 'storefront';
        $clientOrderId = $options['client_order_id'] ?? null;
        $autoApprove = (bool) ($options['auto_approve_supplier'] ?? false);

        // A retry of an order that already went through is answered before any
        // other check — the stock or the price may have changed since, and the
        // caller is asking "what happened to my order", not placing a new one.
        if ($clientOrderId !== null && ($existing = $this->findByClientOrderId($user, $clientOrderId))) {
            $this->refuseDifferentContents($existing, $input);

            return new PlacedOrder($existing, false);
        }

        if ($user->verification_status !== 'approved') {
            throw new OrderPlacementException('kyc_required', __('api.orders.kyc_required'), 403);
        }

        // sellable() combines is_active with supplier stock on both the variation
        // and its parent product (Product::scopeSellable()) — a variation whose
        // own row is on but whose product is off (or out of stock, or withdrawn)
        // is caught in this one query instead of a separate follow-up check.
        // A variation an admin has hidden from this customer's user type is refused exactly
        // like one that is out of stock, so the answer reveals nothing about what exists.
        $audience = CatalogAudience::forUser($user);
        $variation = ProductsVariation::sellable()
            ->visibleTo($audience)
            ->with(['product'] + ProductsVariation::ownTierPrices($audience))
            ->find($input['product_variation_id']);

        if (!$variation) {
            throw new OrderPlacementException('product_unavailable', __('api.orders.unavailable'), 422);
        }

        // Its supplier is switched off, so the order could never be sent: refused before the
        // debit rather than charged and left waiting.
        if (SupplierOrderFulfillment::supplierIsOff($variation)) {
            throw new OrderPlacementException('product_unavailable', __('api.orders.unavailable'), 422);
        }

        // What the checkout asks for is decided by RecipientInputs: the inputs a supplier
        // declares for this variation (a WhatsApp number for Swift), else the product type.
        // Enforced here too, because a missing recipient means the supplier call fails after
        // the user has already been debited.
        $productType = (int) ($variation->product->product_type_id ?? 0);
        $recipient = RecipientInputs::resolve($variation, $input);

        // Supplier floors (e.g. Jawaker sells from 10,000 coins) — rejected here,
        // before any debit, instead of failing upstream after the user has paid.
        // Coin orders carry the real coin count, so both bounds read "10,000 Coins".
        $quantity = (int) $input['quantity'];
        $isCoin = $productType === Product::TYPE_COIN;
        $bound = fn (int $n) => $isCoin
            ? trim(number_format($n) . ' ' . ($variation->unit_label ?? ''))
            : (string) $n;

        $minQuantity = $variation->minOrderQuantity();
        if ($quantity < $minQuantity) {
            throw new OrderPlacementException(
                'below_min_quantity',
                __('api.orders.min_quantity', ['min' => $bound($minQuantity)]),
                422,
                ['min_quantity' => $minQuantity]
            );
        }

        $maxQuantity = $variation->maxOrderQuantity();
        if ($quantity > $maxQuantity) {
            throw new OrderPlacementException(
                'above_max_quantity',
                __('api.orders.max_quantity', ['max' => $bound($maxQuantity)]),
                422,
                ['max_quantity' => $maxQuantity]
            );
        }

        // "Type any amount" variations: the price is the sum of the fixed amounts it is sent as.
        // No amount, or a part that is not priced, is refused by the zero check below.
        $isAmount = AmountPricing::spec($variation) !== null;
        $amountCents = $isAmount ? (int) RecipientInputs::amountCents($recipient['snapshot']) : 0;

        $totalPrice = $isAmount
            ? round((float) AmountPricing::totalFor($variation, $user, $amountCents), 3)
            : self::totalFor($variation, $user, $quantity);

        // A $0 total would be accepted by the balance check and write no ledger row, so the
        // customer gets it free while the supplier still charges us. Supplier feeds do send
        // zero-priced rows, and sub-cent costs round down to $0.00.
        if ($totalPrice <= 0) {
            throw new OrderPlacementException('product_unavailable', __('api.orders.unavailable'), 422);
        }

        $shortfall = null;
        $existing = null;

        $cost = $isAmount
            ? AmountPricing::costFor($variation, $amountCents)
            : self::costFor($variation, $quantity);

        $order = DB::transaction(function () use ($user, $input, $quantity, $totalPrice, $cost, $source, $clientOrderId, $autoApprove, $recipient, &$shortfall, &$existing) {
            $lockedUser = User::where('id', $user->id)->lockForUpdate()->first();

            // Re-checked under the user lock: two concurrent retries of the same
            // client_order_id serialise here, and the second sees the first's
            // order. The UNIQUE (users_id, client_order_id) index is the backstop.
            if ($clientOrderId !== null && ($existing = $this->findByClientOrderId($lockedUser, $clientOrderId))) {
                $this->refuseDifferentContents($existing, $input);

                return null;
            }

            // In whole mills (0.001): comparing the DECIMAL's string against a float is how a customer
            // holding exactly $0.21 was told they were $0.00 short of a $0.21 order.
            if ((int) round((float) $lockedUser->credits_balance * 1000) < (int) round($totalPrice * 1000)) {
                // Captured under the lock so the figures reported to the user are the
                // ones the decision was actually made on.
                $shortfall = [
                    'balance' => round((float) $lockedUser->credits_balance, 3),
                    'required' => round((float) $totalPrice, 3),
                    'missing' => round((float) $totalPrice - (float) $lockedUser->credits_balance, 3),
                ];

                return null;
            }

            $order = new Order;
            $order->product_variation_id = $input['product_variation_id'];
            $order->quantity = $quantity;
            $order->users_id = $lockedUser->id;
            $order->total_price = $totalPrice;
            // What this order costs us, frozen now: supplier costs move on every sync, and the sales
            // report must state the cost of the order as it was placed (null = no cost known).
            $order->cost_total = $cost;
            $order->cost_source = $cost === null ? null : 'placement';
            $order->recipient_user = $recipient['recipient_user'];
            $order->recipient_phone_number = $recipient['recipient_phone_number'];
            $order->recipient_inputs = $recipient['snapshot'] ?: null;
            $order->client_order_id = $clientOrderId;
            $order->source = $source;

            // An auto-approved order is debited once, here, exactly like a pending
            // one: the ledger's PENDING → APPROVED delta is 0, so recording the
            // order as APPROVED from the start keeps credits_applied_status and
            // the ledger in agreement without a second entry.
            $status = $autoApprove && SupplierOrderFulfillment::isExternal($order)
                ? Order::STATUS_APPROVED
                : Order::STATUS_PENDING;
            $order->statuses_id = $status;
            // Credits are debited below for exactly this status, so the ledger and
            // the order agree from the moment it is created.
            $order->credits_applied_status = $status;
            // Set now, as the CMS approval does: it is what puts an order whose job is lost
            // (worker down, queue cleared) on the Supplier health list.
            if ($status === Order::STATUS_APPROVED) {
                $order->external_source = SupplierOrderFulfillment::sourceOf($order);
            }
            $order->save();

            // Through the ledger rather than `$lockedUser->credits_balance -= …`.
            // That was float arithmetic on a value that is now DECIMAL, and it left
            // no record of why a balance changed. The arithmetic now happens in SQL
            // and produces an auditable row.
            CreditLedger::record(
                $lockedUser,
                -$totalPrice,
                CreditLedgerEntry::REASON_ORDER_PLACED,
                $order,
                ['quantity' => $order->quantity, 'variation_id' => $order->product_variation_id, 'source' => $source],
                "order:{$order->id}:place",
                CreditLedgerEntry::ACTOR_USER,
                $lockedUser->id
            );

            DB::table('users')->where('id', $lockedUser->id)->update([
                'total_purchases' => DB::raw('total_purchases + ' . number_format($totalPrice, 4, '.', '')),
            ]);

            return $order;
        });

        if ($existing) {
            return new PlacedOrder($existing, false);
        }

        if (!$order) {
            throw new OrderPlacementException(
                'insufficient_credits',
                __('api.orders.insufficient_credits'),
                400,
                [
                    'balance' => $shortfall['balance'] ?? null,
                    'required' => $shortfall['required'] ?? null,
                    'missing' => $shortfall['missing'] ?? null,
                ]
            );
        }

        // After commit: the supplier call must never sit inside the money transaction.
        if ((int) $order->statuses_id === Order::STATUS_APPROVED) {
            FulfillSupplierOrderJob::dispatchSafely((int) $order->id);
        } else {
            $this->notifyAdmin($order);
        }

        return new PlacedOrder($order, true);
    }

    /**
     * What this user pays for `$quantity` of `$variation`: their tier's price when
     * one is set (product_price_variations.price always holds the resolved figure),
     * else the public price. A coin / social-media price is per pricingUnit() units
     * (e.g. $0.13 per 1,000) and the customer types any amount, so the total is
     * prorated and rounded up to the mill — the storefront displays the same formula.
     */
    public static function totalFor(ProductsVariation $variation, User $user, int $quantity): float
    {
        $unitPrice = self::unitPriceFor($variation, $user);

        return $variation->isProrated()
            ? ProductsVariation::coinTotal($unitPrice, $quantity, $variation->pricingUnit())
            : round($unitPrice * $quantity, 3);
    }

    /**
     * The whole order's cost in USD (unrounded, 6 dp), or null when the variation has no recorded
     * cost (a hand-priced row). `cost_price` is per unit and `orders.quantity` is the real unit
     * count for every product type (coins, followers, 1), so the product is right for all of them.
     */
    public static function costFor(ProductsVariation $variation, int $quantity): ?float
    {
        $unit = $variation->cost_price ?? $variation->external_price;

        return $unit === null ? null : round((float) $unit * max(1, $quantity), 6);
    }

    public static function unitPriceFor(ProductsVariation $variation, User $user): float
    {
        $unitPrice = (float) $variation->price;
        if ($user->user_types_id) {
            $match = $variation->priceVariations->firstWhere('user_types_id', $user->user_types_id);
            if ($match) {
                $unitPrice = (float) $match->price;
            }
        }

        return $unitPrice;
    }

    /**
     * A reference seen before is a retry only when it asks for the same thing. With another
     * product or quantity it is a second order under a used reference; answering 200 with the
     * first one told the caller it had been placed.
     */
    private function refuseDifferentContents(Order $existing, array $input): void
    {
        $sameVariation = (int) $existing->product_variation_id === (int) ($input['product_variation_id'] ?? 0);
        $sameQuantity = !array_key_exists('quantity', $input) || (int) $existing->quantity === (int) $input['quantity'];

        if (!$sameVariation || !$sameQuantity || !$this->sameRecipient($existing, $input)) {
            throw new OrderPlacementException('client_order_id_conflict', __('api.orders.client_order_id_conflict'), 409, [
                'order_id' => $existing->id,
            ]);
        }
    }

    /**
     * Whether a repeat names the recipient and the typed amount the first order was placed for.
     * A custom amount always has quantity 1, so the amount is the only thing that tells a $3
     * top-up from a $1 one; another phone number is another order just the same.
     *
     * Compared as stored (normalised), and only on the inputs both sides carry, so a repeat
     * stays a repeat when the supplier has since changed what the product asks for.
     */
    private function sameRecipient(Order $existing, array $input): bool
    {
        $variation = ProductsVariation::find($existing->product_variation_id);
        if (!$variation) {
            return true;
        }

        try {
            $resolved = RecipientInputs::resolve($variation, $input);
        } catch (OrderPlacementException $e) {
            // What was accepted then may be refused by a newer rule; the first order stands.
            return true;
        }

        // The two columns, then the snapshot of everything the checkout asked for (an order
        // from before the snapshot has only the columns).
        $stored = array_filter([
            'recipient_user' => $existing->recipient_user,
            'recipient_phone_number' => $existing->recipient_phone_number,
        ], fn ($value) => filled($value));
        foreach (is_array($existing->recipient_inputs) ? $existing->recipient_inputs : [] as $row) {
            $stored[(string) ($row['key'] ?? '')] = (string) ($row['value'] ?? '');
        }

        foreach ($resolved['snapshot'] as $row) {
            $key = (string) $row['key'];
            if (array_key_exists($key, $stored) && (string) $stored[$key] !== (string) $row['value']) {
                return false;
            }
        }

        return true;
    }

    private function findByClientOrderId(User $user, string $clientOrderId): ?Order
    {
        // withTrashed: an admin soft-deleting the order must not let a retry
        // through as a brand-new, second debit.
        return Order::withTrashed()
            ->where('users_id', $user->id)
            ->where('client_order_id', $clientOrderId)
            ->first();
    }

    private function notifyAdmin(Order $order): void
    {
        $adminEmail = FixedSetting::adminEmail();
        if (!$adminEmail) {
            return;
        }

        $requestedLocale = app()->getLocale();
        $subject = __('emails.subjects.new_order');

        // After the reply, never inside the request: the order is committed and the customer is
        // already debited, and a slow mail server made the storefront give up and the customer
        // try again, which bought a second time.
        AfterResponse::run(function () use ($order, $requestedLocale, $adminEmail, $subject) {
            Mail::send('emails.order-request', compact('order', 'requestedLocale'), function ($message) use ($adminEmail, $subject) {
                $message->to($adminEmail)->subject($subject);
            });
        }, 'Order notification email failed', ['order_id' => $order->id]);
    }
}
