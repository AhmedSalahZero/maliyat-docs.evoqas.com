<?php

namespace Tests\Feature\Accounting;

use App\Models\EquipmentPurchase;
use App\Models\Expense;
use App\Models\InventoryPurchase;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * S3 + S18: opening balances, entered once through the Opening Balance
 * wizard, then corrected from the ordinary screens (every screen shows
 * an Edit button on them). Figures are the real ones of Nile Star
 * Trading Co.: cash 50,000, bank 800,000, opening stock 67,000,
 * customers owe 27,700, suppliers are owed 37,000, equipment 30,000.
 */
class OpeningBalanceEditTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    private \App\Models\Customer $customer;

    private \App\Models\Vendor $supplier;

    private \App\Models\Item $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading']);

        $this->customer = $this->customer('Cairo Mart');
        $this->supplier = $this->vendor('Delta Supplies');
        $this->item     = $this->item('Rice 5kg Bag');

        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01',
            'cash_amount'  => 50000,
            'bank_amount'  => 800000,
            'customers'    => [['customer_id' => $this->customer->id, 'amount' => 27700]],
            'suppliers'    => [['vendor_id' => $this->supplier->id, 'amount' => 37000]],
            'inventory'    => [['item_id' => $this->item->id, 'qty' => 1000, 'unit_price' => 67]],
            'equipment'    => [['name' => 'Delivery Van', 'category_id' => $this->equipmentCategory('Vehicle')->id, 'amount' => 30000, 'date' => '2026-01-01', 'accumulated_depreciation' => 6000]],
        ]);
    }

    /** Positive control: the wizard itself puts everything against Owner's Equity. */
    public function test_opening_balance_lands_on_owners_equity(): void
    {
        // 50,000 + 800,000 + 27,700 - 37,000 + 67,000 + (30,000 - 6,000) = 931,700
        $this->assertMoney(-931700.00, $this->gl('3000'));
        $this->assertMoney(0.00, $this->gl('4000'));
        $this->assertMoney(27700.00, $this->gl('1100'));
        $this->assertMoney(-37000.00, $this->gl('2000'));
        $this->assertMoney(67000.00, $this->gl('1200'));
        $this->assertLedgerBalanced();
    }

    /** S3a: the customer opening balance is corrected from 27,700 to 25,000 on the Sales screen of a trading company. */
    public function test_editing_opening_customer_balance_does_not_create_revenue(): void
    {
        $sale = Sale::where('is_opening_balance', true)->firstOrFail();

        // An opening balance is not goods sold: the line needs no item, even in a trading company.
        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $this->customer->id,
            'date'        => $sale->date->toDateString(),
            'lines'       => [['item_id' => null, 'qty' => 1, 'unit_price' => 25000]],
            'vat_rate'    => 0,
        ]);

        $this->assertMoney(0.00, $this->gl('4000'), 'Sales Revenue after correcting an opening receivable');
        $this->assertMoney(25000.00, $this->gl('1100'));
        $this->assertMoney(-929000.00, $this->gl('3000'));
        $this->assertSame(0, \App\Models\SaleLine::where('sale_id', $sale->id)->count(), 'an opening balance has no invoice lines');
        $this->assertLedgerBalanced();
    }

    /** A normal sale on the same screen still needs an item in a trading company. */
    public function test_normal_sale_still_needs_an_item_in_a_trading_company(): void
    {
        $this->buy($this->supplier, [['item_id' => $this->item->id, 'qty' => 10, 'qty_per_uom' => 1, 'unit_price' => 67]], '2026-11-01', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $this->item->id, 'qty' => 1, 'unit_price' => 90]], '2026-11-02', ['vat_rate' => 0]);

        $this->assertTrue($this->wasRefused('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $this->customer->id,
            'date'        => '2026-11-02',
            'lines'       => [['item_id' => null, 'qty' => 1, 'unit_price' => 90]],
            'vat_rate'    => 0,
        ]));
    }

    /** S3a in a service company (Cairo Business Solutions sells services, so a line without an item is allowed). */
    public function test_editing_opening_customer_balance_in_a_service_company(): void
    {
        $this->company->forceFill(['business_types' => ['service']])->save();
        $sale = Sale::where('is_opening_balance', true)->firstOrFail();

        $this->ok('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $this->customer->id,
            'date'        => $sale->date->toDateString(),
            'lines'       => [['item_id' => null, 'qty' => 1, 'unit_price' => 25000]],
            'vat_rate'    => 0,
        ]);

        $this->assertMoney(0.00, $this->gl('4000'), 'Sales Revenue after correcting an opening receivable');
        $this->assertMoney(-929000.00, $this->gl('3000'), "Owner's Equity after the correction");
    }

    /** S3b: the supplier opening balance is corrected from 37,000 to 35,000 on the Expenses screen. */
    public function test_editing_opening_supplier_balance_does_not_create_an_expense(): void
    {
        $expense = Expense::where('is_opening_balance', true)->firstOrFail();

        $refused = $this->wasRefused('PUT', "/app/expenses/{$expense->id}", [
            'vendor_id'   => $this->supplier->id,
            'category_id' => $expense->category_id,
            'date'        => $expense->date->toDateString(),
            'amount'      => 35000,
        ]);

        $this->assertFalse($refused, 'the correction is saved');
        {
            $pl = $this->reports()->profitAndLoss('2025-01-01', $this->today);
            $this->assertMoney(0.00, $pl['operating_expenses'], 'P&L expenses after correcting an opening payable');
            $this->assertMoney(-933700.00, $this->gl('3000'), "Owner's Equity after the correction");
        }
    }

    /** S3c: opening stock corrected from 1,000 to 900 bags on the Purchases screen. */
    public function test_editing_opening_stock_keeps_it_out_of_payables(): void
    {
        $purchase = InventoryPurchase::where('is_opening_balance', true)->firstOrFail();
        $line     = $purchase->lines()->firstOrFail();

        $refused = $this->wasRefused('PUT', "/app/inventory-purchases/{$purchase->id}", [
            'vendor_id' => $purchase->vendor_id,
            'date'      => $purchase->date->toDateString(),
            'lines'     => [['item_id' => $this->item->id, 'qty' => 900, 'qty_per_uom' => 1, 'unit_price' => 67]],
            'vat_rate'  => 0,
        ]);

        $this->assertFalse($refused, 'the correction is saved');
        {
            // Only the real supplier balance (37,000) may be owed.
            $this->assertMoney(-37000.00, $this->gl('2000'), 'Accounts Payable after correcting opening stock');
            $this->assertMoney(60300.00, $this->gl('1200'));
            // 931,700 - (67,000 - 60,300) = 925,000
            $this->assertMoney(-925000.00, $this->gl('3000'));
        }
    }

    /** S3d: the opening van is renamed on the Equipment screen; its 6,000 opening depreciation must survive. */
    public function test_editing_opening_equipment_keeps_its_accumulated_depreciation(): void
    {
        $van = EquipmentPurchase::where('is_opening_balance', true)->firstOrFail();

        $refused = $this->wasRefused('PUT', "/app/equipment-purchases/{$van->id}", [
            'vendor_id'   => $van->vendor_id,
            'category_id' => $van->category_id,
            'name'        => 'Delivery Van (Toyota)',
            'qty'         => 1,
            'unit_price'  => 30000,
            'date'        => $van->date->toDateString(),
        ]);

        $this->assertFalse($refused, 'the correction is saved');
        {
            $this->assertMoney(-6000.00, $this->gl('1310'), 'Accumulated depreciation after a rename');
            $this->assertMoney(-37000.00, $this->gl('2000'), 'Accounts Payable after a rename');
            $this->assertMoney(6000.00, (float) EquipmentPurchase::find($van->id)->accumulated_depreciation);
        }
    }

    /**
     * S18: opening stock for an item bought by the carton (24 pieces).
     * The wizard asks for "Quantity" and "Cost per unit". The owner types
     * 240 pieces at 12.50 a piece = 3,000.
     */
    public function test_opening_stock_for_a_carton_item(): void
    {
        $this->ok('DELETE', '/app/opening-balance');
        $juice = $this->item('Juice 250ml', 24, 'pc');

        $this->ok('POST', '/app/opening-balance', [
            'opening_date' => '2026-01-01',
            'inventory'    => [['item_id' => $juice->id, 'qty' => 240, 'unit_price' => 12.50]],
        ]);

        $this->assertMoney(3000.00, $this->gl('1200'));
        $ledger = DB::table('inventory_stock_ledger')->where('item_id', $juice->id)->orderByDesc('id')->first();

        // Either the wizard means cartons (10 cartons = 240 pieces at 12.50 each)
        // or pieces (240 at 12.50). Both give 240 pieces worth 3,000.
        $this->assertEqualsWithDelta(240, (float) $ledger->ending_qty, 0.0001, 'pieces in stock');
        $this->assertEqualsWithDelta(12.50, (float) $ledger->average_cost, 0.0001, 'cost per piece');
    }
}
