<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives the redesigned homepage its first content: which categories and products it shows,
 * and a headline that says what the store sells. All of it stays editable in the CMS.
 *
 * Nothing staff have chosen is replaced: products are filled in only while none are picked,
 * categories only while the list is the single "CARDS SECTION" it held, texts only while they
 * are still the old ones. Rows are found by slug, and one that no longer exists is skipped.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        'TELECOME', 'GAMING', 'MOVIE STREAMING', 'CARDS SECTION',
        'LIVE APPLICATIONS', 'ALFA USHARE BUNDLES', 'AI TOOLS & AUTOMATION', 'DESIGN AND CREATIVE TOOLS',
    ];

    /** The first eight are "Popular products"; the rest fill the rows of their own category. */
    private const PRODUCTS = [
        'pubg-auto',
        'touch-direct-recharge-bycel-recharge-touch',
        'FREE FIRE',
        'SPOTIFY',
        'alfa-direct-recharge-bycel-recharge-alfa',
        'CHATGPT PLUS - 1 MONTH - INDIVIDUAL PLAN - PRIVATE',
        'HBO MAX',
        'CANVA PRO',

        'alfa-recharge-vouchers-bycel-voucher-alfa',
        'touch-recharge-vouchers-bycel-voucher-touch',

        'MOBILE LEGENDS', 'clash-of-clans-c181e3decf3b', 'CLASH ROYALE', 'yalla-ludo-diamonds',

        'STARZ PLAY', 'APPLE TV', 'YANGO PLAY', 'VIKI RAKUTEN',
    ];

    /** [table, locale, column, old text, new text] */
    private const TEXTS = [
        ['banner_swiper_translations', 'en', 'title', 'WELCOME TO', 'Top up your games, phone line and subscriptions'],
        ['banner_swiper_translations', 'ar', 'title', 'مرحباً بكم في', 'اشحن ألعابك وخطك واشتراكاتك'],
        ['banner_swiper_translations', 'en', 'subtitle', 'BECHAALANY CONNECT', 'Search for a product, or pick a category below.'],
        ['banner_swiper_translations', 'ar', 'subtitle', 'BECHAALANY CONNECT', 'ابحث عن منتج، أو اختر فئة من الأسفل.'],
        ['banner_swiper_translations', 'en', 'description', 'Where speed and reliability meet to deliver the best digital solutions.', null],
        ['banner_swiper_translations', 'ar', 'description', 'حيث تلتقي السرعة والموثوقية لتقديم أفضل الحلول الرقمية.', null],
        ['homepage_settings_translations', 'en', 'featured_products_section_title', 'FEATURED PRODUCTS', 'Popular products'],
        ['homepage_settings_translations', 'ar', 'featured_products_section_title', 'المنتجات المميزة', 'منتجات شائعة'],
    ];

    private const HINTS = [
        ['homepage-settings', 'featured_products', 'The first 8 are shown as "Popular products". Any after that are shown in a row for their own category (for example games or streaming), up to 4 per category. Drag to reorder. Pick products with a real picture.'],
    ];

    public function up(): void
    {
        $setting = DB::table('homepage_settings')->where('cms_draft_flag', '!=', 1)->value('id');
        if ($setting) {
            $this->fillProducts($setting);
            $this->fillCategories($setting);
        }

        foreach (self::TEXTS as [$table, $locale, $column, $old, $new]) {
            $this->swapText($table, $locale, $column, $old, $new);
        }
        foreach (self::HINTS as [$route, $field, $hint]) {
            $this->setField($route, 'fields', $field, ['description' => $hint]);
        }
        // No page prints this title now. Hidden, never unregistered: a CMS page save drops
        // any column missing from cms_pages.
        $this->setField('homepage-settings', 'translatable_fields', 'latest_products_section_title', ['hide_edit' => 1, 'hide_create' => 1]);
    }

    /** The chosen products and categories stay: by now they may be staff's own choice. */
    public function down(): void
    {
        foreach (self::TEXTS as [$table, $locale, $column, $old, $new]) {
            if ($new !== null) {
                $this->swapText($table, $locale, $column, $new, $old);
            }
        }
        foreach (self::HINTS as [$route, $field]) {
            $this->setField($route, 'fields', $field, ['description' => null]);
        }
        $this->setField('homepage-settings', 'translatable_fields', 'latest_products_section_title', ['hide_edit' => 0, 'hide_create' => 0]);
    }

    private function fillProducts(int $setting): void
    {
        $pivot = 'featured_product_homepage_setting';
        if (DB::table($pivot)->where('homepage_setting_id', $setting)->exists()) {
            return;
        }
        $this->insert($pivot, 'product_id', $setting, $this->idsInOrder('products', self::PRODUCTS));
    }

    private function fillCategories(int $setting): void
    {
        $pivot = 'homepage_category_homepage_setting';
        $current = DB::table($pivot)
            ->join('categories', 'categories.id', '=', "$pivot.category_id")
            ->where('homepage_setting_id', $setting)
            ->pluck('categories.slug')->all();
        if ($current !== [] && $current !== ['CARDS SECTION']) {
            return;
        }
        $ids = $this->idsInOrder('categories', self::CATEGORIES);
        if ($ids === []) {
            return;
        }
        DB::table($pivot)->where('homepage_setting_id', $setting)->delete();
        $this->insert($pivot, 'category_id', $setting, $ids);
    }

    /** @return array<int, int> */
    private function idsInOrder(string $table, array $slugs): array
    {
        $ids = DB::table($table)->whereIn('slug', $slugs)->where('cms_draft_flag', '!=', 1)->pluck('id', 'slug');

        return array_values(array_filter(array_map(fn ($slug) => $ids[$slug] ?? null, $slugs)));
    }

    private function insert(string $pivot, string $column, int $setting, array $ids): void
    {
        DB::table($pivot)->insert(array_map(fn ($id, $i) => [
            $column => $id,
            'homepage_setting_id' => $setting,
            'ht_pos' => $i + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ], $ids, array_keys($ids)));
    }

    private function swapText(string $table, string $locale, string $column, string $from, ?string $to): void
    {
        DB::table($table)->where('locale', $locale)->where($column, $from)->update([$column => $to, 'updated_at' => now()]);
    }

    private function setField(string $route, string $column, string $name, array $values): void
    {
        $page = DB::table('cms_pages')->where('route', $route)->first();
        if (!$page) {
            return;
        }
        $fields = json_decode($page->{$column}, true) ?: [];
        foreach ($fields as $i => $field) {
            if ($field['name'] === $name) {
                $fields[$i] = array_merge($field, $values);
            }
        }
        DB::table('cms_pages')->where('id', $page->id)->update([$column => json_encode($fields)]);
    }
};
