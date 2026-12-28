<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Corrects category names and a few titles written in capitals.
 *
 * A text changes only while it is still the old one, so nothing staff edited is replaced. The
 * address (slug) of a category never changes, not even "TELECOME": customers and search engines
 * have those links. No supplier sync renames an existing category.
 */
return new class extends Migration
{
    /** Slug => Arabic name. Replaces the English name, or adds the missing Arabic row. */
    private const ARABIC_CATEGORIES = [
        'MOVIE STREAMING' => 'الأفلام والمسلسلات',
        'MUSIC STREAMING' => 'بث الموسيقى',
        'ALFA USHARE BUNDLES' => 'باقات ألفا Ushare',
        'AI TOOLS & AUTOMATION' => 'أدوات الذكاء الاصطناعي والأتمتة',
        'DESIGN AND CREATIVE TOOLS' => 'أدوات التصميم والإبداع',
        'SOCIAL MEDIA SERVICES' => 'خدمات التواصل الاجتماعي',
        'LEARNING TOOLS' => 'أدوات التعلّم',
        'BUSINESS AND WORKFLOW' => 'أدوات الأعمال',
        'CAREER AND RESUME TOOLS' => 'أدوات الوظائف والسيرة الذاتية',
        'ANTIVIRUS' => 'برامج مكافحة الفيروسات',
        'WELLNESS & MEDITATION' => 'الصحة والتأمل',
        'DATING APPS' => 'تطبيقات المواعدة',
        'RECOVER YOUR GMAIL ACCOUNT' => 'استرجاع حساب Gmail',
        'instagram-likes-japan-2fa48fb6a7c0' => 'إعجابات إنستغرام (اليابان)',
        'tiktok-follower-norefill-6749cf908390' => 'متابعو تيك توك (بدون تعويض)',
    ];

    /** [table, locale, column, old text, new text] */
    private const TEXTS = [
        ['categories_translations', 'en', 'title', 'TELECOME', 'Telecom'],
        ['fixed_settings_translations', 'en', 'back_button_label', 'back', 'Back'],

        ['logging_pages_settings_translations', 'en', 'sign_in_title', 'WELCOME BACK', 'Welcome back'],
        ['logging_pages_settings_translations', 'en', 'sign_in_subtitle', 'Login to continue', 'Log in to continue'],
        ['logging_pages_settings_translations', 'en', 'login_button', 'LOGIN', 'Log in'],
        ['logging_pages_settings_translations', 'en', 'google_button', 'CONTINUE WITH GOOGLE', 'Continue with Google'],
        ['logging_pages_settings_translations', 'en', 'sign_up_title', 'CREATE ACCOUNT', 'Create account'],
        ['logging_pages_settings_translations', 'en', 'sign_up_button', 'CREATE ACCOUNT', 'Create account'],
        ['logging_pages_settings_translations', 'en', 'forget_password_label', 'Forgot Password ?', 'Forgot password?'],

        ['about_page_settings_translations', 'en', 'title', 'ABOUT US', 'About us'],
        ['about_page_settings_translations', 'en', 'contact_section_title', 'CONTACT US', 'Contact us'],
        ['about_page_settings_translations', 'en', 'social_section_title', 'FOLLOW US', 'Follow us'],
        ['contact_page_settings_translations', 'en', 'title', 'GET IN TOUCH', 'Get in touch'],
    ];

    public function up(): void
    {
        foreach (self::ARABIC_CATEGORIES as $slug => $arabic) {
            $this->nameInArabic($slug, $arabic);
        }
        foreach (self::TEXTS as [$table, $locale, $column, $old, $new]) {
            $this->swapText($table, $locale, $column, $old, $new);
        }

        // The year this runs, because it may be deployed after New Year.
        $footers = DB::table('fixed_settings_translations')->where('footer_copyright', 'like', '%©2025%')->get(['id', 'footer_copyright']);
        foreach ($footers as $footer) {
            DB::table('fixed_settings_translations')->where('id', $footer->id)->update([
                'footer_copyright' => str_replace('©2025', '©' . now()->year, $footer->footer_copyright),
                'updated_at' => now(),
            ]);
        }
    }

    /** The Arabic names and the year stay: nothing records which rows were new. */
    public function down(): void
    {
        foreach (self::TEXTS as [$table, $locale, $column, $old, $new]) {
            $this->swapText($table, $locale, $column, $new, $old);
        }
    }

    private function nameInArabic(string $slug, string $arabic): void
    {
        foreach (DB::table('categories')->where('slug', $slug)->pluck('id') as $id) {
            $names = DB::table('categories_translations')->where('category_id', $id)->pluck('title', 'locale');

            if (!$names->has('ar')) {
                DB::table('categories_translations')->insert([
                    'category_id' => $id, 'locale' => 'ar', 'title' => $arabic, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } elseif (in_array($names['ar'], [null, '', $slug, $names['en'] ?? null], true)) {
                DB::table('categories_translations')->where('category_id', $id)->where('locale', 'ar')
                    ->update(['title' => $arabic, 'updated_at' => now()]);
            }
        }
    }

    private function swapText(string $table, string $locale, string $column, string $from, string $to): void
    {
        // BINARY: the column ignores case, so "LOGIN" would also match a "Login" staff typed.
        DB::table($table)->where('locale', $locale)->whereRaw("BINARY `{$column}` = ?", [$from])->update([$column => $to, 'updated_at' => now()]);
    }
};
