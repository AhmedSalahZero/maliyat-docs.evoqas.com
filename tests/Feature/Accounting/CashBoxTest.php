<?php

namespace Tests\Feature\Accounting;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * F7: the cash box (1000) never goes below zero, whichever screen takes
 * the money out. Since 2026-12-08 the bank (1010) cannot either: see
 * BankAndCashRefusalTest. Nile Star figures:
 * the company starts with 50,000 cash and 800,000 in the bank.
 */
class CashBoxTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private \App\Models\Vendor $supplier;

    private \App\Models\Customer $customer;

    private \App\Models\Item $oil;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
        $this->supplier = $this->vendor('Delta Supplies');
        $this->customer = $this->customer('Cairo Mart');
        $this->oil = $this->item('Cooking Oil 1L');

        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 50000, 'bank_amount' => 800000]);
    }

    private function rent(float $amount, string $date, string $method = 'cash'): array
    {
        return [
            'vendor_id' => $this->supplier->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => $date, 'amount' => $amount, 'mode' => 'now', 'method' => $method,
        ];
    }

    public function test_cash_expense_larger_than_the_cash_box_is_refused_and_writes_nothing(): void
    {
        $lines = DB::table('journal_lines')->count();

        $response = $this->post('/app/expenses', $this->rent(60000, '2026-11-15'));
        $response->assertSessionHasErrors('amount_now');
        $response->assertSessionHas('error');

        $this->assertSame($lines, DB::table('journal_lines')->count(), 'nothing posted');
        $this->assertSame(0, \App\Models\Expense::where('is_opening_balance', false)->count(), 'no expense saved');
        $this->assertMoney(50000.00, $this->gl('1000'));
    }

    public function test_exactly_what_is_in_the_cash_box_can_be_paid(): void
    {
        $this->ok('POST', '/app/expenses', $this->rent(50000, '2026-11-15'));
        $this->assertMoney(0.00, $this->gl('1000'));
    }

    /** The overdraft allowed on 2026-12-07 was withdrawn on 2026-12-08. */
    public function test_bank_cannot_go_below_zero(): void
    {
        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $this->rent(900000, '2026-11-15', 'bank')));
        $this->assertMoney(800000.00, $this->gl('1010'));
    }

    /** Back-dated: the cash was there on 1 November, but it was spent on 10 November. */
    public function test_back_dated_payment_that_would_make_a_later_day_negative_is_refused(): void
    {
        $this->ok('POST', '/app/expenses', $this->rent(45000, '2026-11-10'));

        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $this->rent(10000, '2026-11-01')));
        $this->assertMoney(5000.00, $this->gl('1000'));
    }

    public function test_pay_money_screen_and_custody_and_owner_draw_are_checked(): void
    {
        $bill = $this->buy($this->supplier, [['item_id' => $this->oil->id, 'qty' => 1000, 'qty_per_uom' => 1, 'unit_price' => 60]], '2026-11-01', ['vat_rate' => 0]);

        $this->assertTrue($this->wasRefused('POST', '/app/payments/pay', [
            'payable_type' => 'inventory_purchase', 'payable_id' => $bill, 'date' => '2026-11-02', 'amount' => 50001, 'method' => 'cash',
        ]), 'Pay Money');

        $this->assertTrue($this->wasRefused('POST', '/app/custodies', [
            'holder_id' => $this->supplier->id, 'amount' => 50001, 'method' => 'cash', 'given_at' => '2026-11-02',
        ]), 'custody');

        $this->assertTrue($this->wasRefused('POST', '/app/owner-transactions', [
            'owner_id' => $this->owner('Ahmed Hassan')->id, 'direction' => 'out', 'category' => 'withdrawal',
            'amount' => 50001, 'method' => 'cash', 'date' => '2026-11-02',
        ]), 'owner draw');

        $this->assertMoney(50000.00, $this->gl('1000'));
    }

    /** Taking cash back out of the books: deleting a cash receipt that was already spent. */
    public function test_deleting_a_spent_cash_receipt_is_refused(): void
    {
        $this->stockUp();
        $sale = $this->sell([['item_id' => $this->oil->id, 'qty' => 100, 'unit_price' => 100]], '2026-11-05', ['customer_id' => $this->customer->id, 'vat_rate' => 0]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-05', 'amount' => 10000, 'method' => 'cash']);
        $this->ok('POST', '/app/expenses', $this->rent(60000, '2026-11-06'));
        $receipt = Payment::where('payable_id', $sale->id)->firstOrFail();

        $this->assertTrue($this->wasRefused('DELETE', "/app/payments/{$receipt->id}"));
        $this->assertTrue($this->wasRefused('DELETE', "/app/sales/{$sale->id}"));
        $this->assertMoney(0.00, $this->gl('1000'));
    }

    /** Editing a payment: re-saving the same cash payment, or moving it to the bank, is never refused. */
    public function test_editing_a_cash_payment(): void
    {
        $this->ok('POST', '/app/expenses', $this->rent(50000, '2026-11-15'));
        $payment = Payment::where('method', 'cash')->where('direction', 'out')->firstOrFail();

        // Same figures: the check counts only what changes.
        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-15', 'amount' => 50000, 'method' => 'cash']);
        // One pound more than the box holds.
        $this->assertTrue($this->wasRefused('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-15', 'amount' => 50001, 'method' => 'cash']));
        // Moved to the bank: adds cash back.
        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-15', 'amount' => 50000, 'method' => 'bank']);
        $this->assertMoney(50000.00, $this->gl('1000'));
    }

    /** A company whose cash box is already negative (old data) can still move money into it. */
    public function test_company_already_below_zero_can_only_add_cash(): void
    {
        // Old data: a 70,000 payment that went through as bank, then was
        // switched to cash straight in the database, as the demo seeder did.
        $this->ok('POST', '/app/expenses', $this->rent(70000, '2026-11-15', 'bank'));
        $payment = Payment::where('direction', 'out')->firstOrFail();
        $accounts = DB::table('accounts')->where('company_id', $this->company->id)->pluck('id', 'code');
        DB::table('payments')->where('id', $payment->id)->update(['method' => 'cash']);
        DB::table('journal_lines')->where('account_id', $accounts['1010'])->where('credit', 70000)->update(['account_id' => $accounts['1000']]);
        $this->assertMoney(-20000.00, $this->gl('1000'));
        $this->assertLedgerBalanced();

        // Any new cash out is refused.
        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $this->rent(200, '2026-11-20')));
        // Correcting the old payment to bank is allowed.
        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-15', 'amount' => 70000, 'method' => 'bank']);
        $this->assertMoney(50000.00, $this->gl('1000'));
    }

    private function stockUp(): void
    {
        $this->buy($this->supplier, [['item_id' => $this->oil->id, 'qty' => 500, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0, 'mode' => 'now', 'method' => 'bank']);
    }
}
