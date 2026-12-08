<?php

namespace Tests\Feature\Accounting;

use App\Models\Company;
use App\Models\Payment;
use App\Models\Sale;
use App\Services\CustomerCreditService;
use App\Services\SaleOverpaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * The one-off repair run on deploy (accounting:repair-audit-findings,
 * called from the 2026_12_08 migration).
 *
 * The data is built the way production has it: sale 2207 of SQUAD
 * Business Consulting was invoiced at 1,185, paid 1,185 by bank, and
 * then corrected to 1,180 by the old code, which left the payment as
 * it was. The customer paid 5 more than the invoice asks for. Sale 2207
 * is a walk-in sale (the shared Cash Customer), so the 5 is handed back;
 * a named customer keeps it as credit.
 */
class RepairAuditFindingsTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->setUpCompany(['service']);
    }

    /** Sale 2207: 1,185 paid by bank, then corrected to 1,180 the old way. */
    private function overpaidSale(?int $customerId = null): Sale
    {
        $sale = $this->sell([['description' => 'Consulting', 'qty' => 1, 'unit_price' => 1185]], '2026-09-01', ['vat_rate' => 0, 'customer_id' => $customerId ?? $this->customer()->id]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-09-02', 'amount' => 1185, 'method' => 'bank']);

        // What the old edit did: invoice and its entry at 1,180, payment untouched.
        DB::table('sales')->where('id', $sale->id)->update(['subtotal' => 1180, 'amount' => 1180]);
        $entry = DB::table('journal_entries')->where('source_type', Sale::class)->where('source_id', $sale->id)->value('id');
        DB::table('journal_lines')->where('journal_entry_id', $entry)->where('debit', 1185)->update(['debit' => 1180]);
        DB::table('journal_lines')->where('journal_entry_id', $entry)->where('credit', 1185)->update(['credit' => 1180]);

        $this->assertMoney(-5.00, $this->gl('1100'), 'Accounts Receivable before the repair');

        return $sale->fresh();
    }

    /** The command runs from a migration: nobody is signed in. */
    private function repair(bool $apply): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('accounting:repair-audit-findings', $apply ? ['--apply' => true] : [])->assertExitCode(0);
    }

    /** A bank already below zero is reported, like the cash box, and left as it is. */
    public function test_a_negative_bank_is_reported_and_left_alone(): void
    {
        $this->overpaidSale();
        // Old data: a bank payment that went through when an overdraft was still allowed.
        $accounts = DB::table('accounts')->where('company_id', $this->company->id)->pluck('id', 'code');
        $this->ok('POST', '/app/owner-transactions', [
            'owner_id' => $this->owner()->id, 'direction' => 'in', 'category' => 'capital_injection',
            'amount' => 3000, 'method' => 'bank', 'date' => '2026-09-03',
        ]);
        DB::table('journal_lines')->where('account_id', $accounts['1010'])->where('debit', 3000)->update(['debit' => 0, 'credit' => 3000]);
        DB::table('journal_lines')->where('account_id', $accounts['3100'])->where('credit', 3000)->update(['debit' => 3000, 'credit' => 0]);
        $this->assertMoney(-1815.00, $this->gl('1010'));

        $this->repair(apply: true);

        $log = json_decode(Storage::disk('local')->get(Storage::disk('local')->allFiles('repairs')[0]), true);
        $this->assertEquals([['company_id' => $this->company->id, 'negative_bank' => -1815]], $log['left']);
        $this->assertMoney(-1815.00, $this->gl('1010'), 'a named customer keeps the extra 5 as credit, so the bank does not move');
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->overpaidSale();
        $lines = DB::table('journal_lines')->count();
        $payments = DB::table('payments')->count();

        $this->repair(apply: false);

        $this->assertSame($lines, DB::table('journal_lines')->count());
        $this->assertSame($payments, DB::table('payments')->count());
        $this->assertSame([], Storage::disk('local')->allFiles('repairs'));
    }

    public function test_the_extra_five_becomes_the_customers_credit(): void
    {
        $sale = $this->overpaidSale();
        $bankBefore = $this->gl('1010');

        $this->repair(apply: true);

        $this->assertMoney(1180.00, (float) $sale->payments()->sum('amount'), 'paid on the invoice');
        $this->assertMoney(0.00, $this->gl('1100'), 'Accounts Receivable');
        $this->assertMoney(-5.00, $this->gl('2300'), 'customer credit (a liability)');
        $this->assertMoney(5.00, app(CustomerCreditService::class)->available((int) $sale->customer_id));
        $this->assertMoney($bankBefore, $this->gl('1010'), 'the bank balance does not move');
        $this->assertLedgerBalanced();

        $credit = Payment::where('is_customer_credit', true)->sole();
        $this->assertSame(['2026-09-02', 'bank', SaleOverpaymentService::CREDIT_NOTE], [$credit->date->toDateString(), $credit->method, $credit->note]);

        $files = Storage::disk('local')->allFiles('repairs');
        $this->assertCount(1, $files);
        $this->assertStringContainsString('"credit_payment_id": '.$credit->id, Storage::disk('local')->get($files[0]));
    }

    /** The real sale 2207: walk-in customer, so the 5 goes back out of the bank (decision 2026-12-08). */
    public function test_walk_in_sale_hands_the_extra_five_back(): void
    {
        $sale = $this->overpaidSale(\App\Models\Customer::cashCustomer($this->company->id)->id);
        $bankBefore = $this->gl('1010');

        $this->repair(apply: true);

        $this->assertMoney(1180.00, (float) $sale->payments()->sum('amount'), 'paid on the invoice');
        $this->assertMoney(0.00, $this->gl('1100'), 'Accounts Receivable');
        $this->assertMoney(0.00, $this->gl('2300'), 'no credit on the shared Cash Customer');
        $this->assertSame(0, Payment::where('is_customer_credit', true)->count());
        $this->assertMoney($bankBefore - 5, $this->gl('1010'), 'the 5 is handed back');
        $this->assertLedgerBalanced();
    }

    public function test_running_it_again_finds_nothing(): void
    {
        $this->overpaidSale();
        $this->repair(apply: true);
        $lines = DB::table('journal_lines')->count();

        $this->repair(apply: true);

        $this->assertSame($lines, DB::table('journal_lines')->count());
        $this->assertCount(1, Storage::disk('local')->allFiles('repairs'), 'no second log: nothing was repaired');
    }

    /** One company failing is rolled back on its own; the next one is still repaired. */
    public function test_a_company_that_fails_does_not_stop_the_others(): void
    {
        $first = $this->overpaidSale();
        $failingCompany = $this->company->id;

        $this->setUpCompany(['service']);
        $second = $this->overpaidSale();

        $this->app->instance(SaleOverpaymentService::class, new class($failingCompany, app(\App\Services\JournalService::class)) extends SaleOverpaymentService
        {
            public function __construct(private readonly int $failFor, \App\Services\JournalService $journal)
            {
                parent::__construct($journal);
            }

            public function settle(Sale $sale): array
            {
                $changes = parent::settle($sale);

                if ((int) $sale->company_id === $this->failFor) {
                    throw new \RuntimeException('simulated failure after writing');
                }

                return $changes;
            }
        });

        $this->repair(apply: true);

        $this->assertMoney(1185.00, (float) $first->payments()->sum('amount'), 'failed company rolled back');
        $this->assertSame(0, Payment::where('company_id', $failingCompany)->where('is_customer_credit', true)->count());
        $this->assertMoney(1180.00, (float) $second->payments()->sum('amount'), 'second company repaired');
    }

    public function test_the_migration_does_nothing_without_companies(): void
    {
        DB::table('companies')->delete();
        $this->assertSame(0, Company::count());

        $migration = require database_path('migrations/2026_12_08_000001_repair_audit_findings.php');
        $migration->up();

        $this->assertSame([], Storage::disk('local')->allFiles('repairs'));
    }

    public function test_the_migration_repairs_and_never_throws(): void
    {
        $sale = $this->overpaidSale();
        $this->app['auth']->forgetGuards();

        $migration = require database_path('migrations/2026_12_08_000001_repair_audit_findings.php');
        $migration->up();

        $this->assertMoney(1180.00, (float) $sale->payments()->sum('amount'));
    }
}
