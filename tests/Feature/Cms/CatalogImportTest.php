<?php

namespace Tests\Feature\Cms;

use App\Category;
use App\Product;
use App\ProductsVariation;
use App\Subcategory;
use App\Services\Cms\CatalogCsv;
use App\Services\Cms\CatalogImporter;
use Hellotreedigital\Cms\Models\Admin;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Bulk catalog editing has to be boring and predictable, because the blast radius is the
 * whole storefront. The two properties that matter:
 *
 *  1. A dry run writes nothing.
 *  2. Supplier-owned products are never touched — their prices are derived from cost ×
 *     profit % by the sync, so an edit here would either be reverted at the next sync or
 *     fight the markup engine until it was.
 */
class CatalogImportTest extends TestCase
{
    private function admin(): Admin
    {
        $admin = new Admin();
        $admin->name = 'Import Admin';
        $admin->email = 'import_' . uniqid() . '@example.test';
        $admin->password = bcrypt('secret-Password1');
        $admin->admin_role_id = null;
        $admin->save();

        return $admin->refresh();
    }

    private function subcategory(): Subcategory
    {
        $suffix = uniqid();

        $category = Category::create(['slug' => 'cat-' . $suffix, 'is_active' => 1]);

        return Subcategory::create([
            'slug' => 'sub-' . $suffix,
            'category_id' => $category->id,
            'is_active' => 1,
        ]);
    }

    private function manualProduct(Subcategory $subcategory, float $price = 10.00): array
    {
        $suffix = uniqid();

        $product = Product::create([
            'slug' => 'prod-' . $suffix,
            'subcategory_id' => $subcategory->id,
            'product_type_id' => 2,
            'is_active' => 1,
        ]);
        $product->translateOrNew('en')->name = 'Original EN';
        $product->translateOrNew('ar')->name = 'Original AR';
        $product->save();

        $variation = ProductsVariation::create([
            'slug' => 'var-' . $suffix,
            'product_id' => $product->id,
            'price' => $price,
            'cost_price' => 5.00,
            'is_active' => 1,
        ]);

        return [$product, $variation];
    }

    /** Builds a CSV whose header is the real one, so the test cannot drift from the app. */
    private function csv(array $rows): string
    {
        $header = CatalogCsv::header();
        $out = fopen('php://temp', 'r+');
        fputcsv($out, $header, ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($out, array_map(fn ($c) => $row[$c] ?? '', $header), ',', '"', '');
        }

        rewind($out);
        $content = stream_get_contents($out);
        fclose($out);

        return $content;
    }

    private function rowFor(Product $product, ProductsVariation $variation, array $overrides = []): array
    {
        return array_merge([
            'product_slug' => $product->slug,
            'category_slug' => $product->subcategory->category->slug,
            'subcategory_slug' => $product->subcategory->slug,
            'product_type_id' => $product->product_type_id,
            'product_is_active' => 1,
            'variation_slug' => $variation->slug,
            'cost_price' => $variation->cost_price,
            'price' => $variation->price,
            'variation_is_active' => 1,
        ], $overrides);
    }

    private function parse(string $csv): array
    {
        $path = tempnam(sys_get_temp_dir(), 'catalog') . '.csv';
        file_put_contents($path, $csv);
        $parsed = CatalogCsv::parse($path);
        unlink($path);

        return $parsed['rows'];
    }

    public function test_export_round_trips_into_an_unchanged_plan(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $rows = $this->parse($this->csv([$this->rowFor($product, $variation)]));
        $plan = (new CatalogImporter())->plan($rows);

        $this->assertSame(CatalogImporter::UNCHANGED, $plan[0]['action'],
            're-importing the current values must be a no-op');
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $rows = $this->parse($this->csv([
            $this->rowFor($product, $variation, ['price' => '99.00']),
        ]));

        $plan = (new CatalogImporter())->plan($rows);

        $this->assertSame(CatalogImporter::UPDATE, $plan[0]['action']);
        $this->assertEquals(10.00, (float) $variation->fresh()->price, 'plan() must not write');
    }

    public function test_committing_updates_price_and_both_translations(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $rows = $this->parse($this->csv([
            $this->rowFor($product, $variation, [
                'price' => '12.50',
                'product_name_en' => 'Renamed EN',
                'product_name_ar' => 'Renamed AR',
            ]),
        ]));

        $summary = (new CatalogImporter())->apply($rows);

        $this->assertSame(1, $summary['updated']);
        $this->assertEquals(12.50, (float) $variation->fresh()->price);

        $fresh = $product->fresh();
        $this->assertSame('Renamed EN', $fresh->translate('en')->name);
        $this->assertSame('Renamed AR', $fresh->translate('ar')->name);
    }

    public function test_profit_percentage_is_imported_per_variation_and_reprices_from_cost(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $rows = $this->parse($this->csv([
            $this->rowFor($product, $variation, ['profit_percentage' => '40']),
        ]));

        (new CatalogImporter())->apply($rows);

        $fresh = $variation->fresh();
        $this->assertEquals(40.00, (float) $fresh->profit_percentage);
        $this->assertEquals(7.00, (float) $fresh->price, 'cost 5.00 at 40%');
    }

    /** The rule the whole importer is built around. */
    public function test_a_supplier_product_is_skipped_and_left_byte_identical(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $product->external_source = 'yassen';
        $product->external_id = 'ext-1';
        $product->save();

        $before = $variation->fresh()->toArray();

        $rows = $this->parse($this->csv([
            $this->rowFor($product, $variation, ['price' => '999.00', 'product_name_en' => 'Hijacked']),
        ]));

        $plan = (new CatalogImporter())->plan($rows);
        $this->assertSame(CatalogImporter::SKIPPED, $plan[0]['action']);
        $this->assertStringContainsString('yassen', $plan[0]['reason']);

        $summary = (new CatalogImporter())->apply($rows);

        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(0, $summary['updated']);
        $this->assertEquals($before['price'], $variation->fresh()->price);
        $this->assertSame('Original EN', $product->fresh()->translate('en')->name);
    }

    public function test_a_new_product_and_variation_are_created(): void
    {
        $subcategory = $this->subcategory();
        $slug = 'new-' . uniqid();

        $rows = $this->parse($this->csv([[
            'product_slug' => $slug,
            'category_slug' => $subcategory->category->slug,
            'subcategory_slug' => $subcategory->slug,
            'product_type_id' => 2,
            'product_is_active' => 1,
            'product_name_en' => 'Brand new',
            'product_name_ar' => 'جديد',
            'variation_slug' => $slug . '-v1',
            'cost_price' => '4.00',
            'price' => '6.00',
            'variation_is_active' => 1,
        ]]));

        $summary = (new CatalogImporter())->apply($rows);

        $this->assertSame(1, $summary['created']);

        $product = Product::withoutGlobalScope('cms_draft_flag')->where('slug', $slug)->first();
        $this->assertNotNull($product);
        $this->assertNull($product->external_source, 'an imported product is never supplier-owned');
        $this->assertSame('جديد', $product->translate('ar')->name);

        $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('slug', $slug . '-v1')->first();
        $this->assertNotNull($variation);
        $this->assertEquals(6.00, (float) $variation->price);
        $this->assertSame($product->id, $variation->product_id);
    }

    public function test_a_bad_row_fails_alone(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $rows = $this->parse($this->csv([
            ['product_slug' => 'ghost-' . uniqid(), 'subcategory_slug' => 'does-not-exist', 'variation_slug' => 'x'],
            $this->rowFor($product, $variation, ['price' => '21.00']),
        ]));

        $plan = (new CatalogImporter())->plan($rows);

        $this->assertSame(CatalogImporter::ERROR, $plan[0]['action']);
        $this->assertSame(CatalogImporter::UPDATE, $plan[1]['action']);

        $summary = (new CatalogImporter())->apply($rows);

        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(1, $summary['updated']);
        $this->assertEquals(21.00, (float) $variation->fresh()->price);
    }

    public function test_a_blank_cell_leaves_the_value_alone(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $rows = $this->parse($this->csv([
            $this->rowFor($product, $variation, ['price' => '', 'cost_price' => '']),
        ]));

        (new CatalogImporter())->apply($rows);

        $this->assertEquals(10.00, (float) $variation->fresh()->price);
        $this->assertEquals(5.00, (float) $variation->fresh()->cost_price);
    }

    public function test_export_downloads_a_csv_with_the_shared_header(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')
            ->get('/' . config('hellotree.cms_route_prefix') . '/catalog-import/export');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('Content-Type'));

        $body = $response->streamedContent();
        $this->assertStringContainsString(CatalogCsv::line(array_slice(CatalogCsv::header(), 0, 3)), $body);
    }

    public function test_preview_stages_the_file_without_writing(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $csv = $this->csv([$this->rowFor($product, $variation, ['price' => '77.00'])]);

        $this->actingAs($this->admin(), 'admin')
            ->post('/' . config('hellotree.cms_route_prefix') . '/catalog-import/preview', [
                'file' => UploadedFile::fake()->createWithContent('catalog.csv', $csv),
            ])
            ->assertOk()
            ->assertSee('to update', false);

        $this->assertEquals(10.00, (float) $variation->fresh()->price, 'preview must not write');
    }

    public function test_commit_refuses_a_path_outside_the_staging_directory(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post('/' . config('hellotree.cms_route_prefix') . '/catalog-import', [
                'path' => '../../.env',
                'hash' => str_repeat('a', 64),
            ])
            ->assertSessionHasErrors('file');
    }

    public function test_the_page_requires_an_admin(): void
    {
        $this->get('/' . config('hellotree.cms_route_prefix') . '/catalog-import')->assertRedirect();
    }

    public static function badNumbers(): array
    {
        return [
            'a thousands separator, as Excel writes it' => ['price', '1,250.00'],
            'a currency sign' => ['price', '$1250'],
            'words' => ['price', 'abc'],
            'a negative price' => ['price', '-5'],
            'a negative cost' => ['cost_price', '-1'],
            'a profit that is not a number' => ['profit_percentage', '10%'],
            'a decimal comma' => ['price', '12,5'],
        ];
    }

    /** "1,250.00" was read as 1 and sold for $1; "$1250" and "abc" were read as 0. */
    #[\PHPUnit\Framework\Attributes\DataProvider('badNumbers')]
    public function test_a_cell_that_is_not_a_plain_number_is_refused_and_changes_nothing(string $column, string $value): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory, 1250.00);

        $rows = $this->parse($this->csv([$this->rowFor($product, $variation, [$column => $value])]));

        $plan = (new CatalogImporter())->plan($rows);
        $this->assertSame(CatalogImporter::ERROR, $plan[0]['action']);
        $this->assertStringContainsString($column, (string) $plan[0]['reason']);

        (new CatalogImporter())->apply($rows);
        $this->assertEquals(1250.00, (float) $variation->fresh()->price);
    }

    /** The forms allow a profit of -100 to 10000, and the export writes what they stored. */
    public function test_an_export_with_a_negative_profit_re_imports_unchanged(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);
        $variation->forceFill(['cost_price' => 10, 'profit_percentage' => -5])->save();
        $variation = $variation->fresh();

        // As the export writes the cell.
        $rows = $this->parse($this->csv([$this->rowFor($product, $variation, ['profit_percentage' => '-5.000'])]));

        $plan = (new CatalogImporter())->plan($rows);
        $this->assertSame(CatalogImporter::UNCHANGED, $plan[0]['action'], (string) ($plan[0]['reason'] ?? ''));
    }

    public function test_a_profit_outside_what_the_forms_allow_is_refused(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        foreach (['-101', '10001'] as $value) {
            $rows = $this->parse($this->csv([$this->rowFor($product, $variation, ['profit_percentage' => $value])]));
            $plan = (new CatalogImporter())->plan($rows);
            $this->assertSame(CatalogImporter::ERROR, $plan[0]['action'], $value);
            $this->assertStringContainsString('profit_percentage', (string) $plan[0]['reason']);
        }
    }

    public function test_a_plain_number_with_decimals_is_still_imported(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $rows = $this->parse($this->csv([$this->rowFor($product, $variation, ['price' => ' 1250.5 '])]));

        $this->assertSame(CatalogImporter::UPDATE, (new CatalogImporter())->plan($rows)[0]['action']);
    }

    public function test_a_slug_that_is_not_url_safe_is_refused(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);

        $rows = $this->parse($this->csv([$this->rowFor($product, $variation, ['product_slug' => '=HYPERLINK("http://evil.test")'])]));

        $this->assertSame(CatalogImporter::ERROR, (new CatalogImporter())->plan($rows)[0]['action']);
    }

    public function test_an_old_slug_is_exported_as_text_not_as_a_formula(): void
    {
        $subcategory = $this->subcategory();
        [$product] = $this->manualProduct($subcategory);
        $product->forceFill(['slug' => '=cmd-' . uniqid()])->save();

        $exported = collect(iterator_to_array(CatalogCsv::rows(), false))->firstWhere('product_slug', "'" . $product->slug);

        $this->assertNotNull($exported);
    }

    public function test_every_exported_cell_is_quoted_so_a_semicolon_cannot_start_a_new_cell(): void
    {
        $this->assertSame('"a;=1+1;b","","5"', CatalogCsv::line(['a;=1+1;b', null, 5]));
    }

    public function test_a_quoted_export_line_parses_back_to_the_same_values(): void
    {
        $this->assertSame(['a;=1+1;b', '', '5', 'say "hi"'], str_getcsv(CatalogCsv::line(['a;=1+1;b', null, 5, 'say "hi"']), ',', '"', ''));
    }

    public function test_an_unedited_export_re_imports_with_no_errors(): void
    {
        $subcategory = $this->subcategory();
        [$product] = $this->manualProduct($subcategory);

        $body = $this->actingAs($this->admin(), 'admin')
            ->get('/' . config('hellotree.cms_route_prefix') . '/catalog-import/export')
            ->streamedContent();

        $rows = $this->parse($body);
        $mine = collect($rows)->firstWhere('product_slug', $product->slug);
        $this->assertNotNull($mine, 'the exported file must parse back into its rows');
        $this->assertSame(CatalogImporter::UNCHANGED, (new CatalogImporter())->plan([$mine])[0]['action']);
    }

    // --- A new variation always gets a price (CMS-014) ------------------------------

    /** A line that adds one variation to an existing product. */
    private function newVariationRow(Product $product, array $cells): array
    {
        return $cells + ['product_slug' => $product->slug, 'variation_slug' => 'new-' . uniqid(), 'variation_is_active' => 1];
    }

    public function test_a_new_variation_with_a_cost_and_a_profit_is_priced_from_them(): void
    {
        [$product] = $this->manualProduct($this->subcategory());

        foreach ([[['cost_price' => '1', 'profit_percentage' => '10'], 1.1], [['cost_price' => '0.001', 'profit_percentage' => '100', 'unit_amount' => '1000'], 2.0]] as [$cells, $price]) {
            $row = $this->newVariationRow($product, $cells);
            $rows = $this->parse($this->csv([$row]));

            $plan = (new CatalogImporter())->plan($rows);
            $this->assertSame(CatalogImporter::UPDATE, $plan[0]['action'], (string) $plan[0]['reason']);
            $this->assertEquals([null, $price], $plan[0]['changes']['variation']['price'] ?? 'the preview shows no price');

            (new CatalogImporter())->apply($rows);
            $variation = ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('slug', $row['variation_slug'])->firstOrFail();
            $this->assertEquals($price, (float) $variation->price);
            $this->assertFalse((bool) $variation->manual_price, 'it follows its cost, as on the variation form');
        }
    }

    public static function pricelessRows(): array
    {
        return [
            'nothing to price from' => [[]],
            'a cost alone' => [['cost_price' => '4']],
            'a profit with no cost' => [['profit_percentage' => '10']],
            'a price of 0' => [['cost_price' => '4', 'price' => '0']],
            'a profit of -100' => [['cost_price' => '4', 'profit_percentage' => '-100']],
            'a price that rounds to 0' => [['cost_price' => '0.0001', 'profit_percentage' => '10']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pricelessRows')]
    public function test_a_new_variation_that_would_cost_nothing_is_refused(array $cells): void
    {
        [$product] = $this->manualProduct($this->subcategory());
        $row = $this->newVariationRow($product, $cells);
        $rows = $this->parse($this->csv([$row]));

        $plan = (new CatalogImporter())->plan($rows);
        $this->assertSame(CatalogImporter::ERROR, $plan[0]['action']);
        $this->assertStringContainsString('price', (string) $plan[0]['reason']);

        (new CatalogImporter())->apply($rows);
        $this->assertDatabaseMissing('products_variations', ['slug' => $row['variation_slug']]);
    }

    // --- The preview refuses what Apply cannot save or would misread (CMS-016) --------

    public static function unsavableCells(): array
    {
        return [
            'a product type that does not exist' => ['product_type_id', '99'],
            'an unknown word for the product' => ['product_is_active', 'oui'],
            'an unknown word for the variation' => ['variation_is_active', 'maybe'],
            'a name longer than its column' => ['product_name_en', str_repeat('n', 192)],
            'a price larger than its column' => ['price', '99999999999'],
            'an amount larger than its column' => ['unit_amount', '99999999999'],
            'a price above the limit of the price screens' => ['price', '2000000'],
            'a profit above the limit of the forms' => ['profit_percentage', '20000'],
            'a unit label longer than its column' => ['variation_unit_label_en', str_repeat('n', 192)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsavableCells')]
    public function test_a_cell_apply_cannot_save_is_an_error_in_the_preview(string $column, string $value): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);
        [$other, $otherVariation] = $this->manualProduct($subcategory);
        $new = $this->rowFor($product, $variation, ['product_slug' => 'fresh-' . uniqid(), 'variation_slug' => 'fresh-' . uniqid(), $column => $value]);
        $rows = $this->parse($this->csv([
            $this->rowFor($product, $variation, [$column => $value]),
            $new,
            $this->rowFor($other, $otherVariation, ['price' => '21']),
        ]));

        $plan = (new CatalogImporter())->plan($rows);
        foreach ([0, 1] as $i) {
            $this->assertSame(CatalogImporter::ERROR, $plan[$i]['action'], "row {$i}");
            $this->assertStringContainsString($column, (string) $plan[$i]['reason']);
        }

        (new CatalogImporter())->apply($rows);
        $this->assertSame(1, (int) $variation->fresh()->is_active, 'switched off by a word nobody checked');
        $this->assertEquals(21.0, (float) $otherVariation->fresh()->price, 'one bad line must not cost the others');
        $this->assertDatabaseMissing('products', ['slug' => $new['product_slug']]);
    }

    public function test_the_yes_and_no_words_a_spreadsheet_writes_are_read(): void
    {
        [$product, $variation] = $this->manualProduct($this->subcategory());

        foreach (['1' => 1, 'TRUE' => 1, 'Yes' => 1, 'y' => 1, '0' => 0, 'FALSE' => 0, 'no' => 0, 'N' => 0] as $word => $expected) {
            (new CatalogImporter())->apply($this->parse($this->csv([$this->rowFor($product, $variation, ['variation_is_active' => (string) $word])])));
            $this->assertSame($expected, (int) $variation->fresh()->is_active, (string) $word);
        }
    }

    /** The public % and a user type's % are both re-priced from the cost, so either can outgrow its column. */
    public function test_a_cost_that_prices_an_existing_variation_out_of_range_is_refused(): void
    {
        $subcategory = $this->subcategory();
        [$product, $variation] = $this->manualProduct($subcategory);
        [$other, $otherVariation] = $this->manualProduct($subcategory);
        \App\ProductPriceVariation::create(['products_variations_id' => $variation->id, 'user_types_id' => \App\UserType::create(['slug' => 'tier-' . uniqid()])->id, 'profit_percentage' => 10]);
        $cost = (float) $variation->fresh()->cost_price;

        foreach ([['cost_price' => '999999999'], ['cost_price' => '900000', 'unit_amount' => '100000'], ['cost_price' => '900000', 'profit_percentage' => '9000']] as $cells) {
            $line = $cells + ['product_slug' => $product->slug, 'variation_slug' => $variation->slug];
            $rows = $this->parse($this->csv([$line, $this->rowFor($other, $otherVariation, ['price' => '21'])]));

            $plan = (new CatalogImporter())->plan($rows);
            $this->assertSame(CatalogImporter::ERROR, $plan[0]['action'], json_encode($cells));

            (new CatalogImporter())->apply($rows);
            $this->assertEquals($cost, (float) $variation->fresh()->cost_price);
            $this->assertEquals(21.0, (float) $otherVariation->fresh()->price);
        }
    }

    /** What a line copied from an export looks like: price, cost and profit % all filled in. */
    public function test_a_new_variation_with_all_three_figures_is_sold_at_the_price_the_preview_shows(): void
    {
        [$product] = $this->manualProduct($this->subcategory());
        $row = $this->newVariationRow($product, ['price' => '7.5', 'cost_price' => '4', 'profit_percentage' => '10']);
        $rows = $this->parse($this->csv([$row]));

        $shown = (new CatalogImporter())->plan($rows)[0]['changes']['variation']['price'][1];
        (new CatalogImporter())->apply($rows);

        $this->assertEquals(7.5, $shown);
        $this->assertEquals($shown, (float) ProductsVariation::withoutGlobalScope('cms_draft_flag')->where('slug', $row['variation_slug'])->firstOrFail()->price);
    }
}
