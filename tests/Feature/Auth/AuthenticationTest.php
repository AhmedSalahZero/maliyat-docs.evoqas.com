<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  Signing in and out.
//
//  Rewritten from the Breeze scaffolding this project was copied
//  with, which assumed a single `dashboard` route and users without
//  a company. Here every non-admin user belongs to a company and
//  lands on app.dashboard; a super admin lands on admin.dashboard.
//
//  Who is refused entry is covered separately in AccountAccessTest.
// ══════════════════════════════════════════════════════════════════
class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_login_screen_can_be_rendered(): void
    {
        $this->get('/login')->assertOk();
    }

    public function test_a_company_user_lands_on_the_company_dashboard(): void
    {
        $user = User::factory()->companyAdmin()->create();

        $response = $this->post('/login', [
            'email'    => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect(route('app.dashboard', absolute: false));
    }

    public function test_a_super_admin_lands_on_the_admin_dashboard(): void
    {
        $user = User::factory()->superAdmin()->create();

        $response = $this->post('/login', [
            'email'    => $user->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect(route('admin.dashboard', absolute: false));
    }

    // The browser remembers the page that sent it to the login screen.
    // When a super admin's session ran out on /admin/feedback and a
    // company user then signs in on the same tab, that page is not
    // theirs: they used to land on a 403 instead of their dashboard.
    public function test_a_company_user_is_not_sent_to_an_admin_page_left_in_the_browser(): void
    {
        foreach (['employee', 'companyAdmin'] as $role) {
            $user = User::factory()->{$role}()->create();

            $this->get('/admin/feedback')->assertRedirect('/login');

            $this->post('/login', ['email' => $user->email, 'password' => 'password'])
                ->assertRedirect(route('app.dashboard', absolute: false));

            $this->get(route('app.dashboard'))->assertOk();
            $this->post('/logout');
        }
    }

    public function test_a_company_user_still_returns_to_their_own_page_after_signing_in(): void
    {
        $user = User::factory()->employee()->create();

        $this->get('/app/profile')->assertRedirect('/login');

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/app/profile');
    }

    public function test_a_super_admin_still_returns_to_the_admin_page_they_were_on(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->get('/admin/feedback')->assertRedirect('/login');

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect('/admin/feedback');
    }

    public function test_the_wrong_password_is_refused(): void
    {
        $user = User::factory()->companyAdmin()->create();

        $this->post('/login', [
            'email'    => $user->email,
            'password' => 'wrong-password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_an_unknown_email_is_refused(): void
    {
        $this->post('/login', [
            'email'    => 'nobody@example.test',
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_repeated_failures_are_rate_limited(): void
    {
        $user = User::factory()->companyAdmin()->create();

        // The limiter allows five attempts before locking the pair.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password']);
        }

        $response = $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password']);

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString(
            'seconds',
            (string) session('errors')->first('email'),
            'The sixth attempt should be throttled, not just rejected.'
        );
    }

    public function test_users_can_log_out(): void
    {
        $user = User::factory()->companyAdmin()->create();

        $this->actingAs($user)->post('/logout')->assertRedirect('/');

        $this->assertGuest();
    }

    // The browser keeps every page opened in a tab, figures included,
    // for its Back button. After a sign-out the next person on the same
    // computer could press Back and read them. Signed-in pages are kept
    // encrypted, and the login page tells the browser to drop the key.
    public function test_signed_in_pages_are_kept_encrypted_in_the_browser_history(): void
    {
        $pages = [
            route('app.dashboard')   => User::factory()->companyAdmin()->create(),
            route('admin.dashboard') => User::factory()->superAdmin()->create(),
        ];

        foreach ($pages as $url => $user) {
            $page = $this->actingAs($user)->get($url)->assertOk()->inertiaPage();

            $this->assertTrue($page['encryptHistory'], $url);
            $this->assertFalse($page['clearHistory'], "{$url} must not lock the signed-in person's own Back button");
        }
    }

    public function test_logging_out_locks_the_pages_left_in_the_browser_history(): void
    {
        $user = User::factory()->companyAdmin()->create();

        $page = $this->actingAs($user)->followingRedirects()->post('/logout')->assertOk()->inertiaPage();

        $this->assertSame('Auth/Login', $page['component']);
        $this->assertTrue($page['clearHistory']);
    }

    public function test_a_session_that_ended_without_logout_locks_them_too(): void
    {
        // The session ran out.
        $page = $this->followingRedirects()->get(route('app.dashboard'))->assertOk()->inertiaPage();
        $this->assertSame('Auth/Login', $page['component']);
        $this->assertTrue($page['clearHistory']);

        // The account was switched off while signed in.
        $user = User::factory()->companyAdmin()->create(['is_active' => false]);
        $page = $this->actingAs($user)->followingRedirects()->get(route('app.dashboard'))->assertOk()->inertiaPage();
        $this->assertSame('Auth/Login', $page['component']);
        $this->assertTrue($page['clearHistory']);
    }

    // Back after a logout asks the server for the old page and gets the
    // login page again. Inertia corrects the address bar only when that
    // answer differs from the page on screen, and a login refused from
    // the old address loses its error message on the way.
    public function test_every_login_page_is_a_new_page_to_the_browser(): void
    {
        $first  = $this->get('/login')->inertiaPage()['props'];
        $second = $this->get('/login')->inertiaPage()['props'];

        $this->assertNotSame($first['opened_at'], $second['opened_at']);
    }

    // The page the last person had open must not become the first page
    // of whoever signs in next: to another company it is a 404.
    public function test_after_a_logout_the_next_person_starts_on_their_own_home_page(): void
    {
        $left = route('app.reports.index');
        $next = User::factory()->companyAdmin()->create();

        // They pressed Back, which asked for the old page again.
        $this->actingAs(User::factory()->companyAdmin()->create())->post('/logout');
        $this->get($left)->assertRedirect('/login');
        $this->post('/login', ['email' => $next->email, 'password' => 'password'])
            ->assertRedirect(route('app.dashboard', absolute: false));
        $this->post('/logout');

        // The session had already run out when Logout was pressed.
        $this->from($left)->post('/logout')->assertRedirect('/');
        $this->post('/login', ['email' => $next->email, 'password' => 'password'])
            ->assertRedirect(route('app.dashboard', absolute: false));
    }

    public function test_the_same_holds_after_an_account_was_switched_off(): void
    {
        $left = route('app.reports.index');
        $off  = User::factory()->companyAdmin()->create(['is_active' => false]);
        $next = User::factory()->companyAdmin()->create();

        $this->actingAs($off)->get($left)->assertRedirect('/login');
        $this->get($left)->assertRedirect('/login');

        $this->post('/login', ['email' => $next->email, 'password' => 'password'])
            ->assertRedirect(route('app.dashboard', absolute: false));
    }

    // Laravel skips the token check while tests run, so these two switch
    // it back on.
    public function test_logout_works_with_an_old_token_after_the_session_ran_out(): void
    {
        $this->app->instance('env', 'local');

        $this->post('/logout')->assertRedirect('/');

        // Only logout: everything else still needs its token.
        $this->post('/login', ['email' => 'a@example.com', 'password' => 'x'])->assertStatus(419);
    }

    public function test_another_site_cannot_log_somebody_out(): void
    {
        $user = User::factory()->companyAdmin()->create();
        $this->app->instance('env', 'local');

        $this->actingAs($user)->post('/logout', [], ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(419);
        $this->assertAuthenticatedAs($user);

        $this->actingAs($user)->post('/logout', [], ['Sec-Fetch-Site' => 'same-origin'])->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_a_link_opened_before_signing_in_still_opens_after_it(): void
    {
        $user = User::factory()->companyAdmin()->create();

        $this->get(route('app.reports.index'))->assertRedirect('/login');

        $this->post('/login', ['email' => $user->email, 'password' => 'password'])
            ->assertRedirect(route('app.reports.index'));
    }
}
