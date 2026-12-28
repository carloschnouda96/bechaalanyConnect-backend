<?php

namespace Tests\Feature\Cms;

use App\Category;
use App\FixedSetting;
use App\Models\User;
use App\Product;
use App\ProductPriceVariation;
use App\SeoPage;
use App\UserType;
use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\AdminRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsCmsAdmin;
use Tests\Concerns\CreatesCatalog;
use Tests\TestCase;

/**
 * What the vendor form saves without checking: a name already used (its slug has a unique
 * index), an address that is not one, a rate below zero. Each was a server error or was saved.
 */
class FormRulesTest extends TestCase
{
    use ActsAsCmsAdmin;
    use CreatesCatalog;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function titled(string $title, array $more = []): array
    {
        return $more + [
            'image' => UploadedFile::fake()->image('a.png'), 'is_active' => 'on', 'draft_cms_field' => 0,
            'en' => ['title' => $title, 'name' => $title, 'description' => ''],
            'ar' => ['title' => $title, 'name' => $title, 'description' => ''],
        ];
    }

    private function create(string $page, array $data)
    {
        return $this->actingAs($this->cmsAdmin(), 'admin')->postJson($this->cmsUrl($page), $data);
    }

    private function save(string $page, int $id, array $data)
    {
        return $this->actingAs($this->cmsAdmin(), 'admin')->putJson($this->cmsUrl($page . '/' . $id), $data);
    }

    private function customer(array $more = []): User
    {
        return User::create($more + [
            'username' => 'fr_' . uniqid(), 'email' => 'fr_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'),
            'email_verified' => 1, 'credits_balance' => 0, 'total_purchases' => 0, 'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
    }

    private function userForm(User $user, array $more = []): array
    {
        return $more + ['username' => $user->username, 'email' => $user->email, 'phone_number' => '', 'country' => '', 'email_verified' => 'on', 'draft_cms_field' => 0];
    }

    // --- CMS-002: a name that is already used ---

    #[DataProvider('sluggedPages')]
    public function test_the_same_name_twice_gets_its_own_slug(string $page, string $table): void
    {
        $slug = 'same-name-' . uniqid();
        $variation = $this->createVariation();
        $data = fn () => $this->titled('Same name', [
            'slug' => $slug, 'category_id' => $variation->product->subcategory->category_id,
            'subcategory_id' => $variation->product->subcategory_id, 'product_type_id' => 2,
        ]);

        $this->create($page, $data())->assertOk();
        $this->create($page, $data())->assertOk();
        $this->create($page, $data())->assertOk();

        $this->assertSame([$slug, $slug . '-2', $slug . '-3'], DB::table($table)->where('slug', 'like', $slug . '%')->orderBy('id')->pluck('slug')->all());
    }

    public static function sluggedPages(): array
    {
        return ['categories' => ['categories', 'categories'], 'subcategories' => ['subcategories', 'subcategories'],
            'products' => ['products', 'products'], 'user types' => ['user-types', 'user_types']];
    }

    public function test_a_taken_slug_on_an_edit_gets_a_suffix_and_the_own_slug_stays(): void
    {
        $taken = Category::create(['slug' => 'taken-' . uniqid(), 'is_active' => 1]);
        $mine = Category::create(['slug' => 'mine-' . uniqid(), 'is_active' => 1, 'image' => 'x.png']);

        $this->save('categories', $mine->id, $this->titled('Mine', ['slug' => $mine->slug]))->assertOk();
        $this->assertSame($mine->slug, $mine->fresh()->slug);

        $this->save('categories', $mine->id, $this->titled('Mine', ['slug' => $taken->slug]))->assertOk();
        $this->assertSame($taken->slug . '-2', $mine->fresh()->slug);
    }

    public function test_an_arabic_and_a_very_long_slug_keep_their_letters(): void
    {
        foreach (['شحن-ألعاب-' . uniqid(), str_repeat('n', 191 - 13) . uniqid()] as $slug) {
            $this->create('categories', $this->titled('Long', ['slug' => $slug]))->assertOk();
            $this->create('categories', $this->titled('Long', ['slug' => $slug]))->assertOk();
            $second = Category::orderByDesc('id')->first()->slug;
            $this->assertStringEndsWith('-2', $second);
            $this->assertStringStartsWith(mb_substr($slug, 0, 180), $second);
            $this->assertLessThanOrEqual(191, mb_strlen($second));
        }
    }

    public function test_a_product_keeps_its_slug_when_the_field_is_emptied(): void
    {
        $product = $this->createVariation()->product;

        $this->save('products', $product->id, $this->titled('Kept', ['slug' => '', 'subcategory_id' => $product->subcategory_id, 'product_type_id' => 2]))->assertOk();

        $this->assertSame($product->slug, Product::find($product->id)->slug);
    }

    /** A page's slug names the storefront page it describes, so it is refused and not suffixed. */
    public function test_an_seo_page_needs_a_free_slug(): void
    {
        $slug = 'seo-' . uniqid();
        $this->create('seo-pages', $this->titled('Seo', ['slug' => $slug]))->assertOk();
        $this->create('seo-pages', $this->titled('Seo', ['slug' => $slug]))->assertStatus(422)->assertJsonValidationErrors('slug');
        $this->create('seo-pages', $this->titled('Seo', ['slug' => '']))->assertStatus(422)->assertJsonValidationErrors('slug');
        $this->assertSame(1, SeoPage::where('slug', 'like', 'seo-%')->where('slug', $slug)->count());
    }

    // --- CMS-012: taken or too long ---

    public function test_a_taken_email_or_username_is_a_field_message(): void
    {
        $other = $this->customer();
        $gone = $this->customer();
        $gone->delete();
        $user = $this->customer();

        foreach ([$other, $gone] as $taken) {
            $this->save('users', $user->id, $this->userForm($user, ['email' => $taken->email]))->assertStatus(422)->assertJsonValidationErrors('email');
            $this->save('users', $user->id, $this->userForm($user, ['username' => $taken->username]))->assertStatus(422)->assertJsonValidationErrors('username');
        }

        $this->save('users', $user->id, $this->userForm($user, ['business_name' => 'Shop']))->assertOk();
        $this->assertSame('Shop', $user->fresh()->business_name);
    }

    public function test_a_role_title_that_is_too_long_is_a_field_message(): void
    {
        $this->create('admin-roles', ['title' => str_repeat('r', 192)])->assertStatus(422)->assertJsonValidationErrors('title');

        $role = new AdminRole();
        $role->title = 'Short';
        $role->save();
        $this->save('admin-roles', $role->id, ['title' => str_repeat('r', 192)])->assertStatus(422)->assertJsonValidationErrors('title');
        $this->save('admin-roles', $role->id, ['title' => 'Still short'])->assertOk();
        $this->assertSame('Still short', $role->fresh()->title);
    }

    public function test_a_second_price_for_the_same_user_type_is_a_message(): void
    {
        $variation = $this->createVariation(10);
        $type = UserType::create(['slug' => 'tier-' . uniqid()]);
        $row = ['products_variations_id' => $variation->id, 'user_types_id' => $type->id, 'price' => 8, 'profit_percentage' => '', 'draft_cms_field' => 0];

        $this->create('product-price-variations', $row)->assertOk();
        $this->create('product-price-variations', $row)->assertStatus(422);
        $this->assertSame(1, ProductPriceVariation::where('products_variations_id', $variation->id)->count());
    }

    // --- CMS-004: not an email address ---

    public function test_what_is_not_an_email_address_is_refused(): void
    {
        $user = $this->customer();
        $this->save('users', $user->id, $this->userForm($user, ['email' => 'not-an-email']))->assertStatus(422)->assertJsonValidationErrors('email');

        $role = new AdminRole();
        $role->title = 'Any';
        $role->save();
        $admin = ['name' => 'A', 'password' => 'secret-Password1', 'password_confirmation' => 'secret-Password1', 'admin_role_id' => $role->id];
        $this->create('admins', $admin + ['email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->create('admins', $admin + ['email' => 'real_' . uniqid() . '@example.test'])->assertOk();
        $created = Admin::orderByDesc('id')->where('name', 'A')->first();
        $this->save('admins', $created->id, ['name' => 'A', 'email' => 'nope', 'admin_role_id' => $role->id])->assertStatus(422)->assertJsonValidationErrors('email');

        $contact = ['phone_number' => '03123456', 'location_url' => '', 'en' => ['branch_name' => 'B', 'address' => ''], 'ar' => ['branch_name' => 'B', 'address' => ''], 'draft_cms_field' => 0];
        $this->create('contact-details', $contact + ['email' => 'QA email'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->create('contact-details', $contact + ['email' => ''])->assertOk();
    }

    /** Staff cannot know the right address, and must still be able to change the rest. */
    public function test_a_record_that_already_has_a_bad_address_can_still_be_saved(): void
    {
        $user = $this->customer(['email' => 'old bad address ' . uniqid()]);

        $this->actingAs($this->cmsAdmin(), 'admin')->get($this->cmsUrl('users/' . $user->id . '/edit'))->assertOk();
        $this->save('users', $user->id, $this->userForm($user, ['business_name' => 'Shop']))->assertOk();

        $this->assertSame('Shop', $user->fresh()->business_name);
    }

    // --- SOLO-003: fixed settings ---

    private function settings(): FixedSetting
    {
        return FixedSetting::withoutGlobalScopes()->first()
            ?? FixedSetting::create(['admin_email' => 'shop@example.test', 'default_profit_percentage' => 10, 'lbp_per_usd' => 89500]);
    }

    private function settingsForm(array $more = []): array
    {
        $settings = $this->settings();
        $row = collect($settings->getAttributes())->except(['id', 'logo', 'dark_mode_logo', 'created_at', 'updated_at'])->map(fn ($value) => (string) $value)->all();
        $row['admin_email'] = 'shop@example.test';
        $row['whatsapp_number'] = '96170000000';
        foreach (['en', 'ar'] as $locale) {
            $row[$locale] = array_fill_keys($settings->translatedAttributes, 'Text');
        }

        return $more + ['draft_cms_field' => 0] + $row;
    }

    #[DataProvider('settingsOutOfRange')]
    public function test_a_setting_out_of_range_is_a_field_message(string $field, string $value): void
    {
        $settings = $this->settings();

        $this->save('fixed-settings', $settings->id, $this->settingsForm([$field => $value]))->assertStatus(422)->assertJsonValidationErrors($field);

        $this->assertEquals($settings->getRawOriginal($field), $settings->fresh()->getRawOriginal($field));
    }

    public static function settingsOutOfRange(): array
    {
        return [
            'profit far below zero' => ['default_profit_percentage', '-500'], 'profit that sells free' => ['default_profit_percentage', '-100'],
            'profit empty' => ['default_profit_percentage', ''], 'profit too large' => ['default_profit_percentage', '99999999999'],
            'rate zero' => ['lbp_per_usd', '0'], 'rate below zero' => ['usharez_lbp_per_usd', '-5'],
            'rate too large' => ['lbp_per_usd', '1e18'], 'report rate below zero' => ['report_lbp_per_usd', '-1'],
            'admin email' => ['admin_email', 'not-an-email'], 'company email' => ['company_email', 'not-an-email'],
        ];
    }

    public function test_settings_in_range_are_saved_and_a_rate_can_be_empty(): void
    {
        $settings = $this->settings();

        $this->save('fixed-settings', $settings->id, $this->settingsForm(['default_profit_percentage' => '-5', 'lbp_per_usd' => '90000', 'usharez_lbp_per_usd' => '', 'report_lbp_per_usd' => '', 'company_email' => '']))->assertOk();

        $settings->refresh();
        $this->assertEquals(-5, $settings->default_profit_percentage);
        $this->assertEquals(90000, $settings->lbp_per_usd);
        $this->assertNull($settings->usharez_lbp_per_usd);
    }

    // --- SOLO-002: a label nothing prints ---

    public function test_the_unused_homepage_label_is_not_asked_for_and_keeps_its_text(): void
    {
        $home = \App\HomepageSetting::withoutGlobalScopes()->first() ?? \App\HomepageSetting::create(['whatsapp_number' => 1]);
        $texts = array_fill_keys(array_diff($home->translatedAttributes, ['view_all_button_label']), 'Text');
        foreach (['en', 'ar'] as $locale) {
            $home->translateOrNew($locale)->view_all_button_label = 'Stored ' . $locale;
        }
        $home->save();

        $html = $this->actingAs($this->cmsAdmin(), 'admin')->get($this->cmsUrl('homepage-settings/' . $home->id . '/edit'))->assertOk()->getContent();
        $this->assertStringNotContainsString('view_all_button_label', $html);
        $this->assertStringContainsString('en[categories_section_title]', $html);

        $form = ['en' => $texts, 'ar' => $texts, 'draft_cms_field' => 0];
        $this->save('homepage-settings', $home->id, $form + ['whatsapp_number' => 96170000000])->assertStatus(422)->assertJsonValidationErrors('whatsapp_number');
        $this->save('homepage-settings', $home->id, $form + ['whatsapp_number' => 70000000])->assertOk();

        $home = $home->fresh();
        $this->assertSame('Stored en', $home->translate('en')->view_all_button_label);
        $this->assertSame('Stored ar', $home->translate('ar')->view_all_button_label);
        $this->assertSame('Text', $home->translate('en')->categories_section_title);
    }
}
