<?php

namespace Tests\Feature\Accounting;

use App\Models\Custody;
use App\Models\Customer;
use App\Models\EquipmentPurchase;
use App\Models\InventoryPurchase;
use App\Models\Item;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\CustomerCreditService;
use App\Services\JournalService;
use App\Services\SaleReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Problems the review of the audit fixes found (rounds 1 and 2,
 * 2026-12-08), kept as regression tests.
 */
class ReviewRegressionTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
    }

    /** Run $once the first time a request locks the company row: another request commits just before the lock. */
    private function onCompanyLock(callable $once): void
    {
        $fired = false;
        DB::listen(function ($query) use (&$fired, $once) {
            if (! $fired && str_contains($query->sql, 'for update') && str_contains($query->sql, '`companies`')) {
                $fired = true;
                $once();
            }
        });
    }

    private function openWith(float $cash, float $bank = 0): void
    {
        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => $cash, 'bank_amount' => $bank]);
    }

    private function cashRent(float $amount, string $date): array
    {
        return [
            'vendor_id' => $this->vendor('Landlord')->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => $date, 'amount' => $amount, 'mode' => 'now', 'method' => 'cash',
        ];
    }

    /** Opening cash 1,000; a 5,000 cash advance on 11-01; 5,500 cash rent on 11-05. */
    private function advanceSpentOnRent(): Payment
    {
        $this->openWith(1000);
        $this->ok('POST', '/app/payments/receive', ['customer_id' => $this->customer('Cairo Mart')->id, 'date' => '2026-11-01', 'amount' => 5000, 'method' => 'cash']);
        $this->ok('POST', '/app/expenses', $this->cashRent(5500, '2026-11-05'));

        return Payment::where('is_customer_credit', true)->firstOrFail();
    }

    /** Walk-in cash sale of 2,000 on 11-02, optional 2,800 cash rent on 11-10, 5,000 cash sale on 12-01; then the 11-02 sale is corrected to 1,500. */
    private function walkInCorrection(bool $withRent): Sale
    {
        $this->openWith(1000);
        $item = $this->item('Oil');
        $this->buy($this->vendor('Delta'), [['item_id' => $item->id, 'qty' => 100, 'unit_price' => 10]], '2026-11-01', ['vat_rate' => 0, 'method' => 'bank']);
        $this->ok('POST', '/app/sales', [
            'date' => '2026-11-02', 'lines' => [['item_id' => $item->id, 'qty' => 20, 'unit_price' => 100]], 'vat_rate' => 0,
            'mode' => 'now', 'method' => 'cash',
        ]);
        $sale = Sale::findOrFail($this->lastId('sales'));
        if ($withRent) {
            $this->ok('POST', '/app/expenses', $this->cashRent(2800, '2026-11-10'));
        }
        $this->ok('POST', '/app/sales', [
            'date' => '2026-12-01', 'lines' => [['item_id' => $item->id, 'qty' => 50, 'unit_price' => 100]], 'vat_rate' => 0,
            'mode' => 'now', 'method' => 'cash',
        ]);

        $this->put("/app/sales/{$sale->id}", [
            'customer_id' => $sale->customer_id, 'date' => '2026-11-02', 'vat_rate' => 0,
            'lines' => [['item_id' => $item->id, 'qty' => 15, 'unit_price' => 100]],
        ]);

        return $sale->fresh();
    }

    // ── Cash box refusals say which day goes below zero (round 2, R2-1 / R2-3) ──

    public function test_paying_more_cash_than_the_box_held_names_the_day_and_what_was_there(): void
    {
        $this->openWith(1000);

        $this->post('/app/expenses', $this->cashRent(5000, '2026-11-05'));

        $this->assertSame('There is not enough money in the cash box: it would be below zero on 2026-11-05. The most you can pay from the cash box on that date is 1,000.00. To add money to the cash box, dated 2026-11-05 or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.', session('error'));
    }

    /** Round 3, H1: the number is the most that can still be paid in cash on that date, not that day's balance. */
    public function test_cash_refusal_gives_the_most_that_can_be_paid_on_that_date(): void
    {
        $this->openWith(6000);
        $this->ok('POST', '/app/expenses', $this->cashRent(5500, '2026-11-20'));

        $this->post('/app/expenses', ['category_id' => $this->expenseCategory('Office Supplies')->id] + $this->cashRent(7000, '2026-11-10'));

        $this->assertSame(
            'There is not enough money in the cash box: it would be below zero on 2026-11-10. The most you can pay from the cash box on that date is 500.00. To add money to the cash box, dated 2026-11-10 or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.',
            session('error'),
        );
    }

    /** Round 3, H2: no cash amount can be paid, so lowering the amount is not offered. */
    public function test_cash_refusal_when_no_cash_amount_can_be_paid(): void
    {
        $this->openWith(1000);
        $this->ok('POST', '/app/expenses', $this->cashRent(1000, '2026-11-01'));

        $this->post('/app/expenses', $this->cashRent(100, '2026-12-01'));

        $this->assertSame('Nothing can be paid from the cash box on 2026-12-01, because its balance is zero or below on that day or later. To add money to the cash box, dated 2026-12-01 or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.', session('error'));
        $this->assertStringNotContainsString('lower the amount', (string) session('error'));
    }

    /** Round 3, H3: the Settle form has no payment method or amount to change. */
    public function test_custody_settle_refusal_fits_the_settle_form(): void
    {
        $this->openWith(3800);
        $holder = $this->vendor('Mahmoud (Office Boy)');
        $this->ok('POST', '/app/custodies', ['holder_id' => $holder->id, 'amount' => 3000, 'method' => 'cash', 'given_at' => '2026-11-01']);
        $custody = Custody::firstOrFail();

        $this->patch("/app/custodies/{$custody->id}/settle", ['settlement_date' => '2026-11-10', 'lines' => [
            ['description' => 'Supplies', 'category_id' => $this->expenseCategory('Office Supplies')->id, 'amount' => 4500],
        ]]);

        $this->assertFalse((bool) $custody->fresh()->settled);
        $this->assertSame('This cannot be saved because the cash box would be below zero on 2026-11-10. To add money to the cash box, dated 2026-11-10 or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.', session('error'));
    }

    public function test_refused_delete_names_the_day_the_cash_box_goes_below_zero(): void
    {
        $advance = $this->advanceSpentOnRent();

        $this->delete("/app/payments/{$advance->id}");

        $this->assertNotNull(Payment::find($advance->id));
        $this->assertSame('This cannot be deleted because the cash box would be below zero on 2026-11-05. To add money to the cash box, dated 2026-11-05 or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.', session('error'));
    }

    public function test_refused_receipt_edit_names_the_day_and_gives_no_pay_from_bank_advice(): void
    {
        $advance = $this->advanceSpentOnRent();

        $this->patch("/app/payments/{$advance->id}", ['date' => '2026-11-01', 'amount' => 100, 'method' => 'cash']);

        $this->assertMoney(5000.00, (float) $advance->fresh()->amount);
        $this->assertSame('This cannot be saved because the cash box would be below zero on 2026-11-05. To add money to the cash box, dated 2026-11-05 or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.', session('error'));
    }

    /** Decision 2026-12-08 (R2-1): a sale correction fixes a typing mistake on the sale's own date; money handed back today is a return. */
    public function test_walk_in_correction_that_empties_a_past_day_points_to_a_return(): void
    {
        $sale = $this->walkInCorrection(true);

        $this->assertMoney(2000.00, (float) $sale->amount, 'cash was 200 on 11-10');
        $this->assertSame('This cannot be saved because the cash box would be below zero on 2026-11-10. If the money was handed back to the customer today, record it with "Apply quantity return" instead of editing the sale. To add money to the cash box, dated 2026-11-10 or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.', session('error'));
    }

    public function test_walk_in_correction_goes_through_when_no_day_goes_below_zero(): void
    {
        $sale = $this->walkInCorrection(false);

        $this->assertMoney(1500.00, (float) $sale->amount);
        $this->assertMoney(1500.00, (float) $sale->payments()->sum('amount'), 'the 500 is handed back, no credit');
        $this->assertMoney(0.00, $this->gl('2300'));
        $this->assertLedgerBalanced();
    }

    // ── Round 2, R2-2: correcting a walk-in opening balance cannot empty the cash box ──

    public function test_walk_in_opening_balance_correction_cannot_push_cash_below_zero(): void
    {
        $cashCustomer = Customer::cashCustomer($this->company->id);
        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01', 'customers' => [['customer_id' => $cashCustomer->id, 'amount' => 5000]],
        ]);
        $sale = Sale::where('is_opening_balance', true)->firstOrFail();
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-01', 'amount' => 5000, 'method' => 'cash']);
        $this->ok('POST', '/app/expenses', $this->cashRent(5000, '2026-11-02'));

        // Corrected on the Opening Balance screen since 2026-12-15.
        $this->put("/app/opening-balance/customers/{$sale->id}", ['customer_id' => $cashCustomer->id, 'amount' => 3000]);

        $this->assertMoney(5000.00, (float) $sale->fresh()->amount);
        $this->assertMoney(0.00, $this->gl('1000'));
        $this->assertSame('This cannot be saved because the cash box would be below zero on 2026-11-02. To add money to the cash box, dated 2026-11-02 or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal). Or move money in from the bank or the wallet in Internal money transfer.', session('error'));
    }

    public function test_walk_in_opening_balance_correction_goes_through_when_cash_allows(): void
    {
        $cashCustomer = Customer::cashCustomer($this->company->id);
        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01', 'customers' => [['customer_id' => $cashCustomer->id, 'amount' => 5000]],
        ]);
        $sale = Sale::where('is_opening_balance', true)->firstOrFail();
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-01', 'amount' => 5000, 'method' => 'cash']);

        $this->ok('PUT', "/app/opening-balance/customers/{$sale->id}", ['customer_id' => $cashCustomer->id, 'amount' => 3000]);

        $this->assertMoney(3000.00, (float) $sale->fresh()->amount);
        $this->assertMoney(3000.00, $this->gl('1000'));
        $this->assertLedgerBalanced();
    }

    // ── Round 1, A2: correcting the opening cash after some was spent ──
    //  "Clear and redo" is gone (2026-12-15). The opening cash is now
    //  corrected in place: raising it, or lowering it to what is still
    //  needed, goes through after cash was spent.

    public function test_opening_cash_can_be_corrected_after_cash_was_spent(): void
    {
        $this->openWith(50000, 800000);
        $this->ok('POST', '/app/expenses', $this->cashRent(45000, '2026-11-10'));

        $this->ok('PUT', '/app/opening-balance/cash-bank', ['cash_amount' => 45000, 'bank_amount' => 800000]);

        $this->assertMoney(0.00, $this->gl('1000'));
    }

    // ── Round 1, A1: a credit receipt changed while the same credit is being used ──

    private function advanceAndInvoice(float $advance, float $invoice): array
    {
        $this->openWith(0, 100000);
        $customer = $this->customer('Cairo Mart');
        $this->ok('POST', '/app/payments/receive', ['customer_id' => $customer->id, 'date' => '2026-11-01', 'amount' => $advance, 'method' => 'bank']);
        $sale = Sale::create([
            'company_id' => $this->company->id, 'customer_id' => $customer->id, 'date' => '2026-11-02',
            'subtotal' => $invoice, 'vat_rate' => 0, 'vat_amount' => 0, 'withholding_amount' => 0, 'amount' => $invoice,
        ]);
        app(JournalService::class)->postSaleInvoice($sale);

        return [Payment::where('is_customer_credit', true)->firstOrFail(), $sale];
    }

    private function useCreditWhenLocked(Sale $sale, float $amount): void
    {
        $this->onCompanyLock(function () use ($sale, $amount) {
            $payment = $sale->payments()->create([
                'company_id' => $sale->company_id, 'date' => '2026-11-03', 'amount' => $amount,
                'method' => CustomerCreditService::METHOD, 'direction' => 'in', 'note' => 'Paid from customer credit',
            ]);
            app(JournalService::class)->postCustomerCreditApplied($payment);
        });
        Cache::flush();
    }

    public function test_credit_receipt_cannot_be_deleted_while_its_credit_is_being_used(): void
    {
        [$advance, $sale] = $this->advanceAndInvoice(500, 500);
        $this->useCreditWhenLocked($sale, 500);

        $this->delete("/app/payments/{$advance->id}");

        $this->assertNotNull(Payment::find($advance->id), 'the used credit receipt stays');
        $this->assertLessThanOrEqual(0.004, $this->gl('2300'), 'Customer credits (2300) never a debit');
    }

    public function test_credit_receipt_cannot_be_lowered_while_its_credit_is_being_used(): void
    {
        [$advance, $sale] = $this->advanceAndInvoice(500, 500);
        $this->useCreditWhenLocked($sale, 500);

        $this->patch("/app/payments/{$advance->id}", ['date' => '2026-11-01', 'amount' => 100, 'method' => 'bank']);

        $this->assertMoney(500.00, (float) $advance->fresh()->amount);
        $this->assertLessThanOrEqual(0.004, $this->gl('2300'), 'Customer credits (2300) never a debit');
    }

    // ── Round 1, A6: a return recorded while an edit or delete of the same sale waits for the lock ──

    private function saleWithReturnWhenLocked(): array
    {
        $this->openWith(0, 100000);
        $item = $this->item('Oil');
        $this->buy($this->vendor('Delta'), [['item_id' => $item->id, 'qty' => 20, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 100]], '2026-11-02', ['vat_rate' => 0]);
        $lineId = $sale->lines()->value('id');

        $this->onCompanyLock(function () use ($sale, $lineId) {
            app(SaleReturnService::class)->record($sale->fresh(), ['date' => '2026-11-03', 'lines' => [['sale_line_id' => $lineId, 'qty' => 2]]]);
        });
        Cache::flush();

        return [$sale, $item];
    }

    public function test_sale_edit_waiting_for_the_lock_does_not_wipe_a_new_return(): void
    {
        [$sale, $item] = $this->saleWithReturnWhenLocked();

        $this->put("/app/sales/{$sale->id}", [
            'customer_id' => $sale->customer_id, 'date' => '2026-11-02', 'vat_rate' => 0,
            'lines' => [['item_id' => $item->id, 'qty' => 8, 'unit_price' => 100]],
        ]);

        $return = SaleReturn::first();
        $this->assertNotNull($return, 'positive control: the return was recorded');
        $this->assertSame(1, $return->lines()->count(), 'the return keeps its line');
        $this->assertSame(__('errors.sale_has_returns'), session('error'));
    }

    public function test_sale_delete_waiting_for_the_lock_keeps_a_sale_that_got_a_return(): void
    {
        [$sale] = $this->saleWithReturnWhenLocked();

        $this->delete("/app/sales/{$sale->id}");

        $this->assertNotNull(Sale::find($sale->id));
        $this->assertSame(1, SaleReturn::count());
        $this->assertSame(__('errors.sale_has_returns'), session('error'));
    }

    // ── Round 1, A6: a custody edited while another tab settles it ──

    public function test_custody_edit_waiting_for_the_lock_does_not_change_a_settled_custody(): void
    {
        $this->openWith(25000);
        $holder = $this->vendor('Mahmoud (Office Boy)');
        $this->ok('POST', '/app/custodies', ['holder_id' => $holder->id, 'amount' => 3000, 'method' => 'cash', 'given_at' => '2026-11-01']);
        $custody = Custody::firstOrFail();

        $this->onCompanyLock(fn () => DB::table('custodies')->where('id', $custody->id)->update(['settled' => true]));
        Cache::flush();

        $this->put("/app/custodies/{$custody->id}", ['holder_id' => $holder->id, 'amount' => 4000, 'method' => 'cash', 'given_at' => '2026-11-01'])
            ->assertStatus(422);

        $this->assertMoney(3000.00, (float) $custody->fresh()->amount);
        $this->assertMoney(3000.00, $this->gl('1400'));
    }

    // ── Round 1, B2: editing opening stock of a carton item keeps the item's packaging ──

    public function test_editing_opening_stock_keeps_the_items_packaging(): void
    {
        $juice = $this->item('Juice 250ml', 24, 'pc');
        $juice->update(['uom' => 'Carton']);
        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01',
            'inventory'    => [['item_id' => $juice->id, 'qty' => 240, 'unit_price' => 12.50]],
        ]);
        $purchase = InventoryPurchase::where('is_opening_balance', true)->firstOrFail();
        $line = $purchase->lines()->firstOrFail();

        // Corrected on the Opening Balance screen: the owner changes 240 to 230.
        $this->ok('PUT', "/app/opening-balance/inventory/{$line->id}", ['item_id' => $juice->id, 'qty' => 230, 'unit_price' => 12.50]);

        $juice = Item::find($juice->id);
        $this->assertEquals(24, (float) $juice->qty_per_uom, 'still bought by the carton of 24');
        $this->assertSame('Carton', $juice->uom);
    }

    // ── Round 1, B3: opening equipment cost corrected, depreciation before the app worked out again ──

    public function test_opening_equipment_cost_edit_recomputes_depreciation_before_the_app(): void
    {
        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01',
            'equipment'    => [['name' => 'Delivery Van', 'category_id' => $this->equipmentCategory('Vehicle')->id, 'amount' => 30000, 'date' => '2024-01-01']],
        ]);
        $van = EquipmentPurchase::where('is_opening_balance', true)->firstOrFail();
        $life = (int) $van->useful_life_years;

        // The screen shows the depreciation before the app filled in; the
        // owner changes only the cost.
        $this->ok('PUT', "/app/opening-balance/equipment/{$van->id}", [
            'category_id' => $van->category_id, 'name' => 'Delivery Van',
            'amount' => 36000, 'date' => '2024-01-01',
            'accumulated_depreciation' => app(\App\Services\OpeningBalanceService::class)->beforeAppDepreciation($van),
        ]);

        // What the wizard gives for 36,000 left blank: 24 months before 2026-01.
        $expectedBeforeApp = round(36000 / ($life * 12), 2) * 24;
        $postedByApp = (float) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.source_type', EquipmentPurchase::class)->where('journal_entries.source_id', $van->id)
            ->where('accounts.code', '5100')->sum(DB::raw('journal_lines.debit - journal_lines.credit'));

        $this->assertMoney($expectedBeforeApp, round((float) EquipmentPurchase::find($van->id)->accumulated_depreciation - $postedByApp, 2));
    }

    // ── Round 1, B6: the first request of the day while the depreciation lock is held ──

    private function vanBoughtInJune(): void
    {
        $this->openWith(0, 100000);
        // Recorded in November, so November itself falls due later.
        $today = now();
        $this->travelTo('2026-11-15');
        $this->ok('POST', '/app/equipment-purchases', [
            'vendor_id' => $this->vendor('Toyota')->id, 'category_id' => $this->equipmentCategory('Vehicle')->id,
            'name' => 'Van', 'qty' => 1, 'unit_price' => 60000, 'date' => '2026-06-01', 'mode' => 'now', 'method' => 'bank',
        ]);
        $this->travelTo($today);
        $this->company->forceFill(['depreciation_checked_on' => '2026-12-06'])->save();
    }

    public function test_first_request_while_lock_is_held_still_posts_depreciation_today(): void
    {
        $this->vanBoughtInJune();
        $before = $this->gl('5100');

        $held = Cache::lock("depreciation:company:{$this->company->id}", 30);
        $this->assertTrue($held->get());
        $this->get('/app/dashboard');                 // tab A arrives while tab B holds the lock
        $held->release();
        $this->get('/app/dashboard');                 // a later page the same day

        $this->assertGreaterThan($before + 0.004, $this->gl('5100'), 'the due depreciation is posted the same day');
    }

    public function test_control_without_the_lock_the_first_request_posts_depreciation(): void
    {
        $this->vanBoughtInJune();

        $this->get('/app/dashboard');

        $this->assertGreaterThan(0.004, $this->gl('5100'));
    }
}
