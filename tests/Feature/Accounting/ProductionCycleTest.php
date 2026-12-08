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
        // Chairs cost (1,700 + 1,500) / 10 = 320; 4 sold = 1,280. Labour paid 300 less than estimated.
        $this->assertMoney(980.00, $pl['cost_of_goods_sold'], 'COGS headline');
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
}
