<?php

namespace Tests\Feature\Accounting;

use App\Models\Custody;
use App\Models\EquipmentPurchase;
use App\Models\Expense;
use App\Models\OwnerTransaction;
use App\Services\DepreciationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Expenses (one-off and recurring), equipment and depreciation, custody
 * floats and owner transactions, with figures from Cairo Business
 * Solutions (rent 20,000 a month, delivery van 380,000 over 5 years).
 */
class ExpensesAssetsCustodyOwnerTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['service']);
        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 25000, 'bank_amount' => 180000]);
    }

    private function supplierStatementsTotal(): float
    {
        $total = 0.0;
        foreach (\App\Models\Vendor::where('company_id', $this->company->id)->get() as $v) {
            $total += $this->reports()->supplierStatement($v)['balance'];
        }

        return round($total, 2);
    }

    /** Inertia props of a report page, the way the browser receives them. */
    private function pageProps(string $url): array
    {
        $response = $this->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => \Inertia\Inertia::getVersion()]);
        $response->assertOk();

        return $response->json('props');
    }

    /** S11: a monthly rent series where some months are still in the future. */
    public function test_future_rent_is_not_owed_yet(): void
    {
        $landlord = $this->vendor('Nasr City Properties');
        $this->ok('POST', '/app/expenses/recurring', [
            'vendor_id' => $landlord->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => '2026-11-01', 'amount' => 20000, 'frequency' => 'monthly', 'count' => 6, 'mode' => 'later',
        ]);

        // November and December are due (today is 7 December); January to April are not.
        $this->assertMoney(-40000.00, $this->gl('2000'));
        $this->assertMoney(40000.00, $this->supplierStatementsTotal(), 'supplier statement vs Accounts Payable');
    }

    /** S11b: a future month can be paid on the Pay Money screen before it is even booked. */
    public function test_future_rent_cannot_be_paid_before_it_is_booked(): void
    {
        $landlord = $this->vendor('Nasr City Properties');
        $this->ok('POST', '/app/expenses/recurring', [
            'vendor_id' => $landlord->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => '2026-11-01', 'amount' => 20000, 'frequency' => 'monthly', 'count' => 6, 'mode' => 'later',
        ]);
        $march = Expense::where('date', '2027-03-01')->firstOrFail();

        $refused = $this->wasRefused('POST', '/app/payments/pay', [
            'payable_type' => 'expense', 'payable_id' => $march->id, 'date' => '2026-12-07', 'amount' => 20000, 'method' => 'bank',
        ]);

        // If it is accepted, payables must not go below what is really owed (40,000 - 20,000 = 20,000 left, not "March paid in advance" as a negative bill).
        $this->assertTrue($refused || $this->gl('2000') <= -39999.99,
            'Accounts Payable = '.$this->gl('2000').' after paying a March rent that is not booked yet');
    }

    /** S24: rent and depreciation that fell due while nobody opened the company. */
    public function test_first_report_after_a_quiet_month_includes_what_fell_due(): void
    {
        $landlord = $this->vendor('Nasr City Properties');
        $this->ok('POST', '/app/expenses/recurring', [
            'vendor_id' => $landlord->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => '2026-12-01', 'amount' => 20000, 'frequency' => 'monthly', 'count' => 3, 'mode' => 'later',
        ]);

        // Nobody opens the app until 10 February 2027.
        $this->travelTo(Carbon::parse('2027-02-10 09:00:00'));

        $props = $this->pageProps('/app/reports/profit-loss?from=2027-01-01&to=2027-01-31');

        // January rent (20,000) belongs to January's P&L.
        $this->assertMoney(20000.00, (float) $props['operating_expenses'], 'January expenses on the first page opened in February');
    }

    /** Control for S24: the second page opened that day does show January's rent. */
    public function test_second_report_after_a_quiet_month_includes_what_fell_due(): void
    {
        $landlord = $this->vendor('Nasr City Properties');
        $this->ok('POST', '/app/expenses/recurring', [
            'vendor_id' => $landlord->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => '2026-12-01', 'amount' => 20000, 'frequency' => 'monthly', 'count' => 3, 'mode' => 'later',
        ]);
        $this->travelTo(Carbon::parse('2027-02-10 09:00:00'));

        $this->pageProps('/app/reports/profit-loss?from=2027-01-01&to=2027-01-31');
        $props = $this->pageProps('/app/reports/profit-loss?from=2027-01-01&to=2027-01-31');

        $this->assertMoney(20000.00, (float) $props['operating_expenses']);
    }

    /** Equipment: purchase, monthly depreciation, never past cost. */
    public function test_equipment_depreciation(): void
    {
        $this->fundBank(200000, '2026-06-01');
        $this->ok('POST', '/app/equipment-purchases', [
            'vendor_id' => $this->vendor('Toyota Egypt')->id, 'category_id' => $this->equipmentCategory('Vehicle')->id,
            'name' => 'Delivery Van', 'qty' => 1, 'unit_price' => 380000, 'date' => '2026-06-15', 'mode' => 'now', 'method' => 'bank',
        ]);
        app(DepreciationService::class)->catchUpCompany($this->company->fresh(), Carbon::parse('2026-12-07'));

        // 380,000 / 60 = 6,333.33 a month; June to November = 6 months = 37,999.98
        $this->assertMoney(-37999.98, $this->gl('1310'));
        $this->assertMoney(37999.98, $this->gl('5100'));
        $van = EquipmentPurchase::firstOrFail();
        $this->assertMoney(37999.98, (float) $van->accumulated_depreciation);
        $this->assertSame('2026-11-30', DB::table('journal_entries')->where('memo', 'Depreciation')->max('date'));
        $this->assertLedgerBalanced();
    }

    /** S14: renaming a van does not wipe its depreciation until tomorrow's catch-up. */
    public function test_editing_equipment_keeps_its_depreciation(): void
    {
        $this->fundBank(200000, '2026-06-01');
        $this->ok('POST', '/app/equipment-purchases', [
            'vendor_id' => $this->vendor('Toyota Egypt')->id, 'category_id' => $this->equipmentCategory('Vehicle')->id,
            'name' => 'Delivery Van', 'qty' => 1, 'unit_price' => 380000, 'date' => '2026-06-15', 'mode' => 'now', 'method' => 'bank',
        ]);
        app(DepreciationService::class)->catchUpCompany($this->company->fresh(), Carbon::parse('2026-12-07'));
        $van = EquipmentPurchase::firstOrFail();

        $this->ok('PUT', "/app/equipment-purchases/{$van->id}", [
            'vendor_id' => $van->vendor_id, 'category_id' => $van->category_id, 'name' => 'Delivery Van (Toyota Hiace)',
            'qty' => 1, 'unit_price' => 380000, 'date' => '2026-06-15',
        ]);

        $bs = $this->reports()->balanceSheet('2026-12-07');
        $this->assertMoney(-37999.98, $this->gl('1310'), 'accumulated depreciation right after a rename');
        $this->assertTrue($bs['is_balanced']);
    }

    /** S25: an asset bought on 31 January depreciates on month ends, February included. */
    public function test_depreciation_on_month_ends_including_february(): void
    {
        $this->ok('POST', '/app/equipment-purchases', [
            'vendor_id' => $this->vendor('Dell Egypt')->id, 'category_id' => $this->equipmentCategory('Mobile/Computer')->id,
            'name' => 'Laptop', 'qty' => 1, 'unit_price' => 36000, 'date' => '2026-01-31', 'mode' => 'now', 'method' => 'bank',
        ]);

        $dates = DB::table('journal_entries')->where('memo', 'Depreciation')->orderBy('date')->pluck('date')->all();
        // 36,000 / 36 months = 1,000 a month.
        $this->assertSame([
            '2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31', '2026-06-30',
            '2026-07-31', '2026-08-31', '2026-09-30', '2026-10-31', '2026-11-30',
        ], $dates);
        $this->assertMoney(-11000.00, $this->gl('1310'));
    }

    /** S29a: custody float settled, then the settled custody is deleted. */
    public function test_deleting_a_settled_custody_reverses_everything(): void
    {
        $holder = $this->vendor('Mahmoud (Office Boy)');
        $this->ok('POST', '/app/custodies', ['holder_id' => $holder->id, 'amount' => 3000, 'method' => 'cash', 'given_at' => '2026-11-01']);
        $custody = Custody::firstOrFail();
        $this->assertMoney(3000.00, $this->gl('1400'));

        $this->ok('PATCH', "/app/custodies/{$custody->id}/settle", ['settlement_date' => '2026-11-10', 'lines' => [
            ['description' => 'Printer paper', 'category_id' => $this->expenseCategory('Office Supplies')->id, 'amount' => 1250.50],
            ['description' => 'Taxi', 'category_id' => $this->expenseCategory('Travel')->id, 'amount' => 380],
        ]]);
        // Spent 1,630.50, returned 1,369.50.
        $this->assertMoney(0.00, $this->gl('1400'));
        $this->assertMoney(25000.00 - 1630.50, $this->gl('1000'));

        $this->ok('DELETE', "/app/custodies/{$custody->id}");
        $this->assertMoney(0.00, $this->gl('1400'));
        $this->assertMoney(25000.00, $this->gl('1000'));
        $pl = $this->reports()->profitAndLoss('2026-11-01', '2026-11-30');
        $this->assertMoney(0.00, $pl['operating_expenses']);
        $this->assertLedgerBalanced();
    }

    /** S29b: owner puts money in, takes some out, then corrects and deletes. Statements = 3100/3200. */
    public function test_owner_transactions_match_the_owner_statements(): void
    {
        $owner = $this->owner('Ahmed Hassan');
        $this->ok('POST', '/app/owner-transactions', ['owner_id' => $owner->id, 'direction' => 'in', 'category' => 'capital_injection', 'amount' => 100000, 'method' => 'bank', 'date' => '2026-11-01']);
        $this->ok('POST', '/app/owner-transactions', ['owner_id' => $owner->id, 'direction' => 'out', 'category' => 'withdrawal', 'amount' => 15000, 'method' => 'cash', 'date' => '2026-11-15']);
        $this->ok('POST', '/app/owner-transactions', ['owner_id' => $owner->id, 'direction' => 'out', 'category' => 'profit_distribution', 'amount' => 28000, 'method' => 'bank', 'date' => '2026-11-30']);

        $withdrawal = OwnerTransaction::where('category', 'withdrawal')->firstOrFail();
        $this->ok('PUT', "/app/owner-transactions/{$withdrawal->id}", ['owner_id' => $owner->id, 'direction' => 'out', 'category' => 'withdrawal', 'amount' => 12000, 'method' => 'bank', 'date' => '2026-11-15']);

        $this->assertMoney(-88000.00, $this->gl('3100'));
        $this->assertMoney(28000.00, $this->gl('3200'));
        $this->assertMoney(25000.00, $this->gl('1000'));
        $this->assertMoney(180000.00 + 100000 - 12000 - 28000, $this->gl('1010'));

        $withdrawals = $this->reports()->ownerStatement($owner, 'withdrawals');
        $this->assertMoney(88000.00, abs((float) $withdrawals['closing_balance']), 'withdrawals statement vs 3100');
        $pl = $this->reports()->profitAndLoss('2026-11-01', '2026-11-30');
        $this->assertMoney(28000.00, $pl['owners_profit_pay']);

        $this->ok('DELETE', "/app/owner-transactions/{$withdrawal->id}");
        $this->assertMoney(-100000.00, $this->gl('3100'));
        $this->assertLedgerBalanced();
    }
}
