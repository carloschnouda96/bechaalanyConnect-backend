<?php

namespace App\Services\Suppliers\Connectors;

use App\Order;
use App\Product;
use App\ProductsVariation;
use App\Services\Suppliers\Contracts\HasCreditLine;
use App\Services\Suppliers\Contracts\ParksBeforeWrite;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\SupplierApiException;
use App\Services\Suppliers\SupplierIndeterminateException;
use App\Services\Suppliers\SupplierOrderFulfillment;
use App\Services\Suppliers\SupplierOrderResult;
use App\Services\Suppliers\SupplierProduct;
use App\Services\Topupapp\TopupappBusinessException;
use App\Services\Topupapp\TopupappClient;
use App\Support\PhoneNumber;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Top Up (topupapp.net) B2B API v2.
 *
 * Always asynchronous (create answers `pending`, then we poll), with server-side account pricing
 * and an IP whitelist. The key is `topupapp` everywhere: "top-up" already means a customer credit
 * request in this codebase.
 *
 * The API reference is behind the supplier's login, so every field below comes from the brief
 * and is parsed tolerantly. Anything unverified is marked; vouchers (type 2) ship OFF because the
 * shape of a delivered code is unknown.
 */
class TopupappConnector implements SupplierConnector, ParksBeforeWrite, HasCreditLine
{
    public const KEY = 'topupapp';

    private const ID_FIELDS = ['player_id', 'user_id', 'account_id', 'uid'];

    public function __construct(private TopupappClient $client)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function isEnabled(): bool
    {
        return (bool) config('services.topupapp.enabled');
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    // -------------------------------------------------------------------- catalog

    /**
     * One supplier category per subcategory (the product rows carry no category id, so each is
     * fetched under its own). Any failure throws for the whole fetch: a partial catalog would be
     * read by the sync as "withdrawn".
     *
     * @return SupplierProduct[]
     */
    public function fetchCatalog(): array
    {
        $out = [];
        $seen = [];

        foreach ($this->listOf($this->client->categories()) as $category) {
            $catId = (string) ($category['id'] ?? '');
            if ($catId === '') {
                continue;
            }
            $catName = trim((string) ($category['name'] ?? 'Category'));
            $image = $this->stringOrNull($category['image'] ?? $category['icon'] ?? null);
            $subs = $this->listOf($category['subcategories'] ?? $category['children'] ?? []);

            $groups = $subs === []
                ? [['key' => "cat:{$catId}", 'name' => $catName, 'filter' => ['category_id' => $catId]]]
                : array_map(fn ($s) => [
                    'key' => 'sub:' . ($s['id'] ?? ''),
                    'name' => $catName . ' › ' . trim((string) ($s['name'] ?? 'Other')),
                    'filter' => ['subcategory_id' => $s['id'] ?? ''],
                ], $subs);

            foreach ($groups as $group) {
                foreach ($this->allProducts($group['filter']) as $row) {
                    $product = $this->toProduct($row, $group['key'], $group['name'], $image);
                    if ($product && !isset($seen[$product->externalId])) {
                        $seen[$product->externalId] = true;
                        $out[] = $product;
                    }
                }
            }
        }

        return $out;
    }

    /** @return array<int, array> */
    private function allProducts(array $filter): array
    {
        $filter += array_filter([
            'region_id' => config('services.topupapp.region_id'),
            'search' => config('services.topupapp.search'),
        ]);

        $rows = [];
        $max = max(1, (int) config('services.topupapp.max_catalog_pages', 50));

        for ($page = 1; $page <= $max; $page++) {
            $response = $this->client->products($filter, $page);
            $rows = array_merge($rows, $this->listOf($response));

            $last = $response['meta']['last_page'] ?? $response['last_page'] ?? null;
            $hasNext = $last !== null ? $page < (int) $last : !empty($response['links']['next'] ?? $response['next_page_url'] ?? null);

            if (!$hasNext) {
                return $rows;
            }
        }

        // Cut off by the cap: returning what we have would withdraw the rest.
        throw new SupplierApiException('Top Up catalog exceeds TOPUPAPP_MAX_CATALOG_PAGES');
    }

    private function toProduct(array $row, string $categoryKey, string $categoryName, ?string $categoryImage): ?SupplierProduct
    {
        $id = (string) ($row['id'] ?? '');
        if ($id === '') {
            return null;
        }

        $currency = $row['currency']['code'] ?? $row['currency'] ?? 'USD';
        if (is_string($currency) && strtoupper($currency) !== 'USD') {
            Log::warning('Top Up product skipped: not priced in USD', ['product_id' => $id, 'currency' => $currency]);

            return null;
        }

        $mode = $this->modeOf($row);
        if ($mode === null) {
            return null;
        }
        [$type, $externalType, $qty] = $mode;

        $price = (float) ($row['price'] ?? 0);

        return new SupplierProduct(
            externalId: $id,
            name: trim((string) ($row['name'] ?? $row['title'] ?? "Product {$id}")),
            categoryExternalId: $categoryKey,
            categoryName: $categoryName,
            categoryImage: $categoryImage,
            unitCost: $price,
            available: $price > 0,
            productTypeId: $type,
            qtyValues: $qty,
            externalType: $externalType,
            image: $this->stringOrNull($row['image'] ?? $row['image_url'] ?? null),
            supplierOffer: array_filter([
                'direct_recharge' => $row['direct_recharge'] ?? null,
                'recommended_phone_field' => $row['recommended_phone_field'] ?? null,
            ]) ?: null,
        );
    }

    /** @return array{0:int,1:string,2:?array}|null  [product type, external type, qty range] or skip */
    private function modeOf(array $row): ?array
    {
        $direct = $row['direct_recharge'] ?? null;
        $canDirect = !empty($row['can_direct_recharge']) && is_array($direct) && !empty($direct['supported']) && !empty($direct['enabled']);

        if ($canDirect) {
            return [Product::TYPE_PHONE, 'direct_recharge', ['min' => 1, 'max' => 1]];
        }

        $required = $this->requiredFields($row);

        if ($required !== null) {
            if ($required === ['phone_number']) {
                return [Product::TYPE_PHONE, 'required_phone', ['min' => 1, 'max' => 1]];
            }
            if (count($required) === 1 && in_array($required[0], self::ID_FIELDS, true)) {
                return [Product::TYPE_USER_ID, 'required:' . $required[0], ['min' => 1, 'max' => 1]];
            }

            // Several or unknown inputs: no UI for them yet (same rule as U-Manage).
            Log::info('Top Up product skipped: required_fields', ['product_id' => $row['id'] ?? null, 'fields' => $required]);

            return null;
        }

        if (!config('services.topupapp.vouchers_enabled')) {
            return null;
        }

        return [Product::TYPE_CODE, 'voucher', null];
    }

    /** @return string[]|null  field names when the product declares any */
    private function requiredFields(array $row): ?array
    {
        $fields = $row['required_fields'] ?? null;

        if (!is_array($fields) || $fields === []) {
            return null;
        }

        $names = [];
        foreach ($fields as $key => $value) {
            $names[] = is_string($key) ? $key : (is_array($value) ? (string) ($value['name'] ?? $value['key'] ?? '') : (string) $value);
        }

        return array_values(array_filter($names));
    }

    // --------------------------------------------------------------------- orders

    public function placeOrder(Order $order, ProductsVariation $variation): SupplierOrderResult
    {
        $productId = (string) ($variation->external_id ?: $variation->product->external_id);
        $type = (int) $variation->product_type_id ?: (int) $variation->product?->product_type_id;
        $quantity = (int) $order->quantity;

        // ---- guards that need no request
        if ($quantity !== 1 && $variation->external_qty_values && (int) ($variation->external_qty_values['max'] ?? 0) === 1) {
            return $this->failed('quantity above 1 is not supported for this product');
        }

        $isPhone = $type === Product::TYPE_PHONE;
        $phone = $isPhone ? $this->phone((string) $order->recipient_phone_number) : null;

        if ($isPhone && $phone === null) {
            return $this->failed('missing or invalid phone number');
        }
        if ($type === Product::TYPE_USER_ID && trim((string) $order->recipient_user) === '') {
            return $this->failed('missing recipient');
        }

        // ---- the exact price right now. A read: if it fails nothing was sent, so the job retries.
        $live = $this->client->product($productId);
        $live = isset($live['data']) && is_array($live['data']) ? $live['data'] : $live;

        $cost = (float) ($variation->cost_price ?? $variation->external_price ?? 0);
        $tolerance = 1 + ((float) config('services.topupapp.price_tolerance_pct', 2)) / 100;
        $livePrice = isset($live['price']) ? (float) $live['price'] : null;

        if ($livePrice !== null && $cost > 0 && $livePrice > $cost * $tolerance) {
            Log::warning('Top Up price rose above the stored cost; order not sent', [
                'order_id' => $order->id, 'stored_cost' => $cost, 'live_price' => $livePrice,
            ]);

            return $this->failed('price changed');
        }

        // ---- build the body; the recharge mode comes from the live product, not stored state
        $body = [
            'type' => 'cartless',
            'product_id' => is_numeric($productId) ? (int) $productId : $productId,
            'quantity' => max(1, $quantity),
            'reference' => (string) $order->external_order_uuid,
        ];

        $direct = $live['direct_recharge'] ?? null;
        $liveDirect = is_array($direct) && !empty($direct['supported']) && !empty($direct['enabled']);

        if ($isPhone && $liveDirect) {
            $body['direct_recharge'] = true;
            $body['direct_recharge_phone_number'] = $phone;
        } elseif ($isPhone) {
            $body['required_fields'] = ['phone_number' => $phone];
        } else {
            $field = $this->idFieldOf($variation) ?? 'player_id';
            $body['required_fields'] = [$field => trim((string) $order->recipient_user)];
        }

        // The live product was read since the order was checked.
        SupplierOrderFulfillment::assertStillToSend($order);

        try {
            $created = $this->client->createOrder($body);
        } catch (SupplierIndeterminateException $e) {
            // Never refund and never re-send: park it for a human. Returned, not rethrown, because
            // the engine clears the parked id on any exception that escapes placeOrder().
            Log::critical('Supplier order outcome indeterminate — reconcile manually', [
                'order_id' => $order->id,
                'source' => self::KEY,
                'error' => $e->getMessage(),
            ]);

            return new SupplierOrderResult(
                externalOrderId: SupplierOrderResult::PARKED_ID_PREFIX . ($order->external_order_uuid ?: $order->id),
                status: SupplierOrderResult::PENDING,
                raw: ['supplier_indeterminate' => true, 'error' => $e->getMessage()],
            );
        } catch (TopupappBusinessException $e) {
            return $this->failed($e->getMessage(), ['http_status' => $e->status]);
        }

        $result = $this->resultFrom($created, (string) $created['id'], $order, $variation);

        if (($created['final_amount'] ?? null) !== null && (float) $created['final_amount'] > (float) $order->total_price) {
            Log::warning('Top Up charged more than the customer paid', [
                'order_id' => $order->id, 'final_amount' => $created['final_amount'], 'total_price' => (string) $order->total_price,
            ]);
        }

        return $result;
    }

    public function checkOrder(Order $order): SupplierOrderResult
    {
        if (str_starts_with((string) $order->external_order_id, SupplierOrderResult::PARKED_ID_PREFIX)) {
            return new SupplierOrderResult(
                $order->external_order_id,
                $order->external_status ?: SupplierOrderResult::PENDING,
                is_array($order->external_response) ? $order->external_response : [],
            );
        }

        $response = $this->client->order((string) $order->external_order_id);
        $response = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;

        return $this->resultFrom($response, (string) $order->external_order_id, $order, $order->product_variation);
    }

    /** @param array<string,mixed> $payload */
    private function resultFrom(array $payload, string $externalId, Order $order, ?ProductsVariation $variation): SupplierOrderResult
    {
        $status = $this->mapStatus($payload['status'] ?? null)
            ?? ($order->external_status ?: SupplierOrderResult::PENDING);

        // refreshStatus() overwrites external_response on every poll, so keep what staff need.
        $raw = array_filter([
            'order_number' => $payload['order_number'] ?? null,
            'status' => $payload['status'] ?? null,
            'final_amount' => $payload['final_amount'] ?? null,
            'provider_response' => Arr::get($payload, 'direct_recharge.provider_response'),
        ], fn ($v) => $v !== null);

        if ($status === SupplierOrderResult::COMPLETED
            && (int) ($variation?->product_type_id ?: $variation?->product?->product_type_id) === Product::TYPE_CODE) {
            $html = $this->codesHtml($payload);

            if ($html === null) {
                // Delivered with nothing to show: never tell the customer "done". Staff decide.
                Log::critical('Top Up voucher completed with no readable code', ['order_id' => $order->id]);
                $raw['topupapp_needs_review'] = true;

                return new SupplierOrderResult($externalId, SupplierOrderResult::PENDING, $raw);
            }

            $order->code = $html;
        }

        return new SupplierOrderResult($externalId, $status, $raw);
    }

    private function mapStatus(mixed $status): ?string
    {
        $value = strtolower(trim((string) $status));

        return match ($value) {
            'pending', 'processing', 'queued' => SupplierOrderResult::PENDING,
            'completed', 'complete', 'success', 'delivered' => SupplierOrderResult::COMPLETED,
            'failed', 'cancelled', 'canceled', 'rejected' => SupplierOrderResult::FAILED,
            default => $this->unknownStatus($value),
        };
    }

    private function unknownStatus(string $value): ?string
    {
        if ($value !== '' && Cache::add('topupapp:unknown-status:' . $value, 1, 86400)) {
            Log::warning('Top Up returned an unknown order status', ['status' => $value]);
        }

        return null;
    }

    /** Tolerant extraction (field names unverified): codes[], pins[], items[].code|pin|serial, voucher.code. */
    private function codesHtml(array $payload): ?string
    {
        $codes = [];
        foreach ((array) ($payload['codes'] ?? $payload['pins'] ?? []) as $c) {
            $codes[] = is_array($c) ? ($c['code'] ?? $c['pin'] ?? null) : $c;
        }
        foreach ((array) ($payload['items'] ?? []) as $item) {
            if (is_array($item)) {
                $codes[] = $item['code'] ?? $item['pin'] ?? $item['serial'] ?? null;
            }
        }
        $codes[] = Arr::get($payload, 'voucher.code');

        $codes = array_values(array_filter(array_map(fn ($c) => is_scalar($c) ? trim((string) $c) : '', $codes)));

        if ($codes === []) {
            return null;
        }

        return '<ul>' . implode('', array_map(fn ($c) => '<li>' . e($c) . '</li>', $codes)) . '</ul>';
    }

    // --------------------------------------------------------------------- wallet

    public function balance(): ?float
    {
        $wallet = $this->usdWallet();

        return $wallet !== null && isset($wallet['balance']) && is_numeric($wallet['balance'])
            ? (float) $wallet['balance']
            : null;
    }

    /** `credit_limit` only; `available_balance` may already include it and would be counted twice. */
    public function creditLine(): ?float
    {
        $wallet = $this->usdWallet();

        return $wallet !== null && isset($wallet['credit_limit']) && is_numeric($wallet['credit_limit'])
            ? (float) $wallet['credit_limit']
            : null;
    }

    /** The USD wallet, or null on any error or when no USD figure exists (never read LBP as dollars). */
    private function usdWallet(): ?array
    {
        try {
            $response = $this->client->balance();
        } catch (\Throwable) {
            return null;
        }

        $response = isset($response['data']) && is_array($response['data']) ? $response['data'] : $response;

        foreach ((array) ($response['wallets'] ?? []) as $wallet) {
            if (is_array($wallet) && strtoupper((string) ($wallet['currency'] ?? $wallet['currency_code'] ?? '')) === 'USD') {
                return $wallet;
            }
        }

        $currency = $response['currency']['code'] ?? $response['currency'] ?? 'USD';

        return is_string($currency) && strtoupper($currency) === 'USD' ? $response : null;
    }

    // -------------------------------------------------------------------- helpers

    private function phone(string $raw): ?string
    {
        return PhoneNumber::toLebaneseNational($raw, (string) config('services.topupapp.phone_format', 'national8'));
    }

    private function idFieldOf(ProductsVariation $variation): ?string
    {
        $type = (string) ($variation->external_type ?? '');

        return str_starts_with($type, 'required:') ? substr($type, 9) : null;
    }

    private function failed(string $message, array $extra = []): SupplierOrderResult
    {
        return new SupplierOrderResult(null, SupplierOrderResult::FAILED, ['message' => $message] + $extra);
    }

    /** @return array<int, array> */
    private function listOf(mixed $response): array
    {
        if (!is_array($response)) {
            return [];
        }
        $list = array_key_exists('data', $response) ? $response['data'] : $response;

        return is_array($list) && array_is_list($list) ? array_values(array_filter($list, 'is_array')) : [];
    }

    private function stringOrNull(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }
}
