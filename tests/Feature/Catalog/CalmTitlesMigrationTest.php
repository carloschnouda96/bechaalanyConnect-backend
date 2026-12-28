<?php

namespace Tests\Feature\Catalog;

use App\Category;
use App\FixedSetting;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The migration that corrects names changes only texts nobody edited, and never an address. */
class CalmTitlesMigrationTest extends TestCase
{
    private function migrate(): void
    {
        (require database_path('migrations/2026_12_28_000005_calm_titles_and_arabic_category_names.php'))->up();
    }

    private function category(string $slug, array $titles): Category
    {
        DB::table('categories')->where('slug', $slug)->update(['slug' => DB::raw("concat('old-', id)")]);
        $category = Category::create(['slug' => $slug, 'cms_draft_flag' => 0]);
        DB::table('categories_translations')->where('category_id', $category->id)->delete();
        foreach ($titles as $locale => $title) {
            DB::table('categories_translations')->insert(['category_id' => $category->id, 'locale' => $locale, 'title' => $title]);
        }

        return $category;
    }

    private function titles(Category $category): array
    {
        return DB::table('categories_translations')->where('category_id', $category->id)->orderByDesc('locale')->pluck('title', 'locale')->all();
    }

    public function test_an_english_name_on_the_arabic_site_is_replaced(): void
    {
        $category = $this->category('ANTIVIRUS', ['en' => 'ANTIVIRUS', 'ar' => 'ANTIVIRUS']);

        $this->migrate();

        $this->assertSame(['en' => 'ANTIVIRUS', 'ar' => 'برامج مكافحة الفيروسات'], $this->titles($category));
    }

    public function test_a_missing_arabic_name_is_added_once(): void
    {
        $category = $this->category('DATING APPS', ['en' => 'DATING APPS']);

        $this->migrate();
        $this->migrate();

        $this->assertSame(['en' => 'DATING APPS', 'ar' => 'تطبيقات المواعدة'], $this->titles($category));
        $this->assertSame(2, DB::table('categories_translations')->where('category_id', $category->id)->count());
    }

    public function test_a_name_staff_wrote_is_kept(): void
    {
        $category = $this->category('LEARNING TOOLS', ['en' => 'LEARNING TOOLS', 'ar' => 'دورات']);

        $this->migrate();

        $this->assertSame('دورات', $this->titles($category)['ar']);
    }

    public function test_telecom_is_spelled_right_and_keeps_its_address(): void
    {
        $category = $this->category('TELECOME', ['en' => 'TELECOME', 'ar' => 'اتصالات']);

        $this->migrate();

        $this->assertSame(['en' => 'Telecom', 'ar' => 'اتصالات'], $this->titles($category));
        $this->assertSame('TELECOME', $category->fresh()->slug);
    }

    public function test_the_footer_gets_this_year_in_both_languages_and_keeps_its_words(): void
    {
        $this->travelTo('2027-01-02');
        $setting = FixedSetting::first() ?? FixedSetting::create([]);
        DB::table('fixed_settings_translations')->where('fixed_setting_id', $setting->id)->delete();
        foreach (['en' => '©2025 Our Shop', 'ar' => '©2025 متجرنا'] as $locale => $text) {
            DB::table('fixed_settings_translations')->insert([
                'fixed_setting_id' => $setting->id, 'locale' => $locale, 'footer_copyright' => $text, 'back_button_label' => 'back',
            ]);
        }

        $this->migrate();

        $rows = DB::table('fixed_settings_translations')->where('fixed_setting_id', $setting->id)->orderByDesc('locale')->get();
        $this->assertSame(['©2027 Our Shop', '©2027 متجرنا'], $rows->pluck('footer_copyright')->all());
        $this->assertSame(['Back', 'back'], $rows->pluck('back_button_label')->all());
    }
}
