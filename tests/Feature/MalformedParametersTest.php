<?php

namespace Tests\Feature;

use App\ApiKey;
use App\Models\User;
use Hellotreedigital\Cms\Models\Admin;
use Tests\TestCase;

/**
 * QA 2026-12 (ACC-011): a list where a single value belongs crashed these routes with a 500,
 * some with an empty body. A malformed parameter is ignored or answered with a 4xx.
 */
class MalformedParametersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }

    private function customer(): User
    {
        $user = User::create([
            'username' => 'mal_' . uniqid(),
            'email' => 'mal_' . uniqid() . '@example.test',
            'password' => bcrypt('Original-Password1'),
            'email_verified' => 1,
            'credits_balance' => 0,
            'total_purchases' => 0,
            'received_amount' => 0,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $user->forceFill(['api_enabled' => 1])->save();

        return $user;
    }

    private function assertNoCrash($response, string $what): void
    {
        $this->assertLessThan(500, $response->getStatusCode(), $what . ' answered ' . $response->getStatusCode()
            . ': ' . ($response->exception ? get_class($response->exception) . ' ' . $response->exception->getMessage() : ''));
    }

    public function test_customer_lists_survive_a_list_where_a_page_number_belongs(): void
    {
        $user = $this->customer();

        foreach (['/api/en/user/orders?page[]=x', '/api/en/user/notifications?page[]=1', '/api/en/user/orders?per_page[]=1', '/api/en/user/notifications?per_page[]=1'] as $url) {
            $this->assertNoCrash($this->actingAs($user, 'sanctum')->getJson($url), $url);
        }
    }

    public function test_the_reseller_api_survives_lists_in_its_query(): void
    {
        $user = $this->customer();
        [, $plain] = ApiKey::issue($user, 'test');

        foreach (['/api/v1/products?page[]=1', '/api/v1/products?per_page[]=1', '/api/v1/orders?client_order_id[]=x', '/api/v1/orders?status[]=x', '/api/v1/orders?page[]=1', '/api/v1/products?search[]=x'] as $url) {
            $this->assertNoCrash($this->withToken($plain)->getJson($url), $url);
        }
    }

    public function test_sign_in_and_two_factor_setup_survive_lists_in_their_fields(): void
    {
        $user = $this->customer();

        $this->assertNoCrash($this->postJson('/api/en/login', ['email' => $user->email, 'password' => 'Original-Password1', 'device_token' => ['x']]), 'login with device_token[]');
        $this->assertNoCrash($this->postJson('/api/en/login', ['email' => [$user->email], 'password' => ['x']]), 'login with email[]');
        $this->assertNoCrash($this->actingAs($user, 'sanctum')->postJson('/api/en/user/two-factor/setup', ['current_password' => ['x']]), 'two-factor setup with current_password[]');
    }

    public function test_cms_lists_survive_malformed_list_parameters(): void
    {
        $admin = new Admin();
        $admin->forceFill(['name' => 'Mal', 'email' => 'mal_' . uniqid() . '@example.test', 'password' => bcrypt('secret-Password1'), 'admin_role_id' => null])->save();
        $admin = $admin->refresh();

        foreach (['custom_search[]=a', 'sort_by[]=id', 'per_page[]=5', 'per_page=-1', 'per_page=0', 'per_page=abc', 'sort_by=id&sort_by_direction=sideways', 'page[]=2'] as $query) {
            $this->assertNoCrash($this->actingAs($admin, 'admin')->get('/admin/orders?' . $query), '/admin/orders?' . $query);
        }
    }

    public function test_a_missing_cms_asset_is_a_404(): void
    {
        $this->get('/asset?path=missing.css')->assertNotFound();
        $this->assertNoCrash($this->get('/asset?path[]=x'), '/asset?path[]=x');
        $this->assertNoCrash($this->get('/asset'), '/asset');
    }
}
