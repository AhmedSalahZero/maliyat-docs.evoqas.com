<?php

namespace Tests\Feature\Accounting;

use App\Models\Custody;
use App\Models\EquipmentPurchase;
use App\Models\InventoryPurchase;
use App\Models\Item;
use App\Models\Sale;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * The points of the client's review of 24 December 2026 that change a
 * figure: dashboard lists, cash per account, depreciation, same-day
 * cost, instalment due dates and the All Entries report.
 */
class ReviewReportNumbersTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private Item $item;

    private Vendor $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading', 'production'], '2026-12-24');
        $this->ok('POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'cash_amount' => 100000, 'bank_amount' => 500000]);
        $this->item     = $this->item('Cotton Shirt');
        $this->supplier = $this->vendor('Delta Supplies');
    }

    private function stock(float $qty, float $price, string $date, array $extra = []): int
    {
        return $this->buy($this->supplier, [['item_id' => $this->item->id, 'qty' => $qty, 'qty_per_uom' => $extra['per'] ?? 1, 'unit_price' => $price]], $date, ['vat_rate' => 0] + $extra);
    }

    private function returnSale(Sale $sale, float $qty, string $date, array $extra = []): void
    {
        $line = (int) DB::table('sale_lines')->where('sale_id', $sale->id)->value('id');
        $this->ok('POST', "/app/sales/{$sale->id}/returns", ['date' => $date, 'lines' => [['sale_line_id' => $line, 'qty' => $qty]]] + $extra);
    }

    private function returnPurchase(int $purchaseId, float $qty, string $date, array $extra = []): void
    {
        $line = (int) DB::table('inventory_purchase_lines')->where('inventory_purchase_id', $purchaseId)->value('id');
        $this->ok('POST', "/app/inventory-purchases/{$purchaseId}/returns", ['date' => $date, 'lines' => [['purchase_line_id' => $line, 'qty' => $qty]]] + $extra);
    }

    private function dashboard(): array
    {
        return $this->get('/app/dashboard?period=month')->assertOk()->viewData('page')['props'];
    }

    // ── 2. Dashboard lists take returns off ──────────────────────

    public function test_dashboard_channels_and_customers_take_returns_off(): void
    {
        $this->stock(500, 50, '2026-11-01');
        $big   = $this->customer('Cairo Mart');
        $other = $this->customer('El Nour Stores');
        $sale = $this->sell([['item_id' => $this->item->id, 'qty' => 100, 'unit_price' => 100]], '2026-12-02', ['customer_id' => $big->id]);
        $this->sell([['item_id' => $this->item->id, 'qty' => 50, 'unit_price' => 100]], '2026-12-03', ['customer_id' => $other->id]);
        $this->returnSale($sale, 80, '2026-12-10');

        $props = $this->dashboard();

        // 15,000 sold, 8,000 back.
        $this->assertMoney(7000, array_sum(array_column($props['sales_by_channel'], 'value')));

        // Cairo Mart kept 20 pieces: 2,000 + 14%. The order follows what is left.
        $this->assertSame(['El Nour Stores', 'Cairo Mart'], array_column($props['top_customers'], 'name'));
        $this->assertMoney(2280, $props['top_customers'][1]['value']);
        $this->assertMoney(20, $props['top_customers'][1]['volume']);
    }

    public function test_dashboard_suppliers_take_returns_off_and_count_pieces(): void
    {
        $id = $this->stock(10, 500, '2026-12-01', ['per' => 10]);
        $this->returnPurchase($id, 4, '2026-12-05');

        $row = $this->dashboard()['top_suppliers'][0];

        $this->assertMoney(3000, $row['value']);
        $this->assertMoney(60, $row['volume']);
    }

    public function test_a_return_this_month_of_last_months_sale_lowers_this_month(): void
    {
        $this->stock(500, 50, '2026-10-01');
        $customer = $this->customer('Cairo Mart');
        $old = $this->sell([['item_id' => $this->item->id, 'qty' => 10, 'unit_price' => 100]], '2026-11-20', ['customer_id' => $customer->id, 'vat_rate' => 0]);
        $this->sell([['item_id' => $this->item->id, 'qty' => 30, 'unit_price' => 100]], '2026-12-03', ['customer_id' => $customer->id, 'vat_rate' => 0]);
        $this->returnSale($old, 10, '2026-12-04');

        $props = $this->dashboard();
        $this->assertMoney(2000, $props['sales_by_channel'][0]['value']);
        $this->assertMoney(2000, $props['top_customers'][0]['value']);
        $this->assertMoney($props['sku_sales_total'], $props['sales_by_channel'][0]['value']);
    }

    /** The channel total is every sale less every return, not the sum of the rows the chart shows. */
    public function test_the_channel_total_matches_sales_whatever_the_chart_leaves_out(): void
    {
        $this->stock(500, 50, '2026-10-01');
        $online = \App\Models\SalesChannel::create(['company_id' => $this->company->id, 'name' => 'Online']);
        $old = $this->sell([['item_id' => $this->item->id, 'qty' => 20, 'unit_price' => 100]], '2026-11-21', ['vat_rate' => 0, 'sales_channel_id' => $online->id]);
        foreach (range(1, 8) as $n) {
            $channel = \App\Models\SalesChannel::create(['company_id' => $this->company->id, 'name' => "Shop {$n}"]);
            $this->sell([['item_id' => $this->item->id, 'qty' => 5, 'unit_price' => 100]], '2026-12-05', ['vat_rate' => 0, 'sales_channel_id' => $channel->id]);
        }
        $this->returnSale($old, 5, '2026-12-20');

        $props = $this->dashboard();

        // 8 x 500 sold, 500 of November's sale back.
        $this->assertMoney(3500, $props['sales_by_channel_total']);
        $this->assertMoney($props['sku_sales_total'], $props['sales_by_channel_total']);

        // Five of the eight by name, the other three in one row, so the
        // percentages add up to every channel shown.
        $this->assertCount(6, $props['sales_by_channel']);
        $other = end($props['sales_by_channel']);
        $this->assertSame(['Other', 'أخرى', 3], [$other['name'], $other['name_ar'], $other['transactions']]);
        $this->assertMoney(1500, $other['value']);
    }

    /** The edit form leaves out a due date nobody touched, so the server keeps its own. */
    public function test_an_edit_without_a_due_date_keeps_it(): void
    {
        $this->stock(500, 50, '2026-10-01');
        $body = ['vat_rate' => 0, 'mode' => 'installment', 'installment_count' => 3, 'installment_interval_days' => 5];
        $sale = $this->sell([['item_id' => $this->item->id, 'qty' => 30, 'unit_price' => 100]], '2026-12-01', $body);
        $edit = fn (string $date) => ['customer_id' => $sale->customer_id, 'date' => $date, 'lines' => [['item_id' => $this->item->id, 'qty' => 30, 'unit_price' => 100]]];

        $this->put("/app/sales/{$sale->id}", $edit('2026-12-07') + ['due_date' => '2026-12-06'])->assertSessionHasErrors('due_date');
        $this->assertSame('2026-12-01', $sale->fresh()->date->toDateString());

        $this->ok('PUT', "/app/sales/{$sale->id}", $edit('2026-12-06'));
        $this->assertSame('2026-12-06', $sale->fresh()->due_date->toDateString());

        // Paid from another screen while the form was open.
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-12-20', 'amount' => 1000, 'method' => 'cash']);
        $this->ok('PUT', "/app/sales/{$sale->id}", $edit('2026-12-06'));
        $this->assertSame('2026-12-11', $sale->fresh()->due_date->toDateString());
        $this->assertSame(['2026-12-06', '2026-12-11', '2026-12-16'], $sale->installments()->orderBy('sequence')->get()->map(fn ($i) => $i->due_date->toDateString())->all());
    }

    public function test_a_pdf_gets_the_memory_it_needs(): void
    {
        $limit = ini_set('memory_limit', '400M');

        try {
            \App\Support\Reports\PdfReportExporter::renderWithMpdf('<p>x</p>', false);
            $this->assertSame('512M', ini_get('memory_limit'));

            // Never lowered.
            ini_set('memory_limit', '1G');
            \App\Support\Reports\PdfReportExporter::renderWithMpdf('<p>x</p>', false);
            $this->assertSame('1G', ini_get('memory_limit'));

            ini_set('memory_limit', '-1');
            \App\Support\Reports\PdfReportExporter::renderWithMpdf('<p>x</p>', false);
            $this->assertSame('-1', ini_get('memory_limit'));
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** Another employee's payment lands between checking the form and locking the asset. */
    public function test_a_payment_saved_while_an_asset_is_edited_does_not_move_its_next_installment(): void
    {
        $body = ['vendor_id' => $this->vendor()->id, 'category_id' => $this->equipmentCategory('Furniture')->id, 'name' => 'Desks', 'qty' => 1, 'unit_price' => 3000,
            'date' => '2026-12-01', 'mode' => 'installment', 'installment_count' => 3, 'installment_interval_days' => 30];
        $this->ok('POST', '/app/equipment-purchases', $body);
        $asset = \App\Models\EquipmentPurchase::firstOrFail();

        $paid = false;
        DB::listen(function ($query) use (&$paid, $asset) {
            if (! $paid && str_contains($query->sql, 'min(`date`)')) {
                $paid = true;
                $asset->payments()->create(['company_id' => $asset->company_id, 'date' => '2026-12-20', 'amount' => 1100, 'method' => 'cash', 'direction' => 'out']);
                DB::table('equipment_purchases')->where('id', $asset->id)->update(['due_date' => '2027-01-30']);
            }
        });
        $this->ok('PUT', "/app/equipment-purchases/{$asset->id}", ['unit_price' => 3300, 'due_date' => '2026-12-31', 'useful_life_years' => 5] + $body);

        $this->assertTrue($paid);
        $this->assertSame('2027-01-30', $asset->fresh()->due_date->toDateString());
        $this->assertSame(['2026-12-31', '2027-01-30', '2027-03-01'], $asset->installments()->orderBy('sequence')->get()->map(fn ($i) => $i->due_date->toDateString())->all());
    }

    /** The edit form hides "leave empty" for these, because the save refuses an empty date. */
    public function test_the_lists_say_which_records_are_paid_in_installments(): void
    {
        $plan = ['vat_rate' => 0, 'mode' => 'installment', 'installment_count' => 3, 'installment_interval_days' => 30];
        $bill = $this->stock(500, 50, '2026-10-01');
        $with = $this->sell([['item_id' => $this->item->id, 'qty' => 30, 'unit_price' => 100]], '2026-12-01', $plan);
        $without = $this->sell([['item_id' => $this->item->id, 'qty' => 1, 'unit_price' => 100]], '2026-12-01', ['vat_rate' => 0]);

        $sales = collect($this->get('/app/sales')->viewData('page')['props']['sales']['data'])->keyBy('id');
        $this->assertTrue($sales[$with->id]['has_installments']);
        $this->assertFalse($sales[$without->id]['has_installments']);

        $this->assertFalse($this->get('/app/inventory-purchases')->viewData('page')['props']['purchases']['data'][0]['has_installments'], "bill {$bill}");
    }

    /** mPDF refuses a piece of HTML longer than pcre.backtrack_limit, which a busy month of All Entries passes. */
    public function test_a_long_report_becomes_a_pdf(): void
    {
        $rows = array_map(fn ($n) => ['cells' => ["Row {$n}", 'عميل']], range(1, 400));
        $html = view('reports.pdf', ['doc' => [
            'title' => 'All entries', 'rtl' => false, 'meta' => [], 'stats' => [], 'company' => 'Trial', 'subtitle' => '', 'period' => '',
            'sections' => [['title' => '', 'columns' => [['label' => 'Row'], ['label' => 'Item']], 'rows' => $rows, 'totals' => ['Total', '400']]],
        ]])->render();
        $limit = ini_set('pcre.backtrack_limit', '30000');

        try {
            $this->assertGreaterThan(30000, strlen($html));
            $pdf = \App\Support\Reports\PdfReportExporter::renderWithMpdf($html, false);
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(5, preg_match_all('#/Type /Page\b#', $pdf));
    }

    // ── 3. Cash per account ──────────────────────────────────────

    /** @return array<string, array<string, float|string>> */
    private function accounts(string $from = '2026-12-01', string $to = '2026-12-31'): array
    {
        return collect($this->reports()->cashFlow($from, $to)['by_account'])->keyBy('account')->all();
    }

    public function test_cash_flow_shows_each_account_with_its_transfers(): void
    {
        $this->ok('POST', '/app/internal-transfers', ['type' => 'bank_to_cash', 'amount' => 100000, 'date' => '2026-12-05', 'note' => null]);
        $this->fundBank(2500, '2026-12-06');

        $a = $this->accounts();
        $this->assertEquals(['account' => 'cash', 'opening' => 100000.0, 'in' => 0.0, 'out' => 0.0, 'transfers' => 100000.0, 'closing' => 200000.0], $a['cash']);
        $this->assertEquals(['account' => 'bank', 'opening' => 500000.0, 'in' => 2500.0, 'out' => 0.0, 'transfers' => -100000.0, 'closing' => 402500.0], $a['bank']);
        $this->assertMoney(0, $a['wallet']['closing']);

        $data = $this->reports()->cashFlow('2026-12-01', '2026-12-31');
        $this->assertMoney($data['current_cash'], array_sum(array_column($data['by_account'], 'closing')));
        $this->assertMoney(0, $data['account_difference']);
        $this->assertMoney($this->gl('1000'), $a['cash']['closing']);
        $this->assertMoney($this->gl('1010'), $a['bank']['closing']);
    }

    public function test_an_opening_balance_inside_the_period_is_beginning_money(): void
    {
        $a = $this->accounts('2026-01-01', '2026-12-31');
        $this->assertMoney(100000, $a['cash']['opening']);
        $this->assertMoney(500000, $a['bank']['opening']);
        $this->assertMoney(0, $a['cash']['in']);
    }

    public function test_a_corrected_payment_is_counted_once(): void
    {
        $id = $this->stock(10, 100, '2026-12-01', ['mode' => 'now', 'method' => 'cash']);
        $payment = (int) DB::table('payments')->where('payable_id', $id)->where('payable_type', InventoryPurchase::class)->value('id');
        $this->ok('PATCH', "/app/payments/{$payment}", ['date' => '2026-12-02', 'amount' => 400, 'method' => 'cash']);

        $cash = $this->accounts()['cash'];
        $this->assertMoney(400, $cash['out']);
        $this->assertMoney(0, $cash['in']);
        $this->assertMoney(99600, $cash['closing']);
    }

    public function test_an_old_wallet_payment_posted_to_the_bank_stays_in_the_bank_row(): void
    {
        $this->ok('POST', '/app/owner-transactions', ['owner_id' => $this->owner()->id, 'direction' => 'in', 'category' => 'capital_injection', 'amount' => 700, 'method' => 'wallet', 'date' => '2026-12-06']);
        $ids = DB::table('accounts')->where('company_id', $this->company->id)->whereIn('code', ['1010', '1020'])->pluck('id', 'code');
        DB::table('journal_lines')->where('account_id', $ids['1020'])->update(['account_id' => $ids['1010']]);

        $data = $this->reports()->cashFlow('2026-12-01', '2026-12-31');
        $a = collect($data['by_account'])->keyBy('account');
        $this->assertMoney(500700, $a['bank']['closing']);
        $this->assertMoney(0, $a['wallet']['closing']);
        $this->assertMoney(0, $data['account_difference']);
    }

    public function test_money_with_no_ledger_entry_shows_as_a_difference(): void
    {
        $id = $this->stock(10, 100, '2026-12-01', ['mode' => 'now', 'method' => 'cash']);
        $payment = DB::table('payments')->where('payable_id', $id)->where('payable_type', InventoryPurchase::class)->value('id');
        $entry = DB::table('journal_entries')->where('source_id', $payment)->where('source_type', \App\Models\Payment::class)->value('id');
        DB::table('journal_lines')->where('journal_entry_id', $entry)->delete();
        DB::table('journal_entries')->where('id', $entry)->delete();

        $this->assertMoney(-1000, $this->reports()->cashFlow('2026-12-01', '2026-12-31')['account_difference']);
    }

    // ── 7. Custody shows who holds it ────────────────────────────

    public function test_cash_flow_names_the_custody_holder(): void
    {
        $this->ok('POST', '/app/custodies', ['holder_id' => $this->vendor('Mahmoud Ali')->id, 'amount' => 5000, 'method' => 'cash', 'given_at' => '2026-12-03']);

        $parties = collect($this->reports()->cashFlow('2026-12-01', '2026-12-31')['movements'])->pluck('party')->all();
        $this->assertSame(['Mahmoud Ali'], $parties);
    }

    // ── 4. Depreciation is posted when the asset is saved ────────

    private function furniture(array $extra = []): array
    {
        return $extra + ['vendor_id' => $this->supplier->id, 'category_id' => $this->equipmentCategory('Furniture')->id, 'name' => 'Desks', 'qty' => 1, 'unit_price' => 12000, 'date' => '2026-01-10', 'mode' => 'now', 'method' => 'cash'];
    }

    public function test_a_back_dated_asset_is_depreciated_as_soon_as_it_is_saved(): void
    {
        $this->ok('POST', '/app/equipment-purchases', $this->furniture());

        // 12,000 / 60 months = 200; January to November = 11 months.
        $this->assertMoney(2200, (float) EquipmentPurchase::firstOrFail()->accumulated_depreciation);
        $this->assertMoney(-2200, $this->gl('1310'));
        $this->assertLedgerBalanced();

        // The daily run finds nothing left.
        $this->assertSame(0, app(\App\Services\DepreciationService::class)->catchUpCompany($this->company));
    }

    public function test_an_asset_bought_this_month_has_no_depreciation_yet(): void
    {
        $this->ok('POST', '/app/equipment-purchases', $this->furniture(['date' => '2026-12-10']));
        $this->assertMoney(0, (float) EquipmentPurchase::firstOrFail()->accumulated_depreciation);
    }

    public function test_the_useful_life_can_be_set_kept_and_changed(): void
    {
        $this->ok('POST', '/app/equipment-purchases', $this->furniture(['useful_life_years' => 10]));
        $asset = EquipmentPurchase::firstOrFail();
        $this->assertSame(10, (int) $asset->useful_life_years);
        $this->assertMoney(1100, (float) $asset->accumulated_depreciation);

        // A new name only: the life typed by the user stays.
        $edit = collect($this->furniture(['name' => 'Office desks']))->except(['mode', 'method'])->all();
        $this->ok('PUT', "/app/equipment-purchases/{$asset->id}", $edit);
        $this->assertSame(10, (int) $asset->fresh()->useful_life_years);
        $this->assertMoney(1100, (float) $asset->fresh()->accumulated_depreciation);

        $this->ok('PUT', "/app/equipment-purchases/{$asset->id}", $edit + ['useful_life_years' => 4]);
        $this->assertMoney(2750, (float) $asset->fresh()->accumulated_depreciation);

        // Another type without a typed life takes that type's own life.
        $this->ok('PUT', "/app/equipment-purchases/{$asset->id}", ['category_id' => $this->equipmentCategory('Machine')->id] + $edit);
        $this->assertSame(10, (int) $asset->fresh()->useful_life_years);

        $row = $this->get('/app/equipment-purchases')->viewData('page')['props']['purchases']['data'][0];
        $this->assertSame(10, $row['useful_life_years']);
        $this->assertLedgerBalanced();
    }

    public function test_a_useful_life_of_zero_is_refused(): void
    {
        $this->post('/app/equipment-purchases', $this->furniture(['useful_life_years' => 0]))->assertSessionHasErrors('useful_life_years');
        $this->assertSame(0, EquipmentPurchase::count());
    }

    // ── 11. Same-day cost: the supplier return leaves first ──────

    public function test_a_supplier_return_leaves_before_the_day_is_averaged(): void
    {
        $old = $this->stock(397, 50, '2026-12-01');
        $this->stock(200, 80, '2026-12-10');
        $this->sell([['item_id' => $this->item->id, 'qty' => 200, 'unit_price' => 100]], '2026-12-10', ['vat_rate' => 0]);
        $this->returnPurchase($old, 198, '2026-12-10');

        // (397 x 50 - 198 x 50 + 200 x 80) / 399 = 65.0376
        $this->assertSame('65.0376', DB::table('sale_lines')->value('unit_cost'));
        $this->assertMoney(13007.52, $this->gl('5000'));
        $this->assertMoney($this->stockLedgerValue(), $this->gl('1200'));
    }

    public function test_a_return_worth_more_than_the_stock_keeps_the_average_before_it(): void
    {
        $this->stock(30, 30, '2026-12-01');
        $dear = $this->stock(70, 72.8571, '2026-12-02');
        // Stock is 100 pieces worth 6,000; 70 leave at 5,100 and leave 30 worth 900.
        $this->sell([['item_id' => $this->item->id, 'qty' => 30, 'unit_price' => 100]], '2026-12-10', ['vat_rate' => 0]);
        $this->returnPurchase($dear, 70, '2026-12-10');
        $this->assertSame('30.0000', DB::table('sale_lines')->value('unit_cost'));

        // Cheaper stock used up first, so the return is worth more than what is left.
        $other = $this->item('Wool Shirt');
        $cheap = $this->buy($this->supplier, [['item_id' => $other->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 10]], '2026-12-01', ['vat_rate' => 0]);
        $back = $this->buy($this->supplier, [['item_id' => $other->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 100]], '2026-12-02', ['vat_rate' => 0]);
        $this->sell([['item_id' => $other->id, 'qty' => 40, 'unit_price' => 100]], '2026-12-03', ['vat_rate' => 0]);
        $this->sell([['item_id' => $other->id, 'qty' => 5, 'unit_price' => 100]], '2026-12-10', ['vat_rate' => 0]);
        // 60 left worth 3,300 (55 each); 50 leave at 100 = 5,000, more than all of it.
        $this->returnPurchase($back, 50, '2026-12-10');
        $line = DB::table('sale_lines')->where('item_id', $other->id)->orderByDesc('id')->value('unit_cost');
        $this->assertSame('55.0000', $line);
        $this->assertMoney($this->stockLedgerValue(), $this->gl('1200'));
    }

    public function test_a_sale_and_its_return_on_a_supplier_return_day_cancel(): void
    {
        $old = $this->stock(100, 50, '2026-12-01');
        $this->stock(100, 80, '2026-12-10');
        $sale = $this->sell([['item_id' => $this->item->id, 'qty' => 20, 'unit_price' => 100]], '2026-12-10', ['vat_rate' => 0]);
        $this->returnPurchase($old, 50, '2026-12-10');
        $this->returnSale($sale, 20, '2026-12-10');

        // 150 pieces: 50 x 50 + 100 x 80 = 10,500.
        $this->assertMoney(0, $this->gl('5000'));
        $this->assertMoney(10500, $this->gl('1200'));
        $this->assertMoney(10500, $this->stockLedgerValue());
    }

    // ── 5. The due date follows the first unpaid instalment ──────

    private function instalmentSale(array $extra = []): Sale
    {
        if (! DB::table('inventory_purchases')->exists()) {
            $this->stock(500, 50, '2026-10-01');
        }

        return $this->sell([['item_id' => $this->item->id, 'qty' => 30, 'unit_price' => 100]], '2026-12-01', $extra + ['vat_rate' => 0, 'mode' => 'installment', 'installment_count' => 3, 'installment_interval_days' => 30]);
    }

    private function due(Sale $sale): ?string
    {
        return $sale->fresh()->due_date?->toDateString();
    }

    private function receive(Sale $sale, float $amount): int
    {
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-12-20', 'amount' => $amount, 'method' => 'cash']);

        return $this->lastId('payments');
    }

    public function test_the_due_date_moves_to_the_next_unpaid_instalment_and_back(): void
    {
        $sale = $this->instalmentSale();
        $this->assertSame('2026-12-31', $this->due($sale));

        $this->receive($sale, 400);
        $this->assertSame('2026-12-31', $this->due($sale));

        $this->receive($sale, 600);
        $this->assertSame('2027-01-30', $this->due($sale));

        // One and a half instalments in all, then two covered.
        $this->receive($sale, 500);
        $this->assertSame('2027-01-30', $this->due($sale));
        $second = $this->receive($sale, 500);
        $this->assertSame('2027-03-01', $this->due($sale));

        $this->ok('PATCH', "/app/payments/{$second}", ['date' => '2026-12-20', 'amount' => 100, 'method' => 'cash']);
        $this->assertSame('2027-01-30', $this->due($sale));

        foreach (DB::table('payments')->where('payable_type', Sale::class)->where('payable_id', $sale->id)->pluck('id') as $id) {
            $this->ok('DELETE', "/app/payments/{$id}");
        }
        $this->assertSame('2026-12-31', $this->due($sale));
    }

    public function test_customer_credit_moves_the_due_date_too(): void
    {
        $sale = $this->instalmentSale();
        $this->ok('POST', '/app/payments/receive', ['customer_id' => $sale->customer_id, 'date' => '2026-12-20', 'amount' => 1000, 'method' => 'cash']);
        $this->ok('POST', '/app/payments/receive', ['sale_id' => $sale->id, 'date' => '2026-12-20', 'amount' => 1000, 'method' => 'cash', 'use_credit' => true]);
        $this->assertSame('2027-01-30', $this->due($sale));
    }

    public function test_a_return_on_a_half_paid_instalment_sale_moves_the_due_date(): void
    {
        $sale = $this->instalmentSale();
        $this->receive($sale, 900);
        $this->assertSame('2026-12-31', $this->due($sale));

        // 3 back: 2,700 left in three parts of 900, the first is paid.
        $this->returnSale($sale, 3, '2026-12-21');
        $this->assertSame('2027-01-30', $this->due($sale));
    }

    public function test_paying_a_bill_moves_its_due_date(): void
    {
        $id = $this->stock(30, 100, '2026-12-01', ['mode' => 'installment', 'installment_count' => 3, 'installment_interval_days' => 30]);
        $this->ok('POST', '/app/payments/pay', ['payable_type' => 'inventory_purchase', 'payable_id' => $id, 'date' => '2026-12-20', 'amount' => 1000, 'method' => 'cash']);
        $this->assertSame('2027-01-30', InventoryPurchase::findOrFail($id)->due_date->toDateString());
    }

    private function editSale(Sale $sale, ?string $due): \Illuminate\Testing\TestResponse
    {
        \Illuminate\Support\Facades\Cache::flush();

        return $this->put("/app/sales/{$sale->id}", ['customer_id' => $sale->customer_id, 'date' => '2026-12-01', 'due_date' => $due, 'lines' => [['item_id' => $this->item->id, 'qty' => 30, 'unit_price' => 100, 'vat_rate' => 0]]]);
    }

    public function test_a_typed_due_date_is_kept_on_the_open_instalment(): void
    {
        $sale = $this->instalmentSale();
        $this->receive($sale, 1000);
        $this->editSale($sale, '2027-02-10')->assertSessionHasNoErrors();
        $this->assertSame('2027-02-10', $this->due($sale));

        $id = $this->receive($sale, 1000);
        $this->assertSame('2027-03-01', $this->due($sale));
        $this->ok('DELETE', "/app/payments/{$id}");
        $this->assertSame('2027-02-10', $this->due($sale));
    }

    public function test_a_typed_due_date_past_the_next_instalment_or_empty_is_refused(): void
    {
        $sale = $this->instalmentSale();
        $this->editSale($sale, '2027-01-31')->assertSessionHasErrors('due_date');
        $this->editSale($sale, null)->assertSessionHasErrors('due_date');
        $this->assertSame('2026-12-31', $this->due($sale));
        $this->editSale($sale, '2027-01-30')->assertSessionHasNoErrors();
    }

    public function test_a_sale_without_instalments_keeps_its_own_due_date(): void
    {
        $this->stock(500, 50, '2026-10-01');
        $sale = $this->sell([['item_id' => $this->item->id, 'qty' => 30, 'unit_price' => 100]], '2026-12-01', ['vat_rate' => 0, 'due_date' => '2027-01-15']);
        $this->receive($sale, 1000);
        $this->assertSame('2027-01-15', $this->due($sale));
        $this->editSale($sale, null)->assertSessionHasNoErrors();
        $this->assertNull($this->due($sale));
    }

    // ── 6. All Entries lists every kind of movement ──────────────

    public function test_all_entries_lists_money_transfers_custody_and_owners(): void
    {
        $this->stock(100, 50, '2026-12-01', ['mode' => 'now', 'method' => 'cash']);
        $sale = $this->sell([['item_id' => $this->item->id, 'qty' => 10, 'unit_price' => 100]], '2026-12-02', ['vat_rate' => 0, 'customer_id' => $this->customer('Cairo Mart')->id]);
        $this->receive($sale, 1000);
        $this->returnSale($sale, 1, '2026-12-21', ['refund_method' => 'cash']);
        $this->ok('POST', '/app/internal-transfers', ['type' => 'bank_to_cash', 'amount' => 700, 'date' => '2026-12-05', 'note' => null]);
        $this->ok('POST', '/app/owner-transactions', ['owner_id' => $this->owner('Ahmed Hassan')->id, 'direction' => 'out', 'category' => 'withdrawal', 'amount' => 300, 'method' => 'cash', 'date' => '2026-12-06']);
        $this->ok('POST', '/app/custodies', ['holder_id' => $this->vendor('Mahmoud Ali')->id, 'amount' => 5000, 'method' => 'cash', 'given_at' => '2026-12-07']);
        $this->ok('PATCH', '/app/custodies/'.Custody::firstOrFail()->id.'/settle', ['settlement_date' => '2026-12-08', 'lines' => [['description' => 'Paper', 'category_id' => $this->expenseCategory('Office Supplies')->id, 'amount' => 3200]]]);

        $rows = $this->reports()->ledger('2026-12-01', '2026-12-31');
        $this->assertEqualsCanonicalizing([
            'inventory_purchase', 'payment_out', 'sale', 'payment_in', 'sale_return', 'transfer_bank_to_cash', 'owner_out', 'custody_given', 'custody_settled',
        ], $rows->pluck('type')->all());

        $by = $rows->keyBy('type');
        $this->assertSame('Cairo Mart', $by['payment_in']['party']);
        $this->assertMoney(1000, $by['payment_in']['amount']);
        $this->assertSame('Delta Supplies', $by['payment_out']['party']);
        $this->assertSame('Mahmoud Ali', $by['custody_given']['party']);
        $this->assertMoney(3200, $by['custody_settled']['amount']);
        $this->assertSame('Ahmed Hassan', $by['owner_out']['party']);

        // The opening cash and bank, and both export files.
        $this->assertEquals(
            ['opening_balance_bank' => 500000.0, 'opening_balance_cash' => 100000.0],
            $this->reports()->ledger('2026-01-01', '2026-01-31')->pluck('amount', 'type')->sortKeys()->all(),
        );
        foreach (['excel', 'pdf'] as $format) {
            $this->get("/app/reports/ledger/export/{$format}?from=2026-01-01&to=2026-12-31")->assertOk();
        }
    }

    // ── 14. The bank name is optional on a refund ────────────────

    public function test_a_bank_refund_needs_no_bank_name(): void
    {
        $id = $this->stock(100, 50, '2026-12-01', ['mode' => 'now', 'method' => 'cash']);
        $sale = $this->sell([['item_id' => $this->item->id, 'qty' => 10, 'unit_price' => 100]], '2026-12-02', ['vat_rate' => 0, 'mode' => 'now', 'method' => 'cash']);

        $this->returnSale($sale, 2, '2026-12-05', ['refund_method' => 'bank']);
        $this->returnPurchase($id, 4, '2026-12-06', ['refund_method' => 'bank']);

        $this->assertMoney(500000 - 200 + 200, $this->gl('1010'));
        $this->assertLedgerBalanced();
    }

    // ── Another company sees none of it ──────────────────────────

    public function test_another_company_is_not_counted(): void
    {
        $this->stock(100, 50, '2026-12-01', ['mode' => 'now', 'method' => 'cash']);
        $sale = $this->sell([['item_id' => $this->item->id, 'qty' => 10, 'unit_price' => 100]], '2026-12-02', ['mode' => 'now', 'method' => 'cash']);
        $this->returnSale($sale, 2, '2026-12-05', ['refund_method' => 'cash']);

        $other = \App\Models\Company::factory()->create(['business_types' => ['trading'], 'trial_ends_at' => null]);
        app(\App\Services\JournalService::class)->seedChartOfAccounts($other);
        $this->actingAs(User::factory()->companyAdmin($other)->create());

        $this->assertCount(0, $this->reports()->ledger('2026-01-01', '2026-12-31'));
        $data = $this->reports()->cashFlow('2026-01-01', '2026-12-31');
        $this->assertMoney(0, array_sum(array_column($data['by_account'], 'closing')));
        $props = $this->dashboard();
        $this->assertSame([], $props['sales_by_channel']);
        $this->assertSame([], $props['top_customers']);
        $this->assertSame([], $props['top_suppliers']);
    }
}
