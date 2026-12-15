<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\OpeningBalance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The reminder a company admin sees until the opening balance is
 * entered (request 2026-12-15): only to a company admin, only while the
 * company has posted none, only during the six months after the company
 * was created, once a day (decision 2026-12-15: the first time the app
 * is opened each day, on any tab or device), and never again once
 * "Do not show this again" is ticked.
 */
class OpeningBalancePromptTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $this->company = Company::factory()->create(['trial_ends_at' => null]);
        $this->admin   = User::factory()->companyAdmin($this->company)->create();
    }

    private function prompt(User $user): array
    {
        $prompt = null;
        $this->actingAs($user)->get('/app/dashboard')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$prompt) {
                $prompt = $page->toArray()['props']['openingBalancePrompt'];
            });

        return $prompt;
    }

    public function test_a_new_company_admin_is_reminded_with_the_last_day(): void
    {
        $this->assertSame(['show' => true, 'last_day' => '2027-06-15'], $this->prompt($this->admin));
    }

    public function test_an_employee_is_not_reminded(): void
    {
        $this->assertFalse($this->prompt(User::factory()->employee($this->company)->create())['show']);
    }

    public function test_no_reminder_once_the_opening_balance_is_posted(): void
    {
        OpeningBalance::create(['company_id' => $this->company->id, 'opening_date' => '2026-12-01', 'status' => 'posted']);

        $this->assertFalse($this->prompt($this->admin)['show']);
    }

    public function test_a_draft_opening_balance_still_reminds(): void
    {
        OpeningBalance::create(['company_id' => $this->company->id, 'opening_date' => '2026-12-01', 'status' => 'draft']);

        $this->assertTrue($this->prompt($this->admin)['show']);
    }

    public function test_no_reminder_after_six_months(): void
    {
        $this->travelTo(Carbon::parse('2027-06-15 18:00:00'));
        $this->assertTrue($this->prompt($this->admin)['show'], 'the last day still reminds');

        $this->travelTo(Carbon::parse('2027-06-16 09:00:00'));
        $this->assertFalse($this->prompt($this->admin)['show']);
    }

    public function test_closing_it_hides_it_for_the_rest_of_the_day_on_every_device(): void
    {
        $this->actingAs($this->admin)->patch('/app/preferences/opening-balance-prompt', ['dont_show' => false])->assertRedirect();

        $admin = $this->admin->fresh();
        $this->assertNull($admin->opening_balance_prompt_dismissed_at, 'Later is not "do not show again"');
        $this->assertFalse($this->prompt($admin)['show'], 'Same day, any page or device');

        $this->travelTo(Carbon::parse('2026-12-15 23:59:00'));
        $this->assertFalse($this->prompt($admin->fresh())['show']);

        // The next day, Cairo time, it shows again.
        $this->travelTo(Carbon::parse('2026-12-16 00:01:00'));
        $this->assertTrue($this->prompt($admin->fresh())['show']);
    }

    public function test_a_new_day_shows_it_even_without_closing_it_the_day_before(): void
    {
        $this->assertTrue($this->prompt($this->admin)['show']);
        $this->assertTrue($this->prompt($this->admin->fresh())['show'], 'Not closed yet: it stays until a button is pressed');
    }

    public function test_do_not_show_again_is_remembered_for_that_admin_only(): void
    {
        $other = User::factory()->companyAdmin($this->company)->create();

        $this->actingAs($this->admin)->patch('/app/preferences/opening-balance-prompt', ['dont_show' => true])->assertRedirect();

        $this->travelTo(Carbon::parse('2026-12-20 09:00:00'));

        $this->assertNotNull($this->admin->fresh()->opening_balance_prompt_dismissed_at);
        $this->assertFalse($this->prompt($this->admin->fresh())['show']);
        $this->assertTrue($this->prompt($other)['show']);
    }
}
