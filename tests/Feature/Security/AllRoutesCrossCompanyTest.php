<?php

namespace Tests\Feature\Security;

// ══════════════════════════════════════════════════════════════════
//  AllRoutesCrossCompanyTest
//
//  THE big isolation test. For every page and action of the app that
//  works on ONE record (a sale, a customer, a payment, a user …):
//
//    1. a bare record of that kind is created for company B;
//    2. a signed-in admin of company A, and then an employee of
//       company A, try it with every method the route accepts
//       (open it, edit it, delete it, …);
//    3. the answer must be "forbidden" or "not found" — never success,
//       never an error page — AND company B's record must be
//       byte-for-byte unchanged afterwards.
//
//  New pages are picked up automatically: the test reads the live
//  route list, so a screen added next month is attacked from day one.
//
//  A control check proves the test is not vacuous: the SAME request,
//  made by company B's own admin, is NOT refused.
//
//  Run:  php artisan test --group=security
// ══════════════════════════════════════════════════════════════════

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Security\Support\ForeignRecords;
use Tests\TestCase;

#[Group('security')]
class AllRoutesCrossCompanyTest extends TestCase
{
    use RefreshDatabase;

    private Company $companyA;

    private Company $companyB;

    /** @var array<class-string, array{table: string, id: int}> */
    private array $foreign = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->companyA = Company::factory()->create(['business_types' => ['service', 'trading', 'production']]);
        $this->companyB = Company::factory()->create(['business_types' => ['service', 'trading', 'production']]);
    }

    public function test_a_user_of_company_a_can_not_see_or_change_any_record_of_company_b(): void
    {
        $users = [
            'admin of A'    => User::factory()->companyAdmin($this->companyA)->create(),
            'employee of A' => User::factory()->employee($this->companyA)->create(),
        ];

        $attacks = $this->attackPlan();
        $this->assertGreaterThan(40, count($attacks), 'The route list produced almost nothing to attack, so this check proved nothing.');

        $bad = [];
        $buildErrors = [];

        foreach ($attacks as $attack) {
            try {
                $target = $this->foreignRecord($attack['model']);
            } catch (\Throwable $e) {
                $buildErrors[$attack['model']] = $attack['model'].': '.$e->getMessage();

                continue;
            }

            $url = $this->urlFor($attack['route'], $attack['bound'], $target['id']);
            $before = ForeignRecords::snapshot($target['table'], $target['id']);

            foreach ($users as $who => $user) {
                $response = $this->actingAs($user)->call($attack['method'], $url);
                $status = $response->getStatusCode();

                // The platform area sends a company user back to their own
                // Home (EnsureAdmin); only that exact redirect counts as refused.
                $sentHome = str_starts_with($url, 'admin/') && $response->isRedirect(route('app.dashboard'));

                if (! in_array($status, [403, 404], true) && ! $sentHome) {
                    $bad[] = "{$attack['method']} /{$url} as {$who}: answered {$status} (expected 403 or 404)";
                }
            }

            $after = ForeignRecords::snapshot($target['table'], $target['id']);
            if ($before !== $after) {
                $bad[] = "{$attack['method']} /{$url}: company B's record CHANGED or disappeared";
            }
        }

        $this->assertSame([], array_values($buildErrors), "Could not build test records (the test itself needs an update):\n".implode("\n", $buildErrors));

        $this->assertSame([], $bad, "[SEC-TENANT · CRITICAL] A user of one company reached another company's record:\n   • ".implode("\n   • ", $bad)
            ."\n\nWhy it matters: companies must never see or change each other's books."
            ."\nHow to fix:     make the model use the BelongsToCompany trait, or check company_id in the controller before acting.");
    }

    public function test_the_same_requests_are_not_refused_for_the_owner_of_the_record(): void
    {
        // Control: proves a 404 above means "isolated", not "the URL was wrong".
        $adminB = User::factory()->companyAdmin($this->companyB)->create();
        $customer = ForeignRecords::create(\App\Models\Customer::class, $this->companyB->id);

        $status = $this->actingAs($adminB)->patch('/app/customers/'.$customer['id'], [])->getStatusCode();

        $this->assertNotContains($status, [403, 404, 500], "The owner of a record was refused (status {$status}); the isolation test above is not trustworthy.");

        $adminA = User::factory()->companyAdmin($this->companyA)->create();
        $this->assertSame(404, $this->actingAs($adminA)->patch('/app/customers/'.$customer['id'], [])->getStatusCode());
    }

    public function test_an_unknown_record_number_and_another_companys_record_look_the_same(): void
    {
        $adminA = User::factory()->companyAdmin($this->companyA)->create();
        $customer = ForeignRecords::create(\App\Models\Customer::class, $this->companyB->id);

        $foreign = $this->actingAs($adminA)->patch('/app/customers/'.$customer['id'], [])->getStatusCode();
        $missing = $this->actingAs($adminA)->patch('/app/customers/99999999', [])->getStatusCode();

        $this->assertSame($missing, $foreign, 'The answer reveals which record numbers exist in other companies.');
    }

    // ── the attack plan, read from the live route list ──────────

    /** @return list<array{route: LaravelRoute, method: string, model: class-string, bound: array<string, class-string>}> */
    private function attackPlan(): array
    {
        $plan = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'app/') && ! str_starts_with($uri, 'admin/')) {
                continue;
            }

            $bound = [];
            foreach ($route->signatureParameters(['subClass' => Model::class]) as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof \ReflectionNamedType && in_array($parameter->getName(), $route->parameterNames(), true)) {
                    $bound[$parameter->getName()] = $type->getName();
                }
            }

            if ($bound === []) {
                continue;
            }

            // Company-owned records are what matter; the platform's own
            // tables (companies, users of other companies …) are covered
            // by the same loop because they are attacked just the same.
            $model = array_values($bound)[0];

            foreach ($route->methods() as $method) {
                if (in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                $plan[] = ['route' => $route, 'method' => $method, 'model' => $model, 'bound' => $bound];
            }
        }

        return $plan;
    }

    /** @return array{table: string, id: int} */
    private function foreignRecord(string $modelClass): array
    {
        if (! isset($this->foreign[$modelClass])) {
            $overrides = [];
            if ($modelClass === User::class) {
                $overrides = ['role' => 'employee', 'email' => 'foreign'.bin2hex(random_bytes(4)).'@example.test'];
            }
            $this->foreign[$modelClass] = ForeignRecords::create($modelClass, $this->companyB->id, $overrides);
        }

        return $this->foreign[$modelClass];
    }

    /** @param array<string, class-string> $bound */
    private function urlFor(LaravelRoute $route, array $bound, int $foreignId): string
    {
        $dummies = ['entity' => 'customers', 'format' => 'excel'];
        $url = $route->uri();

        foreach ($route->parameterNames() as $name) {
            $value = isset($bound[$name]) ? (string) $foreignId : ($dummies[$name] ?? '1');
            $url = str_replace(['{'.$name.'?}', '{'.$name.'}'], $value, $url);
        }

        return $url;
    }
}
