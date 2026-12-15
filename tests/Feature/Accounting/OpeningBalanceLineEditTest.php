<?php

namespace Tests\Feature\Accounting;

use App\Models\Company;
use App\Models\EquipmentPurchase;
use App\Models\Expense;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseLine;
use App\Models\OpeningBalance;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Correcting a posted opening balance line by line from Settings >
 * Opening Balance (request 2026-12-15). "Clear and redo" is gone: it was
 * refused as soon as opening stock had been sold or an opening balance
 * had been collected, so a mistake could never be fixed.
 *
 * Starting figures (Nile Star Trading Co.): cash 50,000, bank 800,000,
 * Cairo Mart owes 27,700, Delta Supplies is owed 37,000, 1,000 bags of
 * rice at 67, a delivery van of 30,000 with 6,000 depreciation taken
 * before the app. Owner's Equity is 931,700.
 */
class OpeningBalanceLineEditTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private \App\Models\Customer $customerRow;

    private \App\Models\Vendor $supplier;

    private \App\Models\Item $rice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);

        $this->customerRow = $this->customer('Cairo Mart');
        $this->supplier    = $this->vendor('Delta Supplies');
        $this->rice        = $this->item('Rice 5kg Bag');

        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01',
            'cash_amount'  => 50000,
            'bank_amount'  => 800000,
            'customers'    => [['customer_id' => $this->customerRow->id, 'amount' => 27700]],
            'suppliers'    => [['vendor_id' => $this->supplier->id, 'amount' => 37000]],
            'inventory'    => [['item_id' => $this->rice->id, 'qty' => 1000, 'unit_price' => 67]],
            'equipment'    => [['name' => 'Delivery Van', 'category_id' => $this->equipmentCategory('Vehicle')->id, 'amount' => 30000, 'date' => '2026-01-01', 'accumulated_depreciation' => 6000]],
        ]);
    }

    private function openingSale(): Sale
    {
        return Sale::where('is_opening_balance', true)->firstOrFail();
    }

    private function openingExpense(): Expense
    {
        return Expense::where('is_opening_balance', true)->firstOrFail();
    }

    private function riceLine(): InventoryPurchaseLine
    {
        return InventoryPurchase::where('is_opening_balance', true)->firstOrFail()->lines()->firstOrFail();
    }

    private function van(): EquipmentPurchase
    {
        return EquipmentPurchase::where('is_opening_balance', true)->firstOrFail();
    }

    private function vanRow(array $changes = []): array
    {
        return array_merge([
            'name' => 'Delivery Van', 'category_id' => $this->equipmentCategory('Vehicle')->id,
            'amount' => 30000, 'date' => '2026-01-01', 'accumulated_depreciation' => 6000,
        ], $changes);
    }

    // ── Customers ────────────────────────────────────────────────

    public function test_customer_balance_is_corrected_against_owners_equity(): void
    {
        $sale = $this->openingSale();

        $this->ok('PUT', "/app/opening-balance/customers/{$sale->id}", ['customer_id' => $this->customerRow->id, 'amount' => 25000]);

        $this->assertMoney(25000.00, $this->gl('1100'));
        $this->assertMoney(-929000.00, $this->gl('3000'));
        $this->assertMoney(0.00, $this->gl('4000'), 'no sales revenue');
        $this->assertLedgerBalanced();
    }

    public function test_a_forgotten_customer_is_added_on_the_opening_date(): void
    {
        $ali = $this->customer('Ali Stores');

        $this->ok('POST', '/app/opening-balance/customers', ['customer_id' => $ali->id, 'amount' => 2000]);

        $sale = Sale::where('customer_id', $ali->id)->firstOrFail();
        $this->assertTrue($sale->is_opening_balance);
        $this->assertSame('2026-01-01', $sale->date->toDateString());
        $this->assertMoney(29700.00, $this->gl('1100'));
        $this->assertMoney(-933700.00, $this->gl('3000'));
        $this->assertLedgerBalanced();
    }

    public function test_a_customer_with_no_collections_can_be_removed(): void
    {
        $sale = $this->openingSale();

        $this->ok('DELETE', "/app/opening-balance/customers/{$sale->id}");

        $this->assertNull(Sale::find($sale->id));
        $this->assertMoney(0.00, $this->gl('1100'));
        $this->assertMoney(-904000.00, $this->gl('3000'));
        $this->assertLedgerBalanced();
    }

    public function test_a_customer_who_already_paid_cannot_be_removed_or_changed(): void
    {
        $sale = $this->openingSale();
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-02-01', 'amount' => 1000, 'method' => 'cash']);

        $this->assertTrue($this->wasRefused('DELETE', "/app/opening-balance/customers/{$sale->id}"));
        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/customers/{$sale->id}", ['customer_id' => $this->customer('Mona')->id, 'amount' => 27700]));

        $this->assertNotNull(Sale::find($sale->id));
        $this->assertSame($this->customerRow->id, (int) $sale->fresh()->customer_id);
        $this->assertMoney(26700.00, $this->gl('1100'));
    }

    public function test_lowering_a_customer_below_what_was_collected_becomes_customer_credit(): void
    {
        $sale = $this->openingSale();
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-02-01', 'amount' => 10000, 'method' => 'cash']);

        $this->ok('PUT', "/app/opening-balance/customers/{$sale->id}", ['customer_id' => $this->customerRow->id, 'amount' => 8000]);

        $this->assertMoney(0.00, $this->gl('1100'));
        $this->assertMoney(-2000.00, $this->gl('2300'), 'the extra 2,000 is the customer credit');
        $this->assertMoney(60000.00, $this->gl('1000'), 'the cash collected stays in the cash box');
        $this->assertLedgerBalanced();
    }

    // ── Suppliers ────────────────────────────────────────────────

    public function test_supplier_balance_is_corrected_without_an_expense(): void
    {
        $expense = $this->openingExpense();

        $this->ok('PUT', "/app/opening-balance/suppliers/{$expense->id}", ['vendor_id' => $this->supplier->id, 'amount' => 35000]);

        $this->assertMoney(-35000.00, $this->gl('2000'));
        $this->assertMoney(-933700.00, $this->gl('3000'));
        $pl = $this->reports()->profitAndLoss('2025-01-01', $this->today);
        $this->assertMoney(5500.00, $pl['operating_expenses'], 'only the van depreciation, no supplier expense');
        $this->assertLedgerBalanced();
    }

    public function test_supplier_cannot_go_below_what_was_paid_or_be_removed_after_a_payment(): void
    {
        $expense = $this->openingExpense();
        $this->ok('POST', '/app/payments/pay', ['payable_type' => 'expense', 'payable_id' => $expense->id, 'date' => '2026-02-01', 'amount' => 20000, 'method' => 'bank']);

        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/suppliers/{$expense->id}", ['vendor_id' => $this->supplier->id, 'amount' => 15000]));
        $this->assertTrue($this->wasRefused('DELETE', "/app/opening-balance/suppliers/{$expense->id}"));
        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/suppliers/{$expense->id}", ['vendor_id' => $this->vendor('Other')->id, 'amount' => 37000]));

        // Down to exactly what was paid is fine.
        $this->ok('PUT', "/app/opening-balance/suppliers/{$expense->id}", ['vendor_id' => $this->supplier->id, 'amount' => 20000]);
        $this->assertMoney(0.00, $this->gl('2000'));
        $this->assertLedgerBalanced();
    }

    public function test_supplier_lines_can_be_added_and_removed(): void
    {
        $nile = $this->vendor('Nile Paper');

        $this->ok('POST', '/app/opening-balance/suppliers', ['vendor_id' => $nile->id, 'amount' => 4000]);
        $this->assertMoney(-41000.00, $this->gl('2000'));

        $added = Expense::where('vendor_id', $nile->id)->firstOrFail();
        $this->assertTrue($added->is_opening_balance);
        $this->ok('DELETE', "/app/opening-balance/suppliers/{$added->id}");

        $this->assertMoney(-37000.00, $this->gl('2000'));
        $this->assertMoney(-931700.00, $this->gl('3000'));
        $this->assertLedgerBalanced();
    }

    // ── Inventory ────────────────────────────────────────────────

    public function test_correcting_the_opening_cost_reprices_sales_already_made(): void
    {
        $this->sell([['item_id' => $this->rice->id, 'qty' => 100, 'unit_price' => 90]], '2026-03-01', ['vat_rate' => 0]);
        $this->assertMoney(6700.00, $this->gl('5000'), 'cost of the 100 bags before the correction');

        $line = $this->riceLine();
        $this->ok('PUT', "/app/opening-balance/inventory/{$line->id}", ['item_id' => $this->rice->id, 'qty' => 1000, 'unit_price' => 70]);

        $this->assertMoney(7000.00, $this->gl('5000'), 'cost of the 100 bags after the correction');
        $this->assertMoney(63000.00, $this->gl('1200'), '900 bags left at 70');
        $this->assertMoney(-934700.00, $this->gl('3000'));
        $this->assertLedgerBalanced();
    }

    public function test_opening_stock_already_sold_cannot_be_taken_away(): void
    {
        $this->sell([['item_id' => $this->rice->id, 'qty' => 100, 'unit_price' => 90]], '2026-03-01', ['vat_rate' => 0]);
        $line = $this->riceLine();

        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/inventory/{$line->id}", ['item_id' => $this->rice->id, 'qty' => 50, 'unit_price' => 67]));
        $this->assertTrue($this->wasRefused('DELETE', "/app/opening-balance/inventory/{$line->id}"));
        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/inventory/{$line->id}", ['item_id' => $this->item('Sugar')->id, 'qty' => 1000, 'unit_price' => 67]));
        $this->assertEqualsWithDelta(900, $this->stockQty($this->rice->id), 0.001);

        // Lowering to what is still on hand after the sale is fine.
        $this->ok('PUT', "/app/opening-balance/inventory/{$line->id}", ['item_id' => $this->rice->id, 'qty' => 100, 'unit_price' => 67]);
        $this->assertEqualsWithDelta(0, $this->stockQty($this->rice->id), 0.001);
        $this->assertLedgerBalanced();
    }

    public function test_inventory_lines_can_be_added_and_the_last_one_removed(): void
    {
        $sugar = $this->item('Sugar 1kg', 12, 'pc');

        $this->ok('POST', '/app/opening-balance/inventory', ['item_id' => $sugar->id, 'qty' => 240, 'unit_price' => 10]);
        $this->assertMoney(69400.00, $this->gl('1200'));
        $this->assertEqualsWithDelta(240, $this->stockQty($sugar->id), 0.001);
        $this->assertSame(1, InventoryPurchase::where('is_opening_balance', true)->count(), 'one opening stock document');
        $this->assertEquals(12, (float) $sugar->fresh()->qty_per_uom, 'the item setup is not touched');

        foreach (InventoryPurchase::where('is_opening_balance', true)->firstOrFail()->lines as $line) {
            $this->ok('DELETE', "/app/opening-balance/inventory/{$line->id}");
        }

        $this->assertSame(0, InventoryPurchase::where('is_opening_balance', true)->count());
        $this->assertMoney(0.00, $this->gl('1200'));
        $this->assertEqualsWithDelta(0, $this->stockQty($this->rice->id), 0.001);
        $this->assertLedgerBalanced();
    }

    public function test_an_inventory_line_of_another_company_is_not_found(): void
    {
        $line   = $this->riceLine();
        $saleId = $this->openingSale()->id;
        $other  = Company::factory()->create(['trial_ends_at' => null]);
        $this->actingAs(User::factory()->companyAdmin($other)->create());

        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/inventory/{$line->id}", ['item_id' => $this->rice->id, 'qty' => 1, 'unit_price' => 1]));
        $this->assertTrue($this->wasRefused('DELETE', "/app/opening-balance/inventory/{$line->id}"));
        $this->assertTrue($this->wasRefused('DELETE', "/app/opening-balance/customers/{$saleId}"));

        $this->assertEquals(1000, (float) $line->fresh()->qty);
        $this->assertNotNull(Sale::withoutGlobalScopes()->find($saleId));
    }

    public function test_an_ordinary_document_is_not_an_opening_line(): void
    {
        $sale = $this->sell([['item_id' => $this->rice->id, 'qty' => 1, 'unit_price' => 90]], '2026-03-01', ['vat_rate' => 0]);

        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/customers/{$sale->id}", ['customer_id' => $this->customerRow->id, 'amount' => 1]));
        $this->assertTrue($this->wasRefused('DELETE', "/app/opening-balance/customers/{$sale->id}"));
        $this->assertNotNull(Sale::find($sale->id));
    }

    // ── Equipment ────────────────────────────────────────────────

    public function test_typed_depreciation_before_the_app_wins(): void
    {
        $van = $this->van();

        $this->ok('PUT', "/app/opening-balance/equipment/{$van->id}", $this->vanRow(['accumulated_depreciation' => 9000]));

        // Book value 30,000 - 9,000 = 21,000 instead of 24,000.
        $this->assertMoney(-928700.00, $this->gl('3000'));
        $this->assertLedgerBalanced();
    }

    public function test_a_new_cost_scales_the_depreciation_before_the_app_when_it_was_not_retyped(): void
    {
        $van = $this->van();

        $this->ok('PUT', "/app/opening-balance/equipment/{$van->id}", $this->vanRow(['amount' => 36000]));

        // 6,000 x 36,000 / 30,000 = 7,200; book value 28,800 instead of 24,000.
        $this->assertMoney(-936500.00, $this->gl('3000'));
        $this->assertLedgerBalanced();
    }

    public function test_a_rename_keeps_the_depreciation(): void
    {
        $van = $this->van();

        $this->ok('PUT', "/app/opening-balance/equipment/{$van->id}", $this->vanRow(['name' => 'Delivery Van (Toyota)']));

        $this->assertSame('Delivery Van (Toyota)', $van->fresh()->name);
        $this->assertMoney(6000.00, app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($van->fresh()));
        $this->assertMoney(-931700.00, $this->gl('3000'));
    }

    public function test_equipment_can_be_added_and_removed(): void
    {
        $this->ok('POST', '/app/opening-balance/equipment', $this->vanRow(['name' => 'Laptop', 'category_id' => $this->equipmentCategory('Vehicle')->id, 'amount' => 20000, 'accumulated_depreciation' => 0]));
        $this->assertMoney(-951700.00, $this->gl('3000'));

        $van = $this->van();
        $this->ok('DELETE', "/app/opening-balance/equipment/{$van->id}");

        $this->assertNull(EquipmentPurchase::find($van->id));
        $this->assertMoney(-927700.00, $this->gl('3000'));
        $this->assertSame(0, \App\Models\JournalEntry::where('source_type', EquipmentPurchase::class)->where('source_id', $van->id)->whereNull('reverses_id')->whereDoesntHave('reversedBy')->count(), 'every entry of the van is reversed');
        $this->assertLedgerBalanced();
    }

    public function test_equipment_date_must_be_on_or_before_the_opening_date(): void
    {
        $van = $this->van();

        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/equipment/{$van->id}", $this->vanRow(['date' => '2026-02-01'])));
        $this->ok('PUT', "/app/opening-balance/equipment/{$van->id}", $this->vanRow(['date' => '2025-06-01']));
        $this->assertSame('2025-06-01', $van->fresh()->date->toDateString());
    }

    // ── Cash and bank ────────────────────────────────────────────

    public function test_cash_and_bank_are_corrected(): void
    {
        $this->ok('PUT', '/app/opening-balance/cash-bank', ['cash_amount' => 40000, 'bank_amount' => 0]);

        $this->assertMoney(40000.00, $this->gl('1000'));
        $this->assertMoney(0.00, $this->gl('1010'));
        $this->assertMoney(-121700.00, $this->gl('3000'));
        $header = OpeningBalance::firstOrFail();
        $this->assertMoney(40000.00, (float) $header->cash_amount);
        $this->assertMoney(0.00, (float) $header->bank_amount);
        $this->assertSame(0, Payment::where('is_opening_balance', true)->where('method', 'bank')->count());

        $this->ok('PUT', '/app/opening-balance/cash-bank', ['cash_amount' => 40000, 'bank_amount' => 5000]);
        $this->assertMoney(5000.00, $this->gl('1010'));
        $this->assertLedgerBalanced();
    }

    public function test_cash_cannot_be_lowered_below_what_was_spent_from_it(): void
    {
        $this->ok('POST', '/app/expenses', [
            'vendor_id' => $this->supplier->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => '2026-05-01', 'amount' => 45000, 'mode' => 'now', 'method' => 'cash',
        ]);

        $this->assertTrue($this->wasRefused('PUT', '/app/opening-balance/cash-bank', ['cash_amount' => 1000, 'bank_amount' => 800000]));

        // The admin is already on the opening balance page: the message
        // gives the other ways to add cash, not "correct the opening cash".
        $message = session('error');
        $this->assertStringContainsString('cash box would be below zero', $message);
        $this->assertStringContainsString('customer collection in Receive / Pay', $message);
        $this->assertStringNotContainsString('Opening Balance', $message);

        $this->assertMoney(5000.00, $this->gl('1000'));
        $this->assertMoney(50000.00, (float) OpeningBalance::firstOrFail()->cash_amount);
    }

    // ── Who and when ─────────────────────────────────────────────

    public function test_an_employee_cannot_change_the_opening_balance(): void
    {
        $this->actingAs(User::factory()->employee($this->company)->create());
        $sale = $this->openingSale();

        $this->put("/app/opening-balance/customers/{$sale->id}", ['customer_id' => $this->customerRow->id, 'amount' => 1])->assertForbidden();
        $this->put('/app/opening-balance/cash-bank', ['cash_amount' => 1, 'bank_amount' => 1])->assertForbidden();
        $this->delete("/app/opening-balance/customers/{$sale->id}")->assertForbidden();

        $this->assertMoney(27700.00, $this->gl('1100'));
    }

    public function test_nothing_can_be_changed_six_months_after_the_company_was_created(): void
    {
        // Created 2026-12-07: the last day is 2027-06-07, six months on.
        $sale = $this->openingSale();

        $this->travelTo(Carbon::parse('2027-06-07 23:00:00'));
        $this->ok('PUT', "/app/opening-balance/customers/{$sale->id}", ['customer_id' => $this->customerRow->id, 'amount' => 27000]);

        $this->travelTo(Carbon::parse('2027-06-08 09:00:00'));
        $response = $this->put("/app/opening-balance/customers/{$sale->id}", ['customer_id' => $this->customerRow->id, 'amount' => 1]);
        $response->assertSessionHas('error', __('errors.ob_window_closed', ['date' => '7 Jun 2027']));
        $this->assertTrue($this->wasRefused('PUT', '/app/opening-balance/cash-bank', ['cash_amount' => 1, 'bank_amount' => 1]));
        $this->assertTrue($this->wasRefused('POST', '/app/opening-balance/customers', ['customer_id' => $this->customerRow->id, 'amount' => 1]));

        $this->assertMoney(27000.00, $this->gl('1100'));
    }

    /**
     * A collection saved by another request just before this one took the
     * company lock is seen: the check runs after the lock, not before.
     */
    public function test_a_collection_saved_while_waiting_for_the_lock_is_counted(): void
    {
        $sale = $this->openingSale();
        $fired = false;

        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$fired, $sale) {
            if (! $fired && str_contains($query->sql, 'for update') && str_contains($query->sql, '`companies`')) {
                $fired = true;
                Payment::create([
                    'company_id' => $this->company->id, 'payable_type' => Sale::class, 'payable_id' => $sale->id,
                    'date' => '2026-02-01', 'amount' => 500, 'method' => 'cash', 'direction' => 'in',
                ]);
            }
        });

        $this->assertTrue($this->wasRefused('DELETE', "/app/opening-balance/customers/{$sale->id}"));
        $this->assertTrue($fired);
        $this->assertNotNull(Sale::find($sale->id));
    }

    // ── The first opening date ───────────────────────────────────

    public function test_a_first_opening_balance_cannot_start_after_the_first_sale(): void
    {
        $this->setUpCompany(['service']);
        $this->sell([['description' => 'Consulting', 'qty' => 1, 'unit_price' => 1000]], '2026-09-16', ['vat_rate' => 0]);

        $this->get('/app/opening-balance')->assertInertia(fn ($page) => $page
            ->where('header.opening_date', '2026-09-16')
            ->where('firstActivityDate', '2026-09-16'));

        $response = $this->post('/app/opening-balance', ['opening_date' => '2026-09-17', 'cash_amount' => 1000]);
        $response->assertSessionHasErrors(['opening_date' => __('errors.ob_date_after_first_activity', ['date' => '16 Sep 2026'])]);
        $this->assertFalse((bool) OpeningBalance::query()->first()?->isPosted());

        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-09-16', 'cash_amount' => 1000]);
        $this->assertTrue(OpeningBalance::query()->firstOrFail()->isPosted());
    }

    // ── Review fixes, 2026-12-15 ─────────────────────────────────

    /** Today is 2026-12-07 and the daily catch-up already ran before the van existed. */
    public function test_the_first_post_charges_the_months_already_due_the_same_day(): void
    {
        // Van bought in the opening month, 30,000 over 5 years: 500 a
        // month, January to November 2026.
        $this->assertMoney(5500.00, $this->gl('5100'));
        $this->assertSame('2026-11-30', $this->van()->last_depreciated_through->toDateString());
        $this->assertLedgerBalanced();
    }

    public function test_a_new_purchase_date_works_out_the_depreciation_before_the_app_again(): void
    {
        // Only the date moves; the form empties the depreciation field.
        $this->ok('PUT', "/app/opening-balance/equipment/{$this->van()->id}", $this->vanRow(['date' => '2024-01-01', 'accumulated_depreciation' => null]));

        // 24 months before 2026-01-01 at 500 a month.
        $this->assertMoney(12000.00, app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($this->van()->fresh()));
        $this->assertMoney(-17500.00, $this->gl('1310'), '12,000 before the app + 5,500 in 2026');
        $this->assertLedgerBalanced();
    }

    public function test_a_blank_depreciation_field_is_worked_out_from_the_purchase_date(): void
    {
        $this->ok('PUT', "/app/opening-balance/equipment/{$this->van()->id}", $this->vanRow(['date' => '2025-07-01', 'accumulated_depreciation' => null]));

        // July to December 2025: 6 months at 500.
        $this->assertMoney(3000.00, app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($this->van()->fresh()));
        $this->assertLedgerBalanced();
    }

    public function test_a_new_useful_life_works_out_the_depreciation_before_the_app_again(): void
    {
        $this->ok('PUT', "/app/opening-balance/equipment/{$this->van()->id}", $this->vanRow(['date' => '2024-01-01', 'accumulated_depreciation' => 12000]));

        // Machine: 10 years, 250 a month, 24 months.
        $this->ok('PUT', "/app/opening-balance/equipment/{$this->van()->id}", $this->vanRow([
            'date' => '2024-01-01', 'accumulated_depreciation' => null, 'category_id' => $this->equipmentCategory('Machine')->id,
        ]));

        $this->assertMoney(6000.00, app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($this->van()->fresh()));
        $this->assertLedgerBalanced();
    }

    public function test_the_same_figure_typed_again_after_a_new_date_is_kept(): void
    {
        // The field was emptied by the new date and the books figure typed back in.
        $this->ok('PUT', "/app/opening-balance/equipment/{$this->van()->id}", $this->vanRow(['date' => '2024-01-01', 'accumulated_depreciation' => 6000]));

        $this->assertMoney(6000.00, app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($this->van()->fresh()));
        $this->assertLedgerBalanced();
    }

    public function test_a_retyped_depreciation_still_wins_over_a_new_date(): void
    {
        $this->ok('PUT', "/app/opening-balance/equipment/{$this->van()->id}", $this->vanRow(['date' => '2024-01-01', 'accumulated_depreciation' => 9000]));

        $this->assertMoney(9000.00, app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($this->van()->fresh()));
    }

    public function test_a_lower_cost_with_the_shown_depreciation_left_as_is_is_scaled_not_refused(): void
    {
        // 30,000 -> 5,000, the field still shows 6,000: 6,000 x 5,000 / 30,000 = 1,000.
        $this->ok('PUT', "/app/opening-balance/equipment/{$this->van()->id}", $this->vanRow(['amount' => 5000]));

        $this->assertMoney(1000.00, app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($this->van()->fresh()));
    }

    public function test_a_typed_depreciation_above_the_cost_is_still_refused(): void
    {
        $this->assertTrue($this->wasRefused('PUT', "/app/opening-balance/equipment/{$this->van()->id}", $this->vanRow(['amount' => 5000, 'accumulated_depreciation' => 7000])));
        $this->assertMoney(6000.00, app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($this->van()->fresh()));
    }

    public function test_saving_the_first_entry_again_from_another_tab_gives_a_message(): void
    {
        $response = $this->post('/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 2000]);

        $this->assertLessThan(500, $response->getStatusCode());
        $response->assertSessionHasErrors(['opening_date' => __('errors.ob_already_posted')]);
        $this->assertMoney(50000.00, (float) \App\Models\OpeningBalance::query()->value('cash_amount'), 'nothing changed');
    }

    public function test_the_opening_cash_is_not_suggested_for_a_day_before_the_opening_date(): void
    {
        $rent = fn (float $amount, string $date) => [
            'vendor_id' => $this->supplier->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => $date, 'amount' => $amount, 'mode' => 'now', 'method' => 'cash',
        ];

        // Before 2026-01-01 the opening cash does not exist yet: raising it cannot help.
        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $rent(500, '2025-12-15')));
        $this->assertStringNotContainsString('opening cash', session('error'));

        // Positive control: on a later day it can help, so it is offered.
        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $rent(60000, '2026-02-01')));
        $this->assertStringContainsString('or enter or correct the opening cash in Settings > Opening Balance.', session('error'));
    }

    public function test_a_bank_refusal_is_shown_on_the_bank_field(): void
    {
        $this->ok('POST', '/app/expenses', [
            'vendor_id' => $this->supplier->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => '2026-05-01', 'amount' => 790000, 'mode' => 'now', 'method' => 'bank',
        ]);

        $this->put('/app/opening-balance/cash-bank', ['cash_amount' => 50000, 'bank_amount' => 1000])
            ->assertSessionHasErrors('bank_amount')
            ->assertSessionDoesntHaveErrors('cash_amount');
        $this->assertMoney(10000.00, $this->gl('1010'));
    }

    public function test_the_page_lists_the_payments_of_each_opening_line(): void
    {
        $sale = $this->openingSale();
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-02-01', 'amount' => 500, 'method' => 'cash']);
        $this->ok('POST', '/app/payments/pay', ['payable_type' => 'expense', 'payable_id' => $this->openingExpense()->id, 'date' => '2026-02-02', 'amount' => 700, 'method' => 'bank']);

        $this->get('/app/opening-balance')->assertInertia(fn ($page) => $page
            ->where('lines.customers.0.payments.0.amount', 500)
            ->where('lines.customers.0.payments.0.date', '2026-02-01')
            ->where('lines.customers.0.payments.0.method', 'cash')
            ->where('lines.suppliers.0.payments.0.amount', 700)
            ->has('paymentChannels'));

        // A wrong collection is removed there, then the line can go.
        $payment = Payment::where('payable_id', $sale->id)->where('payable_type', Sale::class)->firstOrFail();
        $this->ok('DELETE', "/app/payments/{$payment->id}");
        $this->ok('DELETE', "/app/opening-balance/customers/{$sale->id}");
        $this->assertNull(Sale::find($sale->id));
    }

    /** A sale saved by another request while this one waited for the lock is seen. */
    public function test_a_first_post_checks_the_first_sale_again_under_the_company_lock(): void
    {
        $this->setUpCompany(['service']);
        $fired = false;

        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$fired) {
            if (! $fired && str_contains($query->sql, 'for update') && str_contains($query->sql, '`companies`')) {
                $fired = true;
                Sale::create([
                    'company_id' => $this->company->id, 'customer_id' => $this->customer('Walk-in Ali')->id,
                    'date' => '2025-12-20', 'subtotal' => 100, 'vat_rate' => 0, 'vat_amount' => 0, 'amount' => 100,
                ]);
            }
        });

        $this->post('/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 1000])
            ->assertSessionHasErrors('opening_date');
        $this->assertTrue($fired);
        $this->assertFalse((bool) OpeningBalance::query()->first()?->isPosted());
    }

    // ── The other screens ────────────────────────────────────────

    public function test_opening_documents_are_not_edited_or_deleted_from_the_other_screens(): void
    {
        $message = __('errors.opening_balance_edit_there');
        $sale    = $this->openingSale();
        $expense = $this->openingExpense();
        $stock   = InventoryPurchase::where('is_opening_balance', true)->firstOrFail();
        $van     = $this->van();

        $this->put("/app/sales/{$sale->id}", [
            'customer_id' => $this->customerRow->id, 'date' => '2026-01-01',
            'lines' => [['item_id' => null, 'qty' => 1, 'unit_price' => 1]], 'vat_rate' => 0,
        ])->assertSessionHas('error', $message);
        $this->delete("/app/sales/{$sale->id}")->assertSessionHas('error', $message);

        $this->put("/app/expenses/{$expense->id}", [
            'vendor_id' => $this->supplier->id, 'category_id' => $expense->category_id, 'date' => '2026-01-01', 'amount' => 1,
        ])->assertSessionHas('error', $message);
        $this->delete("/app/expenses/{$expense->id}")->assertSessionHas('error', $message);

        $this->put("/app/inventory-purchases/{$stock->id}", [
            'vendor_id' => $stock->vendor_id, 'date' => '2026-01-01', 'vat_rate' => 0,
            'lines' => [['item_id' => $this->rice->id, 'qty' => 1, 'qty_per_uom' => 1, 'unit_price' => 1]],
        ])->assertSessionHas('error', $message);
        $this->delete("/app/inventory-purchases/{$stock->id}")->assertSessionHas('error', $message);

        $this->put("/app/equipment-purchases/{$van->id}", [
            'vendor_id' => $van->vendor_id, 'category_id' => $van->category_id, 'name' => 'X', 'qty' => 1, 'unit_price' => 1, 'date' => '2026-01-01',
        ])->assertSessionHas('error', $message);
        $this->delete("/app/equipment-purchases/{$van->id}")->assertSessionHas('error', $message);

        $this->assertMoney(-931700.00, $this->gl('3000'), 'nothing changed');
        $this->assertNotNull(Sale::find($sale->id));
        $this->assertNotNull(EquipmentPurchase::find($van->id));
    }

    public function test_money_against_an_opening_balance_is_still_collected_from_the_payments_screen(): void
    {
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $this->openingSale()->id, 'date' => '2026-02-01', 'amount' => 700, 'method' => 'cash']);

        $this->assertMoney(27000.00, $this->gl('1100'));
    }
}
