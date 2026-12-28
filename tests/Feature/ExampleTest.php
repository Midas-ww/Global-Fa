<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/login?local=1');

        $response->assertStatus(200);
    }

    public function test_login_redirects_to_portal(): void
    {
        $response = $this->get('/login');

        $response->assertStatus(302);
    }

    public function test_logout_redirects_to_portal_logout(): void
    {
        $response = $this->post('/logout');

        $response->assertStatus(302);
        $this->assertStringContainsString('localhost:8000/logout', $response->headers->get('Location'));
    }

    public function test_portal_redirects_to_superapp_portal(): void
    {
        $user = User::factory()->create();
        $response = $this->actingAs($user)->get('/sso/portal');

        $response->assertStatus(302);
        $this->assertStringContainsString('localhost:8000/sso/callback', $response->headers->get('Location'));
        $this->assertStringContainsString('target=portal', $response->headers->get('Location'));
    }

    public function test_sso_callback_authenticates_with_configured_secret(): void
    {
        config(['services.sso.secret' => '297008ed9f49ad6198f6846c78235fd9cb5842d8f2184470']);

        $payload = [
            'user_id' => 1,
            'email' => 'superadmin@mjg.com',
            'name' => 'Super Admin',
            'role' => 'super_admin',
            'expires_at' => now()->addMinutes(2)->timestamp,
            'nonce' => 'test-nonce-123',
        ];
        $token = base64_encode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', $token, '297008ed9f49ad6198f6846c78235fd9cb5842d8f2184470');

        $response = $this->get("/sso/callback?token={$token}&signature={$signature}");

        $response->assertRedirect(route('finance.dashboard'));
        $this->assertAuthenticated();
    }
}
