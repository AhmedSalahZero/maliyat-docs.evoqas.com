<?php

namespace Tests\Feature\Accounting;

use App\Models\Installment;
use App\Models\Payment;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Sales cycle of a trading company shaped like Nile Star Trading Co.
 * (EGP, VAT 14%, real prices from its data).
 */
class SalesCycleTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
    }

    private function stock(\App\Models\Item $item, float $qty, float $price, string $date = '2026-11-01'): void
    {
        $this->buy($this->vendor(), [['item_id' => $item->id, 'qty' => $qty, 'qty_per_uom' => 1, 'unit_price' => $price]], $date, ['vat_rate' => 0]);
    }

    /** Positive control: a normal credit sale posts AR = revenue + VAT and COGS at average cost. */
    public function test_credit_sale_posts_receivable_revenue_vat_and_cost(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40);

        $this->sell([['item_id' => $item->id, 'qty' => 40, 'unit_price' => 68.50]], '2026-11-10');

        // 40 x 68.50 = 2,740.00; VAT 14% = 383.60; total 3,123.60. Cost 40 x 52.40 = 2,096.00.
        $this->assertMoney(3123.60, $this->gl('1100'));
        $this->assertMoney(-2740.00, $this->gl('4000'));
        $this->assertMoney(-383.60, $this->gl('2100'));
        $this->assertMoney(2096.00, $this->gl('5000'));
        $this->assertMoney(5240.00 - 2096.00, $this->gl('1200'));
        $this->assertMoney($this->stockLedgerValue(), $this->gl('1200'));
        $this->assertLedgerBalanced();
    }

    /**
     * Line total = qty x price rounded half-up to the cent.
     * 18.06 x 165.75 = 2,993.445 exactly -> 2,993.45 (the line in Nile Star sale 1600).
     */
    public function test_line_total_rounds_half_up_like_a_calculator(): void
    {
        $item = $this->item('Sugar 1kg Bag');
        $this->stock($item, 50, 120);

        $sale = $this->sell([['item_id' => $item->id, 'qty' => 18.06, 'unit_price' => 165.75]], '2026-11-10', ['vat_rate' => 0]);

        $line = DB::table('sale_lines')->where('sale_id', $sale->id)->first();
        $this->assertMoney(2993.45, (float) $line->line_total, 'line total');
        $this->assertMoney(2993.45, (float) $sale->subtotal, 'invoice subtotal');
        $this->assertMoney(-2993.45, $this->gl('4000'), 'revenue in the ledger');
    }

    /** Control for the rounding test: a product that is not on a half cent. */
    public function test_line_total_control_without_half_cent(): void
    {
        $item = $this->item('Sugar 1kg Bag');
        $this->stock($item, 50, 120);

        $sale = $this->sell([['item_id' => $item->id, 'qty' => 18.06, 'unit_price' => 165.70]], '2026-11-10', ['vat_rate' => 0]);

        // 18.06 x 165.70 = 2,992.542 -> 2,992.54
        $this->assertMoney(2992.54, (float) $sale->subtotal);
    }

    /**
     * S4: an invoice is edited down below what the customer already paid.
     * Paid 3,000 on an invoice of 3,420, then the invoice is corrected to 2,280.
     */
    public function test_editing_a_sale_below_what_was_paid(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40);
        $customer = $this->customer();

        $sale = $this->sell([['item_id' => $item->id, 'qty' => 50, 'unit_price' => 60]], '2026-11-10', [
            'customer_id' => $customer->id, 'mode' => 'partial', 'amount_now' => 3000, 'method' => 'cash',
        ]);
        $this->assertMoney(3420.00, (float) $sale->amount);

        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $customer->id,
            'date'        => '2026-11-10',
            'lines'       => [['item_id' => $item->id, 'qty' => 50, 'unit_price' => 40]],
            'vat_rate'    => 14,
        ]);

        // New total 2,280. The customer paid 3,000: 720 is money we owe back,
        // so it belongs in Customer Credits (2300), not as a negative receivable.
        $this->assertMoney(0.00, $this->gl('1100'), 'Accounts Receivable');
        $this->assertMoney(-720.00, $this->gl('2300'), 'Customer Credits');
        $this->assertMoney(0.00, Sale::find($sale->id)->balance(), 'invoice balance');
        $this->assertMoney(720.00, app(\App\Services\CustomerCreditService::class)->available($customer->id), 'credit the customer can use');
        $this->assertMoney(3000.00, $this->gl('1000'), 'cash received does not change');
        $this->assertLedgerBalanced();
    }

    /** F3: the surplus is bigger than the last receipt, and part of the invoice was paid from credit. */
    public function test_surplus_comes_back_from_credit_first_then_newest_receipts(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40);
        $customer = $this->customer();
        $credits = app(\App\Services\CustomerCreditService::class);

        // The customer has 500 on account from an earlier advance.
        $this->ok('POST', '/app/payments/receive', ['customer_id' => $customer->id, 'date' => '2026-11-01', 'amount' => 500, 'method' => 'cash']);

        // Invoice 3,420, paid 500 from credit, then 1,000 cash and 1,920 by bank.
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 50, 'unit_price' => 60]], '2026-11-10', ['customer_id' => $customer->id]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-10', 'amount' => 500, 'use_credit' => true]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-11', 'amount' => 1000, 'method' => 'cash']);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-12', 'amount' => 1920, 'method' => 'bank']);
        $this->assertMoney(0.00, $credits->available($customer->id));

        // Corrected to 10 x 60 + 14% = 684. Surplus 2,736: 500 from credit, then 1,920 bank, then 316 of the cash.
        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $customer->id, 'date' => '2026-11-10',
            'lines' => [['item_id' => $item->id, 'qty' => 10, 'unit_price' => 60]], 'vat_rate' => 14,
        ]);

        $this->assertMoney(0.00, Sale::find($sale->id)->balance());
        $this->assertMoney(684.00, (float) Sale::find($sale->id)->payments()->sum('amount'));
        $this->assertSame(0, Sale::find($sale->id)->payments()->where('method', 'credit')->count(), 'credit use taken back first');
        $this->assertMoney(500.00 + 2236.00, $credits->available($customer->id));
        $this->assertMoney(0.00, $this->gl('1100'));
        $this->assertMoney(-2736.00, $this->gl('2300'));
        $this->assertMoney(1500.00, $this->gl('1000'), 'cash: 500 advance + 1,000 receipt, unchanged');
        $this->assertMoney(1920.00, $this->gl('1010'), 'bank unchanged');
        $this->assertLedgerBalanced();
    }

    /** F3 control: an edit that leaves the invoice still owed, or paid exactly, moves nothing to credit. */
    public function test_edit_without_surplus_moves_nothing(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40);
        $customer = $this->customer();
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 100]], '2026-11-10', [
            'customer_id' => $customer->id, 'mode' => 'partial', 'amount_now' => 1140, 'method' => 'cash',
        ]);

        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $customer->id, 'date' => '2026-11-10',
            'lines' => [['item_id' => $item->id, 'qty' => 10, 'unit_price' => 100]], 'vat_rate' => 14,
        ]);

        $this->assertSame(0, \App\Models\Payment::where('is_customer_credit', true)->count());
        $this->assertMoney(0.00, $this->gl('2300'));
    }

    /** S4b: the installment plan after an edit still adds up to the invoice. */
    public function test_installments_follow_an_edited_invoice(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40);
        $customer = $this->customer();

        $sale = $this->sell([['item_id' => $item->id, 'qty' => 60, 'unit_price' => 100]], '2026-11-10', [
            'customer_id' => $customer->id, 'mode' => 'installment', 'installment_count' => 3, 'installment_interval_days' => 30,
        ]);
        $this->assertMoney(6840.00, (float) Installment::where('payable_id', $sale->id)->sum('amount'));

        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $customer->id,
            'date'        => '2026-11-10',
            'lines'       => [['item_id' => $item->id, 'qty' => 30, 'unit_price' => 100]],
            'vat_rate'    => 14,
        ]);

        // Invoice is now 3,420. The schedule the customer is chased on should say the same.
        $this->assertMoney(3420.00, (float) Installment::where('payable_type', Sale::class)->where('payable_id', $sale->id)->sum('amount'));
    }

    /**
     * S17: a receipt dated before its invoice.
     * Invoice dated 2026-11-20, receipt dated 2026-11-05: on 2026-11-10 the
     * balance sheet would show a negative receivable.
     */
    public function test_receipt_cannot_be_dated_before_its_invoice(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40, '2026-11-01');
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 100]], '2026-11-20');

        $refused = $this->wasRefused('POST', '/app/payments/receive', [
            'sale_id' => $sale->id, 'date' => '2026-11-05', 'amount' => 1140, 'method' => 'cash',
        ]);

        $this->assertTrue($refused || $this->gl('1100', '2026-11-10') >= -0.004,
            'AR on 2026-11-10 = '.$this->gl('1100', '2026-11-10').' (receipt accepted before the invoice date)');
    }

    /** S17b: moving an invoice date after its receipts. */
    public function test_invoice_date_cannot_move_after_its_receipts(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40, '2026-11-01');
        $customer = $this->customer();
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 100]], '2026-11-05', [
            'customer_id' => $customer->id, 'mode' => 'now', 'method' => 'cash',
        ]);

        $refused = $this->wasRefused('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $customer->id,
            'date'        => '2026-11-25',
            'lines'       => [['item_id' => $item->id, 'qty' => 10, 'unit_price' => 100]],
            'vat_rate'    => 14,
        ]);

        $this->assertTrue($refused || $this->gl('1100', '2026-11-10') >= -0.004,
            'AR on 2026-11-10 = '.$this->gl('1100', '2026-11-10').' (invoice moved after the cash it received)');
    }

    /** F5 boundary: a receipt on the invoice date itself, and an edit that keeps the invoice on its payment date, are fine. */
    public function test_payment_on_the_invoice_date_is_allowed(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40, '2026-11-01');
        $customer = $this->customer();
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 100]], '2026-11-20', ['customer_id' => $customer->id]);

        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-20', 'amount' => 500, 'method' => 'cash']);
        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $customer->id, 'date' => '2026-11-20',
            'lines' => [['item_id' => $item->id, 'qty' => 10, 'unit_price' => 110]], 'vat_rate' => 14,
        ]);

        // Moving it one day later than its payment is refused.
        $this->assertTrue($this->wasRefused('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $customer->id, 'date' => '2026-11-21',
            'lines' => [['item_id' => $item->id, 'qty' => 10, 'unit_price' => 110]], 'vat_rate' => 14,
        ]));
        $this->assertMoney(1254.00 - 500.00, $this->gl('1100'));
    }

    /** F5 on the supplier side: a bill payment cannot come before the bill either. */
    public function test_bill_payment_cannot_be_dated_before_its_bill(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $purchase = $this->buy($this->vendor(), [['item_id' => $item->id, 'qty' => 10, 'qty_per_uom' => 1, 'unit_price' => 52.40]], '2026-11-10', ['vat_rate' => 0]);
        $this->fundBank(100, '2026-11-01');

        $this->assertTrue($this->wasRefused('POST', '/app/payments/pay', [
            'payable_type' => 'inventory_purchase', 'payable_id' => $purchase, 'date' => '2026-11-09', 'amount' => 100, 'method' => 'bank',
        ]));
        $this->ok('POST', '/app/payments/pay', [
            'payable_type' => 'inventory_purchase', 'payable_id' => $purchase, 'date' => '2026-11-10', 'amount' => 100, 'method' => 'bank',
        ]);
    }

    /** S30: a draft turned into an invoice posts exactly like a normal invoice. */
    public function test_draft_becomes_a_normal_invoice(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40);
        $customer = $this->customer();

        $this->ok('POST', '/app/sale-drafts', ['data' => ['customer_id' => $customer->id, 'lines' => [['item_id' => $item->id, 'qty' => 10, 'unit_price' => 70]]]]);
        $draftId = (int) DB::table('sale_drafts')->max('id');
        $this->assertSame(0, DB::table('journal_entries')->where('company_id', $this->company->id)->where('source_type', Sale::class)->count());

        $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 70]], '2026-11-10', ['customer_id' => $customer->id, 'draft_id' => $draftId]);

        $this->assertMoney(798.00, $this->gl('1100'));
        $this->assertMoney(524.00, $this->gl('5000'));
        $this->assertSame(0, DB::table('sale_drafts')->where('id', $draftId)->count());
        $this->assertLedgerBalanced();
    }

    /** S28: changing a receipt from cash to bank moves it between the two accounts. */
    public function test_changing_payment_method_moves_money_between_cash_and_bank(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->stock($item, 100, 52.40);
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 100]], '2026-11-10', ['mode' => 'now', 'method' => 'cash']);
        $payment = Payment::where('payable_id', $sale->id)->where('payable_type', Sale::class)->firstOrFail();

        $this->assertMoney(1140.00, $this->gl('1000'));

        $this->ok('PATCH', "/app/payments/{$payment->id}", ['date' => '2026-11-10', 'amount' => 1140, 'method' => 'instapay']);

        $this->assertMoney(0.00, $this->gl('1000'));
        $this->assertMoney(1140.00, $this->gl('1010'));
        $cf = $this->reports()->cashFlow('2026-11-01', '2026-11-30');
        $this->assertMoney($this->gl('1000') + $this->gl('1010'), $cf['current_cash']);
    }
}
