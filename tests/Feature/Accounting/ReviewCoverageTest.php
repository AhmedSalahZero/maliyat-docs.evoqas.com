<?php

namespace Tests\Feature\Accounting;

use App\Models\EquipmentPurchase;
use App\Models\Expense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Paths of the F9, F10, F12, F17 and F18 fixes that the first review
 * found without a test of their own (review round 1, 2026-12-08).
 */
class ReviewCoverageTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
    }

    /** @return array<string, mixed> */
    private function dashboard(): array
    {
        return $this->get('/app/dashboard')->assertOk()->viewData('page')['props'];
    }

    private function monthlyRent(\App\Models\Vendor $landlord): void
    {
        $this->ok('POST', '/app/expenses/recurring', [
            'vendor_id' => $landlord->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => '2026-11-01', 'amount' => 20000, 'frequency' => 'monthly', 'count' => 6, 'mode' => 'later',
        ]);
    }

    /** F10: the Pay Money screen lists only the rent months that are due (November and December). */
    public function test_pay_screen_lists_only_due_rent_months(): void
    {
        $this->monthlyRent($this->vendor('Nasr City Properties'));

        $bills = collect($this->get('/app/payments/open-bills')->assertOk()->json('data'));
        $dates = $bills->pluck('date')->sort()->values()->all();

        $this->assertSame(6, Expense::count(), 'positive control: the whole series exists');
        $this->assertSame(['2026-11-01', '2026-12-01'], $dates);
    }

    /** F9 + F18: open bills and top suppliers on the Dashboard ignore future rent and opening balances. */
    public function test_dashboard_bills_and_top_suppliers(): void
    {
        $landlord = $this->vendor('Nasr City Properties');
        $old = $this->vendor('Old Supplier');
        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01', 'bank_amount' => 100000,
            'suppliers' => [['vendor_id' => $old->id, 'amount' => 90000]],
        ]);
        $this->monthlyRent($landlord);

        $props = $this->dashboard();

        // November and December rent, plus the 90,000 still owed from the opening balance.
        $this->assertSame(3, $props['open_bills_count'], 'no future rent months');
        $suppliers = collect($props['top_suppliers']);
        $this->assertFalse($suppliers->pluck('name')->contains('Old Supplier'), 'an opening balance is not a purchase');
        $this->assertMoney(40000.00, (float) $suppliers->firstWhere('name', 'Nasr City Properties')['value']);
    }

    /** F18: an opening balance owed by a customer is not a sale to them. */
    public function test_dashboard_top_customers_ignore_opening_balances(): void
    {
        $old = $this->customer('Old Customer');
        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01', 'customers' => [['customer_id' => $old->id, 'amount' => 50000]],
        ]);
        $item = $this->item('Oil');
        $this->buy($this->vendor('Delta'), [['item_id' => $item->id, 'qty' => 10, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $this->sell([['item_id' => $item->id, 'qty' => 2, 'unit_price' => 100]], '2026-11-02', ['vat_rate' => 0, 'customer_id' => $this->customer('Cairo Mart')->id]);

        $names = collect($this->dashboard()['top_customers'])->pluck('name');

        $this->assertTrue($names->contains('Cairo Mart'), 'positive control');
        $this->assertFalse($names->contains('Old Customer'));
    }

    /** F17: each item on the Dashboard is net of its returns. */
    public function test_dashboard_item_sales_are_net_of_returns(): void
    {
        $oil = $this->item('Oil');
        $rice = $this->item('Rice');
        $this->buy($this->vendor('Delta'), [['item_id' => $oil->id, 'qty' => 20, 'unit_price' => 50], ['item_id' => $rice->id, 'qty' => 20, 'unit_price' => 30]], '2026-11-01', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $oil->id, 'qty' => 10, 'unit_price' => 100], ['item_id' => $rice->id, 'qty' => 5, 'unit_price' => 60]], '2026-11-02', ['vat_rate' => 0]);
        $oilLine = $sale->lines()->where('item_id', $oil->id)->value('id');
        $this->ok('POST', "/app/sales/{$sale->id}/returns", ['date' => '2026-11-03', 'lines' => [['sale_line_id' => $oilLine, 'qty' => 4]]]);

        $sku = collect($this->dashboard()['sku_sales']);

        $this->assertMoney(600.00, (float) $sku->firstWhere('name', 'Oil')['value'], '10 x 100 - 4 x 100');
        $this->assertMoney(300.00, (float) $sku->firstWhere('name', 'Rice')['value']);
    }

    /** F12: a cost and date correction re-posts the depreciation from the new figures the same day. */
    public function test_equipment_cost_and_date_correction_reposts_depreciation(): void
    {
        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'bank_amount' => 200000]);
        $this->ok('POST', '/app/equipment-purchases', [
            'vendor_id' => $this->vendor('Toyota')->id, 'category_id' => $this->equipmentCategory('Vehicle')->id,
            'name' => 'Van', 'qty' => 1, 'unit_price' => 60000, 'date' => '2026-06-01', 'mode' => 'later',
        ]);
        $van = EquipmentPurchase::where('is_opening_balance', false)->firstOrFail();
        $monthly = 60000 / ((int) $van->useful_life_years * 12);
        $this->company->forceFill(['depreciation_checked_on' => '2026-12-06'])->save();
        $this->get('/app/dashboard');
        $this->assertMoney(round($monthly, 2) * 6, $this->gl('5100'), 'positive control: June to November');

        $this->ok('PUT', "/app/equipment-purchases/{$van->id}", [
            'vendor_id' => $van->vendor_id, 'category_id' => $van->category_id, 'name' => 'Van',
            'qty' => 1, 'unit_price' => 72000, 'date' => '2026-09-01',
        ]);

        // 72,000 from September: September, October, November.
        $newMonthly = round(72000 / ((int) $van->useful_life_years * 12), 2);
        $this->assertMoney($newMonthly * 3, $this->gl('5100'));
        $this->assertMoney(-$newMonthly * 3, $this->gl('1310'));
        $this->assertMoney(72000.00, $this->gl('1300'));
        $this->assertLedgerBalanced();
    }

    /** F1 + decision 2026-12-08: correcting an opening van's cost scales the depreciation taken before the app. */
    public function test_opening_equipment_cost_correction_scales_earlier_depreciation(): void
    {
        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01',
            'equipment'    => [['name' => 'Delivery Van', 'category_id' => $this->equipmentCategory('Vehicle')->id, 'amount' => 30000, 'date' => '2024-01-01', 'accumulated_depreciation' => 12000]],
        ]);
        $van = EquipmentPurchase::where('is_opening_balance', true)->firstOrFail();
        $posted = fn () => (float) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.source_type', EquipmentPurchase::class)->where('journal_entries.source_id', $van->id)
            ->where('accounts.code', '5100')->sum(DB::raw('journal_lines.debit - journal_lines.credit'));

        // Corrected on the Opening Balance screen (2026-12-15): the
        // depreciation before the app is shown as it is (12,000) and left.
        $this->ok('PUT', "/app/opening-balance/equipment/{$van->id}", [
            'category_id' => $van->category_id, 'name' => 'Delivery Van',
            'amount' => 36000, 'date' => '2024-01-01', 'accumulated_depreciation' => 12000,
        ]);

        $fresh = EquipmentPurchase::find($van->id);
        $this->assertMoney(14400.00, round((float) $fresh->accumulated_depreciation - $posted(), 2), '12,000 x 36,000 / 30,000');
        // Owner's equity: 36,000 - 14,400 before the app.
        $this->assertMoney(-21600.00, $this->gl('3000'));
        $this->assertMoney(0.00, $this->gl('2000'), 'never a bill to a supplier');
        $this->assertLedgerBalanced();
    }
}
