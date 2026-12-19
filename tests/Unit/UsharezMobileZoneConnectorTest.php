<?php

namespace Tests\Unit;

use App\Order;
use App\ProductsVariation;
use App\Services\Suppliers\Connectors\UsharezConnector;
use App\Services\Suppliers\Connectors\UsharezMobileZoneConnector;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The linked usharez account (Mobile Zone) is UsharezConnector under its own key. These pin that
 * it never reads or spends the PRIMARY account's URL or token, and keeps its own settings.
 */
class UsharezMobileZoneConnectorTest extends TestCase
{
    private const PRIMARY = 'https://primary.usharez.test';
    private const MZ = 'https://mz.usharez.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.usharez.base_url' => self::PRIMARY,
            'services.usharez.token' => 'primary-token',
            'services.usharez.enabled' => true,
            'services.usharez-mz.base_url' => self::MZ,
            'services.usharez-mz.token' => 'mz-token',
            'services.usharez-mz.enabled' => true,
            'services.usharez-mz.name_suffix' => ' (Mobile Zone)',
        ]);
        Http::preventStrayRequests();
    }

    private function mz(): UsharezMobileZoneConnector
    {
        return new UsharezMobileZoneConnector(89500.0);
    }

    public function test_it_is_a_separate_registered_key(): void
    {
        $connector = app(SupplierRegistry::class)->get('usharez-mz');

        $this->assertInstanceOf(UsharezMobileZoneConnector::class, $connector);
        $this->assertInstanceOf(UsharezConnector::class, $connector);
        $this->assertSame('usharez-mz', $connector->key());
        $this->assertSame('usharez', app(SupplierRegistry::class)->get('usharez')->key());
    }

    public function test_it_reads_its_own_enabled_flag_not_the_primarys(): void
    {
        config(['services.usharez-mz.enabled' => false]);

        $this->assertFalse($this->mz()->isEnabled());
        $this->assertTrue(app(SupplierRegistry::class)->get('usharez')->isEnabled());
    }

    public function test_a_missing_token_never_falls_back_to_the_primary_account(): void
    {
        config(['services.usharez-mz.token' => null, 'services.usharez-mz.base_url' => null]);
        Http::fake();

        $connector = $this->mz();

        $this->assertFalse($connector->isConfigured());
        $this->assertNull($connector->balance());
        // Whatever the unconfigured client does, it must carry nothing of the primary account.
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'primary') || $r->hasHeader('Authorization', 'Bearer primary-token'));
    }

    public function test_catalog_calls_go_to_its_own_host_with_its_own_token_and_are_labelled(): void
    {
        Http::fake([
            self::MZ . '/api/quota/admin/stock' => Http::response(['success' => true, 'data' => [['quota_size' => '11 GB', 'price' => 660000]]]),
            self::MZ . '/api/alfa-gifts' => Http::response(['message' => 'forbidden'], 403),
        ]);

        $rows = $this->mz()->fetchCatalog();

        $this->assertCount(1, $rows);
        $this->assertSame('quota:11', $rows[0]->externalId);
        $this->assertStringEndsWith('(Mobile Zone)', $rows[0]->name);
        $this->assertStringEndsWith('(Mobile Zone)', $rows[0]->categoryName);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::MZ) && $r->hasHeader('Authorization', 'Bearer mz-token'));
        Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), self::PRIMARY));
    }

    public function test_the_primary_account_keeps_its_plain_names(): void
    {
        Http::fake([
            self::PRIMARY . '/api/quota/admin/stock' => Http::response(['success' => true, 'data' => [['quota_size' => '11 GB', 'price' => 660000]]]),
            self::PRIMARY . '/api/alfa-gifts' => Http::response([], 403),
        ]);

        $rows = (new UsharezConnector(new \App\Services\Usharez\UsharezClient(), 89500.0))->fetchCatalog();

        $this->assertSame('Internet Quota Bundles', $rows[0]->categoryName);
    }

    public function test_an_order_is_placed_on_its_own_account_only(): void
    {
        Http::fake([self::MZ . '/api/v2/quota/admin/allocate' => Http::response(['success' => true, 'jobId' => 'JOB_9', 'status' => 'queued'], 202)]);

        $order = new Order();
        $order->id = 9;
        $order->quantity = 1;
        $order->recipient_phone_number = '03123456';
        $order->external_order_uuid = 'uuid-mz';
        $variation = new ProductsVariation();
        $variation->external_id = 'quota:11';

        $result = $this->mz()->placeOrder($order, $variation);

        $this->assertSame('quota:JOB_9', $result->externalOrderId);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::MZ) && $r->hasHeader('Authorization', 'Bearer mz-token'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'primary'));
    }
}
