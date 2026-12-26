<?php

namespace Tests\Feature\Accounting;

use App\Models\Category;
use App\Models\Company;
use App\Models\Item;
use App\Models\Sale;
use App\Models\User;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/** Data saved before the client's review of 24 December 2026 was handled. */
class ReviewReportRepairTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading', 'production'], '2026-12-24');
        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 100000, 'bank_amount' => 0]);
    }

    /** One sale on a supplier-return day, put back to the cost the old order gave it (60.0503). */
    private function oldCosting(string $item = 'Cotton Shirt'): Item
    {
        $shirt = $this->item($item);
        $old = $this->buy($this->vendor(), [['item_id' => $shirt->id, 'qty' => 397, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $this->buy($this->vendor(), [['item_id' => $shirt->id, 'qty' => 200, 'qty_per_uom' => 1, 'unit_price' => 80]], '2026-11-10', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $shirt->id, 'qty' => 200, 'unit_price' => 100]], '2026-11-10', ['vat_rate' => 0]);
        $line = (int) DB::table('inventory_purchase_lines')->where('inventory_purchase_id', $old)->value('id');
        $this->ok('POST', "/app/inventory-purchases/{$old}/returns", ['date' => '2026-11-10', 'lines' => [['purchase_line_id' => $line, 'qty' => 198]]]);

        DB::table('sale_lines')->where('sale_id', $sale->id)->update(['unit_cost' => 60.0503]);
        $journal = app(JournalService::class);
        $journal->reverseCostOfGoodsSoldFor($sale);
        $journal->postCostOfGoodsSold($sale->fresh(), 12010.06);

        return $shirt;
    }

    private function run_(array $options = []): array
    {
        // The command runs without a signed-in user.
        auth()->logout();
        $code = Artisan::call('accounting:recalculate-supplier-return-costs', $options);
        $output = Artisan::output();
        $this->actingAs($this->admin);

        return [$code, $output];
    }

    public function test_the_list_shows_the_difference_and_saves_nothing(): void
    {
        $this->oldCosting();
        $entries = DB::table('journal_entries')->count();

        [$code, $output] = $this->run_();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('2026-11', $output);
        $this->assertStringContainsString('12,010.06', $output);
        $this->assertStringContainsString('13,007.52', $output);
        $this->assertStringContainsString('-997.46', $output);
        $this->assertSame($entries, DB::table('journal_entries')->count());
        $this->assertSame('60.0503', DB::table('sale_lines')->value('unit_cost'));
    }

    public function test_apply_saves_and_a_second_run_finds_nothing(): void
    {
        $this->oldCosting();
        $this->run_(['--apply' => true]);

        $this->assertSame('65.0376', DB::table('sale_lines')->value('unit_cost'));
        $this->assertMoney(13007.52, $this->gl('5000'));
        $this->assertMoney($this->stockLedgerValue(), $this->gl('1200'));
        $this->assertLedgerBalanced();

        $this->assertStringContainsString('No change in the cost of goods sold or in production runs.', $this->run_()[1]);
    }

    public function test_a_company_with_an_old_run_with_other_costs_is_left_and_listed(): void
    {
        $shirt = $this->oldCosting();
        DB::table('production_orders')->insert([
            'company_id' => $this->company->id, 'item_id' => $shirt->id, 'date' => '2026-10-01', 'qty_produced' => 1,
            'labor_cost' => 0, 'other_cost_total' => 50, 'material_cost' => 0, 'total_cost' => 50, 'unit_cost' => 50,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        [$code, $output] = $this->run_(['--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('left as it is', $output);
        $this->assertSame('60.0503', DB::table('sale_lines')->value('unit_cost'));
    }

    /** The product is not sold yet, so only the run's own cost changes. */
    public function test_a_production_run_that_changes_is_listed(): void
    {
        $flour = $this->item('Flour', 1, 'kg', 'raw_material');
        $bread = $this->item('Bread', 1, 'pc', 'product');
        $old = $this->buy($this->vendor(), [['item_id' => $flour->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $this->buy($this->vendor(), [['item_id' => $flour->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 80]], '2026-11-10', ['vat_rate' => 0]);
        $this->ok('POST', '/app/production-orders', ['item_id' => $bread->id, 'date' => '2026-11-10', 'qty_produced' => 10, 'labor_cost' => 0, 'materials' => [['item_id' => $flour->id, 'qty' => 50]]]);
        $line = (int) DB::table('inventory_purchase_lines')->where('inventory_purchase_id', $old)->value('id');
        $this->ok('POST', "/app/inventory-purchases/{$old}/returns", ['date' => '2026-11-10', 'lines' => [['purchase_line_id' => $line, 'qty' => 50]]]);
        // Back to what the old order gave: 50 kg at (5,000 + 8,000) / 200.
        $run = \App\Models\ProductionOrder::firstOrFail();
        DB::table('production_order_material_lines')->update(['unit_cost_snapshot' => 65, 'line_total' => 3250]);
        app(JournalService::class)->reverseEntriesFor($run);
        $run->forceFill(['material_cost' => 3250, 'total_cost' => 3250, 'unit_cost' => 325])->save();
        app(JournalService::class)->postProductionOrder($run->fresh());

        [, $output] = $this->run_();
        $this->assertStringNotContainsString('No change in the cost of goods sold or in production runs.', $output);
        $this->assertStringContainsString('Bread', $output);
        $this->assertStringContainsString('3,250.00', $output);
        $this->assertStringContainsString('3,500.00', $output);
        $this->assertMoney(3250, (float) DB::table('production_orders')->value('total_cost'));

        $this->run_(['--apply' => true]);
        $this->assertMoney(3500, (float) DB::table('production_orders')->value('total_cost'));
        $this->assertStringContainsString('No change in the cost of goods sold or in production runs.', $this->run_()[1]);
    }

    public function test_only_the_company_asked_for_is_changed(): void
    {
        $this->oldCosting();
        $other = Company::factory()->create();

        $this->run_(['--company' => $other->id, '--apply' => true]);
        $this->assertSame('60.0503', DB::table('sale_lines')->value('unit_cost'));

        $this->run_(['--company' => $this->company->id, '--apply' => true]);
        $this->assertSame('65.0376', DB::table('sale_lines')->value('unit_cost'));
    }

    // ── Due dates saved before they followed the instalments ─────

    private function migrateDueDates(): void
    {
        (require database_path('migrations/2026_12_26_000001_move_due_dates_to_the_open_installment.php'))->up();
    }

    private function instalmentSale(float $paid, ?string $dueDate): Sale
    {
        if (! DB::table('inventory_purchases')->exists()) {
            $this->buy($this->vendor(), [['item_id' => $this->item('Shirt')->id, 'qty' => 500, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-10-01', ['vat_rate' => 0]);
        }
        $sale = $this->sell([['item_id' => Item::firstOrFail()->id, 'qty' => 30, 'unit_price' => 100]], '2026-12-01', ['vat_rate' => 0, 'mode' => 'installment', 'installment_count' => 3, 'installment_interval_days' => 30]);
        if ($paid > 0) {
            $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-12-20', 'amount' => $paid, 'method' => 'cash']);
        }
        DB::table('sales')->where('id', $sale->id)->update(['due_date' => $dueDate]);

        return $sale;
    }

    public function test_the_migration_moves_only_dates_left_on_a_paid_instalment(): void
    {
        $late   = $this->instalmentSale(1000, '2026-12-31');
        $unpaid = $this->instalmentSale(0, '2026-12-31');
        $typed  = $this->instalmentSale(0, '2027-01-10');
        $full   = $this->instalmentSale(3000, '2026-12-31');

        $this->migrateDueDates();
        $this->migrateDueDates();

        $due = fn (Sale $s) => $s->fresh()->due_date->toDateString();
        $this->assertSame('2027-01-30', $due($late));
        $this->assertSame('2026-12-31', $due($unpaid));
        $this->assertSame('2027-01-10', $due($typed));
        $this->assertSame('2026-12-31', $due($full));

        // A date typed by hand survives the next part payment.
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $typed->id, 'date' => '2026-12-21', 'amount' => 100, 'method' => 'cash']);
        $this->assertSame('2027-01-10', $due($typed));
    }

    /** Typed as 5 January, then the first instalment was paid: the date said nothing about the second one. */
    public function test_the_migration_does_not_move_the_next_instalment_to_a_date_typed_before_the_payment(): void
    {
        $sale = $this->instalmentSale(1000, '2027-01-05');
        $later = $this->instalmentSale(1000, '2027-02-10');

        $this->migrateDueDates();

        $this->assertSame('2027-01-30', $sale->fresh()->due_date->toDateString());
        $this->assertSame(['2026-12-31', '2027-01-30', '2027-03-01'], $this->instalmentDates($sale));
        // Later than the open instalment: it can only have been typed for that one.
        $this->assertSame('2027-02-10', $later->fresh()->due_date->toDateString());
        $this->assertSame(['2026-12-31', '2027-02-10', '2027-03-01'], $this->instalmentDates($later));
    }

    private function instalmentDates(Sale $sale): array
    {
        return $sale->installments()->orderBy('sequence')->get()->map(fn ($i) => $i->due_date->toDateString())->all();
    }

    // ── Arabic names of expense categories ───────────────────────

    private function rent(): Category
    {
        $rent = $this->expenseCategory('Rent');
        $this->ok('POST', '/app/expenses', ['vendor_id' => $this->vendor()->id, 'category_id' => $rent->id, 'date' => '2026-12-05', 'amount' => 500, 'mode' => 'now', 'method' => 'cash']);

        return $rent;
    }

    private function profitAndLossCategory(): array
    {
        $row = $this->reports()->profitAndLoss('2026-12-01', '2026-12-31')['expenses_by_category']->first();

        return [$row->category, $row->category_ar];
    }

    public function test_the_profit_and_loss_has_the_arabic_name_and_follows_a_rename(): void
    {
        $rent = $this->rent();
        $this->assertSame(['Rent', 'إيجار'], $this->profitAndLossCategory());

        $this->ok('PATCH', "/app/categories/{$rent->id}", ['name' => 'Office rent']);
        $this->assertSame(['Office rent', null], $this->profitAndLossCategory());
        $this->assertNull($rent->fresh()->name_ar);
    }

    public function test_the_migration_names_accounts_made_before(): void
    {
        $rent = $this->rent();
        DB::table('accounts')->where('code', "EXP-{$rent->id}")->update(['name' => 'Old name', 'name_ar' => null]);

        (require database_path('migrations/2026_12_26_000002_name_expense_accounts_after_their_category.php'))->up();

        $this->assertSame(['Rent', 'إيجار'], $this->profitAndLossCategory());
        $this->assertMoney(0, (float) DB::table('accounts')->where('company_id', $this->company->id)->where('code', '1000')->where('name', 'Rent')->count());
    }

    public function test_the_expense_list_sends_the_arabic_name(): void
    {
        $this->rent();
        $row = $this->get('/app/expenses')->viewData('page')['props']['expenses']['data'][0];
        $this->assertSame('إيجار', $row['category_ar']);
    }
}
