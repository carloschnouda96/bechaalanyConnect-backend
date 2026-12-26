<?php

namespace Tests\Feature;

use App\ApiKey;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** One error shape per API: `{message, code}` for the storefront, `{error: {code, message}}` for resellers. */
class ApiErrorShapeTest extends TestCase
{
    private function customer(): User
    {
        $user = User::create([
            'username' => 'shape_' . uniqid(),
            'email' => 'shape_' . uniqid() . '@example.test',
            'password' => bcrypt('secret-Password1'),
            'email_verified' => 1,
            'verification_statuses_id' => User::VERIFICATION_APPROVED,
        ]);
        $user->forceFill(['api_enabled' => true])->save();

        return $user;
    }

    private function asReseller(): self
    {
        return $this->withHeader('Authorization', 'Bearer ' . ApiKey::issue($this->customer(), 't', null)[1]);
    }

    public function test_reseller_errors_from_the_framework_are_documented_ones(): void
    {
        $api = $this->asReseller();

        $api->getJson('/api/v1/orders/abc')->assertStatus(404)->assertJsonPath('error.code', 'not_found')->assertJsonMissingPath('code');
        $api->getJson('/api/v1/nothing')->assertStatus(404)->assertJsonPath('error.code', 'not_found');
        $response = $api->putJson('/api/v1/orders')->assertStatus(405);
        $this->assertNotEmpty($response->json('error.message'));
        $this->assertSame('http_error', $response->json('error.code'));
        $this->assertNotEmpty($response->headers->get('Allow'));
    }

    public function test_reseller_rate_limit_says_so_and_says_how_long(): void
    {
        $api = $this->asReseller();
        for ($i = 0; $i < 125; $i++) {
            $response = $api->getJson('/api/v1/balance');
        }

        $response->assertStatus(429)->assertJsonPath('error.code', 'rate_limited');
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }

    public function test_an_unexpected_reseller_error_keeps_its_reference(): void
    {
        Route::get('/api/v1/boom', fn () => throw new \RuntimeException('secret detail'));
        config(['app.debug' => false]);

        $response = $this->getJson('/api/v1/boom')->assertStatus(500)->assertJsonPath('error.code', 'server_error');
        $this->assertNotEmpty($response->json('error.ref'));
        $this->assertStringNotContainsString('secret detail', $response->getContent());
    }

    public function test_storefront_rate_limit_keeps_its_shape_and_says_how_long(): void
    {
        Sanctum::actingAs($this->customer());
        for ($i = 0; $i < 20; $i++) {
            $this->deleteJson('/api/en/user/two-factor/devices');
        }

        $response = $this->deleteJson('/api/en/user/two-factor/devices')->assertStatus(429)->assertJsonPath('code', 'rate_limited');
        $this->assertNotEmpty($response->json('message'));
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }

    public function test_a_signed_out_caller_gets_401_whatever_they_accept(): void
    {
        foreach (['/api/en/user/profile', '/api/en/user/orders'] as $path) {
            $this->get($path)->assertStatus(401)->assertJsonPath('code', 'unauthenticated');
        }
    }

    public function test_a_missing_notification_says_so_with_a_code(): void
    {
        Sanctum::actingAs($this->customer());

        foreach ([$this->deleteJson('/api/user/notifications/999999999'), $this->postJson('/api/user/notifications/999999999/acknowledge')] as $response) {
            $response->assertStatus(404)->assertExactJson(['message' => 'Notification not found.', 'code' => 'not_found']);
        }
    }

    public function test_a_missing_api_key_is_not_called_an_order(): void
    {
        Sanctum::actingAs($this->customer());

        $this->deleteJson('/api/user/api-keys/999999999')->assertStatus(404)
            ->assertExactJson(['message' => 'API key not found.', 'code' => 'not_found']);
        $this->assertNotSame('api.api_keys.not_found', __('api.api_keys.not_found', [], 'ar'));
        $this->assertNotSame('API key not found.', __('api.api_keys.not_found', [], 'ar'));
    }

    public function test_a_second_identity_submission_has_a_code(): void
    {
        $user = $this->customer();
        $user->forceFill(['verification_statuses_id' => User::VERIFICATION_PENDING])->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/en/kyc/submit')->assertStatus(409)->assertJsonPath('code', 'kyc_already_submitted');
    }
}
