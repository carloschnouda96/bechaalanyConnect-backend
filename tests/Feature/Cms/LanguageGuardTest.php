<?php

namespace Tests\Feature\Cms;

use Hellotreedigital\Cms\Models\Admin;
use Hellotreedigital\Cms\Models\Language;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The storefront and the API are built for exactly `en` and `ar`. Deleting one blanked every
 * storefront page, renaming a slug does the same, and an added one breaks the forms of every
 * translated record (QA SOLO-007, SOLO-008).
 */
class LanguageGuardTest extends TestCase
{
    private function asSuperAdmin(): static
    {
        $admin = new Admin();
        $admin->forceFill(['name' => 'Lang', 'email' => 'lang_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'), 'admin_role_id' => null])->save();

        return $this->actingAs($admin->refresh(), 'admin');
    }

    private function url(string $path = ''): string
    {
        return '/' . config('hellotree.cms_route_prefix') . '/languages' . $path;
    }

    private function rows(): array
    {
        return DB::table('languages')->orderBy('id')->get(['id', 'slug', 'title', 'direction'])->map(fn ($r) => (array) $r)->all();
    }

    private function language(string $slug): Language
    {
        return Language::where('slug', $slug)->firstOrFail();
    }

    public function test_a_language_cannot_be_deleted_alone_or_in_a_list(): void
    {
        $before = $this->rows();
        $ar = $this->language('ar')->id;

        $this->asSuperAdmin()->delete($this->url('/' . $ar))->assertForbidden();
        // The vendor refuses only a list as long as the table, so repeat an id to get past that.
        $this->asSuperAdmin()->delete($this->url('/' . implode(',', [$ar, $ar, $this->language('en')->id])))->assertForbidden();

        $this->assertSame($before, $this->rows());
    }

    public function test_a_language_cannot_be_added(): void
    {
        $before = $this->rows();

        $this->asSuperAdmin()->get($this->url('/create'))->assertForbidden();
        $this->asSuperAdmin()->post($this->url(), ['slug' => 'fr', 'title' => 'FR', 'direction' => 'ltr'])->assertForbidden();

        $this->assertSame($before, $this->rows());
    }

    public function test_a_language_code_cannot_be_changed(): void
    {
        $before = $this->rows();

        foreach ([['en', 'english'], ['en', 'EN'], ['ar', 'en'], ['ar', '']] as [$slug, $typed]) {
            $this->asSuperAdmin()->putJson($this->url('/' . $this->language($slug)->id), ['slug' => $typed, 'title' => 'X', 'direction' => 'ltr'])
                ->assertStatus(422)->assertJsonValidationErrors('slug');
        }

        $this->assertSame($before, $this->rows());
    }

    public function test_the_title_and_direction_can_still_be_changed(): void
    {
        $ar = $this->language('ar');

        $this->asSuperAdmin()->get($this->url('/' . $ar->id . '/edit'))->assertOk();
        $this->asSuperAdmin()->putJson($this->url('/' . $ar->id), ['slug' => 'ar', 'title' => 'العربية', 'direction' => 'rtl'])->assertOk();
        $this->assertSame(['ar', 'العربية', 'rtl'], array_values($ar->fresh()->only(['slug', 'title', 'direction'])));

        $this->asSuperAdmin()->putJson($this->url('/' . $ar->id), ['slug' => 'ar', 'title' => 'AR', 'direction' => 'sideways'])
            ->assertStatus(422)->assertJsonValidationErrors('direction');
    }

    public function test_the_list_still_opens(): void
    {
        $this->asSuperAdmin()->get($this->url())->assertOk();
    }

    /** `route:cache` keeps a vendor route whose verbs differ from ours, and the first one wins. */
    public function test_a_route_cache_does_not_bring_a_replaced_vendor_save_back(): void
    {
        $routes = app('router')->getRoutes();
        $cached = (new \Illuminate\Routing\CompiledRouteCollection(...array_values($routes->compile())))
            ->setRouter(app('router'))->setContainer(app());

        foreach (['languages', 'admins', 'admin-roles'] as $page) {
            $route = $cached->match(Request::create('/' . config('hellotree.cms_route_prefix') . "/{$page}/1", 'PUT'));
            $this->assertStringStartsWith('App\\Http\\Controllers\\Cms\\', $route->getActionName(), $page);
        }
    }
}
