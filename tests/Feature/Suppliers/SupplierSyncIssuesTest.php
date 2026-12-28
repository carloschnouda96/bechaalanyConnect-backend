<?php

namespace Tests\Feature\Suppliers;

use App\Product;
use App\ProductsVariation;
use App\Services\Suppliers\SupplierCatalogSync;
use App\Services\Suppliers\SupplierProduct;
use App\SupplierCategory;
use App\Category;
use App\Subcategory;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * "There is an error when importing items from 1stXpanel": the sync used to answer a
 * refused row with a bare error COUNT, so nobody could say what was wrong. These pin
 * that a refusal now carries its reason, and that the failures a long or emoji name
 * could cause no longer stop an import.
 */
class SupplierSyncIssuesTest extends TestCase
{
    private const SOURCE = '1xpanel';

    private Subcategory $subcategory;

    protected function setUp(): void
    {
        parent::setUp();

        $category = Category::create(['slug' => 'issues-' . uniqid(), 'is_active' => 1]);
        $this->subcategory = Subcategory::create(['slug' => 'issues-sub-' . uniqid(), 'category_id' => $category->id, 'is_active' => 1]);
    }

    private function dto(string $id, string $name, string $category, string $categoryName, int $type = Product::TYPE_SOCIAL, string $externalType = 'Default'): SupplierProduct
    {
        return new SupplierProduct(
            externalId: $id,
            name: $name,
            categoryExternalId: $category,
            categoryName: $categoryName,
            categoryImage: null,
            unitCost: 0.0021,
            available: true,
            productTypeId: $type,
            qtyValues: ['min' => 100, 'max' => 10000],
            externalType: $externalType,
        );
    }

    /** Discover, then tick Import on the categories, as an admin does on Supplier imports. */
    private function enable(FakeMappedConnector $connector, array $grouped = [], array $mappedTo = []): void
    {
        (new SupplierCatalogSync())->sync($connector, true);

        foreach (SupplierCategory::withoutGlobalScope('cms_draft_flag')->where('source', self::SOURCE)->get() as $category) {
            $category->import_enabled = true;
            $category->group_as_single_product = in_array($category->external_id, $grouped, true);
            $category->product_id = $mappedTo[$category->external_id] ?? null;
            $category->save();
        }
    }

    public function test_a_type_mismatch_is_reported_with_its_reason_and_a_hint(): void
    {
        $product = Product::create(['slug' => 'wrongtype-' . uniqid(), 'subcategory_id' => $this->subcategory->id, 'product_type_id' => Product::TYPE_CODE, 'is_active' => 1]);
        $connector = new FakeMappedConnector(self::SOURCE, [$this->dto('svc-1', 'Likes', 'likes', 'Instagram Likes')]);
        $this->enable($connector, [], ['likes' => $product->id]);

        $sync = new SupplierCatalogSync();
        $summary = $sync->sync($connector);

        $this->assertSame(1, $summary['errors']);
        $issue = $sync->issues()[0];
        $this->assertSame('mapped_type_mismatch', $issue['code']);
        $this->assertSame('Instagram Likes', $issue['category']);
        $this->assertSame('svc-1', $issue['external_id']);
        $this->assertStringContainsString('its rows need type', $issue['message']);
        $this->assertStringContainsString('Product Type', $issue['hint']);
    }

    public function test_a_grouped_category_that_mixes_service_kinds_refuses_the_odd_row(): void
    {
        $connector = new FakeMappedConnector(self::SOURCE, [
            $this->dto('svc-1', 'Followers', 'followers', 'Followers', Product::TYPE_SOCIAL, 'Default'),
            $this->dto('svc-2', 'Followers package', 'followers', 'Followers', 1, 'Package'),
        ]);
        $this->enable($connector, ['followers']);

        $sync = new SupplierCatalogSync();
        $summary = $sync->sync($connector);

        $this->assertSame(1, $summary['created']);
        $this->assertSame(1, $summary['errors']);
        $this->assertSame('group_type_mismatch', $sync->issues()[0]['code']);
        $this->assertSame(1, ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('external_source', self::SOURCE)->count());
    }

    public function test_very_long_and_emoji_names_import_instead_of_failing(): void
    {
        $long = 'Real Kazakhstan 🇰🇿 Telegram Auto Views ' . str_repeat('Not Limit Post - Include ', 12);
        $this->assertGreaterThan(191, mb_strlen($long));

        $connector = new FakeMappedConnector(self::SOURCE, [$this->dto('svc-long', $long, 'tg-views', $long)]);
        $this->enable($connector);

        $sync = new SupplierCatalogSync();
        $summary = $sync->sync($connector);

        $this->assertSame(0, $summary['errors'], json_encode($sync->issues()));
        $this->assertSame(1, $summary['created']);

        $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('external_id', 'svc-long')->firstOrFail();
        $this->assertLessThanOrEqual(191, mb_strlen($variation->slug));
        $this->assertLessThanOrEqual(191, mb_strlen((string) $variation->translate('en')->name));
        $this->assertLessThanOrEqual(191, mb_strlen(SupplierCategory::withoutGlobalScope('cms_draft_flag')->where('external_id', 'tg-views')->value('name')));
    }

    public function test_one_bad_category_does_not_stop_the_others_being_discovered(): void
    {
        $tooLongId = str_repeat('x', 400);
        $connector = new FakeMappedConnector(self::SOURCE, [
            $this->dto('svc-1', 'One', 'good-one', 'Good One'),
            $this->dto('svc-2', 'Two', $tooLongId, 'Bad'),
            $this->dto('svc-3', 'Three', 'good-two', 'Good Two'),
        ]);

        $sync = new SupplierCatalogSync();
        $sync->sync($connector, true);

        $ids = SupplierCategory::withoutGlobalScope('cms_draft_flag')->where('source', self::SOURCE)->pluck('external_id')->all();
        $this->assertContains('good-one', $ids);
        $this->assertContains('good-two', $ids);
    }

    /** Seen live: a category saved as a CMS draft was looked up through the draft scope, missed, and inserted again. */
    public function test_a_category_saved_as_a_draft_is_refreshed_not_inserted_twice(): void
    {
        $connector = new FakeMappedConnector(self::SOURCE, [$this->dto('svc-1', 'Followers', 'twitter-followerrefill', 'Twitter - follower(Refill)')]);
        (new SupplierCatalogSync())->sync($connector, true);
        $rows = fn () => SupplierCategory::withoutGlobalScope('cms_draft_flag')->where('source', self::SOURCE)->where('external_id', 'twitter-followerrefill');
        $rows()->update(['cms_draft_flag' => 1, 'name' => 'Old name']);

        $sync = new SupplierCatalogSync();
        $sync->sync($connector, true);

        $this->assertSame([], $sync->issues());
        $this->assertSame(1, $rows()->count());
        $this->assertSame('Twitter - follower(Refill)', $rows()->value('name'));
        $this->assertSame(1, (int) $rows()->value('cms_draft_flag'), 'the sync must not publish a draft');
    }

    public function test_rows_refused_for_their_type_import_once_the_product_type_is_corrected(): void
    {
        $product = Product::create(['slug' => 'retyped-' . uniqid(), 'subcategory_id' => $this->subcategory->id, 'product_type_id' => Product::TYPE_USER_ID, 'is_active' => 1]);
        $connector = new FakeMappedConnector(self::SOURCE, [$this->dto('svc-1', 'Likes', 'likes', 'Instagram Likes')]);
        $this->enable($connector, ['likes'], ['likes' => $product->id]);
        $this->assertSame(1, (new SupplierCatalogSync())->sync($connector)['errors']);

        $product->update(['product_type_id' => Product::TYPE_SOCIAL]);
        $summary = (new SupplierCatalogSync())->sync($connector);

        $this->assertSame(0, $summary['errors']);
        $this->assertSame(1, $summary['created']);
        $variation = ProductsVariation::where('product_id', $product->id)->firstOrFail();
        $this->assertSame(1000, (int) $variation->unit_amount);
        $this->assertGreaterThan(0, (float) $variation->price);
    }

    public function test_the_command_prints_why_rows_were_refused_and_remembers_the_run(): void
    {
        $product = Product::create(['slug' => 'wrongtype-' . uniqid(), 'subcategory_id' => $this->subcategory->id, 'product_type_id' => Product::TYPE_CODE, 'is_active' => 1]);
        $connector = new FakeMappedConnector(self::SOURCE, [$this->dto('svc-1', 'Likes', 'likes', 'Instagram Likes')]);
        $this->enable($connector, [], ['likes' => $product->id]);

        $this->app->make(\App\Services\Suppliers\SupplierRegistry::class);
        $this->app->bind(\App\Services\Suppliers\SupplierRegistry::class, fn () => new class($connector) extends \App\Services\Suppliers\SupplierRegistry {
            public function __construct(private $c) {}
            public function get(?string $key): ?\App\Services\Suppliers\Contracts\SupplierConnector { return $this->c; }
        });

        Cache::forget('supplier-sync:last:' . self::SOURCE);

        $this->artisan(self::SOURCE . ':sync')
            ->expectsOutputToContain('[mapped_type_mismatch]')
            ->assertExitCode(0);

        $last = Cache::get('supplier-sync:last:' . self::SOURCE);
        $this->assertTrue($last['ok']);
        $this->assertSame(1, $last['issue_count']);
        $this->assertSame('mapped_type_mismatch', $last['issues'][0]['code']);
    }

    public function test_supplier_health_shows_the_last_sync_and_why_rows_were_refused(): void
    {
        config([
            'services.1xpanel.base_url' => 'https://1xpanel.test',
            'services.1xpanel.key' => 'SECRET-PANEL-KEY',
            'services.1xpanel.enabled' => true,
        ]);
        \Illuminate\Support\Facades\Http::fake();

        Cache::put('supplier-sync:last:1xpanel', [
            'at' => '2026-12-18 10:00:00', 'ok' => true, 'failure' => null,
            'summary' => ['created' => 3, 'updated' => 1, 'errors' => 2],
            'issues' => [['code' => 'mapped_type_mismatch', 'category' => 'Instagram Likes', 'external_id' => 'svc-1', 'message' => 'refused for a test', 'hint' => 'Pick the right product type.']],
            'issue_count' => 2,
        ], now()->addDay());

        $admin = new \Hellotreedigital\Cms\Models\Admin();
        $admin->name = 'Issues Admin';
        $admin->email = 'issues_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        $this->actingAs($admin->refresh(), 'admin')
            ->get('/' . config('hellotree.cms_route_prefix') . '/supplier-health')
            ->assertOk()
            ->assertSee('2 row(s) not imported')
            ->assertSee('mapped_type_mismatch')
            ->assertSee('refused for a test')
            ->assertSee('Pick the right product type.');
    }

    public function test_declared_checkout_inputs_are_stored_and_a_malformed_declaration_refuses_the_row(): void
    {
        $good = $this->dto('svc-ok', 'Netflix', 'streaming', 'Streaming', Product::TYPE_USER_ID, 'Package');
        $good->inputs = [['key' => 'recipient_user', 'kind' => 'whatsapp', 'required' => true]];
        $bad = $this->dto('svc-bad', 'Spotify', 'streaming', 'Streaming', Product::TYPE_USER_ID, 'Package');
        $bad->inputs = [['key' => 'Not Valid', 'kind' => 'whatsapp']];

        $connector = new FakeMappedConnector(self::SOURCE, [$good, $bad]);
        $this->enable($connector);

        $sync = new SupplierCatalogSync();
        $summary = $sync->sync($connector);

        $this->assertSame(1, $summary['errors']);
        $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('external_id', 'svc-ok')->firstOrFail();
        $this->assertSame('whatsapp', $variation->input_fields[0]['kind']);
        $this->assertNull(ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('external_id', 'svc-bad')->first());
    }
}
