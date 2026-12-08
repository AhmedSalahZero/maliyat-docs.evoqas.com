<?php

namespace Tests\Feature\Accounting;

use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Owner;
use App\Models\PaymentChannel;
use App\Models\Sale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Accounting\Concerns\AccountingScenario;
use Tests\TestCase;

/**
 * S21: a user of Nile Star sends ids that belong to Al-Ahram.
 * S22: an employee (not the company admin) edits and deletes.
 * S23: an invoice from a closed month is edited after its report was handed over.
 */
class TenantAndPermissionTest extends TestCase
{
    use AccountingScenario;
    use RefreshDatabase;

    /** @var array<string, int> */
    private array $other = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCompany(['trading', 'production']);

        // Al-Ahram, the other company on the same server.
        $ahram = Company::factory()->create(['business_types' => ['trading', 'production'], 'trial_ends_at' => null]);
        app(JournalService::class)->seedChartOfAccounts($ahram);
        Category::seedDefaults($ahram->id);
        $ahramAdmin = User::factory()->companyAdmin($ahram)->create();

        $this->actingAs($ahramAdmin);
        $item = Item::create(['company_id' => $ahram->id, 'name' => 'Beech Wood Sheet', 'type' => 'trading', 'qty_per_uom' => 1, 'base_unit_name' => 'Sheet']);
        $raw  = Item::create(['company_id' => $ahram->id, 'name' => 'Fabric', 'type' => 'raw_material', 'qty_per_uom' => 1, 'base_unit_name' => 'Sqm']);
        $vendor = Vendor::create(['company_id' => $ahram->id, 'name' => 'El Sallab Timber']);
        $customer = Customer::create(['company_id' => $ahram->id, 'name' => 'Ahram Customer']);
        $this->ok('POST', '/app/inventory-purchases', ['vendor_id' => $vendor->id, 'date' => '2026-11-01', 'lines' => [['item_id' => $item->id, 'qty' => 50, 'qty_per_uom' => 1, 'unit_price' => 85]], 'vat_rate' => 0, 'mode' => 'later']);
        $this->ok('POST', '/app/sales', ['customer_id' => $customer->id, 'date' => '2026-11-02', 'lines' => [['item_id' => $item->id, 'qty' => 5, 'unit_price' => 120]], 'vat_rate' => 0, 'mode' => 'later']);
        $this->ok('POST', '/app/expenses', ['vendor_id' => $vendor->id, 'category_id' => Category::where('company_id', $ahram->id)->where('kind', 'expense')->value('id'), 'date' => '2026-11-03', 'amount' => 500, 'mode' => 'later']);

        $this->other = [
            'company'     => $ahram->id,
            'item'        => $item->id,
            'raw'         => $raw->id,
            'vendor'      => $vendor->id,
            'customer'    => $customer->id,
            'sale'        => (int) Sale::where('company_id', $ahram->id)->value('id'),
            'purchase'    => (int) DB::table('inventory_purchases')->where('company_id', $ahram->id)->value('id'),
            'expense'     => (int) DB::table('expenses')->where('company_id', $ahram->id)->value('id'),
            'category'    => (int) Category::where('company_id', $ahram->id)->where('kind', 'expense')->value('id'),
            'equipment_category' => (int) Category::where('company_id', $ahram->id)->where('kind', 'equipment')->value('id'),
            'channel'     => (int) PaymentChannel::create(['company_id' => $ahram->id, 'name' => 'CIB Account'])->id,
            'owner'       => (int) Owner::create(['company_id' => $ahram->id, 'name' => 'Ahram Owner'])->id,
        ];

        $this->actingAs($this->admin);
    }

    private function ahramLedgerSnapshot(): string
    {
        return md5(json_encode(DB::table('journal_lines')->where('company_id', $this->other['company'])->orderBy('id')->get(['id', 'account_id', 'debit', 'credit'])));
    }

    public function test_ids_from_another_company_are_refused_everywhere(): void
    {
        $o   = $this->other;
        $mine = [
            'customer' => $this->customer()->id,
            'vendor'   => $this->vendor()->id,
            'item'     => $this->item('Cooking Oil 1L')->id,
        ];
        $this->buy(Vendor::find($mine['vendor']), [['item_id' => $mine['item'], 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $before = $this->ahramLedgerSnapshot();
        $myLines = DB::table('journal_lines')->where('company_id', $this->company->id)->count();

        $attempts = [
            'sale to their customer'       => ['POST', '/app/sales', ['customer_id' => $o['customer'], 'date' => '2026-11-05', 'lines' => [['item_id' => $mine['item'], 'qty' => 1, 'unit_price' => 70]], 'vat_rate' => 0, 'mode' => 'later']],
            'sale of their item'           => ['POST', '/app/sales', ['customer_id' => $mine['customer'], 'date' => '2026-11-05', 'lines' => [['item_id' => $o['item'], 'qty' => 1, 'unit_price' => 70]], 'vat_rate' => 0, 'mode' => 'later']],
            'sale paid to their channel'   => ['POST', '/app/sales', ['customer_id' => $mine['customer'], 'date' => '2026-11-05', 'lines' => [['item_id' => $mine['item'], 'qty' => 1, 'unit_price' => 70]], 'vat_rate' => 0, 'mode' => 'now', 'method' => 'bank', 'payment_channel_id' => $o['channel']]],
            'purchase from their vendor'   => ['POST', '/app/inventory-purchases', ['vendor_id' => $o['vendor'], 'date' => '2026-11-05', 'lines' => [['item_id' => $mine['item'], 'qty' => 1, 'qty_per_uom' => 1, 'unit_price' => 50]], 'vat_rate' => 0, 'mode' => 'later']],
            'receipt on their sale'        => ['POST', '/app/payments/receive', ['sale_id' => $o['sale'], 'date' => '2026-11-05', 'amount' => 100, 'method' => 'cash']],
            'credit to their customer'     => ['POST', '/app/payments/receive', ['customer_id' => $o['customer'], 'date' => '2026-11-05', 'amount' => 100, 'method' => 'cash']],
            'payment on their bill'        => ['POST', '/app/payments/pay', ['payable_type' => 'inventory_purchase', 'payable_id' => $o['purchase'], 'date' => '2026-11-05', 'amount' => 100, 'method' => 'bank']],
            'payment on their expense'     => ['POST', '/app/payments/pay', ['payable_type' => 'expense', 'payable_id' => $o['expense'], 'date' => '2026-11-05', 'amount' => 100, 'method' => 'bank']],
            'expense in their category'    => ['POST', '/app/expenses', ['vendor_id' => $mine['vendor'], 'category_id' => $o['category'], 'date' => '2026-11-05', 'amount' => 100, 'mode' => 'later']],
            'equipment in their category'  => ['POST', '/app/equipment-purchases', ['vendor_id' => $mine['vendor'], 'category_id' => $o['equipment_category'], 'name' => 'Van', 'qty' => 1, 'unit_price' => 1000, 'date' => '2026-11-05', 'mode' => 'later']],
            'custody to their vendor'      => ['POST', '/app/custodies', ['holder_id' => $o['vendor'], 'amount' => 100, 'method' => 'bank', 'given_at' => '2026-11-05']],
            'owner draw by their owner'    => ['POST', '/app/owner-transactions', ['owner_id' => $o['owner'], 'direction' => 'out', 'category' => 'withdrawal', 'amount' => 100, 'method' => 'bank', 'date' => '2026-11-05']],
            'production from their raw'    => ['POST', '/app/production-orders', ['item_id' => $mine['item'], 'date' => '2026-11-05', 'qty_produced' => 1, 'materials' => [['item_id' => $o['raw'], 'qty' => 1]], 'labor_cost' => 0]],
            'opening balance for their customer' => ['POST', '/app/opening-balance', ['opening_date' => '2026-01-01', 'customers' => [['customer_id' => $o['customer'], 'amount' => 100]]]],
            'edit their sale'              => ['PUT', "/app/sales/{$o['sale']}", ['customer_id' => $mine['customer'], 'date' => '2026-11-02', 'lines' => [['item_id' => $mine['item'], 'qty' => 1, 'unit_price' => 1]], 'vat_rate' => 0]],
            'delete their sale'            => ['DELETE', "/app/sales/{$o['sale']}", []],
            'delete their bill'            => ['DELETE', "/app/inventory-purchases/{$o['purchase']}", []],
        ];

        $accepted = [];
        foreach ($attempts as $label => [$method, $url, $data]) {
            if (! $this->wasRefused($method, $url, $data)) {
                $accepted[] = $label;
            }
        }

        $this->assertSame([], $accepted, 'accepted with another company\'s ids');
        $this->assertSame($before, $this->ahramLedgerSnapshot(), "Al-Ahram's ledger changed");
        $this->assertSame($myLines, DB::table('journal_lines')->where('company_id', $this->company->id)->count(), 'a refused request still wrote to our ledger');
    }

    /** S22: an employee may enter and edit, but deletes are for the admin only. */
    public function test_employee_cannot_delete_financial_records(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $purchase = $this->buy($this->vendor(), [['item_id' => $item->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 70]], '2026-11-05', ['mode' => 'now', 'method' => 'cash']);
        $payment = DB::table('payments')->where('payable_type', Sale::class)->where('payable_id', $sale->id)->value('id');

        $this->actingAs(User::factory()->employee($this->company)->create());

        $accepted = [];
        foreach (["/app/sales/{$sale->id}", "/app/payments/$payment", "/app/inventory-purchases/$purchase"] as $url) {
            if (! $this->wasRefused('DELETE', $url)) {
                $accepted[] = $url;
            }
        }
        $this->assertSame([], $accepted, 'employee deleted');
        $this->assertSame(1, Sale::where('id', $sale->id)->count());
    }

    /**
     * S23: there is no period lock. November's books were handed over on
     * 1 December; on 7 December a November invoice is changed. This test
     * records the behaviour; the report lists it as a missing feature.
     */
    public function test_closed_month_can_still_be_changed(): void
    {
        $item = $this->item('Cooking Oil 1L');
        $this->buy($this->vendor(), [['item_id' => $item->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 50]], '2026-11-01', ['vat_rate' => 0]);
        $customer = $this->customer();
        $sale = $this->sell([['item_id' => $item->id, 'qty' => 10, 'unit_price' => 70]], '2026-11-05', ['customer_id' => $customer->id]);
        $handedOver = $this->reports()->profitAndLoss('2026-11-01', '2026-11-30')['revenue'];

        $changed = ! $this->wasRefused('PUT', "/app/sales/{$sale->id}", [
            'customer_id' => $customer->id, 'date' => '2026-11-05',
            'lines' => [['item_id' => $item->id, 'qty' => 10, 'unit_price' => 90]], 'vat_rate' => 14,
        ]);

        $now = $this->reports()->profitAndLoss('2026-11-01', '2026-11-30')['revenue'];
        $this->assertTrue($changed);
        $this->assertMoney(700.00, $handedOver);
        $this->assertMoney(900.00, $now, 'November revenue after the edit: the report already handed over is no longer true');
    }
}
