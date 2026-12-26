<?php

namespace Tests\Feature\Accounting;

use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * One month of a trading company shaped like Nile Star, then every
 * report is compared with the ledger and with the other reports,
 * on screen (Inertia props) and in the Excel export.
 */
class ReportsCrossCheckTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private \App\Models\Customer $cairoMart;

    private \App\Models\Customer $elNour;

    private \App\Models\Vendor $delta;

    private \App\Models\Item $oil;

    private \App\Models\Item $rice;

    private \App\Models\Owner $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);

        $this->cairoMart = $this->customer('Cairo Mart');
        $this->elNour    = $this->customer('El Nour Stores');
        $this->delta     = $this->vendor('Delta Supplies');
        $this->oil       = $this->item('Cooking Oil 1L');
        $this->rice      = $this->item('Rice 5kg Bag');
        $this->owner     = $this->owner('Ahmed Hassan');

        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01', 'cash_amount' => 50000, 'bank_amount' => 800000,
            'customers' => [['customer_id' => $this->cairoMart->id, 'amount' => 27700]],
        ]);

        $this->buy($this->delta, [
            ['item_id' => $this->oil->id, 'qty' => 300, 'qty_per_uom' => 1, 'unit_price' => 52.40],
            ['item_id' => $this->rice->id, 'qty' => 200, 'qty_per_uom' => 1, 'unit_price' => 212.40],
        ], '2026-11-02', ['mode' => 'partial', 'amount_now' => 30000, 'method' => 'bank']);

        $sale = $this->sell([['item_id' => $this->oil->id, 'qty' => 120, 'unit_price' => 68.50]], '2026-11-05', ['customer_id' => $this->cairoMart->id, 'mode' => 'now', 'method' => 'cash']);
        $this->sell([['item_id' => $this->rice->id, 'qty' => 40, 'unit_price' => 279.90]], '2026-11-30', ['customer_id' => $this->elNour->id, 'mode' => 'partial', 'amount_now' => 5000, 'method' => 'instapay']);
        $this->sell([['item_id' => $this->rice->id, 'qty' => 10, 'unit_price' => 279.90]], '2026-12-01', ['customer_id' => $this->elNour->id]);

        $line = (int) DB::table('sale_lines')->where('sale_id', $sale->id)->value('id');
        $this->ok('POST', "/app/sales/{$sale->id}/returns", ['date' => '2026-11-08', 'lines' => [['sale_line_id' => $line, 'qty' => 20]], 'refund_method' => 'cash']);

        $this->ok('POST', '/app/expenses', ['vendor_id' => $this->vendor('Nasr City Properties')->id, 'category_id' => $this->expenseCategory('Rent')->id, 'date' => '2026-11-01', 'amount' => 20000, 'mode' => 'now', 'method' => 'bank']);
        $this->ok('POST', '/app/owner-transactions', ['owner_id' => $this->owner->id, 'direction' => 'out', 'category' => 'profit_distribution', 'amount' => 28000, 'method' => 'bank', 'date' => '2026-11-30']);
    }

    private function props(string $url): array
    {
        $response = $this->get($url, ['X-Inertia' => 'true', 'X-Inertia-Version' => \Inertia\Inertia::getVersion()]);
        $response->assertOk();

        return $response->json('props');
    }

    /** All cell values of an Excel export, as strings. */
    private function excelCells(string $url): array
    {
        $response = $this->get($url);
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $response->streamedContent());
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $cells = [];
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                $value = $cell->getCalculatedValue();
                if ($value !== null && $value !== '') {
                    $cells[] = is_float($value) || is_int($value) ? number_format((float) $value, 2) : (string) $value;
                }
            }
        }

        return $cells;
    }

    private function assertExcelShows(array $cells, float $amount, string $what): void
    {
        $needle = number_format($amount, 2);
        $found = collect($cells)->contains(fn ($c) => str_contains($c, $needle));
        $this->assertTrue($found, "Excel export does not show $what ($needle)");
    }

    /** Positive control: the books for November tie together. */
    public function test_november_books_tie_together(): void
    {
        $pl = $this->reports()->profitAndLoss('2026-11-01', '2026-11-30');
        // Revenue: 120 x 68.50 - 20 x 68.50 + 40 x 279.90 = 8,220 - 1,370 + 11,196 = 18,046
        $this->assertMoney(18046.00, $pl['revenue']);
        // COGS: 100 oil x 52.40 + 40 rice x 212.40 = 5,240 + 8,496 = 13,736
        $this->assertMoney(13736.00, $pl['cost_of_goods_sold']);
        $this->assertMoney(20000.00, $pl['operating_expenses']);
        $this->assertMoney(28000.00, $pl['owners_profit_pay']);

        $bs = $this->reports()->balanceSheet('2026-11-30');
        $this->assertTrue($bs['is_balanced']);
        $tb = $this->reports()->trialBalance('2026-01-01', '2026-11-30');
        $this->assertTrue($tb['is_balanced']);
        $this->assertLedgerBalanced();
    }

    /** S25: report ranges include both ends, and a sale on 1 December stays out of November. */
    public function test_report_range_includes_both_ends(): void
    {
        $pl = $this->reports()->profitAndLoss('2026-11-30', '2026-11-30');
        $this->assertMoney(11196.00, $pl['revenue'], 'sale on the last day of the range');

        $dec = $this->reports()->profitAndLoss('2026-12-01', '2026-12-01');
        $this->assertMoney(2799.00, $dec['revenue']);

    }

    /** S13a: the dashboard "sales by item" total equals the P&L revenue for the same year. */
    public function test_dashboard_item_sales_match_profit_and_loss(): void
    {
        $dash = $this->props('/app/dashboard?period=year');
        $pl   = $this->reports()->profitAndLoss('2026-01-01', '2026-12-31');

        $this->assertMoney($pl['revenue'], (float) $dash['sku_sales_total'], 'dashboard item sales vs P&L revenue (a return of 1,370 was made)');
    }

    /** S13b: an opening balance is not a sale: it does not make a customer a top buyer. */
    public function test_dashboard_top_customers_leave_out_opening_balances(): void
    {
        $dash = $this->props('/app/dashboard?period=year');
        $cairo = collect($dash['top_customers'])->firstWhere('id', $this->cairoMart->id);

        // Cairo Mart bought 8,220 + 14% = 9,370.80 this year and sent back 1,370 + 14% = 1,561.80.
        // Its 27,700 is a balance carried in from before.
        $this->assertMoney(7809.00, (float) ($cairo['value'] ?? 0), 'Cairo Mart on the top customers list');
    }

    /** S15: the P&L export shows every line the screen shows, owners' profit pay included. */
    public function test_profit_and_loss_export_matches_the_screen(): void
    {
        $screen = $this->props('/app/reports/profit-loss?from=2026-11-01&to=2026-11-30');
        $cells  = $this->excelCells('/app/reports/profit-loss/export/excel?from=2026-11-01&to=2026-11-30');

        $this->assertExcelShows($cells, $screen['revenue'], 'revenue');
        $this->assertExcelShows($cells, $screen['net_profit'], 'net profit');
        $this->assertExcelShows($cells, $screen['owners_profit_pay'], "owners' profit pay");
        $this->assertExcelShows($cells, $screen['net_profit_after_owners_draw'], "net profit after owners' draw");
    }

    /** S31: the other exports show the same totals as the screen. */
    public function test_other_exports_match_the_screen(): void
    {
        $missing = [];
        $check = function (string $label, string $url, float $amount) use (&$missing) {
            $cells = $this->excelCells($url);
            if (! collect($cells)->contains(fn ($c) => str_contains($c, number_format($amount, 2)))) {
                $missing[] = "$label (".number_format($amount, 2).')';
            }
        };

        $tb = $this->reports()->trialBalance('2026-01-01', '2026-11-30');
        $check('trial balance total', '/app/reports/trial-balance/export/excel?tb_from=2026-01-01&tb_to=2026-11-30', $tb['total_closing_debit']);

        $bs = $this->reports()->balanceSheet('2026-11-30');
        $check('balance sheet total assets', '/app/reports/balance-sheet/export/excel?bs_as_of=2026-11-30', $bs['total_assets']);

        $cs = $this->reports()->customerStatement($this->elNour);
        $check('El Nour statement balance', "/app/reports/customer-statement/{$this->elNour->id}/export/excel", $cs['balance']);

        $ss = $this->reports()->supplierStatement($this->delta);
        $check('Delta statement balance', "/app/reports/supplier-statement/{$this->delta->id}/export/excel", $ss['balance']);

        $cf = $this->reports()->cashFlow('2026-11-01', '2026-11-30');
        $check('cash flow current cash', '/app/reports/cash-flow/export/excel?from=2026-11-01&to=2026-11-30', $cf['current_cash']);

        $inv = $this->reports()->inventoryStatement();
        $check('inventory total', '/app/reports/inventory-statement/export/excel', $inv['total_stock_value']);

        $this->assertSame([], $missing, 'exports that do not show the screen total');
    }

    /** Cash flow (payments table) vs the ledger, and statements vs receivables/payables. */
    public function test_cash_flow_and_statements_match_the_ledger(): void
    {
        $cf = $this->reports()->cashFlow('2026-11-01', '2026-11-30');
        $this->assertMoney($this->gl('1000', '2026-11-30') + $this->gl('1010', '2026-11-30'), $cf['current_cash']);

        $customers = 0.0;
        foreach ([$this->cairoMart, $this->elNour] as $c) {
            $customers += $this->reports()->customerStatement($c)['balance'];
        }
        $this->assertMoney($this->gl('1100') + $this->gl('2300'), $customers);
        $this->assertMoney(-$this->gl('2000'), $this->reports()->supplierStatement($this->delta)['balance']);
        $this->assertMoney($this->gl('1200'), $this->reports()->inventoryStatement()['total_stock_value']);
    }
}
