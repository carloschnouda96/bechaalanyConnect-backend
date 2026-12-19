<?php

namespace App\Services\Topupapp;

use App\Services\Suppliers\SupplierApiException;
use App\Services\Suppliers\SupplierIndeterminateException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP wrapper for the Top Up B2B API v2 (Bearer token, every call in USD).
 *
 * Reads retry (never on 401/403/429) and any failure is a SupplierApiException. The one write,
 * createOrder(), is sent ONCE: a timeout, 5xx or unreadable answer may mean it was processed, so
 * it is SupplierIndeterminateException and the connector parks the order instead of re-sending.
 *
 * 401 and 403 are NEVER a business failure here (unlike usharez): 403 means this server's IP is
 * not whitelisted or the account is disabled, and refunding customers for that would mass-refund
 * every order during a host move. Messages never contain headers, the token or transport text.
 */
class TopupappClient
{
    private const RATE_LIMIT_KEY = 'topupapp:rate-limited-until';

    public function isConfigured(): bool
    {
        return filled(config('services.topupapp.base_url')) && filled(config('services.topupapp.token'));
    }

    // ------------------------------------------------------------------- reads

    public function categories(): array
    {
        return $this->get('/categories');
    }

    public function products(array $filters = [], int $page = 1): array
    {
        return $this->get('/products', array_filter($filters + ['page' => $page], fn ($v) => $v !== null && $v !== ''));
    }

    /** The checkout price and recharge modes right now, with a short timeout and no retry. */
    public function product(string $id): array
    {
        return $this->get('/products/' . rawurlencode($id), [], preview: true);
    }

    public function order(string $id): array
    {
        return $this->get('/orders/' . rawurlencode($id));
    }

    public function balance(): array
    {
        return $this->get('/balance');
    }

    // ------------------------------------------------------------------- write

    /**
     * @throws SupplierIndeterminateException outcome unknown: never re-send, never refund
     * @throws TopupappBusinessException      refused: nothing was bought
     * @throws SupplierApiException           401/403/429/wallet empty: nothing processed, retry later
     */
    public function createOrder(array $body): array
    {
        $this->assertNotRateLimited();

        try {
            $response = $this->request((int) config('services.topupapp.timeout_post', 60))->post('/orders', $body);
        } catch (ConnectionException) {
            throw new SupplierIndeterminateException('POST /orders: no answer (timeout or connection dropped)');
        }

        $status = $response->status();

        if ($response->successful()) {
            $json = $response->json();
            $id = is_array($json) ? ($json['data']['id'] ?? $json['id'] ?? null) : null;

            if (!is_array($json) || $id === null || $id === '') {
                throw new SupplierIndeterminateException('POST /orders: HTTP ' . $status . ' with no order id');
            }

            return isset($json['data']) && is_array($json['data']) ? $json['data'] : $json;
        }

        $message = $this->messageOf($response);

        if ($status >= 500 || $status === 408) {
            throw new SupplierIndeterminateException("POST /orders: HTTP {$status}");
        }
        if ($status === 409) {
            // The reference is our idempotency key: a duplicate means the first POST went through.
            throw new SupplierIndeterminateException('POST /orders: HTTP 409 duplicate reference');
        }
        if ($status === 401) {
            Log::critical('Top Up refused the token (401): check TOPUPAPP_API_TOKEN');
            throw new SupplierApiException('POST /orders: HTTP 401', $status);
        }
        if ($status === 403) {
            Log::critical('Top Up answered 403: whitelist this server\'s egress IP, or the account is disabled');
            throw new SupplierApiException('POST /orders: HTTP 403', $status);
        }
        if ($status === 429) {
            throw $this->rateLimited($response);
        }
        if ($status === 402 || preg_match('/insufficient|balance|wallet/i', $message)) {
            Log::critical('Top Up wallet is empty: the order stays unplaced until it is topped up');
            throw new SupplierApiException('POST /orders: wallet empty', $status);
        }

        throw new TopupappBusinessException("POST /orders: HTTP {$status} {$message}", $status);
    }

    // ----------------------------------------------------------------- internals

    private function get(string $path, array $query = [], bool $preview = false): array
    {
        $this->assertNotRateLimited();

        $timeout = (int) config($preview ? 'services.topupapp.timeout_preview' : 'services.topupapp.timeout_get', $preview ? 20 : 30);

        try {
            $request = $this->request($timeout);
            if (!$preview) {
                $request = $request->retry(2, 500, function ($e) {
                    $status = $e instanceof RequestException ? $e->response->status() : null;

                    return !in_array($status, [401, 403, 429], true);
                }, throw: false);
            }
            $response = $request->get($path, $query);
        } catch (ConnectionException) {
            throw new SupplierApiException("GET {$path}: no answer");
        }

        if ($response->status() === 429) {
            throw $this->rateLimited($response);
        }
        if ($response->status() === 401 || $response->status() === 403) {
            Log::critical("Top Up answered {$response->status()} on a read: check TOPUPAPP_API_TOKEN and the server's whitelisted IP");
        }
        if (!$response->successful()) {
            throw new SupplierApiException("GET {$path}: HTTP {$response->status()} " . $this->messageOf($response), $response->status());
        }

        $json = $response->json();
        if (!is_array($json)) {
            throw new SupplierApiException("GET {$path}: unreadable answer");
        }

        return $json;
    }

    private function request(int $timeout): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.topupapp.base_url'), '/'))
            ->withToken((string) config('services.topupapp.token'))
            ->acceptJson()
            ->asJson()
            ->withHeaders(['X-Currency' => 'USD'])
            ->timeout($timeout);
    }

    private function messageOf(Response $response): string
    {
        $json = $response->json();
        $message = is_array($json) ? ($json['message'] ?? $json['error'] ?? '') : '';

        return is_string($message) ? mb_substr($message, 0, 200) : '';
    }

    private function rateLimited(Response $response): TopupappRateLimitedException
    {
        $seconds = max(1, min(900, (int) ($response->header('Retry-After') ?: 60)));
        Cache::put(self::RATE_LIMIT_KEY, now()->addSeconds($seconds)->timestamp, $seconds);

        return new TopupappRateLimitedException("Top Up rate limit: retry in {$seconds}s", 429);
    }

    private function assertNotRateLimited(): void
    {
        $until = Cache::get(self::RATE_LIMIT_KEY);

        if ($until && $until > now()->timestamp) {
            throw new TopupappRateLimitedException('Top Up rate limit: backing off', 429);
        }
    }
}
