<?php

namespace Tests\Feature\Accounting;

use App\Http\Requests\App\StoreReceiptRequest;
use App\Http\Requests\App\StoreSaleRequest;
use App\Models\Payment;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * S20: two people press Save at the same moment.
 *
 * The stock and "paid <= owed" checks run in the form request, before
 * the controller's transaction, and no row is locked. To reproduce the
 * overlap deterministically, the second request is run in full right
 * after the first one has passed validation and before it writes.
 * That is exactly the order two real requests can take, since nothing
 * makes the second one wait.
 */
class ConcurrencyTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private bool $secondSent = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
    }

    /** Run $second once, right after a request of class $requestClass has been validated. */
    private function overlapAfterValidation(string $requestClass, callable $second): void
    {
        $this->app->afterResolving($requestClass, function () use ($second) {
            if ($this->secondSent) {
                return;
            }
            $this->secondSent = true;
            $second();
        });
    }

    public function test_two_cashiers_sell_the_last_five_bottles(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $this->buy($this->vendor(), [['item_id' => $oil->id, 'qty' => 5, 'qty_per_uom' => 1, 'unit_price' => 52.40]], '2026-11-01', ['vat_rate' => 0]);
        $a = $this->customer('Cairo Mart');
        $b = $this->customer('El Nour Stores');

        $this->overlapAfterValidation(StoreSaleRequest::class, function () use ($oil, $b) {
            Cache::flush();
            $this->post('/app/sales', ['customer_id' => $b->id, 'date' => '2026-11-10', 'lines' => [['item_id' => $oil->id, 'qty' => 5, 'unit_price' => 68.50]], 'vat_rate' => 0, 'mode' => 'later']);
        });

        Cache::flush();
        $this->post('/app/sales', ['customer_id' => $a->id, 'date' => '2026-11-10', 'lines' => [['item_id' => $oil->id, 'qty' => 5, 'unit_price' => 68.50]], 'vat_rate' => 0, 'mode' => 'later']);

        $this->assertTrue($this->secondSent);
        $sold = (float) DB::table('sale_lines')->where('item_id', $oil->id)->sum('qty');
        $this->assertLessThanOrEqual(5, $sold, "sold $sold bottles out of 5 in stock");
        $this->assertGreaterThanOrEqual(-0.0001, $this->stockQty($oil->id), 'stock on hand');
    }

    public function test_two_people_record_the_same_receipt(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $this->buy($this->vendor(), [['item_id' => $oil->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 52.40]], '2026-11-01', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $oil->id, 'qty' => 20, 'unit_price' => 68.50]], '2026-11-10', ['vat_rate' => 0]);

        // The invoice is 1,370. Two people record the customer's 1,370 transfer (one by bank, one by Instapay, so the duplicate guard does not see the same body).
        $this->overlapAfterValidation(StoreReceiptRequest::class, function () use ($sale) {
            Cache::flush();
            $this->post('/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-11', 'amount' => 1370, 'method' => 'instapay']);
        });

        Cache::flush();
        $this->post('/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-11', 'amount' => 1370, 'method' => 'bank']);

        $this->assertTrue($this->secondSent);
        $paid = (float) Payment::where('payable_type', Sale::class)->where('payable_id', $sale->id)->sum('amount');
        $this->assertLessThanOrEqual(1370.004, $paid, "paid $paid on an invoice of 1,370");
        $this->assertGreaterThanOrEqual(-0.004, $this->gl('1100'), 'Accounts Receivable');
    }

    /** Control: the same two sales one after the other: the second is refused. */
    public function test_control_second_sale_after_the_first_is_refused(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $this->buy($this->vendor(), [['item_id' => $oil->id, 'qty' => 5, 'qty_per_uom' => 1, 'unit_price' => 52.40]], '2026-11-01', ['vat_rate' => 0]);

        $this->sell([['item_id' => $oil->id, 'qty' => 5, 'unit_price' => 68.50]], '2026-11-10', ['vat_rate' => 0]);
        $this->assertTrue($this->wasRefused('POST', '/app/sales', ['customer_id' => $this->customer('El Nour Stores')->id, 'date' => '2026-11-10', 'lines' => [['item_id' => $oil->id, 'qty' => 5, 'unit_price' => 68.50]], 'vat_rate' => 0, 'mode' => 'later']));
    }

    /** Control: the same two receipts one after the other: the second is refused. */
    public function test_control_second_receipt_after_the_first_is_refused(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $this->buy($this->vendor(), [['item_id' => $oil->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 52.40]], '2026-11-01', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $oil->id, 'qty' => 20, 'unit_price' => 68.50]], '2026-11-10', ['vat_rate' => 0]);

        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-11', 'amount' => 1370, 'method' => 'bank']);
        $this->assertTrue($this->wasRefused('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-11-11', 'amount' => 1370, 'method' => 'instapay']));
    }
}
