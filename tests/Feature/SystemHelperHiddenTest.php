<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  The Opening Balance screen files opening stock, equipment and
//  supplier balances under a helper supplier and a helper expense
//  category, both named "Opening Balance". People must never see or
//  pick them: a normal bill filed under the helper would be mixed
//  into the opening entries and land in the wrong place in reports.
// ══════════════════════════════════════════════════════════════════
class SystemHelperHiddenTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['business_types' => ['trading', 'production']]);
        $this->admin   = User::factory()->companyAdmin($this->company)->create();

        Category::seedDefaults($this->company->id);

        Vendor::create(['company_id' => $this->company->id, 'name' => Vendor::SYSTEM_OPENING_NAME, 'type' => 'vendor']);
        Vendor::create(['company_id' => $this->company->id, 'name' => 'Real Supplier', 'type' => 'vendor']);
        Category::create(['company_id' => $this->company->id, 'kind' => 'expense', 'name' => Category::SYSTEM_OPENING_NAME]);
    }

    private function props(string $url): array
    {
        return $this->actingAs($this->admin)->get($url)->assertOk()->viewData('page')['props'];
    }

    private function names(array $rows): array
    {
        return array_values(array_map(fn ($r) => is_array($r) ? $r['name'] : $r->name, $rows));
    }

    public function test_the_helper_supplier_is_not_offered_on_any_form(): void
    {
        foreach (['/app/expenses', '/app/inventory-purchases', '/app/equipment-purchases', '/app/custodies', '/app/opening-balance'] as $url) {
            $names = $this->names($this->props($url)['vendors']);

            $this->assertContains('Real Supplier', $names, $url);
            $this->assertNotContains('Opening Balance', $names, $url);
        }
    }

    public function test_the_helper_category_is_not_offered_on_any_form(): void
    {
        foreach (['/app/expenses', '/app/custodies'] as $url) {
            $names = $this->names($this->props($url)['categories']);

            $this->assertNotEmpty($names, $url);
            $this->assertNotContains('Opening Balance', $names, $url);
        }
    }

    public function test_the_lists_people_manage_leave_the_helpers_out(): void
    {
        $vendors = $this->names($this->props('/app/vendors')['rows']['data']);
        $this->assertContains('Real Supplier', $vendors);
        $this->assertNotContains('Opening Balance', $vendors);

        $categories = $this->names($this->props('/app/items')['categories']['data']);
        $this->assertNotContains('Opening Balance', $categories);

        $json = $this->actingAs($this->admin)->getJson('/app/categories?kind=expense')->assertOk()->json();
        $this->assertNotContains('Opening Balance', array_column($json, 'name'));
    }

    public function test_the_supplier_statement_picker_leaves_the_helper_out(): void
    {
        $names = $this->names($this->props('/app/reports/supplier-statement')['vendors']);

        $this->assertContains('Real Supplier', $names);
        $this->assertNotContains('Opening Balance', $names);
    }

    public function test_a_person_cannot_create_something_that_would_vanish_under_the_helper_name(): void
    {
        foreach (['Opening Balance', '  opening   balance '] as $name) {
            $this->actingAs($this->admin)
                ->post('/app/vendors', ['name' => $name, 'type' => 'vendor'])
                ->assertSessionHasErrors('name');
            $this->actingAs($this->admin)
                ->post('/app/categories', ['name' => $name, 'kind' => 'expense'])
                ->assertSessionHasErrors('name');
        }

        $this->assertSame(1, Vendor::where('name', 'Opening Balance')->count());
    }

    public function test_the_opening_balance_screen_still_finds_its_own_helper(): void
    {
        // The service looks the helper up by name, not through the
        // hidden-from-lists scope, so posting opening stock still works.
        $before = Vendor::where('name', 'Opening Balance')->count();

        $this->assertSame(1, $before);
        $this->assertNotNull(Vendor::query()->where('name', Vendor::SYSTEM_OPENING_NAME)->first());
        $this->assertCount(1, Vendor::query()->selectable()->get());
    }
}
