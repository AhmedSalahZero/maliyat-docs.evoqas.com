<?php

namespace Tests\Feature\Security;

// ══════════════════════════════════════════════════════════════════
//  SecurityHeadersTest
//
//  Proves the browser-protection headers really arrive on real pages
//  (the static test only proves the middleware is written and
//  registered). Checks the sign-in page, a signed-in page, an error
//  page, and that the https-only header appears on https and not on
//  plain http.
//
//  Run:  php artisan test --group=security
// ══════════════════════════════════════════════════════════════════

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('security')]
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sign_in_page_carries_the_protection_headers(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->assertStringContainsString('camera=()', (string) $response->headers->get('Permissions-Policy'));
    }

    public function test_a_signed_in_page_carries_the_protection_headers(): void
    {
        $user = User::factory()->companyAdmin()->create();

        $response = $this->actingAs($user)->get('/app/dashboard');

        $this->assertContains($response->getStatusCode(), [200, 302]);
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_an_error_page_carries_the_protection_headers_too(): void
    {
        $response = $this->get('/this-page-does-not-exist');

        $response->assertNotFound();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_the_https_only_header_is_sent_on_https_and_not_on_http(): void
    {
        $this->get('/login')->assertHeaderMissing('Strict-Transport-Security');

        $secure = $this->get('https://localhost/login');

        $this->assertStringContainsString('max-age=31536000', (string) $secure->headers->get('Strict-Transport-Security'));
    }
}
