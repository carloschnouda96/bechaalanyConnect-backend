<?php

namespace Tests\Feature\Catalog;

use App\HomepageSetting;
use App\Product;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/** The migration that fills the new homepage never replaces what staff chose or wrote. */
class HomepageContentMigrationTest extends TestCase
{
    use CreatesCatalog;

    private int $setting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setting = (HomepageSetting::without('featured_products')->first() ?? HomepageSetting::create([]))->id;
        DB::table('featured_product_homepage_setting')->delete();
        DB::table('homepage_category_homepage_setting')->delete();
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_28_000003_fill_new_homepage.php'))->up();
    }

    private function product(string $slug): Product
    {
        $product = $this->createVariation(5)->product;
        DB::table('products')->where('id', $product->id)->update(['slug' => $slug]);

        return $product;
    }

    private function featured(): array
    {
        return DB::table('featured_product_homepage_setting')->orderBy('ht_pos')->pluck('product_id')->all();
    }

    public function test_it_fills_an_empty_list_in_order_and_skips_missing_products(): void
    {
        DB::table('products')->whereIn('slug', ['SPOTIFY', 'pubg-auto'])->update(['slug' => DB::raw("concat('old-', id)")]);
        $spotify = $this->product('SPOTIFY');
        $pubg = $this->product('pubg-auto');

        $this->migrate();

        $ours = array_values(array_intersect($this->featured(), [$spotify->id, $pubg->id]));
        $this->assertSame([$pubg->id, $spotify->id], $ours);
    }

    public function test_it_keeps_what_staff_already_chose(): void
    {
        $chosen = $this->product('chosen-' . uniqid());
        DB::table('featured_product_homepage_setting')->insert(['homepage_setting_id' => $this->setting, 'product_id' => $chosen->id, 'ht_pos' => 1]);
        $category = $chosen->subcategory->category_id;
        DB::table('homepage_category_homepage_setting')->insert(['homepage_setting_id' => $this->setting, 'category_id' => $category, 'ht_pos' => 1]);

        $this->migrate();

        $this->assertSame([$chosen->id], $this->featured());
        $this->assertSame([$category], DB::table('homepage_category_homepage_setting')->pluck('category_id')->all());
    }
}
