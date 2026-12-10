<?php

namespace Tests\Feature\Accounting;

use App\Models\ProductionOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * Production cycle of a furniture workshop shaped like Al-Ahram
 * Furniture Manufacturing: buy wood and fabric, make chairs, pay the
 * workers, sell the chairs.
 */
class ProductionCycleTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private \App\Models\Item $wood;

    private \App\Models\Item $fabric;

    private \App\Models\Item $chair;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['production']);

        $this->wood   = $this->item('Beech Wood Sheet', 1, 'Sheet', 'raw_material');
        $this->fabric = $this->item('Upholstery Fabric', 1, 'Sqm', 'raw_material');
        $this->chair  = $this->item('Dining Chair', 1, 'pc', 'product');
    }

    private function produce(float $qty, array $materials, float $labor, string $date): ProductionOrder
    {
        $this->ok('POST', '/app/production-orders', [
            'item_id'      => $this->chair->id,
            'date'         => $date,
            'qty_produced' => $qty,
            'materials'    => $materials,
            'labor_cost'   => $labor,
        ]);

        return ProductionOrder::query()->findOrFail($this->lastId('production_orders'));
    }

    private function assertBooksAgree(): void
    {
        $this->assertMoney($this->stockLedgerValue(), $this->gl('1200'), 'Inventory 1200 vs stock ledger');
        $this->assertLedgerBalanced();
    }

    /** Positive control: one run, labour accrued then paid exactly. */
    public function test_run_with_materials_and_labour(): void
    {
        $v = $this->vendor('El Sallab Timber');
        $this->buy($v, [['item_id' => $this->wood->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 85]], '2026-11-01', ['vat_rate' => 0]);
        $this->buy($v, [['item_id' => $this->fabric->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 120]], '2026-11-01', ['vat_rate' => 0]);

        $order = $this->produce(20, [['item_id' => $this->wood->id, 'qty' => 40], ['item_id' => $this->fabric->id, 'qty' => 10]], 2000, '2026-11-03');

        // 40 x 85 + 10 x 120 = 4,600 materials + 2,000 labour = 6,600 -> 330 a chair
        $this->assertMoney(6600.00, (float) $order->fresh()->total_cost);
        $this->assertEqualsWithDelta(330, (float) $order->fresh()->unit_cost, 0.0001);
        $this->assertMoney(-2000.00, $this->gl('2200'));

        $this->fundBank(2000, '2026-11-30');
        $this->ok('POST', '/app/expenses', [
            'vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id,
            'date' => '2026-11-30', 'amount' => 2000, 'is_production_labor' => true, 'mode' => 'now', 'method' => 'bank',
        ]);
        $this->assertMoney(0.00, $this->gl('2200'), 'S16: labour accrued is cleared by the payroll');
        $this->assertBooksAgree();
    }

    /** S16 variant: payroll higher than the estimate -> the difference goes to cost of goods sold. */
    public function test_payroll_above_the_estimate(): void
    {
        $v = $this->vendor('El Sallab Timber');
        $this->buy($v, [['item_id' => $this->wood->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 85]], '2026-11-01', ['vat_rate' => 0]);
        $this->produce(10, [['item_id' => $this->wood->id, 'qty' => 20]], 1500, '2026-11-03');

        $this->ok('POST', '/app/expenses', [
            'vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id,
            'date' => '2026-11-30', 'amount' => 1800, 'is_production_labor' => true, 'mode' => 'later',
        ]);

        $this->assertMoney(0.00, $this->gl('2200'));
        $this->assertMoney(300.00, $this->gl('5000'), 'labour variance in COGS');
        // 8,500 for the wood (bought on credit) + 1,800 payroll
        $this->assertMoney(-10300.00, $this->gl('2000'));
        $this->assertBooksAgree();
    }

    /**
     * S9b: material quantities with real decimals from Al-Ahram's data.
     * The run's material cost is rounded once over all lines, the stock
     * ledger rounds each line.
     */
    public function test_material_cost_rounding_keeps_inventory_in_step(): void
    {
        $v = $this->vendor('El Sallab Timber');
        // Averages with 4 decimals: 3 purchases at different prices.
        $this->buy($v, [['item_id' => $this->wood->id, 'qty' => 22.5, 'qty_per_uom' => 1, 'unit_price' => 8.95]], '2026-11-01', ['vat_rate' => 0]);
        $this->buy($v, [['item_id' => $this->wood->id, 'qty' => 13.5, 'qty_per_uom' => 1, 'unit_price' => 9.17]], '2026-11-01', ['vat_rate' => 0]);
        $this->buy($v, [['item_id' => $this->fabric->id, 'qty' => 13.5, 'qty_per_uom' => 1, 'unit_price' => 74.46]], '2026-11-01', ['vat_rate' => 0]);
        $this->buy($v, [['item_id' => $this->fabric->id, 'qty' => 7, 'qty_per_uom' => 1, 'unit_price' => 71.13]], '2026-11-01', ['vat_rate' => 0]);

        // Fixed run sizes with the kind of decimals found in Al-Ahram's runs.
        $runs = [
            [2, 1.37, 0.89, 215.40], [1, 0.73, 1.21, 132.75], [3, 2.11, 0.47, 388.10], [2, 1.94, 1.03, 260.00],
            [1, 0.41, 0.23, 104.55], [3, 1.59, 1.47, 317.80], [2, 0.97, 0.66, 199.95], [1, 1.13, 0.31, 150.25],
            [2, 2.03, 1.19, 276.40], [3, 0.58, 0.94, 345.00], [1, 1.77, 0.52, 121.35],
        ];
        foreach ($runs as $d => [$qty, $woodQty, $fabricQty, $labor]) {
            $this->produce($qty, [
                ['item_id' => $this->wood->id, 'qty' => $woodQty],
                ['item_id' => $this->fabric->id, 'qty' => $fabricQty],
            ], $labor, sprintf('2026-11-%02d', $d + 2));
        }

        $mismatch = DB::table('production_orders as p')->where('p.company_id', $this->company->id)
            ->whereRaw('ABS(p.material_cost - (SELECT COALESCE(SUM(line_total),0) FROM production_order_material_lines WHERE production_order_id = p.id)) > 0.004')
            ->count();

        $ledgerVsStock = round($this->gl('1200') - $this->stockLedgerValue(), 2);
        $this->assertSame([0, 0.0], [$mismatch, $ledgerVsStock], 'runs whose material cost differs from their lines, and 1200 minus stock ledger');
        $this->assertLedgerBalanced();
    }

    /** S10: P&L cost of goods sold by item adds up to the headline when there is a labour variance. */
    public function test_cogs_by_item_adds_up_with_a_labour_variance(): void
    {
        $v = $this->vendor('El Sallab Timber');
        $this->buy($v, [['item_id' => $this->wood->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 85]], '2026-11-01', ['vat_rate' => 0]);
        $this->produce(10, [['item_id' => $this->wood->id, 'qty' => 20]], 1500, '2026-11-03');
        $this->sell([['item_id' => $this->chair->id, 'qty' => 4, 'unit_price' => 750]], '2026-11-10');
        $this->ok('POST', '/app/expenses', [
            'vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id,
            'date' => '2026-11-30', 'amount' => 1200, 'is_production_labor' => true, 'mode' => 'later',
        ]);

        $pl = $this->reports()->profitAndLoss('2026-11-01', '2026-11-30');
        // Chairs cost (1,700 + 1,500) / 10 = 320; 4 sold = 1,280. Labour paid 300 less than
        // estimated: a payroll never credits COGS, so the 300 simply keeps waiting.
        $this->assertMoney(1280.00, $pl['cost_of_goods_sold'], 'COGS headline');
        $this->assertMoney(-300.00, $this->gl('2200'), 'the unpaid 300 of estimate is still owed');
        $byItem = round(collect($pl['cost_of_goods_sold_by_item'])->sum(fn ($r) => (float) ((array) $r)['total']), 2);
        $this->assertMoney($pl['cost_of_goods_sold'], $byItem, 'COGS by item must add up to the headline');
    }

    /** S26: wood bought by the bundle (10 sheets), used by the sheet in production. */
    public function test_raw_material_bought_by_bundle_used_by_sheet(): void
    {
        $board = $this->item('MDF Board', 10, 'Sheet', 'raw_material');
        $this->buy($this->vendor(), [['item_id' => $board->id, 'qty' => 5, 'uom' => 'Bundle', 'qty_per_uom' => 10, 'base_unit_name' => 'Sheet', 'unit_price' => 1500]], '2026-11-01', ['vat_rate' => 0]);

        // 50 sheets at 150. Use 12 sheets.
        $order = $this->produce(4, [['item_id' => $board->id, 'qty' => 12]], 0, '2026-11-02');

        $this->assertMoney(1800.00, (float) $order->fresh()->material_cost);
        $this->assertEqualsWithDelta(38, $this->stockQty($board->id), 0.0001);
        $this->assertBooksAgree();
    }

    /** S1 for production: a run cannot use wood that is not in stock, and its purchase cannot be deleted after. */
    public function test_production_respects_material_stock(): void
    {
        $v = $this->vendor('El Sallab Timber');
        $purchase = $this->buy($v, [['item_id' => $this->wood->id, 'qty' => 10, 'qty_per_uom' => 1, 'unit_price' => 85]], '2026-11-01', ['vat_rate' => 0]);

        $this->assertTrue($this->wasRefused('POST', '/app/production-orders', [
            'item_id' => $this->chair->id, 'date' => '2026-11-02', 'qty_produced' => 5,
            'materials' => [['item_id' => $this->wood->id, 'qty' => 11]], 'labor_cost' => 0,
        ]), 'run using more wood than in stock');

        $this->produce(4, [['item_id' => $this->wood->id, 'qty' => 8]], 0, '2026-11-02');
        $this->assertTrue($this->wasRefused('DELETE', "/app/inventory-purchases/$purchase"), 'delete the wood the run used');
        $this->assertBooksAgree();
    }

    /** F16: the Excel export shows the labour difference as its own cost-of-sales line. */
    public function test_profit_and_loss_export_shows_the_labour_difference(): void
    {
        $v = $this->vendor('El Sallab Timber');
        $this->buy($v, [['item_id' => $this->wood->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 85]], '2026-11-01', ['vat_rate' => 0]);
        $this->produce(10, [['item_id' => $this->wood->id, 'qty' => 20]], 1500, '2026-11-03');
        $this->ok('POST', '/app/expenses', [
            'vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id,
            'date' => '2026-11-30', 'amount' => 1800, 'is_production_labor' => true, 'mode' => 'later',
        ]);

        $response = $this->get('/app/reports/profit-loss/export/excel?from=2026-11-01&to=2026-11-30');
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $response->streamedContent());
        $rows = \PhpOffice\PhpSpreadsheet\IOFactory::load($path)->getActiveSheet()->toArray();
        unlink($path);

        $row = collect($rows)->first(fn ($r) => in_array('Production labor: paid vs estimated', $r, true));
        $this->assertNotNull($row, 'the labour difference has its own labelled line');
        $this->assertSame('EGP 300.00', $row[1]);
    }

    // ══ Labour estimate and payroll: a payroll settles at most its own amount ══

    private function payroll(float $amount, string $date, string $mode = 'later'): void
    {
        $this->ok('POST', '/app/expenses', [
            'vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id,
            'date' => $date, 'amount' => $amount, 'is_production_labor' => true, 'mode' => $mode,
        ]);
    }

    private function estimate(float $labor): void
    {
        $this->buy($this->vendor('El Sallab Timber'), [['item_id' => $this->wood->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 85]], '2026-11-01', ['vat_rate' => 0]);
        $this->produce(10, [['item_id' => $this->wood->id, 'qty' => 20]], $labor, '2026-11-03');
    }

    /** Weekly payrolls add up to the estimate: each clears its own share, COGS never moves. */
    public function test_weekly_payrolls_settle_the_estimate_one_share_at_a_time(): void
    {
        $this->estimate(2800);

        foreach ([1 => '2026-11-08', 2 => '2026-11-15', 3 => '2026-11-22', 4 => '2026-11-29'] as $week => $date) {
            $this->payroll(700, $date);
            $this->assertMoney(-(2800 - 700 * $week), $this->gl('2200'), "week $week: what is still owed");
            $this->assertMoney(0.00, $this->gl('5000'), "week $week: COGS is untouched");
        }
        $this->assertBooksAgree();
    }

    /** The case that used to break COGS: one small ticked payroll against a big estimate. */
    public function test_a_small_payroll_never_wipes_the_estimate_or_pushes_cogs_below_zero(): void
    {
        $this->estimate(2000);

        $this->payroll(300, '2026-11-10');

        $this->assertMoney(-1700.00, $this->gl('2200'), 'the other 1,700 is still owed');
        $this->assertGreaterThanOrEqual(0.0, $this->gl('5000'), 'COGS can not go below zero because of a payroll');
        $this->assertMoney(0.00, $this->gl('5000'));
        $this->assertBooksAgree();
    }

    /** Payrolls above the estimate: the extra is real added cost, once. */
    public function test_payrolls_above_the_estimate_add_only_the_extra_to_cogs(): void
    {
        $this->estimate(1500);

        $this->payroll(1000, '2026-11-10');
        $this->assertMoney(-500.00, $this->gl('2200'));
        $this->assertMoney(0.00, $this->gl('5000'));

        $this->payroll(900, '2026-11-20');   // clears the last 500, 400 is extra
        $this->assertMoney(0.00, $this->gl('2200'));
        $this->assertMoney(400.00, $this->gl('5000'), 'only the 400 above the estimate');

        $this->payroll(250, '2026-11-25');   // nothing left to clear: all of it is extra
        $this->assertMoney(650.00, $this->gl('5000'));
        $this->assertBooksAgree();
    }

    /** Editing and deleting a ticked payroll puts the estimate back exactly. */
    public function test_editing_and_deleting_a_ticked_payroll_restores_the_estimate(): void
    {
        $this->estimate(2000);
        $this->payroll(1500, '2026-11-10');
        $id = $this->lastId('expenses');
        $this->assertMoney(-500.00, $this->gl('2200'));

        $put = fn (float $amount) => $this->ok('PUT', "/app/expenses/$id", [
            'vendor_id' => $this->vendor('Workers')->id, 'category_id' => $this->expenseCategory('Salaries')->id,
            'date' => '2026-11-10', 'amount' => $amount, 'is_production_labor' => true, 'mode' => 'later',
        ]);

        $put(700);
        $this->assertMoney(-1300.00, $this->gl('2200'), 'smaller payroll: more is waiting');
        $this->assertMoney(0.00, $this->gl('5000'));

        $put(2500);
        $this->assertMoney(0.00, $this->gl('2200'));
        $this->assertMoney(500.00, $this->gl('5000'), 'the 500 above the estimate');

        $this->ok('DELETE', "/app/expenses/$id");
        $this->assertMoney(-2000.00, $this->gl('2200'), 'deleted: the whole estimate waits again');
        $this->assertMoney(0.00, $this->gl('5000'));
        $this->assertBooksAgree();
    }

    /** The one deliberate way to release an estimate: recorded, limited, reversible. */
    public function test_closing_out_the_remaining_estimate_is_the_only_way_cogs_is_credited(): void
    {
        $this->estimate(2000);
        $this->payroll(1500, '2026-11-10');
        $this->assertMoney(-500.00, $this->gl('2200'));

        // More than is waiting is refused.
        $this->assertTrue($this->wasRefused('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 800]), 'closing out more than is waiting');
        $this->assertMoney(-500.00, $this->gl('2200'));

        $this->ok('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 500, 'note' => 'Workers agreed a lower wage']);
        $closeId = $this->lastId('production_labor_closeouts');

        $this->assertMoney(0.00, $this->gl('2200'), 'nothing waiting any more');
        $this->assertMoney(-500.00, $this->gl('5000'), 'the cost of the batches is 500 lower');

        $pl = $this->reports()->profitAndLoss('2026-11-01', '2026-11-30');
        $byItem = round(collect($pl['cost_of_goods_sold_by_item'])->sum(fn ($r) => (float) ((array) $r)['total']), 2);
        $this->assertMoney($pl['cost_of_goods_sold'], $byItem, 'COGS by item still adds up to the headline');

        $this->ok('DELETE', "/app/production-labor-closeouts/$closeId");
        $this->assertMoney(-500.00, $this->gl('2200'), 'deleting the close-out puts the estimate back');
        $this->assertMoney(0.00, $this->gl('5000'));
        $this->assertBooksAgree();
    }

    /** A close-out needs a real amount and a real date. */
    public function test_a_close_out_with_nothing_to_close_or_a_bad_amount_is_refused(): void
    {
        $this->assertTrue($this->wasRefused('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => 100]), 'nothing is waiting');

        $this->estimate(1000);
        foreach ([0, -5, 'abc', null] as $bad) {
            $this->assertTrue($this->wasRefused('POST', '/app/production-labor-closeouts', ['date' => '2026-11-30', 'amount' => $bad]), 'amount '.var_export($bad, true));
        }
        $this->assertMoney(-1000.00, $this->gl('2200'));
    }
}
