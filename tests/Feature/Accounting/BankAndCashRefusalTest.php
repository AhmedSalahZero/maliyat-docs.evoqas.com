<?php

namespace Tests\Feature\Accounting;

use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * The bank (1010) can never go below zero, the same as the cash box
 * (decision 2026-12-08, replaces the overdraft allowed on 2026-12-07).
 * Bank transfer, InstaPay and Visa all post to 1010, so the check is
 * on their total. The wallet has its own account (1020) since
 * 2026-12-10 and is checked on its own.
 *
 * Every refusal, for either account, also says how money gets in:
 * a customer collection, money from a partner, or (for a company
 * admin, the only one who can enter it) the opening balance when the
 * company has not posted one yet.
 */
class BankAndCashRefusalTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private const CASH_WAYS = 'To add money to the cash box, dated %s or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal). Or move money in from the bank or the wallet in Internal money transfer.';

    private const CASH_WAYS_OPENING = 'To add money to the cash box, dated %s or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), or move money in from the bank or the wallet in Internal money transfer, or enter or correct the opening cash in Settings > Opening Balance.';

    private const BANK_WAYS = 'To add money to the bank, dated %s or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), paid by Bank, InstaPay or Visa. Or move money in from the cash box or the wallet in Internal money transfer.';

    private const BANK_WAYS_OPENING = 'To add money to the bank, dated %s or earlier: record a customer collection in Receive / Pay, or money from a partner (Capital injection) in Owner Transactions (Owner injection / withdrawal), paid by Bank, InstaPay or Visa. Or move money in from the cash box or the wallet in Internal money transfer, or enter or correct the opening bank balance in Settings > Opening Balance.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
    }

    private function openWith(float $cash, float $bank): void
    {
        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => $cash, 'bank_amount' => $bank]);
    }

    private function rent(float $amount, string $date, string $method): array
    {
        return [
            'vendor_id' => $this->vendor('Landlord')->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => $date, 'amount' => $amount, 'mode' => 'now', 'method' => $method,
        ];
    }

    /** A service company sells hours, so no stock is needed. */
    private function consultingSale(float $amount): \App\Models\Sale
    {
        $this->company->forceFill(['business_types' => ['service']])->save();

        return $this->sell([['description' => 'Consulting', 'qty' => 1, 'unit_price' => $amount]], '2026-11-05', ['vat_rate' => 0]);
    }

    // ── The bank is checked like the cash box ─────────────────────

    public function test_bank_payment_larger_than_the_bank_is_refused_and_writes_nothing(): void
    {
        $this->openWith(50000, 8000);
        $lines = DB::table('journal_lines')->count();

        $response = $this->post('/app/expenses', $this->rent(8001, '2026-11-15', 'bank'));

        $response->assertSessionHasErrors('amount_now');
        $this->assertSame($lines, DB::table('journal_lines')->count(), 'nothing posted');
        $this->assertMoney(8000.00, $this->gl('1010'));
    }

    public function test_every_non_cash_method_counts_as_the_bank(): void
    {
        $this->openWith(50000, 3000);

        // The wallet has its own account since 2026-12-10 (see ReviewFixesDecemberTenTest).
        foreach (['instapay', 'visa'] as $method) {
            $this->assertTrue($this->wasRefused('POST', '/app/expenses', $this->rent(3001, '2026-11-15', $method)), $method);
        }

        $this->ok('POST', '/app/expenses', $this->rent(1000, '2026-11-15', 'instapay'));
        $this->ok('POST', '/app/expenses', $this->rent(1000, '2026-11-16', 'bank'));
        $this->ok('POST', '/app/expenses', $this->rent(1000, '2026-11-17', 'visa'));
        $this->assertMoney(0.00, $this->gl('1010'));
        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $this->rent(1, '2026-11-18', 'bank')));
    }

    public function test_back_dated_bank_payment_that_would_make_a_later_day_negative_is_refused(): void
    {
        $this->openWith(0, 10000);
        $this->ok('POST', '/app/expenses', $this->rent(9000, '2026-11-10', 'bank'));

        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $this->rent(2000, '2026-11-01', 'bank')));
        $this->assertMoney(1000.00, $this->gl('1010'));
    }

    /** Old data: a bank already below zero can still take money in, and a payment can move off it. */
    public function test_bank_already_below_zero_can_only_take_money_in(): void
    {
        $this->openWith(100000, 0);
        // Written as cash, then switched to bank straight in the database (old data).
        $this->ok('POST', '/app/expenses', $this->rent(20000, '2026-11-15', 'cash'));
        $payment = Payment::where('direction', 'out')->firstOrFail();
        $accounts = DB::table('accounts')->where('company_id', $this->company->id)->pluck('id', 'code');
        DB::table('payments')->where('id', $payment->id)->update(['method' => 'bank']);
        DB::table('journal_lines')->where('account_id', $accounts['1000'])->where('credit', 20000)->update(['account_id' => $accounts['1010']]);
        $this->assertMoney(-20000.00, $this->gl('1010'));

        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $this->rent(100, '2026-11-20', 'bank')));
        $this->ok('POST', '/app/owner-transactions', [
            'owner_id' => $this->owner()->id, 'direction' => 'in', 'category' => 'capital_injection',
            'amount' => 5000, 'method' => 'bank', 'date' => '2026-11-20',
        ]);
        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-15', 'amount' => 20000, 'method' => 'cash']);
        $this->assertMoney(5000.00, $this->gl('1010'));
    }

    /** Moving an out-payment from cash to an empty bank lowers the bank: refused, and the text is the bank's. */
    public function test_moving_a_payment_from_cash_to_an_empty_bank_is_refused(): void
    {
        $this->openWith(50000, 0);
        $this->ok('POST', '/app/expenses', $this->rent(10000, '2026-11-15', 'cash'));
        $payment = Payment::where('direction', 'out')->firstOrFail();

        $this->patch("/app/payments/{$payment->id}", ['date' => '2026-11-15', 'amount' => 10000, 'method' => 'bank']);

        $this->assertSame(
            'This cannot be saved because the bank would be below zero on 2026-11-15. '.sprintf(self::BANK_WAYS_OPENING, '2026-11-15'),
            session('error'),
        );
        $this->assertMoney(40000.00, $this->gl('1000'));
        $this->assertMoney(0.00, $this->gl('1010'));
    }

    /** A collection booked to the bank by mistake, moved to cash after the bank money was spent. */
    public function test_moving_a_spent_bank_receipt_to_cash_is_refused(): void
    {
        $this->openWith(0, 0);
        $sale = $this->consultingSale(5000);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-05', 'amount' => 5000, 'method' => 'visa']);
        $this->ok('POST', '/app/expenses', $this->rent(5000, '2026-11-06', 'bank'));
        $receipt = Payment::where('direction', 'in')->where('is_opening_balance', false)->firstOrFail();

        $this->patch("/app/payments/{$receipt->id}", ['date' => '2026-11-05', 'amount' => 5000, 'method' => 'cash']);

        $this->assertSame(
            'This cannot be saved because the bank would be below zero on 2026-11-06. '.sprintf(self::BANK_WAYS_OPENING, '2026-11-06'),
            session('error'),
        );
        $this->assertMoney(0.00, $this->gl('1010'));
    }

    /** One change that takes both below zero: the cash box is named. */
    public function test_when_both_go_below_zero_the_cash_box_is_named(): void
    {
        $this->openWith(0, 0);
        $sale = $this->consultingSale(2000);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-05', 'amount' => 1000, 'method' => 'cash']);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-05', 'amount' => 1000, 'method' => 'bank']);
        $this->ok('POST', '/app/expenses', $this->rent(1000, '2026-11-06', 'cash'));
        $this->ok('POST', '/app/expenses', $this->rent(1000, '2026-11-07', 'bank'));

        $this->delete("/app/sales/{$sale->id}");

        $this->assertSame(
            'This cannot be deleted because the cash box would be below zero on 2026-11-06. '.sprintf(self::CASH_WAYS_OPENING, '2026-11-06'),
            session('error'),
        );
        $this->assertNotNull($sale->fresh());
    }

    // ── The text: how money gets in ───────────────────────────────

    public function test_no_opening_balance_yet_offers_it_for_the_cash_box(): void
    {
        $this->post('/app/expenses', $this->rent(200, '2026-12-01', 'cash'));

        $this->assertSame(
            'Nothing can be paid from the cash box on 2026-12-01, because its balance is zero or below on that day or later. '.sprintf(self::CASH_WAYS_OPENING, '2026-12-01'),
            session('error'),
        );
    }

    public function test_no_opening_balance_yet_offers_it_for_the_bank(): void
    {
        $this->post('/app/expenses', $this->rent(200, '2026-12-01', 'bank'));

        $this->assertSame(
            'Nothing can be paid from the bank on 2026-12-01, because its balance is zero or below on that day or later. '.sprintf(self::BANK_WAYS_OPENING, '2026-12-01'),
            session('error'),
        );
    }

    /**
     * A posted opening balance can be corrected for six months after the
     * company was created (decision 2026-12-15), so it is still offered.
     */
    public function test_a_posted_opening_balance_is_offered_while_it_can_be_corrected(): void
    {
        $this->openWith(1000, 0);

        $this->post('/app/expenses', $this->rent(1500, '2026-11-10', 'cash'));
        $this->assertSame(
            'There is not enough money in the cash box: it would be below zero on 2026-11-10. The most you can pay from the cash box on that date is 1,000.00. '.sprintf(self::CASH_WAYS_OPENING, '2026-11-10'),
            session('error'),
        );
    }

    /** Six months after the company was created the opening balance is closed, so it is not offered. */
    public function test_opening_balance_is_not_offered_after_six_months(): void
    {
        $this->openWith(1000, 0);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2027-06-08 10:00:00'));
        $this->company->forceFill(['depreciation_checked_on' => '2027-06-08'])->save();

        $this->post('/app/expenses', $this->rent(1500, '2027-06-07', 'cash'));
        $this->assertSame(
            'There is not enough money in the cash box: it would be below zero on 2027-06-07. The most you can pay from the cash box on that date is 1,000.00. '.sprintf(self::CASH_WAYS, '2027-06-07'),
            session('error'),
        );

        $this->post('/app/expenses', $this->rent(1500, '2027-06-07', 'bank'));
        $this->assertSame(
            'Nothing can be paid from the bank on 2027-06-07, because its balance is zero or below on that day or later. '.sprintf(self::BANK_WAYS, '2027-06-07'),
            session('error'),
        );
    }

    /** Opening the page leaves a draft; a draft is not posted, so it is still offered. */
    public function test_a_draft_opening_balance_is_still_offered(): void
    {
        $this->get('/app/opening-balance')->assertOk();

        $this->post('/app/expenses', $this->rent(200, '2026-12-01', 'bank'));
        $this->assertSame(
            'Nothing can be paid from the bank on 2026-12-01, because its balance is zero or below on that day or later. '.sprintf(self::BANK_WAYS_OPENING, '2026-12-01'),
            session('error'),
        );
    }

    /** The refused delete, the case the longer toast is for, in the bank's words. */
    public function test_deleting_a_spent_bank_receipt_names_the_bank(): void
    {
        $sale = $this->consultingSale(3000);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-05', 'amount' => 3000, 'method' => 'instapay']);
        $this->ok('POST', '/app/expenses', $this->rent(3000, '2026-11-06', 'bank'));
        $receipt = Payment::where('direction', 'in')->firstOrFail();

        $this->delete("/app/payments/{$receipt->id}");

        $this->assertSame(
            'This cannot be deleted because the bank would be below zero on 2026-11-06. '.sprintf(self::BANK_WAYS_OPENING, '2026-11-06'),
            session('error'),
        );
        $this->assertNotNull($receipt->fresh());
    }

    public function test_bank_with_some_money_names_the_most_that_can_be_paid(): void
    {
        $this->openWith(0, 500);

        $this->post('/app/expenses', $this->rent(800, '2026-11-10', 'bank'));

        $this->assertSame(
            'There is not enough money in the bank: it would be below zero on 2026-11-10. The most you can pay from the bank on that date is 500.00. '.sprintf(self::BANK_WAYS_OPENING, '2026-11-10'),
            session('error'),
        );
    }

    /** Only a company admin can enter the opening balance, so an employee is not told to. */
    public function test_employee_is_not_offered_the_opening_balance(): void
    {
        $this->actingAs(\App\Models\User::factory()->employee($this->company)->create());

        $this->post('/app/expenses', $this->rent(200, '2026-12-01', 'cash'));
        $this->assertSame(
            'Nothing can be paid from the cash box on 2026-12-01, because its balance is zero or below on that day or later. '.sprintf(self::CASH_WAYS, '2026-12-01'),
            session('error'),
        );

        $this->post('/app/expenses', $this->rent(200, '2026-12-01', 'bank'));
        $this->assertSame(
            'Nothing can be paid from the bank on 2026-12-01, because its balance is zero or below on that day or later. '.sprintf(self::BANK_WAYS, '2026-12-01'),
            session('error'),
        );
    }

    public function test_arabic_user_reads_the_arabic_bank_text(): void
    {
        $this->admin->forceFill(['language' => 'ar'])->save();

        $this->post('/app/expenses', $this->rent(200, '2026-12-01', 'visa'));

        $this->assertSame(
            'لا يمكن الصرف من البنك بتاريخ 2026-12-01 لأن رصيده صفر أو بالسالب في هذا اليوم أو بعده. '
            .'لإضافة رصيد للبنك بتاريخ 2026-12-01 أو قبله: سجل تحصيلا من عميل في «تحصيل / دفع»، أو تمويلا من الشركاء (ضخ رأس مال) في «معاملات الملاك» (إيداع / سحب مالك)، واختر تحويل بنكي أو إنستاباي أو فيزا. أو حول إليه من الخزينة أو المحفظة في «تحويل داخلي للنقدية»، أو أدخل أو عدل رصيد البنك في أول المدة من «الإعدادات > الرصيد الافتتاحي».',
            session('error'),
        );
    }

    public function test_arabic_user_reads_the_arabic_text(): void
    {
        $this->admin->forceFill(['language' => 'ar'])->save();

        $this->post('/app/expenses', $this->rent(200, '2026-12-01', 'cash'));

        $this->assertSame(
            'لا يمكن الصرف من الخزينة بتاريخ 2026-12-01 لأن رصيدها صفر أو بالسالب في هذا اليوم أو بعده. '
            .'لإضافة رصيد للخزينة بتاريخ 2026-12-01 أو قبله: سجل تحصيلا من عميل في «تحصيل / دفع»، أو تمويلا من الشركاء (ضخ رأس مال) في «معاملات الملاك» (إيداع / سحب مالك)، أو حول إليها من البنك أو المحفظة في «تحويل داخلي للنقدية»، أو أدخل أو عدل رصيد الخزينة في أول المدة من «الإعدادات > الرصيد الافتتاحي».',
            session('error'),
        );
    }
}
