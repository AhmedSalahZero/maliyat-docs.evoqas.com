<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\User;
use App\Models\UserLoginActivity;
use App\Notifications\VerifyEmailCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

// Who may use the app before confirming their email address, and how a
// sign-in is counted.
class UnverifiedAccessTest extends TestCase
{
    use RefreshDatabase;

    private function admin(bool $verified): User
    {
        return User::factory()->companyAdmin(Company::factory()->create())->create([
            'email_verified_at' => $verified ? '2026-01-05 10:00:00' : null,
            'password'          => 'Password123!',
        ]);
    }

    private function resetPassword(User $user, ?string $token = null)
    {
        return $this->post('/reset-password', [
            'token'                 => $token ?? Password::createToken($user),
            'email'                 => $user->email,
            'password'              => 'Brand-new1',
            'password_confirmation' => 'Brand-new1',
        ]);
    }

    public function test_an_unverified_user_with_a_session_is_sent_to_the_code_screen(): void
    {
        config(['auth_verification.enabled' => true]);
        $user = $this->admin(verified: false);

        $this->actingAs($user)->get('/app/dashboard')->assertRedirect(route('verification.notice'));
        $this->actingAs($user)->get('/app/sales')->assertRedirect(route('verification.notice'));

        // The screen they land on knows their address and does not bounce back.
        $props = $this->actingAs($user)->get('/verify-email')->assertOk()->viewData('page')['props'];
        $this->assertSame($user->email, $props['email']);
    }

    public function test_an_unverified_super_admin_is_kept_out_of_the_admin_area(): void
    {
        config(['auth_verification.enabled' => true]);
        $admin = User::factory()->superAdmin()->unverified()->create();

        $this->actingAs($admin)->get('/admin/dashboard')->assertRedirect(route('verification.notice'));
    }

    public function test_a_verified_user_still_gets_in(): void
    {
        config(['auth_verification.enabled' => true]);

        $this->actingAs($this->admin(verified: true))->get('/app/dashboard')->assertOk();
    }

    public function test_nobody_is_held_back_when_verification_is_off(): void
    {
        config(['auth_verification.enabled' => false]);

        $this->actingAs($this->admin(verified: false))->get('/app/dashboard')->assertOk();
    }

    public function test_resetting_the_password_from_the_emailed_link_verifies_the_address(): void
    {
        foreach ([true, false] as $enabled) {
            config(['auth_verification.enabled' => $enabled]);
            $user = $this->admin(verified: false);

            $this->resetPassword($user)->assertRedirect(route('app.dashboard'));

            $this->assertNotNull($user->fresh()->email_verified_at, 'switch '.($enabled ? 'on' : 'off'));
            $this->get('/app/dashboard')->assertOk();
            $this->post('/logout');
        }
    }

    public function test_a_reset_keeps_the_original_verification_date(): void
    {
        $user = $this->admin(verified: true);

        $this->resetPassword($user)->assertSessionHasNoErrors();

        $this->assertSame('2026-01-05 10:00:00', $user->fresh()->email_verified_at->toDateTimeString());
    }

    public function test_a_failed_reset_verifies_nothing(): void
    {
        $user = $this->admin(verified: false);

        $this->resetPassword($user, 'not-a-real-token')->assertSessionHasErrors('email');

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_one_sign_in_is_counted_once(): void
    {
        $user = $this->admin(verified: true);

        $this->post('/login', ['email' => $user->email, 'password' => 'Password123!'])
            ->assertRedirect(route('app.dashboard', absolute: false));
        $this->get('/app/dashboard')->assertOk();

        $this->assertSame(1, $user->fresh()->login_count);
        $this->assertSame(1, UserLoginActivity::where('user_id', $user->id)->count());

        $this->post('/logout');
        $this->post('/login', ['email' => $user->email, 'password' => 'Password123!']);

        $this->assertSame(2, $user->fresh()->login_count);
    }

    // ── A refused sign-in is not a sign-in ───────────────────────

    private function assertNoSignInRecorded(User $user): void
    {
        $this->assertGuest();
        $this->assertSame(0, $user->fresh()->login_count);
        $this->assertNull($user->fresh()->last_login_at);
        $this->assertSame(0, UserLoginActivity::where('user_id', $user->id)->count());
    }

    public function test_a_sign_in_refused_for_an_unverified_email_is_not_recorded(): void
    {
        Notification::fake();
        config(['auth_verification.enabled' => true]);
        $user = $this->admin(verified: false);

        $this->post('/login', ['email' => $user->email, 'password' => 'Password123!', 'remember' => true])
            ->assertSessionHasErrors(['needs_verification' => '1', 'verification_code_sent' => '1']);

        $this->assertNoSignInRecorded($user);
        Notification::assertSentToTimes($user, VerifyEmailCodeNotification::class, 1);
    }

    public function test_a_sign_in_refused_for_a_suspended_user_is_not_recorded(): void
    {
        $user = $this->admin(verified: true);
        $user->forceFill(['is_active' => false])->save();

        $this->post('/login', ['email' => $user->email, 'password' => 'Password123!'])
            ->assertSessionHasErrors(['email' => __($user->fresh()->accessDenialReason())]);

        $this->assertNoSignInRecorded($user);
    }

    public function test_a_wrong_password_says_nothing_about_the_account(): void
    {
        Notification::fake();
        config(['auth_verification.enabled' => true]);
        $user = $this->admin(verified: false);

        $this->post('/login', ['email' => $user->email, 'password' => 'wrong-Password1'])
            ->assertSessionHasErrors(['email' => trans('auth.failed')])
            ->assertSessionDoesntHaveErrors(['needs_verification']);

        $this->assertNoSignInRecorded($user);
        Notification::assertNothingSent();
    }

    // ── The code screen sends the code it talks about ────────────

    public function test_opening_the_code_screen_signed_in_sends_one_code(): void
    {
        Notification::fake();
        config(['auth_verification.enabled' => true]);
        $user = $this->admin(verified: false);

        $this->actingAs($user)->get('/verify-email')->assertOk();
        $this->actingAs($user)->get('/verify-email')->assertOk();

        Notification::assertSentToTimes($user, VerifyEmailCodeNotification::class, 1);
    }

    public function test_an_expired_code_is_replaced_when_the_screen_opens(): void
    {
        Notification::fake();
        config(['auth_verification.enabled' => true]);
        $user = $this->admin(verified: false);

        $this->actingAs($user)->get('/verify-email');
        $this->travel(config('auth_verification.expires_minutes') + 1)->minutes();
        $this->actingAs($user)->get('/verify-email')->assertOk();

        Notification::assertSentToTimes($user, VerifyEmailCodeNotification::class, 2);
    }

    public function test_a_guest_opening_the_code_screen_sends_nothing(): void
    {
        Notification::fake();
        config(['auth_verification.enabled' => true]);
        $user = $this->admin(verified: false);

        $this->get('/verify-email?email='.$user->email)->assertOk();

        Notification::assertNothingSent();
    }

    public function test_the_code_screen_opens_even_when_the_mail_fails(): void
    {
        config(['auth_verification.enabled' => true, 'mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'nope']]);

        $this->actingAs($this->admin(verified: false))->get('/verify-email')->assertOk();
    }
}
