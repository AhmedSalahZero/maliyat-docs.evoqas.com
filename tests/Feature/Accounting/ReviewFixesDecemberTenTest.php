<?php

namespace Tests\Feature\Accounting;

use App\Models\Account;
use App\Models\Expense;
use App\Models\Payment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Fixes from the review of 2026-12-10 (internal transfers, wallet
 * account 1020, labour close-out, reserved helper names).
 *
 * Decision 2026-12-10: the cash box (1000), the bank (1010) and the
 * electronic wallet (1020) may never go below zero, for any reason.
 */
class ReviewFixesDecemberTenTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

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

    // ── The wallet never goes below zero ─────────────────────────

    public function test_a_wallet_payment_larger_than_the_wallet_is_refused_and_names_the_wallet(): void
    {
        $this->setUpCompany(['trading']);
        $this->openWith(50000, 800000);
        $this->ok('POST', '/app/internal-transfers', ['type' => 'bank_to_wallet', 'amount' => 2000, 'date' => '2026-11-01']);
        $lines = DB::table('journal_lines')->count();

        $response = $this->post('/app/expenses', $this->rent(3000, '2026-11-10', 'wallet'));

        $response->assertSessionHasErrors('amount_now');
        $this->assertSame($lines, DB::table('journal_lines')->count(), 'nothing posted');
        $this->assertMoney(2000.00, $this->gl('1020'));
        $this->assertStringStartsWith(
            'There is not enough money in the electronic wallet: it would be below zero on 2026-11-10. The most you can pay from the wallet on that date is 2,000.00.',
            session('errors')->first('amount_now'),
        );
        $this->assertStringContainsString('Or move money in from the cash box or the bank in Internal money transfer.', session('errors')->first('amount_now'));
    }

    public function test_the_bank_and_the_wallet_are_checked_apart(): void
    {
        $this->setUpCompany(['trading']);
        $this->openWith(0, 3000);

        // 3,000 in the bank does not pay a wallet bill.
        $this->assertTrue($this->wasRefused('POST', '/app/expenses', $this->rent(100, '2026-11-10', 'wallet')));

        $this->ok('POST', '/app/internal-transfers', ['type' => 'bank_to_wallet', 'amount' => 1000, 'date' => '2026-11-01']);
        $this->ok('POST', '/app/expenses', $this->rent(1000, '2026-11-10', 'wallet'));
        $this->assertMoney(0.00, $this->gl('1020'));
        $this->assertMoney(2000.00, $this->gl('1010'));
    }

    // ── A wallet payment made before account 1020 existed ─────────

    /**
     * Before 2026-12-10 a wallet payment was booked to the bank. Saving
     * it again, unchanged, must leave it there: the bank and the wallet
     * keep the balances they had.
     */
    public function test_resaving_an_old_wallet_payment_keeps_it_in_the_bank(): void
    {
        $this->setUpCompany(['trading']);
        $this->openWith(50000, 800000);
        $this->ok('POST', '/app/expenses', $this->rent(3000, '2026-11-10', 'bank'));
        $payment = Payment::query()->where('payable_type', Expense::class)->latest('id')->firstOrFail();

        // Make it what an old wallet payment looks like: method wallet,
        // posted to 1010, created before the wallet account existed.
        DB::table('payments')->where('id', $payment->id)->update(['method' => 'wallet', 'created_at' => '2026-12-01 10:00:00']);
        DB::table('accounts')->where('company_id', $this->company->id)->where('code', Account::WALLET)->update(['created_at' => '2026-12-10 09:00:00']);
        $this->assertMoney(797000.00, $this->gl('1010'));
        $this->assertMoney(0.00, $this->gl('1020'));

        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-10', 'amount' => 3000, 'method' => 'wallet']);

        $this->assertMoney(797000.00, $this->gl('1010'));
        $this->assertMoney(0.00, $this->gl('1020'));
        $this->assertLedgerBalanced();
    }

    public function test_a_new_wallet_payment_still_lands_in_the_wallet_after_an_edit(): void
    {
        $this->setUpCompany(['trading']);
        $this->openWith(50000, 800000);
        $this->ok('POST', '/app/internal-transfers', ['type' => 'bank_to_wallet', 'amount' => 5000, 'date' => '2026-11-01']);
        $this->ok('POST', '/app/expenses', $this->rent(3000, '2026-11-10', 'wallet'));
        $payment = Payment::query()->where('payable_type', Expense::class)->latest('id')->firstOrFail();

        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-10', 'amount' => 2500, 'method' => 'wallet']);

        $this->assertMoney(2500.00, $this->gl('1020'));
        $this->assertMoney(795000.00, $this->gl('1010'));
    }

    /**
     * A wallet payment saved by the old code after the wallet account
     * was created (between the migration and the new code going live)
     * was still booked to the bank. It stays there when edited.
     */
    public function test_an_old_wallet_payment_booked_to_the_bank_after_the_migration_stays_in_the_bank(): void
    {
        $this->setUpCompany(['trading']);
        $this->openWith(50000, 800000);
        $this->ok('POST', '/app/expenses', $this->rent(3000, '2026-11-10', 'bank'));
        $payment = Payment::query()->where('payable_type', Expense::class)->latest('id')->firstOrFail();
        DB::table('payments')->where('id', $payment->id)->update(['method' => 'wallet']);

        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-10', 'amount' => 2500, 'method' => 'wallet']);

        $this->assertMoney(797500.00, $this->gl('1010'));
        $this->assertMoney(0.00, $this->gl('1020'));
    }

    /**
     * An old bank payment changed to "wallet" is paid from the wallet
     * from then on, so the wallet balance and its guard see it.
     */
    public function test_an_old_bank_payment_changed_to_wallet_moves_to_the_wallet(): void
    {
        $this->setUpCompany(['trading']);
        $this->openWith(50000, 800000);
        $this->ok('POST', '/app/internal-transfers', ['type' => 'bank_to_wallet', 'amount' => 5000, 'date' => '2026-11-01']);
        $this->ok('POST', '/app/expenses', $this->rent(3000, '2026-11-10', 'bank'));
        $payment = Payment::query()->where('payable_type', Expense::class)->latest('id')->firstOrFail();
        DB::table('payments')->where('id', $payment->id)->update(['created_at' => '2026-12-01 10:00:00']);
        DB::table('accounts')->where('company_id', $this->company->id)->where('code', Account::WALLET)->update(['created_at' => '2026-12-10 09:00:00']);

        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-10', 'amount' => 3000, 'method' => 'wallet']);

        $this->assertMoney(795000.00, $this->gl('1010'));
        $this->assertMoney(2000.00, $this->gl('1020'));

        // Saved again unchanged, it stays in the wallet.
        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-10', 'amount' => 3000, 'method' => 'wallet']);
        $this->assertMoney(2000.00, $this->gl('1020'));
        $this->assertLedgerBalanced();
    }

    /**
     * Lowering a sale paid by an old wallet receipt turns the surplus
     * into customer credit. That money was in the bank, so it stays
     * in the bank: nothing moves into the wallet.
     */
    public function test_lowering_a_sale_keeps_an_old_wallet_receipt_surplus_in_the_bank(): void
    {
        $this->setUpCompany(['service']);
        $this->openWith(50000, 800000);
        $sale = $this->sell([['description' => 'Consulting', 'qty' => 1, 'unit_price' => 3000]], '2026-11-05', ['vat_rate' => 0]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-05', 'amount' => 3000, 'method' => 'bank']);
        $receipt = Payment::query()->where('direction', 'in')->where('payable_id', $sale->id)->firstOrFail();
        DB::table('payments')->where('id', $receipt->id)->update(['method' => 'wallet', 'created_at' => '2026-12-01 10:00:00']);
        DB::table('accounts')->where('company_id', $this->company->id)->where('code', Account::WALLET)->update(['created_at' => '2026-12-10 09:00:00']);

        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $sale->customer_id, 'date' => '2026-11-05', 'vat_rate' => 0,
            'lines' => [['description' => 'Consulting', 'qty' => 1, 'unit_price' => 2000]],
        ]);

        $this->assertMoney(803000.00, $this->gl('1010'));
        $this->assertMoney(0.00, $this->gl('1020'));
        $this->assertLedgerBalanced();
    }

    /** The whole receipt turns into credit: it was in the bank and stays there. */
    public function test_lowering_a_sale_below_an_old_wallet_receipt_keeps_the_credit_in_the_bank(): void
    {
        $this->setUpCompany(['service']);
        $this->openWith(50000, 800000);
        $sale = $this->sell([['description' => 'Consulting', 'qty' => 1, 'unit_price' => 3000]], '2026-11-05', ['vat_rate' => 0]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-05', 'amount' => 1000, 'method' => 'bank']);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-06', 'amount' => 2000, 'method' => 'bank']);
        DB::table('payments')->where('payable_id', $sale->id)->where('direction', 'in')->update(['method' => 'wallet']);

        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $sale->customer_id, 'date' => '2026-11-05', 'vat_rate' => 0,
            'lines' => [['description' => 'Consulting', 'qty' => 1, 'unit_price' => 1000]],
        ]);

        $this->assertMoney(803000.00, $this->gl('1010'));
        $this->assertMoney(0.00, $this->gl('1020'));
        $this->assertMoney(-2000.00, $this->gl('2300'), '2,000 kept as customer credit');
        $this->assertLedgerBalanced();
    }

    // ── Payroll booked under the old rule ─────────────────────────

    private function productionRun(int $labor, string $date = '2026-11-03'): int
    {
        $wood = \App\Models\Item::query()->where('name', 'Beech Wood Sheet')->first() ?? $this->item('Beech Wood Sheet', 1, 'Sheet', 'raw_material');
        $chair = \App\Models\Item::query()->where('name', 'Dining Chair')->first() ?? $this->item('Dining Chair', 1, 'pc', 'product');
        if (! DB::table('inventory_purchases')->exists()) {
            $this->buy($this->vendor('El Sallab Timber'), [['item_id' => $wood->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 85]], '2026-11-01', ['vat_rate' => 0]);
        }
        $this->ok('POST', '/app/production-orders', ['item_id' => $chair->id, 'date' => $date, 'qty_produced' => 10, 'materials' => [['item_id' => $wood->id, 'qty' => 20]], 'labor_cost' => $labor]);

        return $this->lastId('production_orders');
    }

    /**
     * A payroll saved before the cap cleared the whole 2,000 estimate
     * with 300 of wages. Fixing its vendor must not rewrite November.
     */
    public function test_resaving_an_old_payroll_without_changing_its_figures_keeps_its_booking(): void
    {
        $this->setUpCompany(['production']);
        $this->productionRun(2000);
        $payroll = fn (string $vendor) => ['vendor_id' => $this->vendor($vendor)->id, 'category_id' => $this->expenseCategory('Salaries')->id, 'date' => '2026-11-10', 'amount' => 300, 'is_production_labor' => true, 'mode' => 'later'];
        $this->ok('POST', '/app/expenses', $payroll('Workers'));
        $expense = Expense::query()->latest('id')->firstOrFail();

        // The old, uncapped booking.
        $journal = app(\App\Services\JournalService::class);
        $journal->reverseEntriesFor($expense);
        $expense->forceFill(['production_labor_applied_snapshot' => 2000])->save();
        $journal->postProductionLaborExpense($expense->fresh(), 2000);
        $this->assertMoney(0.00, $this->gl('2200'));
        $this->assertMoney(-1700.00, $this->gl('5000'));

        $this->ok('PUT', "/app/expenses/{$expense->id}", $payroll('Workshop Team'));

        $this->assertMoney(0.00, $this->gl('2200'));
        $this->assertMoney(-1700.00, $this->gl('5000'));
        $this->assertEquals(2000.0, (float) $expense->fresh()->production_labor_applied_snapshot);
    }

    public function test_changing_an_old_payroll_amount_books_it_again_under_the_cap(): void
    {
        $this->setUpCompany(['production']);
        $this->productionRun(2000);
        $payroll = fn (int $amount) => ['vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id, 'date' => '2026-11-10', 'amount' => $amount, 'is_production_labor' => true, 'mode' => 'later'];
        $this->ok('POST', '/app/expenses', $payroll(300));
        $expense = Expense::query()->latest('id')->firstOrFail();
        $journal = app(\App\Services\JournalService::class);
        $journal->reverseEntriesFor($expense);
        $expense->forceFill(['production_labor_applied_snapshot' => 2000])->save();
        $journal->postProductionLaborExpense($expense->fresh(), 2000);

        $this->ok('PUT', "/app/expenses/{$expense->id}", $payroll(400));

        $this->assertEquals(400.0, (float) $expense->fresh()->production_labor_applied_snapshot);
        $this->assertMoney(-1600.00, $this->gl('2200'), '1,600 of the estimate still owed');
    }

    // ── A production run whose labour was closed out ──────────────

    public function test_deleting_a_run_whose_labour_was_closed_out_is_refused(): void
    {
        $this->setUpCompany(['production']);
        $run = $this->productionRun(2000);
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 2000]);

        $response = $this->delete("/app/production-orders/{$run}");

        $response->assertSessionHas('error', 'This production run cannot be deleted. On 2026-11-30, the labor paid in payroll or closed out would be 2,000.00 more than the estimate of the production runs. Lower the production labor payroll, or ask a company admin to delete the close-out.');
        $this->assertNotNull(\App\Models\ProductionOrder::find($run));
        $this->assertMoney(0.00, $this->gl('2200'));
        $this->assertMoney(-2000.00, $this->gl('5000'));
    }

    public function test_lowering_the_labour_of_a_closed_out_run_is_refused(): void
    {
        $this->setUpCompany(['production']);
        $run = $this->productionRun(2000);
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 1500]);
        $order = \App\Models\ProductionOrder::findOrFail($run);
        $wood = \App\Models\Item::query()->where('name', 'Beech Wood Sheet')->firstOrFail();

        $payload = ['item_id' => $order->item_id, 'date' => '2026-11-03', 'qty_produced' => 10, 'materials' => [['item_id' => $wood->id, 'qty' => 20]]];

        $this->assertTrue($this->wasRefused('PUT', "/app/production-orders/{$run}", $payload + ['labor_cost' => 1000]));
        $this->assertEquals(2000.0, (float) $order->fresh()->labor_cost);

        // Down to what was closed out is still fine.
        $this->ok('PUT', "/app/production-orders/{$run}", $payload + ['labor_cost' => 1500]);
        $this->assertMoney(0.00, $this->gl('2200'));
    }

    /**
     * Payroll already settled 1,500 of a 2,000 estimate and the other
     * 500 was closed out. Lowering the run to 600 would leave 1,400
     * more settled than estimated.
     */
    public function test_lowering_a_run_below_payroll_plus_close_out_is_refused(): void
    {
        $this->setUpCompany(['production']);
        $run = $this->productionRun(2000);
        $this->ok('POST', '/app/expenses', ['vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id, 'date' => '2026-11-10', 'amount' => 1500, 'is_production_labor' => true, 'mode' => 'later']);
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 500]);
        $this->assertMoney(0.00, $this->gl('2200'));
        $order = \App\Models\ProductionOrder::findOrFail($run);
        $wood = \App\Models\Item::query()->where('name', 'Beech Wood Sheet')->firstOrFail();
        $payload = ['item_id' => $order->item_id, 'date' => '2026-11-03', 'qty_produced' => 10, 'materials' => [['item_id' => $wood->id, 'qty' => 20]]];

        $this->put("/app/production-orders/{$run}", $payload + ['labor_cost' => 600]);

        $this->assertSame(
            'This change cannot be saved. On 2026-11-10, the labor paid in payroll or closed out would be 900.00 more than the estimate of the production runs. Keep the run\'s date and labor as they were, lower the production labor payroll, or ask a company admin to delete the close-out.',
            session('error'),
        );
        $this->assertEquals(2000.0, (float) $order->fresh()->labor_cost);
        $this->assertMoney(0.00, $this->gl('2200'));
    }

    /** Moving the run past its close-out date puts the message on the date. */
    public function test_moving_a_closed_out_run_after_its_close_out_is_refused_on_the_date(): void
    {
        $this->setUpCompany(['production']);
        $run = $this->productionRun(2000);
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-20', 'amount' => 2000]);
        $order = \App\Models\ProductionOrder::findOrFail($run);
        $wood = \App\Models\Item::query()->where('name', 'Beech Wood Sheet')->firstOrFail();

        $this->put("/app/production-orders/{$run}", ['item_id' => $order->item_id, 'date' => '2026-11-25', 'qty_produced' => 10, 'materials' => [['item_id' => $wood->id, 'qty' => 20]], 'labor_cost' => 2000])
            ->assertSessionHasErrors('date')
            ->assertSessionDoesntHaveErrors('labor_cost');

        $this->assertSame('2026-11-03', $order->fresh()->date->toDateString());
    }

    public function test_deleting_a_close_out_that_is_already_gone_says_so(): void
    {
        $this->setUpCompany(['production']);
        $this->productionRun(2000);
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 500]);
        $closeout = $this->lastId('production_labor_closeouts');
        $logs = DB::table('deletion_logs')->count();

        // Another person deletes it right after this request loaded it,
        // while this request waits on the lock.
        $done = false;
        \App\Models\ProductionLaborCloseout::retrieved(function ($model) use (&$done) {
            if (! $done) {
                $done = true;
                app(\App\Services\JournalService::class)->reverseEntriesFor($model);
                DB::table('production_labor_closeouts')->where('id', $model->id)->delete();
            }
        });

        $this->delete("/app/production-labor-closeouts/{$closeout}")
            ->assertSessionHas('error', __('errors.already_deleted'));

        $this->assertSame($logs, DB::table('deletion_logs')->count(), 'no second deletion log');
        $this->assertMoney(-2000.00, $this->gl('2200'));
    }

    public function test_deleting_a_transfer_that_was_already_deleted_finds_nothing(): void
    {
        $this->setUpCompany(['trading']);
        $this->openWith(50000, 800000);
        $this->ok('POST', '/app/internal-transfers', ['type' => 'bank_to_cash', 'amount' => 100, 'date' => '2026-11-01']);
        $transfer = $this->lastId('internal_transfers');
        $this->ok('DELETE', "/app/internal-transfers/{$transfer}");
        $logs = DB::table('deletion_logs')->count();

        // Like every other delete in the app: the record is gone, so the
        // second request finds nothing (404). The race while waiting on
        // the lock is covered by the "already gone says so" test.
        $this->delete("/app/internal-transfers/{$transfer}")->assertNotFound();
        $this->assertSame($logs, DB::table('deletion_logs')->count(), 'no second deletion log');
        $this->assertMoney(800000.00, $this->gl('1010'));
    }

    private function runPayload(int $run, array $changes): array
    {
        $order = \App\Models\ProductionOrder::findOrFail($run);
        $wood = \App\Models\Item::query()->where('name', 'Beech Wood Sheet')->firstOrFail();

        return $changes + ['item_id' => $order->item_id, 'date' => $order->date->toDateString(), 'qty_produced' => (float) $order->qty_produced, 'materials' => [['item_id' => $wood->id, 'qty' => 20]], 'labor_cost' => (float) $order->labor_cost];
    }

    /** Payroll alone already settled 1,500 of the 2,000 estimate. */
    public function test_lowering_a_run_below_its_payroll_is_refused(): void
    {
        $this->setUpCompany(['production']);
        $run = $this->productionRun(2000);
        $this->ok('POST', '/app/expenses', ['vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id, 'date' => '2026-11-10', 'amount' => 1500, 'is_production_labor' => true, 'mode' => 'later']);

        $this->put("/app/production-orders/{$run}", $this->runPayload($run, ['labor_cost' => 600]))
            ->assertSessionHasErrors('labor_cost');

        $this->assertSame('This change cannot be saved. On 2026-11-10, the labor paid in payroll or closed out would be 900.00 more than the estimate of the production runs. Keep the run\'s date and labor as they were, lower the production labor payroll, or ask a company admin to delete the close-out.', session('error'));
        $this->assertEquals(2000.0, (float) \App\Models\ProductionOrder::find($run)->labor_cost);

        // Down to what payroll settled is still fine.
        $this->ok('PUT', "/app/production-orders/{$run}", $this->runPayload($run, ['labor_cost' => 1500]));
        $this->assertMoney(0.00, $this->gl('2200'));
    }

    /**
     * A close-out dated back before a later one may only take what is
     * still waiting on every day after it, not just on its own day.
     */
    public function test_a_backdated_close_out_cannot_take_what_a_later_close_out_used(): void
    {
        $this->setUpCompany(['production']);
        $this->productionRun(2000, '2026-11-03');
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-20', 'amount' => 1500]);
        $this->productionRun(3000, '2026-11-25');

        $this->post('/app/production-labor-closeouts', ['date' => '2026-11-05', 'amount' => 2000])
            ->assertSessionHasErrors('amount');
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-05', 'amount' => 500]);

        $this->assertMoney(-3000.00, $this->gl('2200'));
    }

    /**
     * Books that already show more settled than estimated on a day (from
     * before this check) must not block an edit that does not make that
     * day worse, such as raising another run's labor.
     */
    public function test_an_edit_that_does_not_lower_the_estimate_is_not_blocked_by_an_older_shortfall(): void
    {
        $this->setUpCompany(['production']);
        $this->productionRun(2000, '2026-11-03');
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-20', 'amount' => 1500]);
        $runB = $this->productionRun(3000, '2026-11-25');

        // An older close-out, saved before the backdating check existed.
        $closeout = \App\Models\ProductionLaborCloseout::create(['company_id' => $this->company->id, 'date' => '2026-11-05', 'amount' => 2000, 'created_by' => $this->admin->id]);
        app(\App\Services\JournalService::class)->postProductionLaborCloseout($closeout);

        $this->ok('PUT', "/app/production-orders/{$runB}", $this->runPayload($runB, ['labor_cost' => 3100]));

        $this->assertEquals(3100.0, (float) \App\Models\ProductionOrder::find($runB)->labor_cost);
    }

    /** A date typed another way is read as the same day. */
    public function test_a_date_in_another_format_is_still_checked(): void
    {
        $this->setUpCompany(['production']);
        $run = $this->productionRun(2000);
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-20', 'amount' => 2000]);

        $this->put("/app/production-orders/{$run}", $this->runPayload($run, ['date' => '11/25/2026']))
            ->assertSessionHasErrors('date');

        $this->assertSame('2026-11-03', \App\Models\ProductionOrder::find($run)->date->toDateString());
    }

    /** A close-out date typed without leading zeros is read as the same day. */
    public function test_a_backdated_close_out_typed_without_zeros_is_still_capped(): void
    {
        $this->setUpCompany(['production']);
        $this->productionRun(2000, '2026-11-03');
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-20', 'amount' => 1500]);
        $this->productionRun(3000, '2026-11-25');

        $this->post('/app/production-labor-closeouts', ['date' => '2026-11-5', 'amount' => 2000])
            ->assertSessionHasErrors('amount');

        $this->assertMoney(-3500.00, $this->gl('2200'));
    }

    public function test_a_run_can_be_deleted_once_its_close_out_is_deleted(): void
    {
        $this->setUpCompany(['production']);
        $run = $this->productionRun(2000);
        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 2000]);
        $closeout = $this->lastId('production_labor_closeouts');

        $this->ok('DELETE', "/app/production-labor-closeouts/{$closeout}");
        $this->ok('DELETE', "/app/production-orders/{$run}");

        $this->assertMoney(0.00, $this->gl('2200'));
        $this->assertMoney(0.00, $this->gl('5000'));
    }

    // ── The hidden "Opening Balance" helper names ──────────────────

    public function test_a_supplier_cannot_be_renamed_to_the_hidden_helper_name(): void
    {
        $this->setUpCompany(['trading']);
        $vendor = $this->vendor('Nile Co');

        $this->patch("/app/vendors/{$vendor->id}", ['name' => 'opening balance'])->assertSessionHasErrors('name');

        $this->assertSame('Nile Co', $vendor->fresh()->name);
    }

    public function test_a_category_cannot_be_renamed_to_the_hidden_helper_name(): void
    {
        $this->setUpCompany(['trading']);
        $category = $this->expenseCategory('Software');

        $this->patch("/app/categories/{$category->id}", ['name' => 'Opening Balance'])->assertSessionHasErrors('name');

        $this->assertSame('Software', $category->fresh()->name);
    }

    public function test_a_supplier_keeps_its_own_name_on_edit(): void
    {
        $this->setUpCompany(['trading']);
        $vendor = $this->vendor('Nile Co');

        $this->ok('PATCH', "/app/vendors/{$vendor->id}", ['name' => 'Nile Company']);

        $this->assertSame('Nile Company', $vendor->fresh()->name);
    }

    // ── Texts ─────────────────────────────────────────────────────

    public function test_a_bad_supplier_type_is_not_called_a_transfer_type(): void
    {
        $this->setUpCompany(['trading']);

        $this->post('/app/vendors', ['name' => 'Delta', 'type' => 'boss'])->assertSessionHasErrors('type');

        $this->assertStringNotContainsString('transfer', session('errors')->first('type'));
    }

    public function test_a_bad_transfer_type_reads_well_in_arabic(): void
    {
        $this->setUpCompany(['trading']);
        $this->admin->forceFill(['language' => 'ar'])->save();

        $this->post('/app/internal-transfers', ['type' => 'nope', 'amount' => 100, 'date' => '2026-11-01'])
            ->assertSessionHasErrors(['type' => 'نوع التحويل المختار غير صالح.']);
    }

    public function test_changed_error_texts_carry_no_arabic_diacritics(): void
    {
        foreach (['duplicate_submission', 'labor_settled_edit', 'labor_settled_delete'] as $key) {
            $this->assertDoesNotMatchRegularExpression('/[\x{064B}-\x{0652}]/u', trans("errors.{$key}", [], 'ar'), $key);
        }
    }

    public function test_transfer_and_close_out_success_messages_follow_the_language(): void
    {
        $this->setUpCompany(['production']);
        $this->admin->forceFill(['language' => 'ar'])->save();
        $this->openWith(50000, 800000);

        $this->post('/app/internal-transfers', ['type' => 'bank_to_cash', 'amount' => 100, 'date' => '2026-11-01'])
            ->assertSessionHas('success', 'تم تسجيل التحويل.');

        $this->productionRun(2000);
        $this->post('/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 500])
            ->assertSessionHas('success', 'تم إقفال تقدير العمالة.');
    }

    public function test_deleting_a_transfer_that_is_already_gone_says_so(): void
    {
        $this->setUpCompany(['trading']);
        $this->openWith(50000, 800000);
        $this->ok('POST', '/app/internal-transfers', ['type' => 'bank_to_cash', 'amount' => 100, 'date' => '2026-11-01']);
        $transfer = \App\Models\InternalTransfer::query()->latest('id')->firstOrFail();

        // Another person deletes it first, while this request waits on the lock.
        $service = app(\App\Services\InternalTransferService::class);
        $logged = 0;
        \App\Models\InternalTransfer::query()->whereKey($transfer->id)->delete();

        try {
            $service->delete($transfer, function () use (&$logged) { $logged++; });
            $this->fail('expected a refusal');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertSame(__('errors.already_deleted'), $e->errors()['amount'][0]);
        }

        $this->assertSame(0, $logged, 'no second deletion log');
    }
}
