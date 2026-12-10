<?php

namespace Tests\Feature\Accounting;

use App\Models\InternalTransfer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Internal Money Transfer: safe, bank and electronic wallet.
 * Nile Star figures: 50,000 in the safe and 800,000 in the bank on 1 Jan.
 */
class InternalTransferTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 50000, 'bank_amount' => 800000]);
    }

    private function transfer(string $type, float $amount, string $date = '2026-11-10'): array
    {
        return ['type' => $type, 'amount' => $amount, 'date' => $date, 'note' => 'test'];
    }

    public function test_bank_to_safe_moves_the_money_and_the_books_balance(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_cash', 10000));

        $this->assertMoney(60000.00, $this->gl('1000'));
        $this->assertMoney(790000.00, $this->gl('1010'));
        $this->assertLedgerBalanced();
    }

    public function test_safe_to_bank_moves_the_money(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('cash_to_bank', 20000));

        $this->assertMoney(30000.00, $this->gl('1000'));
        $this->assertMoney(820000.00, $this->gl('1010'));
    }

    public function test_wallet_transfers_both_ways(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_wallet', 5000));
        $this->assertMoney(5000.00, $this->gl('1020'));

        $this->ok('POST', '/app/internal-transfers', $this->transfer('wallet_to_cash', 2000));
        $this->assertMoney(3000.00, $this->gl('1020'));
        $this->assertMoney(52000.00, $this->gl('1000'));
        $this->assertMoney(795000.00, $this->gl('1010'));
    }

    public function test_more_than_the_safe_holds_is_refused_and_writes_nothing(): void
    {
        $lines = DB::table('journal_lines')->count();

        $response = $this->post('/app/internal-transfers', $this->transfer('cash_to_bank', 50000.01));
        $response->assertSessionHasErrors('amount');

        $this->assertSame($lines, DB::table('journal_lines')->count());
        $this->assertSame(0, InternalTransfer::count());
        $this->assertMoney(50000.00, $this->gl('1000'));
    }

    public function test_exactly_what_the_safe_holds_can_be_moved(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('cash_to_bank', 50000));
        $this->assertMoney(0.0, $this->gl('1000'));
    }

    public function test_more_than_the_bank_holds_is_refused(): void
    {
        $this->post('/app/internal-transfers', $this->transfer('bank_to_cash', 800000.01))->assertSessionHasErrors('amount');
        $this->assertMoney(800000.00, $this->gl('1010'));
    }

    public function test_an_empty_wallet_cannot_be_drawn_on(): void
    {
        $this->post('/app/internal-transfers', $this->transfer('wallet_to_bank', 1))->assertSessionHasErrors('amount');
    }

    public function test_a_back_dated_transfer_that_would_break_a_later_day_is_refused(): void
    {
        // 2 Nov the safe pays out 40,000 of what it holds, so it is left with 10,000.
        $this->ok('POST', '/app/internal-transfers', $this->transfer('cash_to_bank', 40000, '2026-11-02'));

        // On 1 Nov the safe held 50,000, but only 10,000 is left from 2 Nov on.
        $this->post('/app/internal-transfers', $this->transfer('cash_to_bank', 20000, '2026-11-01'))->assertSessionHasErrors('amount');
        $this->ok('POST', '/app/internal-transfers', $this->transfer('cash_to_bank', 10000, '2026-11-01'));
    }

    public function test_the_refusal_names_the_place_and_what_is_available(): void
    {
        $this->post('/app/internal-transfers', $this->transfer('cash_to_bank', 60000));

        $this->assertSame(
            __('errors.transfer_not_enough', ['source' => __('errors.transfer_place_cash'), 'date' => '2026-11-10', 'available' => '50,000.00']),
            session('error')
        );
    }

    public function test_the_form_rejects_a_bad_type_a_zero_amount_and_a_future_date(): void
    {
        $this->post('/app/internal-transfers', $this->transfer('cash_to_mars', 10))->assertSessionHasErrors('type');
        $this->post('/app/internal-transfers', $this->transfer('cash_to_bank', 0))->assertSessionHasErrors('amount');
        $this->post('/app/internal-transfers', $this->transfer('cash_to_bank', 10, '2027-12-31'))->assertSessionHasErrors('date');
    }

    public function test_a_transfer_changes_neither_profit_nor_total_cash(): void
    {
        $before = $this->reports()->cashFlow('2026-11-01', '2026-11-30');

        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_cash', 10000));

        $after = $this->reports()->cashFlow('2026-11-01', '2026-11-30');
        $this->assertMoney($before['current_cash'], $after['current_cash']);
        $this->assertMoney($before['cash_in'], $after['cash_in']);
        $this->assertMoney($before['cash_out'], $after['cash_out']);
    }

    public function test_deleting_a_transfer_puts_everything_back(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_cash', 10000));
        $id = $this->lastId('internal_transfers');

        $this->ok('DELETE', "/app/internal-transfers/{$id}");

        $this->assertMoney(50000.00, $this->gl('1000'));
        $this->assertMoney(800000.00, $this->gl('1010'));
        $this->assertSame(0, InternalTransfer::count());
        $this->assertLedgerBalanced();
    }

    public function test_a_transfer_cannot_be_deleted_once_its_money_was_moved_on(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_wallet', 5000, '2026-11-01'));
        $first = $this->lastId('internal_transfers');
        $this->ok('POST', '/app/internal-transfers', $this->transfer('wallet_to_cash', 5000, '2026-11-02'));

        $this->delete("/app/internal-transfers/{$first}")->assertSessionHasErrors('amount');
        $this->assertSame(2, InternalTransfer::count());
    }

    public function test_an_employee_cannot_delete_a_transfer(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_cash', 100));
        $id = $this->lastId('internal_transfers');

        $this->actingAs(User::factory()->employee($this->company)->create());
        $this->delete("/app/internal-transfers/{$id}")->assertForbidden();
    }

    public function test_another_companys_transfer_cannot_be_reached(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_cash', 100));
        $id = $this->lastId('internal_transfers');

        $other = \App\Models\Company::factory()->create();
        $this->actingAs(User::factory()->companyAdmin($other)->create());

        $this->delete("/app/internal-transfers/{$id}")->assertNotFound();
    }

    public function test_the_page_shows_the_three_balances(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_wallet', 1234.5));

        $this->get('/app/internal-transfers')->assertInertia(fn ($page) => $page
            ->component('App/InternalTransfers/Index')
            ->where('balances.cash', 50000)
            ->where('balances.bank', 798765.5)
            ->where('balances.wallet', 1234.5));
    }

    public function test_a_wallet_payment_lands_in_the_wallet_account(): void
    {
        $this->ok('POST', '/app/internal-transfers', $this->transfer('bank_to_wallet', 100));
        $before = $this->gl('1020');

        $customer = $this->customer('Cairo Mart');
        $this->ok('POST', '/app/payments/receive', ['customer_id' => $customer->id, 'date' => '2026-11-11', 'amount' => 70, 'method' => 'wallet']);

        $this->assertMoney($before + 70, $this->gl('1020'));
        $this->assertLedgerBalanced();
    }
}
