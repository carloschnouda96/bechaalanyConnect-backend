<?php

namespace App\Services\Suppliers\Connectors;

use App\Order;
use App\ProductsVariation;
use App\Services\Suppliers\Contracts\ParksBeforeWrite;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\SupplierIndeterminateException;
use App\Services\Suppliers\SupplierOrderResult;
use App\Services\Suppliers\SupplierProduct;
use App\Services\Swift\SwiftClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SwiftServices adapter (Perfect Panel v2). Absorbs the differences from Yassen:
 *   - cost: `Package` services charge a flat `rate` per unit; `Default` SMM
 *     services charge `rate` per 1000 (see unitCost()). This catalog is all
 *     Package, so the unit cost is the rate as-is.
 *   - availability = presence in the services list (no `available` flag)
 *   - categories are grouped by the `category` string (no numeric id)
 *   - the recipient maps to the supplier `link` field
 *   - status vocabulary differs and NO delivered code is returned, so orders are
 *     status-tracking only: Completed/In progress/Awaiting/Partial stay APPROVED,
 *     Canceled/Fail → refund + REJECTED.
 *
 * All synced Swift products are product_type_id = 1 (recipient/link field), but checkout asks
 * for a WhatsApp number (declared per row through SupplierProduct::$inputs) and it is sent as
 * `link`.
 */
class SwiftConnector implements SupplierConnector, ParksBeforeWrite
{
    public const KEY = 'swift';

    /** Marks an order whose add outcome is unknown: not a Swift order id, so never polled. */
    private const PARKED_ID_PREFIX = SupplierOrderResult::PARKED_ID_PREFIX;

    public function __construct(private SwiftClient $client)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function isEnabled(): bool
    {
        return (bool) config('services.swift.enabled');
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    public function fetchCatalog(): array
    {
        $out = [];
        foreach ($this->client->services() as $raw) {
            try {
                if (!is_array($raw)) {
                    continue;
                }
                $externalId = (string) ($raw['service'] ?? '');
                if ($externalId === '') {
                    continue;
                }

                $category = trim((string) ($raw['category'] ?? '')) ?: 'Uncategorized';
                $type = isset($raw['type']) ? (string) $raw['type'] : null;

                $out[] = new SupplierProduct(
                    externalId: $externalId,
                    name: trim((string) ($raw['name'] ?? 'Service')),
                    // No category id in Perfect Panel — group by a slug of the name.
                    categoryExternalId: Str::slug($category) ?: 'uncategorized',
                    categoryName: $category,
                    categoryImage: null,
                    unitCost: $this->unitCost((float) ($raw['rate'] ?? 0), $type),
                    // Presence in the list implies availability (no `available` flag).
                    available: true,
                    productTypeId: 1,
                    qtyValues: $this->qtyValues($raw['min'] ?? null, $raw['max'] ?? null),
                    externalType: $type,
                    // Every Swift service is an account or subscription delivered to a
                    // WhatsApp number, not a game user id. Sent to Swift as `link` all the same.
                    inputs: [['key' => 'recipient_user', 'kind' => 'whatsapp', 'required' => true]],
                );
            } catch (\Throwable $e) {
                // One unreadable row (a list where a name belongs, say) must not stop the
                // whole import: skip it and keep the rest.
                Log::warning('Supplier catalog row skipped: it could not be read', [
                    'source' => $this->key(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $out;
    }

    public function placeOrder(Order $order, ProductsVariation $variation): SupplierOrderResult
    {
        $service = $variation->external_id ?: $variation->product->external_id;

        try {
            $response = $this->client->addOrder(
                $service,
                (string) $order->recipient_user,
                (int) $order->quantity,
            );

            // A 200 with no order id says nothing about whether it was bought.
            if (!isset($response['order'])) {
                throw new SupplierIndeterminateException('add returned no order id');
            }
        } catch (SupplierIndeterminateException $e) {
            // Never refund and never re-send: park it PENDING for a human, who rejects it in
            // the CMS to refund if the panel shows no such order. The id keeps fulfill() from
            // re-sending, and checkOrder() does not poll it.
            Log::critical('Supplier order outcome indeterminate — reconcile manually', [
                'order_id' => $order->id,
                'source' => $this->key(),
                'error' => $e->getMessage(),
            ]);

            return new SupplierOrderResult(
                externalOrderId: self::PARKED_ID_PREFIX . ($order->external_order_uuid ?: $order->id),
                status: SupplierOrderResult::PENDING,
                raw: ['supplier_indeterminate' => true, 'error' => $e->getMessage()],
            );
        }

        return new SupplierOrderResult(
            externalOrderId: (string) $response['order'],
            status: SupplierOrderResult::PENDING,
            raw: $response,
        );
    }

    public function checkOrder(Order $order): SupplierOrderResult
    {
        if (str_starts_with((string) $order->external_order_id, self::PARKED_ID_PREFIX)) {
            return new SupplierOrderResult(
                $order->external_order_id,
                $order->external_status ?: SupplierOrderResult::PENDING,
                is_array($order->external_response) ? $order->external_response : [],
            );
        }

        $response = $this->client->status((string) $order->external_order_id);

        // "Partial" is final at the panel: part was delivered and the rest refunded to us. It
        // never becomes Completed or Canceled, so a person has to decide (deliver or refund).
        if (is_string($response['status'] ?? null) && strtolower(trim($response['status'])) === 'partial') {
            $response = [SupplierOrderResult::NEEDS_REVIEW => 'partial'] + $response;
        }

        return new SupplierOrderResult(
            externalOrderId: $order->external_order_id,
            status: $this->mapStatus($response['status'] ?? null) ?? ($order->external_status ?: SupplierOrderResult::PENDING),
            raw: $response,
        );
    }

    public function balance(): ?float
    {
        try {
            $response = $this->client->balance();
        } catch (\Throwable $e) {
            return null;
        }

        return isset($response['balance']) && is_numeric($response['balance'])
            ? (float) $response['balance']
            : null;
    }

    /**
     * Status ∈ In progress | Awaiting | Partial | Completed | Canceled | Fail.
     * Completed → completed; Canceled/Fail → failed; everything in-flight → pending.
     */
    private function mapStatus(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }

        return match (strtolower(trim($status))) {
            'completed' => SupplierOrderResult::COMPLETED,
            'canceled', 'cancelled', 'fail', 'failed' => SupplierOrderResult::FAILED,
            default => SupplierOrderResult::PENDING, // In progress, Awaiting, Partial, …
        };
    }

    /**
     * Per-single-unit cost. Perfect Panel "Package" services (subscriptions,
     * accounts — the whole Swift catalog here) charge a flat `rate` for one
     * package, so the unit cost IS the rate. Classic "Default" SMM services price
     * `rate` per 1000 units, so divide. Confirmed against live data: every Swift
     * service is Package with rates like $8 (Netflix) / $19.80 (Anghami) — `/1000`
     * would have priced them at sub-cent.
     */
    private function unitCost(float $rate, ?string $type): float
    {
        if ($type !== null && strcasecmp(trim($type), 'Package') === 0) {
            return $rate;
        }
        return $rate / 1000;
    }

    private function qtyValues($min, $max): ?array
    {
        if ($min === null && $max === null) {
            return null;
        }
        return [
            'min' => $min !== null ? (int) $min : null,
            'max' => $max !== null ? (int) $max : null,
        ];
    }
}
