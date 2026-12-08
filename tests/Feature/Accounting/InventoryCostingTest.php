<?php

namespace Tests\Feature\Accounting;

use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Moving-average costing for a trading company shaped like Nile Star.
 * The rule checked everywhere: Inventory (1200) in the ledger equals
 * the stock ledger's closing value, and each sale's posted cost of
 * goods sold equals the cost of its lines.
 */
class InventoryCostingTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);
    }

    private function assertBooksAgree(string $context = ''): void
    {
        $this->assertMoney($this->stockLedgerValue(), $this->gl('1200'), "Inventory 1200 vs stock ledger $context");

        $mismatch = [];
        foreach (Sale::where('company_id', $this->company->id)->where('is_opening_balance', false)->get() as $sale) {
            $lines = round((float) DB::table('sale_lines')->where('sale_id', $sale->id)->get()
                ->sum(fn ($l) => \App\Support\FinancialRules::money((float) $l->qty * (float) ($l->qty_per_uom ?: 1) * (float) $l->unit_cost)), 2);
            $posted = round((float) DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')->where('a.code', '5000')
                ->where('e.source_type', Sale::class)->where('e.source_id', $sale->id)
                ->sum(DB::raw('l.debit - l.credit')), 2);
            if (abs($lines - $posted) > 0.004) {
                $mismatch[] = "sale {$sale->id}: lines $lines posted $posted";
            }
        }
        $this->assertSame([], $mismatch, "Posted COGS vs line cost $context");
        $this->assertLedgerBalanced();
    }

    /** Positive control: two purchases at different prices, one sale. */
    public function test_average_cost_after_two_purchases(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $v   = $this->vendor();
        $this->buy($v, [['item_id' => $oil->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $this->buy($v, [['item_id' => $oil->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 56]], '2026-11-02', ['vat_rate' => 0]);
        $this->sell([['item_id' => $oil->id, 'qty' => 30, 'unit_price' => 70]], '2026-11-03');

        // Average (5,000 + 2,800) / 150 = 52.00; cost 30 x 52 = 1,560
        $this->assertMoney(1560.00, $this->gl('5000'));
        $this->assertMoney(6240.00, $this->gl('1200'));
        $this->assertBooksAgree();
    }

    /** S1b: the negative average cost found in Nile Star's data. Current code must not produce it. */
    public function test_average_cost_never_goes_negative(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $v   = $this->vendor();
        $this->buy($v, [['item_id' => $oil->id, 'qty' => 10, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $this->sell([['item_id' => $oil->id, 'qty' => 10, 'unit_price' => 70]], '2026-11-02');
        $this->buy($v, [['item_id' => $oil->id, 'qty' => 5, 'qty_per_uom' => 1, 'unit_price' => 3]], '2026-11-03', ['vat_rate' => 0]);
        $this->sell([['item_id' => $oil->id, 'qty' => 5, 'unit_price' => 70]], '2026-11-04');

        $this->assertSame(0, DB::table('inventory_stock_ledger')->where('company_id', $this->company->id)->where('average_cost', '<', 0)->count());
        $this->assertSame(0, DB::table('sale_lines')->where('unit_cost', '<', 0)->count());
        $this->assertBooksAgree();
    }

    /** S1: every screen path that could take stock below zero. */
    public function test_screens_refuse_to_take_stock_below_zero(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $v   = $this->vendor();
        $purchaseId = $this->buy($v, [['item_id' => $oil->id, 'qty' => 20, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-05', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $oil->id, 'qty' => 15, 'unit_price' => 70]], '2026-11-10');

        $attempts = [
            'sell more than in stock' => ['POST', '/app/sales', ['customer_id' => $this->customer()->id, 'date' => '2026-11-11', 'lines' => [['item_id' => $oil->id, 'qty' => 6, 'unit_price' => 70]], 'vat_rate' => 14, 'mode' => 'later']],
            'delete the purchase' => ['DELETE', "/app/inventory-purchases/$purchaseId", []],
            'move the purchase after the sale' => ['PUT', "/app/inventory-purchases/$purchaseId", ['vendor_id' => $v->id, 'date' => '2026-11-12', 'lines' => [['item_id' => $oil->id, 'qty' => 20, 'qty_per_uom' => 1, 'unit_price' => 50]], 'vat_rate' => 0]],
            'cut the purchase below what was sold' => ['PUT', "/app/inventory-purchases/$purchaseId", ['vendor_id' => $v->id, 'date' => '2026-11-05', 'lines' => [['item_id' => $oil->id, 'qty' => 10, 'qty_per_uom' => 1, 'unit_price' => 50]], 'vat_rate' => 0]],
            'move the sale before the purchase' => ['PUT', "/app/sales/{$sale->id}", ['customer_id' => $sale->customer_id, 'date' => '2026-11-01', 'lines' => [['item_id' => $oil->id, 'qty' => 15, 'unit_price' => 70]], 'vat_rate' => 14]],
            'sell on a date before the purchase' => ['POST', '/app/sales', ['customer_id' => $this->customer()->id, 'date' => '2026-11-04', 'lines' => [['item_id' => $oil->id, 'qty' => 2, 'unit_price' => 70]], 'vat_rate' => 14, 'mode' => 'later']],
        ];

        $accepted = [];
        foreach ($attempts as $label => [$method, $url, $data]) {
            if (! $this->wasRefused($method, $url, $data)) {
                $accepted[] = $label;
            }
        }

        $this->assertSame([], $accepted, 'accepted although stock would go negative');
        $this->assertSame(0, DB::table('inventory_stock_ledger')->where('company_id', $this->company->id)->where('ending_qty', '<', -0.0001)->count());
        $this->assertBooksAgree();
    }

    /** S2: a service company (Cairo Business Solutions) sells an item it never bought. */
    public function test_service_company_cannot_sell_an_item_it_does_not_have(): void
    {
        $this->company->forceFill(['business_types' => ['service']])->save();
        $license = $this->item('Accounting Software License');

        $this->assertTrue($this->wasRefused('POST', '/app/sales', [
            'customer_id' => $this->customer()->id, 'date' => '2026-11-10',
            'lines' => [['item_id' => $license->id, 'qty' => 3, 'unit_price' => 4500]], 'vat_rate' => 14, 'mode' => 'later',
        ]));
        $this->assertSame(0, DB::table('inventory_stock_ledger')->where('company_id', $this->company->id)->count());
    }

    /**
     * S9: a month of trading with Nile Star's real prices, then a purchase
     * entered late (back-dated). Every sale after it gets re-costed. The
     * books must still agree to the cent.
     */
    public function test_backdated_purchase_recosts_every_later_sale_to_the_cent(): void
    {
        $items = [
            $this->item('Sugar 1kg Bag'), $this->item('Rice 5kg Bag'), $this->item('Tea Box 100'),
        ];
        $prices = [[118.35, 165.75], [212.40, 279.90], [74.46, 98.15]];
        $v = $this->vendor();
        mt_srand(13);

        foreach ($items as $i => $item) {
            $this->buy($v, [['item_id' => $item->id, 'qty' => 400, 'qty_per_uom' => 1, 'unit_price' => $prices[$i][0]]], '2026-10-01', ['vat_rate' => 14]);
        }

        for ($day = 2; $day <= 28; $day++) {
            $i = $day % 3;
            $qty = mt_rand(103, 1897) / 100;   // 1.03 .. 18.97 like the real lines
            $this->sell([['item_id' => $items[$i]->id, 'qty' => $qty, 'unit_price' => $prices[$i][1]]], sprintf('2026-10-%02d', $day));
            if ($day % 5 === 0) {
                $this->buy($v, [['item_id' => $items[$i]->id, 'qty' => 37.5, 'qty_per_uom' => 1, 'unit_price' => round($prices[$i][0] * (1 + mt_rand(-40, 40) / 1000), 2)]], sprintf('2026-10-%02d', $day), ['vat_rate' => 14]);
            }
        }
        $this->assertBooksAgree('before the late purchase');

        // The late bill: received on 3 October, entered at the end of the month.
        foreach ($items as $i => $item) {
            $this->buy($v, [['item_id' => $item->id, 'qty' => 13.5, 'qty_per_uom' => 1, 'unit_price' => round($prices[$i][0] * 1.0317, 2)]], '2026-10-03', ['vat_rate' => 14]);
        }
        $this->assertBooksAgree('after the late purchase');
    }

    /** S9 (direct): a re-cost that changes a sale's cost by exactly one cent must be posted. */
    public function test_one_cent_cost_change_is_posted(): void
    {
        $tea = $this->item('Tea Box 100');
        $v   = $this->vendor();
        // 3 boxes for 3,732.51 -> average 1,244.17; sale of 1 box costs 1,244.17.
        $first = $this->buy($v, [['item_id' => $tea->id, 'qty' => 3, 'qty_per_uom' => 1, 'unit_price' => 1244.17]], '2026-11-01', ['vat_rate' => 0]);
        $this->sell([['item_id' => $tea->id, 'qty' => 1, 'unit_price' => 1500]], '2026-11-05');
        $this->assertMoney(1244.17, $this->gl('5000'));

        // Correct the bill to 1,244.18 a box: the sale now costs 1,244.18.
        $this->ok('PUT', "/app/inventory-purchases/$first", ['vendor_id' => $v->id, 'date' => '2026-11-01', 'lines' => [['item_id' => $tea->id, 'qty' => 3, 'qty_per_uom' => 1, 'unit_price' => 1244.18]], 'vat_rate' => 0]);

        $this->assertMoney(1244.18, $this->gl('5000'), 'cost of the sale after the bill was corrected by one cent');
        $this->assertBooksAgree();
    }

    /**
     * F15 with old data: a sale posted before the rounding fix carries
     * 2,993.44 for 18.06 x 165.75 = 2,993.445. The next recalculation of
     * the item must repost it at 2,993.45, or the ledger stays a cent
     * away from the stock ledger, which now uses the new rounding.
     */
    public function test_sale_posted_with_the_old_rounding_is_reposted_on_the_next_recalculation(): void
    {
        $sugar = $this->item('Sugar 1kg Bag');
        $v = $this->vendor();
        $bill = $this->buy($v, [['item_id' => $sugar->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 165.75]], '2026-11-01', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $sugar->id, 'qty' => 18.06, 'unit_price' => 200]], '2026-11-10', ['vat_rate' => 0]);
        $this->assertMoney(2993.45, $this->gl('5000'));

        // What the old code posted: one cent less on both sides.
        $entry = DB::table('journal_entries')->where('source_type', \App\Models\Sale::class)->where('source_id', $sale->id)
            ->whereExists(fn ($q) => $q->from('journal_lines')->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id')->where('accounts.code', '5000'))
            ->value('id');
        DB::table('journal_lines')->where('journal_entry_id', $entry)->where('debit', 2993.45)->update(['debit' => 2993.44]);
        DB::table('journal_lines')->where('journal_entry_id', $entry)->where('credit', 2993.45)->update(['credit' => 2993.44]);
        $this->assertMoney(2993.44, $this->gl('5000'));

        // Any change that recalculates sugar: the bill re-saved as it was.
        $this->ok('PUT', "/app/inventory-purchases/$bill", ['vendor_id' => $v->id, 'date' => '2026-11-01', 'lines' => [['item_id' => $sugar->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 165.75]], 'vat_rate' => 0]);

        $this->assertMoney(2993.45, $this->gl('5000'), 'cost of the sale after the recalculation');
        $this->assertBooksAgree();
        $this->assertLedgerBalanced();
    }

    /** Control for the one-cent test with amounts where float subtraction is exact enough. */
    public function test_one_cent_cost_change_control(): void
    {
        $tea = $this->item('Tea Box 100');
        $v   = $this->vendor();
        $first = $this->buy($v, [['item_id' => $tea->id, 'qty' => 3, 'qty_per_uom' => 1, 'unit_price' => 3721.16]], '2026-11-01', ['vat_rate' => 0]);
        $this->sell([['item_id' => $tea->id, 'qty' => 1, 'unit_price' => 4000]], '2026-11-05');
        $this->ok('PUT', "/app/inventory-purchases/$first", ['vendor_id' => $v->id, 'date' => '2026-11-01', 'lines' => [['item_id' => $tea->id, 'qty' => 3, 'qty_per_uom' => 1, 'unit_price' => 3721.17]], 'vat_rate' => 0]);

        $this->assertMoney(3721.17, $this->gl('5000'));
        $this->assertBooksAgree();
    }

    /** Buying by the carton and selling by the piece. */
    public function test_carton_purchase_and_piece_sale(): void
    {
        $juice = $this->item('Juice 250ml', 24, 'pc');
        $this->buy($this->vendor(), [['item_id' => $juice->id, 'qty' => 10, 'uom' => 'Carton', 'qty_per_uom' => 24, 'base_unit_name' => 'pc', 'unit_price' => 300]], '2026-11-01', ['vat_rate' => 0]);

        // 240 pieces at 12.50. Sell 30 pieces.
        $this->sell([['item_id' => $juice->id, 'qty' => 30, 'uom' => 'pc', 'qty_per_uom' => 1, 'unit_price' => 18]], '2026-11-02');

        $this->assertEqualsWithDelta(210, $this->stockQty($juice->id), 0.0001);
        $this->assertMoney(375.00, $this->gl('5000'));
        $this->assertBooksAgree();
    }

    /** S19: inventory statement "sold" vs costing when there are opening-balance sales. */
    public function test_inventory_statement_matches_ledger_value(): void
    {
        $oil = $this->item('Cooking Oil 1L');
        $this->buy($this->vendor(), [['item_id' => $oil->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $this->sell([['item_id' => $oil->id, 'qty' => 40, 'unit_price' => 70]], '2026-11-02');

        $report = $this->reports()->inventoryStatement();
        $row = collect($report['items'])->firstWhere('id', $oil->id);
        $this->assertMoney($this->gl('1200'), $report['total_stock_value']);
        $this->assertEqualsWithDelta(60, (float) ($row['qty_on_hand'] ?? $row['stock'] ?? $row['closing_qty'] ?? $this->stockQty($oil->id)), 0.0001);
    }
}
