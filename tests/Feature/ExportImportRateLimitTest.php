<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  Report exports and Excel uploads are heavy for the server. Each
//  person gets a cap per minute so one stuck button or script cannot
//  slow the system for every other company. Normal use is far below
//  the cap, and the limit is per person, not shared.
// ══════════════════════════════════════════════════════════════════
class ExportImportRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->admin   = User::factory()->companyAdmin($this->company)->create();

        app(JournalService::class)->seedChartOfAccounts($this->company);
    }

    public function test_the_default_limits_leave_normal_use_alone(): void
    {
        $this->assertSame(20, (int) config('app.export_limit_per_minute', 20));
        $this->assertSame(6, (int) config('app.import_limit_per_minute', 6));

        // A handful of downloads in a row all go through.
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($this->admin)->get('/app/reports/profit-loss/export/excel')->assertOk();
        }
    }

    public function test_too_many_exports_in_a_minute_are_stopped(): void
    {
        config(['app.export_limit_per_minute' => 2]);

        $this->actingAs($this->admin)->get('/app/reports/profit-loss/export/excel')->assertOk();
        $this->actingAs($this->admin)->get('/app/reports/profit-loss/export/excel')->assertOk();
        $this->actingAs($this->admin)->get('/app/reports/profit-loss/export/excel')->assertStatus(429);
    }

    public function test_the_cap_is_shared_by_every_export_report_of_one_person(): void
    {
        config(['app.export_limit_per_minute' => 2]);

        $this->actingAs($this->admin)->get('/app/reports/profit-loss/export/excel')->assertOk();
        $this->actingAs($this->admin)->get('/app/reports/cash-flow/export/excel')->assertOk();
        $this->actingAs($this->admin)->get('/app/reports/trial-balance/export/excel')->assertStatus(429);
    }

    public function test_one_persons_exports_do_not_use_up_a_colleagues(): void
    {
        config(['app.export_limit_per_minute' => 1]);
        $colleague = User::factory()->employee($this->company)->create();

        $this->actingAs($this->admin)->get('/app/reports/profit-loss/export/excel')->assertOk();
        $this->actingAs($this->admin)->get('/app/reports/profit-loss/export/excel')->assertStatus(429);

        $this->actingAs($colleague)->get('/app/reports/profit-loss/export/excel')->assertOk();
    }

    public function test_every_export_route_carries_the_cap(): void
    {
        $missing = [];

        foreach (app('router')->getRoutes() as $route) {
            if (str_contains($route->uri(), '/export/') || str_ends_with((string) $route->getName(), '.export')) {
                if (! in_array('throttle:exports', $route->gatherMiddleware(), true)) {
                    $missing[] = $route->uri();
                }
            }
        }

        $this->assertSame([], $missing, 'Export routes without the rate limit: '.implode(', ', $missing));
    }

    public function test_too_many_uploads_in_a_minute_are_stopped(): void
    {
        config(['app.import_limit_per_minute' => 2]);

        // Empty uploads are refused (422) but still count as attempts.
        $this->actingAs($this->admin)->postJson('/app/imports/customers', [])->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/app/imports/customers', [])->assertStatus(422);
        $this->actingAs($this->admin)->postJson('/app/imports/customers', [])->assertStatus(429);
    }

    public function test_downloading_the_template_is_not_capped_like_an_upload(): void
    {
        config(['app.import_limit_per_minute' => 1]);

        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($this->admin)->get('/app/imports/customers/template')->assertOk();
        }
    }

    public function test_the_too_many_page_is_friendly_in_both_languages(): void
    {
        $this->assertNotSame('errors.page_429_message', __('errors.page_429_message', [], 'en'));
        $this->assertNotSame('errors.page_429_message', __('errors.page_429_message', [], 'ar'));
    }
}
