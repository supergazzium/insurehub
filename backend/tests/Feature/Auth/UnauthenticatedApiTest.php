<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bug 10d/10e — an unauthenticated API request must return 401 JSON, not a
 * 500 "Route [login] not defined" (which also leaked a debug stack trace).
 * Laravel 11 defaults redirectGuestsTo(route('login')); bootstrap/app.php now
 * returns null for api/* so the guest guard throws a plain
 * AuthenticationException → rendered as 401 JSON.
 */
class UnauthenticatedApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_me_without_token_returns_401_json_when_expecting_json(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertStatus(401)
            ->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_auth_me_without_token_returns_401_even_without_accept_json_header(): void
    {
        // The original bug only manifested when the caller did NOT send
        // Accept: application/json (a plain browser/curl request), which made
        // expectsJson() false and triggered the route('login') redirect → 500.
        $response = $this->get('/api/v1/auth/me', ['Accept' => 'text/html']);

        $response->assertStatus(401);
        $this->assertStringNotContainsString('Route [login] not defined', (string) $response->getContent());
    }
}
