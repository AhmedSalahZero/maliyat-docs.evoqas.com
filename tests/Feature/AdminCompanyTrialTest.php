<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  A super_admin extending (or ending) a company's free trial from
//  /admin/companies. Access is decided live from trial_ends_at on
//  every request (User::accessDenialReason), so the new date must be
//  the only thing needed for a locked-out company to get back in.
// ══════════════════════════════════════════════════════════════════
class AdminCompanyTrialTest extends TestCase
{
    use RefreshDatabase;

    private function login(User $user): \Illuminate\Testing\TestResponse
    {
        return $this->post('/login', ['email' => $user->email, 'password' => 'password']);
    }

    private function lapsedCompany(): Company
    {
        return Company::factory()->create([
            'trial_ends_at'      => now()->subDays(3),
            'expiry_notified_at' => now()->subDays(10),
        ]);
    }

    public function test_extending_a_lapsed_trial_lets_the_company_sign_in_again(): void
    {
        $company = $this->lapsedCompany();
        $member  = User::factory()->companyAdmin($company)->create();
        $admin   = User::factory()->superAdmin()->create();

        $this->login($member)->assertSessionHasErrors('email');
        $this->post('/logout');

        $newEnd = now()->addDays(14)->toDateString();

        $this->actingAs($admin)
            ->patch(route('admin.companies.trial', $company), ['trial_ends_at' => $newEnd])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $company->refresh();
        $this->assertSame($newEnd.' 23:59:59', $company->trial_ends_at->format('Y-m-d H:i:s'));
        $this->assertNull($company->expiry_notified_at, 'The reminder email must be able to fire again before the new end.');

        $this->post('/logout');
        $this->login($member)->assertRedirect(route('app.dashboard', absolute: false));
        $this->assertAuthenticatedAs($member);
    }

    public function test_marking_a_company_unlimited_clears_the_end_date(): void
    {
        $company = $this->lapsedCompany();
        $admin   = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->patch(route('admin.companies.trial', $company), ['unlimited' => true, 'trial_ends_at' => null])
            ->assertSessionHasNoErrors();

        $company->refresh();
        $this->assertNull($company->trial_ends_at);
        $this->assertFalse($company->hasLapsed());
    }

    public function test_a_date_in_the_past_is_refused(): void
    {
        $company = $this->lapsedCompany();
        $before  = $company->trial_ends_at->toDateTimeString();
        $admin   = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->patch(route('admin.companies.trial', $company), ['trial_ends_at' => now()->subDay()->toDateString()])
            ->assertSessionHasErrors('trial_ends_at');

        $this->assertSame($before, $company->refresh()->trial_ends_at->toDateTimeString());
    }

    public function test_a_date_past_the_column_range_is_refused(): void
    {
        // trial_ends_at is a MySQL TIMESTAMP, which ends in January 2038.
        $company = $this->lapsedCompany();
        $admin   = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->patch(route('admin.companies.trial', $company), ['trial_ends_at' => '2040-01-01'])
            ->assertSessionHasErrors('trial_ends_at');
    }

    public function test_a_date_is_required_unless_unlimited(): void
    {
        $company = $this->lapsedCompany();
        $admin   = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->patch(route('admin.companies.trial', $company), ['trial_ends_at' => ''])
            ->assertSessionHasErrors('trial_ends_at');
    }

    public function test_choosing_today_keeps_access_until_the_end_of_today(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 09:00:00', config('app.timezone')));

        $company = $this->lapsedCompany();
        $member  = User::factory()->companyAdmin($company)->create();
        $admin   = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->patch(route('admin.companies.trial', $company), ['trial_ends_at' => '2026-12-06'])
            ->assertSessionHasNoErrors();

        $this->travelTo(Carbon::parse('2026-12-06 23:59:00', config('app.timezone')));
        $this->assertNull($member->fresh()->accessDenialReason());

        $this->travelTo(Carbon::parse('2026-12-07 00:00:01', config('app.timezone')));
        $this->assertSame('errors.subscription_expired', $member->fresh()->accessDenialReason());
    }

    public function test_only_a_super_admin_can_change_a_trial(): void
    {
        $company = $this->lapsedCompany();
        $other   = Company::factory()->create();
        $before  = $company->trial_ends_at->toDateTimeString();

        foreach ([User::factory()->companyAdmin($other)->create(), User::factory()->employee($other)->create()] as $user) {
            $this->actingAs($user)
                ->patch(route('admin.companies.trial', $company), ['trial_ends_at' => now()->addMonth()->toDateString()]);
        }

        $this->assertSame($before, $company->refresh()->trial_ends_at->toDateTimeString());
    }

    public function test_the_companies_page_shows_the_trial_state(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-06 09:00:00', config('app.timezone')));

        $lapsed   = $this->lapsedCompany();
        $paid     = Company::factory()->create(['trial_ends_at' => null]);
        $expiring = Company::factory()->create(['trial_ends_at' => Carbon::parse('2026-12-11 23:59:59', config('app.timezone'))]);
        $admin    = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get(route('admin.companies.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('companies.data', fn ($rows) => collect($rows)->contains(fn ($row) => $row['id'] === $lapsed->id
                    && $row['trial_ends_at'] === $lapsed->trial_ends_at->toDateString()
                    && $row['trial_lapsed'] === true
                    && $row['trial_days_left'] === 0)
                    && collect($rows)->contains(fn ($row) => $row['id'] === $paid->id
                    && $row['trial_ends_at'] === null
                    && $row['trial_lapsed'] === false
                    && $row['trial_days_left'] === null)
                    && collect($rows)->contains(fn ($row) => $row['id'] === $expiring->id
                    && $row['trial_ends_at'] === '2026-12-11'
                    && $row['trial_lapsed'] === false
                    && $row['trial_days_left'] === 5)));
    }

    public function test_an_end_in_the_middle_of_the_day_shows_its_time(): void
    {
        // Companies that signed up on their own end at the time of day
        // they registered, not at midnight.
        Carbon::setTestNow(Carbon::parse('2026-12-06 09:00:00', config('app.timezone')));

        $midday = Company::factory()->create(['trial_ends_at' => Carbon::parse('2026-12-12 12:15:38', config('app.timezone'))]);
        $fullDay = Company::factory()->create(['trial_ends_at' => Carbon::parse('2026-12-12 23:59:59', config('app.timezone'))]);
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->get(route('admin.companies.index'))
            ->assertInertia(fn ($page) => $page
                ->where('companies.data', fn ($rows) => collect($rows)->firstWhere('id', $midday->id)['trial_ends_time'] === '12:15'
                    && collect($rows)->firstWhere('id', $fullDay->id)['trial_ends_time'] === null));
    }

    public function test_date_errors_name_the_field_as_the_form_does(): void
    {
        $company = $this->lapsedCompany();
        $admin   = User::factory()->superAdmin()->create(['language' => 'en']);

        foreach ([now()->subDay()->toDateString(), '2040-01-01'] as $date) {
            $this->actingAs($admin)
                ->patch(route('admin.companies.trial', $company), ['trial_ends_at' => $date])
                ->assertSessionHasErrors('trial_ends_at');

            $message = session('errors')->first('trial_ends_at');
            $this->assertStringContainsString('last day', strtolower($message), $date);
            $this->assertStringNotContainsString('2038', $message, $date);
            $this->assertStringNotContainsString('trial ends at', strtolower($message), $date);
        }
    }

    public function test_the_reminder_email_reads_right_for_a_paid_period_too(): void
    {
        // An admin can now set an end date for a company that paid, so
        // the reminder must not call it a free trial, and the date in
        // it is the last day the team can still sign in.
        Carbon::setTestNow(Carbon::parse('2026-12-07 07:00:00', config('app.timezone')));

        $company = Company::factory()->create(['trial_ends_at' => Carbon::parse('2026-12-13 23:59:59', config('app.timezone'))]);

        foreach (['en', 'ar'] as $language) {
            $admin = User::factory()->companyAdmin($company)->create(['language' => $language]);
            $mail  = (new \App\Notifications\TrialEndingNotification($company, 6))->toMail($admin);
            $text  = $mail->subject.' '.$mail->render();

            foreach (['free', 'trying', 'Access stops', 'مجاني', 'لتجربتك', 'يتوقف الدخول في هذا التاريخ'] as $word) {
                $this->assertStringNotContainsString($word, $text, "{$language}: {$word}");
            }
            $this->assertStringContainsString('2026-12-13', $text);
        }

        $translations = file_get_contents(resource_path('js/lang/appTranslations.js'));
        $this->assertStringNotContainsString('free trial ends', $translations);
        $this->assertStringNotContainsString('فترتك المجانية', $translations);
    }
}
