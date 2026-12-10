<?php

namespace Tests\Feature\Security;

// ══════════════════════════════════════════════════════════════════
//  AuthenticationSecurityTest
//
//  Attack tests for signing in, signing out, resetting a password and
//  registering. Each test uses its own random e-mail address so the
//  sign-in lock-out counter of one test can never leak into another.
//
//  Run:  php artisan test --group=security
// ══════════════════════════════════════════════════════════════════

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('security')]
class AuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Right-Passw0rd!';

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
    }

    // ── sign in ─────────────────────────────────────────────────

    public function test_repeated_wrong_passwords_lock_the_sign_in_for_a_while(): void
    {
        $user = $this->makeUser();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong-'.$i]);
        }

        $sixth = $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]);

        $sixth->assertSessionHasErrors('email');
        // Even the CORRECT password must fail after five wrong ones in a row.
        $this->assertGuest();
    }

    public function test_a_wrong_password_and_an_unknown_email_get_the_same_answer(): void
    {
        $user = $this->makeUser();

        $this->post('/login', ['email' => $user->email, 'password' => 'nope-nope-1A!']);
        $forWrong = session('errors')->first('email');

        $this->post('/login', ['email' => 'nobody'.bin2hex(random_bytes(4)).'@example.test', 'password' => 'nope-nope-1A!']);
        $forUnknown = session('errors')->first('email');

        $this->assertNotSame('', $forWrong);
        $this->assertSame($forWrong, $forUnknown, '[SEC-ENUM-LOGIN · LOW] The sign-in form answers differently for a real and an unknown e-mail.');
    }

    public function test_a_correct_password_signs_in_the_control(): void
    {
        $user = $this->makeUser();

        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD]);

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_deactivated_user_can_not_sign_in_even_with_the_right_password(): void
    {
        $user = $this->makeUser(['is_active' => false]);

        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_a_user_of_a_deactivated_company_can_not_sign_in(): void
    {
        $user = $this->makeUser();
        Company::withoutGlobalScopes()->whereKey($this->company->id)->update(['is_active' => false]);

        $this->post('/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_a_user_deactivated_while_signed_in_is_cut_off_on_the_next_page(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        // Same object the session holds, so the change is seen by the next request.
        $user->forceFill(['is_active' => false])->save();

        $this->get('/app/dashboard')->assertRedirect(route('login', absolute: false));
        $this->assertGuest();
    }

    public function test_a_company_deactivated_while_signed_in_is_cut_off_on_the_next_page(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);
        Company::withoutGlobalScopes()->whereKey($this->company->id)->update(['is_active' => false]);

        $this->get('/app/customers')->assertRedirect(route('login', absolute: false));
        $this->assertGuest();
    }

    public function test_a_deactivated_user_can_still_sign_out(): void
    {
        $user = $this->makeUser(['is_active' => false]);

        $this->actingAs($user)->post('/logout');

        $this->assertGuest();
    }

    // ── password reset ──────────────────────────────────────────

    /**
     * DECISION (Dec 2026): the reset form tells a person when the e-mail they
     * typed has no account ("We could not find an account…"), because small
     * business owners mistype addresses and need to know. The sign-up form
     * already reveals taken addresses, so hiding it here alone would add
     * little. The protection that matters is the speed limit, tested below.
     * To hide it completely, remove 'exists:users,email' from
     * ForgotPasswordRequest and replace this test with a same-answer check.
     */
    public function test_the_password_reset_form_sends_mail_only_to_real_accounts(): void
    {
        Notification::fake();
        $user = $this->makeUser();

        $this->post('/forgot-password', ['email' => $user->email])->assertSessionHasNoErrors();
        $this->post('/forgot-password', ['email' => 'ghost'.bin2hex(random_bytes(4)).'@example.test'])->assertSessionHasErrors('email');

        Notification::assertSentToTimes($user, \App\Notifications\ResetPasswordNotification::class, 1);
        Notification::assertCount(1);
    }

    public function test_the_password_reset_form_is_speed_limited_so_it_can_not_be_used_to_scan_addresses(): void
    {
        Notification::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/forgot-password', ['email' => "scan{$i}@example.test"]);
        }

        $this->post('/forgot-password', ['email' => 'scan-last@example.test'])->assertStatus(429);
    }

    public function test_a_reset_token_can_not_be_reused(): void
    {
        $user = $this->makeUser();
        $token = Password::createToken($user);

        $payload = ['token' => $token, 'email' => $user->email, 'password' => 'Brand-New-Passw0rd!', 'password_confirmation' => 'Brand-New-Passw0rd!'];
        $this->post('/reset-password', $payload)->assertSessionHasNoErrors();

        // The first reset signs the person in; sign out so the second attempt is a stranger's.
        Auth::logout();

        $second = $this->post('/reset-password', array_merge($payload, ['password' => 'Another-Passw0rd!1', 'password_confirmation' => 'Another-Passw0rd!1']));

        $second->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('Brand-New-Passw0rd!', (string) DB::table('users')->where('id', $user->id)->value('password')));
    }

    public function test_a_made_up_reset_token_changes_nothing(): void
    {
        $user = $this->makeUser();
        $before = (string) DB::table('users')->where('id', $user->id)->value('password');

        $this->post('/reset-password', ['token' => 'not-a-real-token', 'email' => $user->email, 'password' => 'Hacked-Passw0rd!1', 'password_confirmation' => 'Hacked-Passw0rd!1'])
            ->assertSessionHasErrors('email');

        $this->assertSame($before, (string) DB::table('users')->where('id', $user->id)->value('password'));
    }

    // ── passwords and what the browser receives ─────────────────

    public function test_passwords_are_stored_hashed_never_as_typed(): void
    {
        $user = $this->makeUser(['password' => 'PlainText-Passw0rd!']);

        $stored = (string) DB::table('users')->where('id', $user->id)->value('password');

        $this->assertNotSame('PlainText-Passw0rd!', $stored);
        $this->assertTrue(Hash::check('PlainText-Passw0rd!', $stored));
    }

    public function test_a_page_never_sends_a_password_hash_to_the_browser(): void
    {
        $user = $this->makeUser();
        $hash = (string) DB::table('users')->where('id', $user->id)->value('password');

        $response = $this->actingAs($user)->get('/app/profile');
        $response->assertOk();
        $body = (string) $response->getContent();

        $this->assertStringNotContainsString($hash, $body);
        $this->assertStringNotContainsString('remember_token', $body);
    }

    // ── public sign-up cannot be used to take powers ────────────

    public function test_signing_up_can_not_make_someone_a_platform_admin_or_join_another_company(): void
    {
        Notification::fake();
        $victim = $this->company;

        $this->post('/register', [
            '_hp'                   => '',
            'company_name'          => 'Attacker Trading',
            'currency'              => 'SAR',
            'business_types'        => ['trading'],
            'name'                  => 'Attacker',
            'email'                 => 'attacker'.bin2hex(random_bytes(3)).'@example.test',
            'password'              => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            'language'              => 'en',
            // The extra fields a hand-made request might add:
            'role'                  => 'super_admin',
            'company_id'            => $victim->id,
            'is_active'             => true,
        ]);

        $attacker = User::withoutGlobalScopes()->where('name', 'Attacker')->first();

        $this->assertNotNull($attacker, 'The sign-up did not create a user, so this check proved nothing.');
        $this->assertSame(UserRole::CompanyAdmin->value, $attacker->role, '[SEC-PRIV · CRITICAL] A sign-up chose its own role.');
        $this->assertNotSame($victim->id, $attacker->company_id, '[SEC-PRIV · CRITICAL] A sign-up joined an existing company.');
    }

    // ── guests and sign-out ─────────────────────────────────────

    public function test_a_guest_is_sent_to_sign_in_not_shown_data(): void
    {
        $this->get('/app/dashboard')->assertRedirect(route('login', absolute: false));
        $this->get('/app/customers')->assertRedirect(route('login', absolute: false));
        $this->get('/admin/dashboard')->assertRedirect(route('login', absolute: false));
    }

    public function test_signing_out_ends_the_session(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)->post('/logout');

        $this->assertGuest();
    }

    // ── helpers ─────────────────────────────────────────────────

    /** @param array<string, mixed> $extra */
    private function makeUser(array $extra = []): User
    {
        return User::factory()->companyAdmin($this->company)->create(array_merge([
            'email'    => 'auth-'.bin2hex(random_bytes(5)).'@example.test',
            'password' => self::PASSWORD,
        ], $extra));
    }
}
