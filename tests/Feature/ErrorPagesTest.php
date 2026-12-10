<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  The error pages (resources/views/errors).
//
//  Somebody who opens a mistyped address or an old bookmark must land
//  on a page that explains what happened and offers a way back — not
//  on a bare "404 | NOT FOUND" with nothing to click.
//
//  Protected here:
//    • every error page has a "Back to Home" link
//    • that link goes to "/", which already sends each kind of person
//      to the right place (company user → dashboard, guest → login)
//    • the pages come in English and Arabic (right-to-left)
//    • the pages never show internal detail (model names, stack traces)
//    • the browser protections from SecurityHeaders are still on them
// ══════════════════════════════════════════════════════════════════
class ErrorPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_that_does_not_exist_offers_a_way_back_home(): void
    {
        $response = $this->get('/there-is-no-such-page');

        $response->assertNotFound();
        $response->assertSee('404');
        $response->assertSee('This page does not exist');
        $response->assertSee('Back to Home');
        $response->assertSee('href="'.url('/').'"', false);
    }

    public function test_the_home_link_sends_a_signed_in_company_user_to_their_dashboard(): void
    {
        $company = Company::factory()->create();
        $admin = User::factory()->companyAdmin($company)->create(['language' => 'en']);

        $this->actingAs($admin)->get('/')->assertRedirect(route('app.dashboard'));
    }

    public function test_the_home_link_sends_a_visitor_who_is_not_signed_in_to_the_login_page(): void
    {
        $response = $this->get('/');

        $response->assertRedirect();
        $this->assertStringContainsString('login', (string) $response->headers->get('Location'));
    }

    public function test_a_missing_record_inside_the_app_shows_the_same_helpful_page(): void
    {
        $company = Company::factory()->create();
        $admin = User::factory()->companyAdmin($company)->create(['language' => 'en']);

        $response = $this->actingAs($admin)->get('/app/reports/customer-statement/999999');

        $response->assertNotFound();
        $response->assertSee('Back to Home');
    }

    public function test_the_page_is_shown_in_arabic_and_right_to_left_for_an_arabic_user(): void
    {
        $company = Company::factory()->create();
        $admin = User::factory()->companyAdmin($company)->create(['language' => 'ar']);

        $response = $this->actingAs($admin)->get('/app/reports/customer-statement/999999');

        $response->assertNotFound();
        $response->assertSee('dir="rtl"', false);
        $response->assertSee('العودة إلى الرئيسية');
        $response->assertSee('هذه الصفحة غير موجودة');
        $response->assertDontSee('Back to Home');
    }

    public function test_a_not_allowed_page_also_offers_a_way_back(): void
    {
        $company = Company::factory()->create();
        $employee = User::factory()->employee($company)->create(['language' => 'en']);

        $response = $this->actingAs($employee)->post('/app/team', [
            'name' => 'Nobody', 'email' => 'nobody@example.com', 'password' => 'Str0ng!Passw0rd', 'password_confirmation' => 'Str0ng!Passw0rd',
        ]);

        $response->assertForbidden();
        $response->assertSee('You do not have access to this page');
        $response->assertSee('Back to Home');
    }

    public function test_the_error_pages_never_show_internal_detail(): void
    {
        $company = Company::factory()->create();
        $admin = User::factory()->companyAdmin($company)->create(['language' => 'en']);

        $body = $this->actingAs($admin)->get('/app/reports/customer-statement/999999')->getContent();

        foreach (['No query results', 'App\\Models', 'Stack trace', 'vendor/laravel', 'ModelNotFoundException'] as $leak) {
            $this->assertStringNotContainsString($leak, $body, "The 404 page leaked: {$leak}");
        }
    }

    public function test_the_error_pages_keep_the_browser_protections(): void
    {
        $response = $this->get('/there-is-no-such-page');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_every_error_page_has_its_words_in_both_languages_and_the_home_link(): void
    {
        foreach (['403', '404', '419', '429', '500'] as $code) {
            $view = resource_path("views/errors/{$code}.blade.php");
            $this->assertFileExists($view, "errors/{$code}.blade.php is missing");

            foreach (['en', 'ar'] as $locale) {
                app()->setLocale($locale);

                foreach (["errors.page_{$code}_title", "errors.page_{$code}_message", 'errors.back_home'] as $key) {
                    $this->assertNotSame($key, __($key), "{$key} has no {$locale} translation");
                }
            }

            $html = view("errors.{$code}")->render();
            $this->assertStringContainsString('href="'.url('/').'"', $html, "errors/{$code} has no Home link");
        }
    }

    public function test_a_wrong_address_inside_the_app_is_shown_in_arabic_to_an_arabic_user(): void
    {
        $admin = User::factory()->companyAdmin(Company::factory()->create())->create(['language' => 'ar']);

        $response = $this->actingAs($admin)->get('/app/there-is-no-such-page');

        $response->assertNotFound();
        $response->assertSee(__('errors.page_404_title', [], 'ar'));
        $response->assertDontSee('This page does not exist');
        $response->assertSee('dir="rtl"', false);
    }

    public function test_a_wrong_address_is_shown_in_english_to_an_english_user(): void
    {
        $admin = User::factory()->companyAdmin(Company::factory()->create())->create(['language' => 'en']);

        $this->actingAs($admin)->get('/app/there-is-no-such-page')
            ->assertNotFound()
            ->assertSee('This page does not exist');
    }

    public function test_a_wrong_address_never_runs_anything(): void
    {
        $this->get('/app/there-is-no-such-page')->assertNotFound();
        $this->get('/admin/there-is-no-such-page')->assertNotFound();
    }

    public function test_a_wrong_address_is_not_found_for_every_method_not_a_405(): void
    {
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->{$method}('/there-is-no-such-page')->assertNotFound();
            $this->{$method}('/app/there-is-no-such-page/..%2F..%2Fetc')->assertNotFound();
        }
    }

    public function test_the_already_deleted_message_exists_in_both_languages(): void
    {
        $this->assertNotSame('errors.already_deleted', __('errors.already_deleted', [], 'en'));
        $this->assertNotSame('errors.already_deleted', __('errors.already_deleted', [], 'ar'));
    }
}
