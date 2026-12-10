<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\InventoryPurchase;
use App\Models\Item;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\CustomerCreditService;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// ══════════════════════════════════════════════════════════════════
//  The Home dashboard, the Profit & Loss report and the Cash Flow
//  report must tell the same story.
//
//  They are computed in different places (the dashboard's cash cards
//  use their own fast query; the reports go through ReportDataService),
//  so each can be right on its own and still drift apart over time.
//  The first sign of that, for a real user, is "why does Home say one
//  number and the report say another?".
//
//  Part 1  Home vs Profit & Loss   — sales, cost, expenses, net profit
//  Part 2  Home vs Cash Flow       — opening, in, out, balance
//  Part 3  Cash Flow adds up       — opening cash + every movement
//                                    listed = closing cash, whatever
//                                    dates are chosen
//
//  One realistic year is entered once (through the real screens'
//  endpoints), then every period the Home screen offers — this month,
//  this quarter, this year — is compared against the report for the
//  same dates. "Today" is fixed at 30 Sep 2026 so the periods are
//  always the same.
//
//  Worked by hand (the whole year):
//    sales 750 + 500 + 300 + 125                  = 1,675
//    cost  65 widgets bought at 10                =   650
//    expenses 400 rent + 150 rent                 =   550
//    net profit 1,675 - 650 - 550                 =   475
//    cash  2,000 + 5,000 opening, +750, +200, -400, -600, +300, -150, +125
//                                                 = 7,225
//  Customer credit used on an invoice moves no money, so a 777 credit
//  row sits in the data on purpose and must never show up in cash.
// ══════════════════════════════════════════════════════════════════
class DashboardMatchesReportsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-30 12:00:00');

        $this->company = Company::factory()->create();
        $this->admin   = User::factory()->companyAdmin($this->company)->create(['language' => 'en']);

        app(JournalService::class)->seedChartOfAccounts($this->company);
        Category::seedDefaults($this->company->id);

        $this->actingAs($this->admin);

        $this->enterTheYear();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ── The data ─────────────────────────────────────────────────

    private function submit(string $url, array $data): void
    {
        $this->post($url, $data)->assertSessionHasNoErrors();
        Cache::flush(); // the double-click guard would otherwise swallow look-alike entries
    }

    private function enterTheYear(): void
    {
        $id = $this->company->id;

        $acme     = Customer::create(['company_id' => $id, 'name' => 'Acme']);
        $beta     = Customer::create(['company_id' => $id, 'name' => 'Beta']);
        $supplier = Vendor::create(['company_id' => $id, 'name' => 'Supplier']);
        $widget   = Item::create(['company_id' => $id, 'name' => 'Widget', 'qty_per_uom' => 1, 'base_unit_name' => 'pc']);
        $category = Category::query()->where('company_id', $id)->where('kind', 'expense')->firstOrFail();

        // Starting balances typed in on day one: one before the year,
        // one on its first day. Both are "money already held", never income.
        $this->payment('2025-12-31', 5000, 'in', 'bank', true);
        $this->payment('2026-01-01', 2000, 'in', 'cash', true);

        // Stock: 100 widgets at 10, owed to the supplier.
        $this->submit('/app/inventory-purchases', [
            'vendor_id' => $supplier->id, 'date' => '2026-01-10',
            'lines' => [['item_id' => $widget->id, 'qty' => 100, 'qty_per_uom' => 1, 'unit_price' => 10]],
            'vat_rate' => 0, 'mode' => 'later',
        ]);

        // January: 30 widgets at 25, paid cash.
        $this->submit('/app/sales', [
            'customer_id' => $acme->id, 'date' => '2026-01-20',
            'lines' => [['item_id' => $widget->id, 'qty' => 30, 'unit_price' => 25]],
            'vat_rate' => 0, 'mode' => 'now', 'method' => 'cash',
        ]);

        // March: 20 at 25 on credit, 200 paid by bank; rent 400 cash;
        // 600 paid to the supplier by bank.
        $this->submit('/app/sales', [
            'customer_id' => $beta->id, 'date' => '2026-03-08',
            'lines' => [['item_id' => $widget->id, 'qty' => 20, 'unit_price' => 25]],
            'vat_rate' => 0, 'mode' => 'later',
        ]);
        $this->submit('/app/payments/receive', [
            'sale_id' => Sale::query()->where('customer_id', $beta->id)->firstOrFail()->id,
            'date' => '2026-03-12', 'amount' => 200, 'method' => 'bank',
        ]);
        $this->submit('/app/expenses', [
            'vendor_id' => $supplier->id, 'category_id' => $category->id,
            'date' => '2026-03-10', 'amount' => 400, 'mode' => 'now', 'method' => 'cash',
        ]);
        $this->submit('/app/payments/pay', [
            'payable_type' => 'inventory_purchase',
            'payable_id' => InventoryPurchase::query()->firstOrFail()->id,
            'date' => '2026-03-15', 'amount' => 600, 'method' => 'bank',
        ]);

        // August: 10 at 30, paid cash.
        $this->submit('/app/sales', [
            'customer_id' => $acme->id, 'date' => '2026-08-05',
            'lines' => [['item_id' => $widget->id, 'qty' => 10, 'unit_price' => 30]],
            'vat_rate' => 0, 'mode' => 'now', 'method' => 'cash',
        ]);

        // September: rent 150 cash; 5 at 25 paid cash.
        $this->submit('/app/expenses', [
            'vendor_id' => $supplier->id, 'category_id' => $category->id,
            'date' => '2026-09-10', 'amount' => 150, 'mode' => 'now', 'method' => 'cash',
        ]);
        $this->submit('/app/sales', [
            'customer_id' => $beta->id, 'date' => '2026-09-12',
            'lines' => [['item_id' => $widget->id, 'qty' => 5, 'unit_price' => 25]],
            'vat_rate' => 0, 'mode' => 'now', 'method' => 'cash',
        ]);

        // Customer credit used on an invoice — no money moved.
        $this->payment('2026-09-15', 777, 'in', CustomerCreditService::METHOD);
    }

    private function payment(string $date, float $amount, string $direction, string $method, bool $opening = false): void
    {
        $payment = Payment::create([
            'company_id' => $this->company->id, 'date' => $date, 'amount' => $amount,
            'direction' => $direction, 'method' => $method, 'is_opening_balance' => $opening,
        ]);

        // An opening balance is in the books too, as the Opening Balance
        // screen posts it: the cash box and the bank may not go below
        // zero, so a later bank payment needs the opening bank money.
        if ($opening) {
            app(JournalService::class)->postOpeningBalanceCash($payment);
        }
    }

    // ── Reading the screens ──────────────────────────────────────

    /** @return array<string, mixed> what the Home screen sends to the page */
    private function home(string $period): array
    {
        return $this->get('/app/dashboard?period='.$period)->assertOk()->viewData('page')['props'];
    }

    /** @return array<string, mixed> */
    private function report(string $name, string $from, string $to): array
    {
        return $this->get("/app/reports/{$name}?from={$from}&to={$to}")->assertOk()->viewData('page')['props'];
    }

    /**
     * Every period Home offers, with the dates it is expected to use
     * (today is fixed at 30 Sep 2026).
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function homePeriods(): array
    {
        return [
            'this month'   => ['month', '2026-09-01', '2026-09-30'],
            'this quarter' => ['quarter', '2026-07-01', '2026-09-30'],
            'this year'    => ['year', '2026-01-01', '2026-12-31'],
        ];
    }

    private function assertMoney(float $expected, mixed $actual, string $what = ''): void
    {
        $this->assertEqualsWithDelta($expected, (float) $actual, 0.005, $what);
    }

    // ── Part 1: Home vs Profit & Loss ────────────────────────────

    #[DataProvider('homePeriods')]
    public function test_home_profit_figures_equal_the_profit_and_loss_report(string $period, string $from, string $to): void
    {
        $home = $this->home($period);

        $this->assertSame($from, $home['period_from'], 'Home is not using the dates this test assumes');
        $this->assertSame($to, $home['period_to']);

        $pl = $this->report('profit-loss', $from, $to);

        foreach (['revenue', 'cost_of_goods_sold', 'operating_expenses', 'net_profit'] as $figure) {
            $this->assertMoney($pl[$figure], $home[$figure], "Home \"{$figure}\" differs from the Profit & Loss report ({$period})");
        }
    }

    public function test_the_whole_year_profit_figures_are_the_ones_worked_out_by_hand(): void
    {
        $home = $this->home('year');

        $this->assertMoney(1675, $home['revenue'], 'sales 750 + 500 + 300 + 125');
        $this->assertMoney(650, $home['cost_of_goods_sold'], '65 widgets bought at 10');
        $this->assertMoney(550, $home['operating_expenses'], 'rent 400 + 150');
        $this->assertMoney(475, $home['net_profit'], '1,675 - 650 - 550');
    }

    // ── Part 2: Home vs Cash Flow ────────────────────────────────

    #[DataProvider('homePeriods')]
    public function test_home_cash_figures_equal_the_cash_flow_report(string $period, string $from, string $to): void
    {
        $home = $this->home($period);
        $flow = $this->report('cash-flow', $from, $to);

        $this->assertMoney($flow['beginning_cash'], $home['beginning_cash'], "Opening cash differs ({$period})");
        $this->assertMoney($flow['cash_in'], $home['total_cash_in'], "Cash in differs ({$period})");
        $this->assertMoney($flow['cash_out'], $home['total_cash_out'], "Cash out differs ({$period})");
        $this->assertMoney($flow['net_flow'], $home['net_cash_flow'], "Net cash flow differs ({$period})");

        // Nothing is dated after these periods end, so the money held today
        // is also the money held on the report's last day.
        $this->assertMoney($flow['current_cash'], $home['cash_balance'], "Cash balance differs ({$period})");
    }

    public function test_the_cash_held_today_is_the_amount_worked_out_by_hand(): void
    {
        $this->assertMoney(7225, $this->home('year')['cash_balance'], '7,000 opening + 750 + 200 - 400 - 600 + 300 - 150 + 125');
        $this->assertMoney(7225, $this->report('cash-flow', '2026-01-01', '2026-12-31')['current_cash']);
    }

    public function test_customer_credit_never_counts_as_cash_anywhere(): void
    {
        $home = $this->home('month');
        $flow = $this->report('cash-flow', '2026-09-01', '2026-09-30');

        // September's real cash in is the 125 sale only — not the 777 credit.
        $this->assertMoney(125, $home['total_cash_in']);
        $this->assertMoney(125, $flow['cash_in']);
        $this->assertSame([], collect($flow['movements'])->where('method', CustomerCreditService::METHOD)->all());
    }

    // ── Part 3: opening + movements = closing ────────────────────

    /**
     * Date ranges chosen to be awkward: the whole year, single months,
     * a month with no movement at all, a range that starts before the
     * 31 Dec opening balance, one that ends before most of the year.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function awkwardRanges(): array
    {
        return [
            'whole year'                      => ['2026-01-01', '2026-12-31'],
            'january'                         => ['2026-01-01', '2026-01-31'],
            'march'                           => ['2026-03-01', '2026-03-31'],
            'a month with nothing in it'      => ['2026-02-01', '2026-02-28'],
            'september'                       => ['2026-09-01', '2026-09-30'],
            'starts before the opening day'   => ['2025-12-01', '2026-12-31'],
            'ends early in the year'          => ['2026-01-01', '2026-03-12'],
            'one single day'                  => ['2026-03-15', '2026-03-15'],
        ];
    }

    #[DataProvider('awkwardRanges')]
    public function test_opening_cash_plus_the_listed_movements_equals_closing_cash(string $from, string $to): void
    {
        $flow = $this->report('cash-flow', $from, $to);

        $listed = collect($flow['movements'])->sum(
            fn ($m) => $m['direction'] === 'in' ? (float) $m['amount'] : -(float) $m['amount']
        );

        $this->assertMoney(
            (float) $flow['beginning_cash'] + $listed,
            $flow['current_cash'],
            "Opening cash + the movements listed does not equal closing cash ({$from} to {$to})"
        );

        // The headline cards agree with the list underneath them.
        $this->assertMoney($listed, $flow['cash_in'] - $flow['cash_out'], 'Cash in - cash out is not what the list adds up to');

        $this->assertMoney(
            collect($flow['movements'])->where('direction', 'in')->sum('amount'),
            $flow['cash_in'],
            'Cash in card differs from the "in" rows listed'
        );
        $this->assertMoney(
            collect($flow['movements'])->where('direction', 'out')->sum('amount'),
            $flow['cash_out'],
            'Cash out card differs from the "out" rows listed'
        );

        // ...and with the by-payment-method table.
        $byMethod = collect($flow['by_method']);
        $this->assertMoney($byMethod->where('direction', 'in')->sum('total'), $flow['cash_in'], 'By-method "in" total differs from Cash in');
        $this->assertMoney($byMethod->where('direction', 'out')->sum('total'), $flow['cash_out'], 'By-method "out" total differs from Cash out');
    }

    #[DataProvider('awkwardRanges')]
    public function test_closing_cash_equals_every_payment_up_to_the_end_date(string $from, string $to): void
    {
        $flow = $this->report('cash-flow', $from, $to);

        // The independent check: add up every real payment on or before the
        // last day straight from the payments table, ignoring the report.
        $held = Payment::query()
            ->where('method', '!=', CustomerCreditService::METHOD)
            ->get()
            // An opening balance dated inside the range is part of the starting
            // position, so like everything dated before the range it counts.
            ->filter(fn (Payment $p) => $p->date->toDateString() <= $to)
            ->sum(fn (Payment $p) => $p->direction === 'in' ? (float) $p->amount : -(float) $p->amount);

        $this->assertMoney($held, $flow['current_cash'], "Closing cash is not the sum of every payment up to {$to}");
    }
}
