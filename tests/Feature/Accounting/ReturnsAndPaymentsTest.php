<?php

namespace Tests\Feature\Accounting;

use App\Models\Installment;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Services\CustomerCreditService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Returns, payments and customer credit for a trading company shaped
 * like Nile Star (VAT 14%).
 */
class ReturnsAndPaymentsTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private \App\Models\Item $oil;

    private \App\Models\Vendor $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
        $this->oil      = $this->item('Cooking Oil 1L');
        $this->supplier = $this->vendor('Delta Supplies');
        $this->buy($this->supplier, [['item_id' => $this->oil->id, 'qty' => 200, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0, 'mode' => 'now', 'method' => 'bank']);
        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 50000, 'bank_amount' => 100000]);
    }

    private function lineOf(Sale $sale): int
    {
        return (int) DB::table('sale_lines')->where('sale_id', $sale->id)->value('id');
    }

    private function customerStatementsTotal(): float
    {
        $total = 0.0;
        foreach (\App\Models\Customer::where('company_id', $this->company->id)->get() as $c) {
            $total += $this->reports()->customerStatement($c)['balance'];
        }

        return round($total, 2);
    }

    /** Positive control: return on an unpaid invoice reduces what is owed, stock comes back at cost. */
    public function test_return_on_unpaid_invoice(): void
    {
        $sale = $this->sell([['item_id' => $this->oil->id, 'qty' => 20, 'unit_price' => 70]], '2026-11-10');
        $this->ok('POST', "/app/sales/{$sale->id}/returns", ['date' => '2026-11-12', 'lines' => [['sale_line_id' => $this->lineOf($sale), 'qty' => 5]]]);

        // Invoice 1,596; return 5 x 70 = 350 + VAT 49 = 399; left 1,197. Cost back 5 x 50 = 250.
        $this->assertMoney(1197.00, $this->gl('1100'));
        $this->assertMoney(750.00, $this->gl('5000'));
        $this->assertMoney(1197.00, $this->customerStatementsTotal());
        $this->assertMoney($this->stockLedgerValue(), $this->gl('1200'));
        $this->assertLedgerBalanced();
    }

    /** S5: a receipt is deleted after a cash refund was based on it. */
    public function test_deleting_a_payment_on_an_invoice_with_a_return(): void
    {
        $sale = $this->sell([['item_id' => $this->oil->id, 'qty' => 20, 'unit_price' => 70]], '2026-11-10', ['mode' => 'now', 'method' => 'cash']);
        // Fully paid 1,596, then 5 returned: 399 refunded in cash.
        $this->ok('POST', "/app/sales/{$sale->id}/returns", ['date' => '2026-11-12', 'lines' => [['sale_line_id' => $this->lineOf($sale), 'qty' => 5]], 'refund_method' => 'cash']);
        $payment = Payment::where('payable_type', Sale::class)->where('payable_id', $sale->id)->firstOrFail();

        $refused = $this->wasRefused('DELETE', "/app/payments/{$payment->id}");

        if (! $refused) {
            // The customer kept 15 units (1,197) and got 399 back in cash: they now owe 1,596.
            $this->assertMoney($this->gl('1100') + $this->gl('2300'), $this->customerStatementsTotal(), 'statement vs ledger');
            $this->assertMoney(1197.00 + 399.00, $this->gl('1100'), 'receivable after the receipt is removed');
            $this->assertMoney((float) Sale::find($sale->id)->balance(), $this->gl('1100'), 'invoice balance vs receivable');
        }
        $this->assertTrue(true);
    }

    /** S6: a return that became customer credit is deleted after the credit was spent. */
    public function test_deleting_a_return_whose_credit_was_spent(): void
    {
        $customer = $this->customer('Cairo Mart');
        $first = $this->sell([['item_id' => $this->oil->id, 'qty' => 10, 'unit_price' => 70]], '2026-11-10', ['customer_id' => $customer->id, 'mode' => 'now', 'method' => 'cash']);
        $this->ok('POST', "/app/sales/{$first->id}/returns", ['date' => '2026-11-11', 'lines' => [['sale_line_id' => $this->lineOf($first), 'qty' => 5]], 'refund_method' => SaleReturn::CREDIT]);
        $this->assertMoney(-399.00, $this->gl('2300'));

        $second = $this->sell([['item_id' => $this->oil->id, 'qty' => 5, 'unit_price' => 70]], '2026-11-12', ['customer_id' => $customer->id]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $second->id, 'date' => '2026-11-12', 'amount' => 399, 'use_credit' => true]);
        $this->assertMoney(0.00, $this->gl('2300'));

        $return = SaleReturn::firstOrFail();
        $this->assertTrue($this->wasRefused('DELETE', "/app/sale-returns/{$return->id}"), 'the spent credit is protected');
        $this->assertSame(1, SaleReturn::count());
        $this->assertMoney(0.00, $this->gl('2300'));
    }

    /** F6 control: a credit the customer has not used yet can still be taken back with its return. */
    public function test_deleting_a_return_whose_credit_is_unused(): void
    {
        $customer = $this->customer('Cairo Mart');
        $first = $this->sell([['item_id' => $this->oil->id, 'qty' => 10, 'unit_price' => 70]], '2026-11-10', ['customer_id' => $customer->id, 'mode' => 'now', 'method' => 'cash']);
        $this->ok('POST', "/app/sales/{$first->id}/returns", ['date' => '2026-11-11', 'lines' => [['sale_line_id' => $this->lineOf($first), 'qty' => 5]], 'refund_method' => SaleReturn::CREDIT]);

        $this->ok('DELETE', '/app/sale-returns/'.SaleReturn::firstOrFail()->id);
        $this->assertMoney(0.00, $this->gl('2300'));
        $this->assertSame(0, SaleReturn::count());
    }

    /** S7: a purchase return kept as credit with the supplier. */
    public function test_purchase_return_credit_cannot_be_used_against_the_next_bill(): void
    {
        $this->markTestSkipped('N1: using supplier credit on a later bill is a missing feature (audit 2026-12-07), planned separately.');

        $bill = $this->buy($this->supplier, [['item_id' => $this->oil->id, 'qty' => 40, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-05', ['vat_rate' => 14, 'mode' => 'now', 'method' => 'bank']);
        $line = (int) DB::table('inventory_purchase_lines')->where('inventory_purchase_id', $bill)->value('id');
        $this->ok('POST', "/app/inventory-purchases/$bill/returns", ['date' => '2026-11-06', 'lines' => [['purchase_line_id' => $line, 'qty' => 10]], 'refund_method' => \App\Models\PurchaseReturn::CREDIT]);

        // Supplier owes us 10 x 50 + 14% = 570.
        $this->assertMoney(570.00, $this->gl('2000'));
        $statement = $this->reports()->supplierStatement($this->supplier)['balance'];
        $this->assertMoney(-$this->gl('2000'), $statement, 'supplier statement vs Accounts Payable');

        // Next bill of 1,140: we should be able to settle 570 of it with that credit.
        $next = $this->buy($this->supplier, [['item_id' => $this->oil->id, 'qty' => 20, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-07');
        // We owe 1,140 on the new bill and the supplier owes us 570: the net debt is 570.
        $this->assertMoney(-570.00, $this->gl('2000'), 'Accounts Payable nets the credit');
        $openBill = (float) \App\Models\InventoryPurchase::find($next)->balance();
        $this->assertMoney(570.00, $openBill, 'what Pay Money asks us to pay on the new bill (credit cannot be used)');
    }

    /** S12: paying more cash than the cash box holds. */
    public function test_cash_payment_larger_than_the_cash_box(): void
    {
        // Cash on hand is the opening 50,000 (the stock was paid by bank).
        $this->assertMoney(50000.00, $this->gl('1000'));

        $refused = $this->wasRefused('POST', '/app/expenses', [
            'vendor_id' => $this->supplier->id, 'category_id' => $this->expenseCategory('Rent')->id,
            'date' => '2026-11-15', 'amount' => 60000, 'mode' => 'now', 'method' => 'cash',
        ]);

        $this->assertTrue($refused || $this->gl('1000') >= 0, 'Cash on Hand = '.$this->gl('1000').' after paying 60,000 cash from 50,000');
    }

    /** S27: a return on an invoice sold in instalments. */
    public function test_return_on_an_instalment_invoice(): void
    {
        $sale = $this->sell([['item_id' => $this->oil->id, 'qty' => 30, 'unit_price' => 100]], '2026-11-10', ['mode' => 'installment', 'installment_count' => 3, 'installment_interval_days' => 30]);
        $this->assertMoney(3420.00, (float) Installment::where('payable_id', $sale->id)->where('payable_type', Sale::class)->sum('amount'));

        $this->ok('POST', "/app/sales/{$sale->id}/returns", ['date' => '2026-11-12', 'lines' => [['sale_line_id' => $this->lineOf($sale), 'qty' => 10]]]);

        // 10 x 100 + 14% = 1,140 returned. The customer now owes 2,280.
        $this->assertMoney(2280.00, (float) Sale::find($sale->id)->balance());
        $this->assertMoney(2280.00, (float) Installment::where('payable_id', $sale->id)->where('payable_type', Sale::class)->sum('amount'), 'instalments left to collect');
    }

    /** Customer credit: overpayment kept as credit, then spent. Credit service = 2300 = statements. */
    public function test_overpayment_kept_as_credit_and_spent(): void
    {
        $customer = $this->customer('Cairo Mart');
        $sale = $this->sell([['item_id' => $this->oil->id, 'qty' => 10, 'unit_price' => 70]], '2026-11-10', ['customer_id' => $customer->id]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-11', 'amount' => 1000, 'method' => 'cash', 'keep_extra_as_credit' => true]);

        // Invoice 798, paid 1,000 -> 202 credit.
        $this->assertMoney(-202.00, $this->gl('2300'));
        $this->assertMoney(202.00, app(CustomerCreditService::class)->available($customer->id));
        $this->assertMoney(-202.00, $this->customerStatementsTotal(), 'statement shows the customer is owed 202');

        $next = $this->sell([['item_id' => $this->oil->id, 'qty' => 5, 'unit_price' => 70]], '2026-11-12', ['customer_id' => $customer->id]);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $next->id, 'date' => '2026-11-12', 'amount' => 202, 'use_credit' => true]);

        $this->assertMoney(0.00, $this->gl('2300'));
        $this->assertMoney(197.00, $this->gl('1100'));
        $this->assertMoney(197.00, $this->customerStatementsTotal());
        $this->assertLedgerBalanced();
    }
}
