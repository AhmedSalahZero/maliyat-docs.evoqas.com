<?php

namespace Tests\Feature\Security;

// ══════════════════════════════════════════════════════════════════
//  RoleAccessTest
//
//  Who may do what:
//    • platform owner (super admin)  – the /admin area only;
//    • company admin                 – the company's books and team;
//    • employee                      – daily work, but no team,
//                                      business-type, opening-balance
//                                      or admin powers.
//
//  Also proves, from the live route list, that every page needs a
//  sign-in (except the reviewed public ones) and that the platform
//  area is closed to company users.
//
//  Run:  php artisan test --group=security
// ══════════════════════════════════════════════════════════════════

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Security\Support\ForeignRecords;
use Tests\TestCase;

#[Group('security')]
class RoleAccessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Addresses a signed-out visitor may legitimately reach, each with the
     * reason. Anything else that is open without signing in fails the test.
     */
    private const PUBLIC_URIS = [
        '/'                      => 'sends a visitor to sign in or to their dashboard',
        'login'                  => 'sign-in form',
        'register'               => 'public sign-up (throttled, honeypot)',
        'forgot-password'        => 'password reset request (throttled)',
        'reset-password'         => 'password reset submit (throttled, needs a valid token)',
        'reset-password/{token}' => 'password reset form (needs a valid token)',
        'locale'                 => 'language switch on the sign-in pages',
        'verify-email'           => 'e-mail code screen after sign-up (throttled)',
        'verify-email/resend'    => 'resend the code (throttled)',
        'up'                     => 'health check for the server monitor',
        '{fallbackPlaceholder}'  => 'catch-all that only answers 404, so the page appears in the visitor\'s language',
        'storage/{path}'         => "the framework's route for the private disk; it only answers to signed, time-limited links (see the test below)",
    ];

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
    }

    // ── every page needs a sign-in ──────────────────────────────

    public function test_every_page_and_action_needs_a_signed_in_user_except_the_reviewed_public_ones(): void
    {
        $open = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $middleware = $route->gatherMiddleware();

            if (array_key_exists($uri, self::PUBLIC_URIS)) {
                continue;
            }
            if (! in_array('auth', $middleware, true)) {
                $open[] = '/'.$uri.'  ['.implode(',', $route->methods()).']';
            }
        }

        $this->assertSame([], $open, "[SEC-AUTH · HIGH] Pages reachable without signing in that nobody has reviewed:\n   • ".implode("\n   • ", $open)
            ."\n\nWhy it matters: anything open to visitors is open to the whole internet."
            ."\nHow to fix:     put the route behind the 'auth' middleware, or add it to PUBLIC_URIS here with the reason.");
    }

    public function test_private_files_can_not_be_fetched_by_guessing_their_address(): void
    {
        \Illuminate\Support\Facades\Storage::disk('local')->put('imports/secret-test-file.txt', 'private contents');

        try {
            $response = $this->get('/storage/imports/secret-test-file.txt');

            $this->assertContains($response->getStatusCode(), [403, 404], '[SEC-FILES · HIGH] A private file was served without a signed link.');
            $this->assertStringNotContainsString('private contents', (string) $response->getContent());
        } finally {
            \Illuminate\Support\Facades\Storage::disk('local')->delete('imports/secret-test-file.txt');
        }
    }

    public function test_the_company_area_is_behind_the_member_check_and_the_platform_area_behind_the_admin_check(): void
    {
        $wrong = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            $middleware = $route->gatherMiddleware();

            if (str_starts_with($uri, 'app/') && ! in_array('member', $middleware, true)) {
                $wrong[] = "/{$uri} has no 'member' check";
            }
            if (str_starts_with($uri, 'admin/') && ! in_array('admin', $middleware, true)) {
                $wrong[] = "/{$uri} has no 'admin' check";
            }
        }

        $this->assertSame([], $wrong, "[SEC-ROLE · HIGH] Routes missing their role check:\n   • ".implode("\n   • ", $wrong));
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in_on_every_page_without_a_record(): void
    {
        $leaks = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if ((! str_starts_with($uri, 'app/') && ! str_starts_with($uri, 'admin/')) || $route->parameterNames() !== []) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                $response = $this->call($method, '/'.$uri);
                $location = (string) $response->headers->get('Location');

                if (! $response->isRedirect() || ! str_contains($location, '/login')) {
                    $leaks[] = "{$method} /{$uri}: answered {$response->getStatusCode()}";
                }
            }
        }

        $this->assertSame([], $leaks, "[SEC-AUTH · CRITICAL] A signed-out visitor was not sent to sign in:\n   • ".implode("\n   • ", $leaks));
    }

    // ── the platform area is closed to company users ────────────

    public function test_company_users_are_refused_everywhere_in_the_platform_area(): void
    {
        $users = [
            'company admin' => User::factory()->companyAdmin($this->company)->create(),
            'employee'      => User::factory()->employee($this->company)->create(),
        ];
        $otherCompany = ForeignRecords::create(Company::class, Company::factory()->create()->id);
        $bad = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'admin/')) {
                continue;
            }

            $url = $uri;
            foreach ($route->parameterNames() as $name) {
                $url = str_replace(['{'.$name.'?}', '{'.$name.'}'], (string) $otherCompany['id'], $url);
            }

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                foreach ($users as $who => $user) {
                    $response = $this->actingAs($user)->call($method, '/'.$url);
                    $status = $response->getStatusCode();
                    // Sent back to their own Home (EnsureAdmin). Any other
                    // redirect, such as back() after a save, still fails.
                    $sentHome = $response->isRedirect(route('app.dashboard'));
                    if (! in_array($status, [403, 404], true) && ! $sentHome) {
                        $bad[] = "{$method} /{$url} as {$who}: answered {$status}";
                    }
                }
            }
        }

        $this->assertSame([], $bad, "[SEC-ADMIN · CRITICAL] A company user reached the platform owner's area:\n   • ".implode("\n   • ", $bad));
    }

    public function test_the_platform_owner_is_sent_to_the_admin_area_not_into_a_companys_books(): void
    {
        $super = User::factory()->superAdmin()->create();

        $this->actingAs($super)->get('/app/dashboard')->assertRedirect(route('admin.dashboard', absolute: false));
        $this->actingAs($super)->get('/app/customers')->assertRedirect(route('admin.dashboard', absolute: false));
        $this->actingAs($super)->get('/admin/dashboard')->assertOk();
    }

    // ── what an employee may not do ─────────────────────────────

    public function test_an_employee_can_not_add_or_change_team_members(): void
    {
        $admin = User::factory()->companyAdmin($this->company)->create();
        $employee = User::factory()->employee($this->company)->create();
        $colleague = User::factory()->employee($this->company)->create(['name' => 'Colleague One']);

        $usersBefore = User::withoutGlobalScopes()->count();

        $this->actingAs($employee)->post('/app/team', [
            'name' => 'Sneaky New', 'email' => 'sneaky@example.test',
            'password' => 'Str0ng-Passw0rd!', 'password_confirmation' => 'Str0ng-Passw0rd!',
        ])->assertForbidden();

        $this->actingAs($employee)->patch('/app/team/'.$colleague->id, ['name' => 'Renamed By Employee'])->assertForbidden();
        $this->actingAs($employee)->patch('/app/team/'.$colleague->id.'/toggle-active')->assertForbidden();
        $this->actingAs($employee)->patch('/app/team/'.$admin->id.'/toggle-active')->assertForbidden();

        $this->assertSame($usersBefore, User::withoutGlobalScopes()->count());
        $this->assertSame('Colleague One', $colleague->fresh()->name);
        $this->assertTrue((bool) $admin->fresh()->is_active, 'An employee switched off the company admin.');
        $this->assertTrue((bool) $colleague->fresh()->is_active);
    }

    public function test_an_employee_can_not_change_the_companys_business_types_or_opening_balances(): void
    {
        $employee = User::factory()->employee($this->company)->create();
        $before = $this->company->fresh()->business_types;

        $this->actingAs($employee)->patch('/app/profile/business-types', ['business_types' => ['production']])->assertForbidden();
        $this->actingAs($employee)->post('/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 1000])->assertForbidden();
        $this->actingAs($employee)->put('/app/opening-balance/cash-bank', ['cash_amount' => 1000, 'bank_amount' => 0])->assertForbidden();

        $this->assertSame($before, $this->company->fresh()->business_types);
    }

    public function test_an_employee_can_not_promote_themselves_through_their_profile(): void
    {
        $employee = User::factory()->employee($this->company)->create(['name' => 'Plain Employee']);

        $this->actingAs($employee)->patch('/app/profile', [
            'name'       => 'Plain Employee',
            'role'       => UserRole::CompanyAdmin->value,
            'company_id' => Company::factory()->create()->id,
            'is_active'  => true,
        ]);

        $fresh = User::withoutGlobalScopes()->find($employee->id);
        $this->assertSame(UserRole::Employee->value, $fresh->role, '[SEC-PRIV · CRITICAL] An employee made themselves an administrator.');
        $this->assertSame($this->company->id, $fresh->company_id, '[SEC-PRIV · CRITICAL] A user moved themselves to another company.');
    }

    public function test_a_company_admin_creates_employees_only_in_their_own_company_with_the_employee_role(): void
    {
        // 'language' is set explicitly: a factory-made user does not carry the
        // database default in memory, and the new employee inherits it.
        $admin = User::factory()->companyAdmin($this->company)->create(['language' => 'en']);
        $otherCompany = Company::factory()->create();

        $this->actingAs($admin)->post('/app/team', [
            'name'                  => 'New Hire',
            'email'                 => 'hire'.bin2hex(random_bytes(3)).'@example.test',
            'password'              => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
            // Extra fields a hand-made request might add:
            'role'                  => UserRole::SuperAdmin->value,
            'company_id'            => $otherCompany->id,
        ]);

        $hire = User::withoutGlobalScopes()->where('name', 'New Hire')->first();

        $this->assertNotNull($hire, 'The employee was not created, so this check proved nothing.');
        $this->assertSame(UserRole::Employee->value, $hire->role, '[SEC-PRIV · CRITICAL] An admin created a user with a role of their choice.');
        $this->assertSame($this->company->id, $hire->company_id, '[SEC-PRIV · CRITICAL] An admin created a user inside another company.');
    }

    public function test_an_admin_can_not_switch_off_an_admin_of_another_company(): void
    {
        // The route sweep covers this generically; this pins the most damaging single action.
        $adminA = User::factory()->companyAdmin($this->company)->create();
        $adminB = User::factory()->companyAdmin()->create();

        $status = $this->actingAs($adminA)->patch('/app/team/'.$adminB->id.'/toggle-active')->getStatusCode();

        $this->assertContains($status, [403, 404]);
        $this->assertTrue((bool) DB::table('users')->where('id', $adminB->id)->value('is_active'), '[SEC-TENANT · CRITICAL] An admin switched off a user of another company.');
    }
}
