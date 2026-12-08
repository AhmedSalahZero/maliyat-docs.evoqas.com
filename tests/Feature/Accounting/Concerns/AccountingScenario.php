<?php

namespace Tests\Feature\Accounting\Concerns;

use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Owner;
use App\Models\Sale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\JournalService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Shared setup and checks for the accounting audit tests.
 *
 * Every business step goes through the real HTTP route, the same way
 * a person on the screen does. Expected figures are worked out by
 * hand inside each test, never copied from what the app produced.
 *
 * The clock is frozen and the company is marked as "already caught
 * up today", so the PostDueDepreciation middleware does not post
 * depreciation or recurring expenses on its own in the middle of a
 * test. Tests that need the catch-up call it explicitly.
 */
trait AccountingScenario
{
    protected Company $company;

    protected User $admin;

    protected string $today = '2026-12-07';

    /**
     * @param  list<string>  $businessTypes  service | trading | production
     */
    protected function setUpCompany(array $businessTypes = ['trading'], ?string $today = null): void
    {
        $this->today = $today ?? $this->today;
        $this->travelTo(Carbon::parse($this->today.' 12:00:00'));

        $this->company = Company::factory()->create([
            'currency'       => 'EGP',
            'business_types' => $businessTypes,
            'trial_ends_at'  => null,   // a paid company, like the three real ones
        ]);
        $this->company->forceFill(['depreciation_checked_on' => $this->today])->save();

        $this->admin = User::factory()->companyAdmin($this->company)->create();

        app(JournalService::class)->seedChartOfAccounts($this->company);
        Category::seedDefaults($this->company->id);

        $this->actingAs($this->admin);
    }

    protected function customer(string $name = 'El Nour Stores'): Customer
    {
        return Customer::create(['company_id' => $this->company->id, 'name' => $name]);
    }

    protected function vendor(string $name = 'Delta Supplies'): Vendor
    {
        return Vendor::create(['company_id' => $this->company->id, 'name' => $name]);
    }

    protected function owner(string $name = 'Ahmed Hassan'): Owner
    {
        return Owner::create(['company_id' => $this->company->id, 'name' => $name]);
    }

    protected function item(string $name = 'Rice 5kg Bag', float $qtyPerUom = 1, string $base = 'pc', string $type = 'trading'): Item
    {
        return Item::create([
            'company_id'     => $this->company->id,
            'name'           => $name,
            'type'           => $type,
            'qty_per_uom'    => $qtyPerUom,
            'base_unit_name' => $base,
        ]);
    }

    protected function expenseCategory(string $name = 'Rent'): Category
    {
        return Category::query()->where('company_id', $this->company->id)
            ->where('kind', 'expense')->where('name', $name)->firstOrFail();
    }

    protected function equipmentCategory(string $name = 'Vehicle'): Category
    {
        return Category::query()->where('company_id', $this->company->id)
            ->where('kind', 'equipment')->where('name', $name)->firstOrFail();
    }

    // ── Sending requests ─────────────────────────────────────────

    /**
     * A step that must succeed: no validation error and no flashed
     * "error" (many refusals in this app are flash messages, and the
     * duplicate-submission guard answers with a 302 + flash error).
     */
    protected function ok(string $method, string $url, array $data = []): TestResponse
    {
        Cache::flush();
        $response = $this->{strtolower($method)}($url, $data);
        $response->assertSessionHasNoErrors();
        $response->assertSessionMissing('error');
        $this->assertLessThan(400, $response->getStatusCode(), $method.' '.$url.' was not accepted');
        Cache::flush();

        return $response;
    }

    /**
     * Send a step and report whether the app refused it (validation
     * error, flashed error, 403/404/422). Writes nothing on its own.
     */
    protected function wasRefused(string $method, string $url, array $data = []): bool
    {
        Cache::flush();
        $response = $this->{strtolower($method)}($url, $data);
        Cache::flush();

        $session = $response->baseResponse->getStatusCode() >= 300 && $response->baseResponse->getStatusCode() < 400
            ? session()
            : null;

        return in_array($response->getStatusCode(), [403, 404, 422], true)
            || ($session && ($session->has('errors') || $session->has('error')));
    }

    /**
     * The bank cannot go below zero, so a test that pays by bank and
     * has no opening bank balance gets the money from a partner first.
     */
    protected function fundBank(float $amount, string $date): void
    {
        $this->ok('POST', '/app/owner-transactions', [
            'owner_id' => $this->owner('Bank Funding Partner')->id, 'direction' => 'in', 'category' => 'capital_injection',
            'amount' => $amount, 'method' => 'bank', 'date' => $date,
        ]);
    }

    protected function lastId(string $table): int
    {
        return (int) DB::table($table)->where('company_id', $this->company->id)->max('id');
    }

    protected function sell(array $lines, string $date, array $extra = []): Sale
    {
        $this->ok('POST', '/app/sales', array_merge([
            'customer_id' => $extra['customer_id'] ?? $this->customer()->id,
            'date'        => $date,
            'lines'       => $lines,
            'vat_rate'    => 14,
            'mode'        => 'later',
        ], $extra));

        return Sale::query()->findOrFail($this->lastId('sales'));
    }

    protected function buy(Vendor $vendor, array $lines, string $date, array $extra = []): int
    {
        $this->ok('POST', '/app/inventory-purchases', array_merge([
            'vendor_id' => $vendor->id,
            'date'      => $date,
            'lines'     => $lines,
            'vat_rate'  => 14,
            'mode'      => 'later',
        ], $extra));

        return $this->lastId('inventory_purchases');
    }

    // ── Reading the books ────────────────────────────────────────

    /** Debit minus credit on an account, straight from journal_lines. */
    protected function gl(string $code, ?string $asOf = null): float
    {
        $query = DB::table('journal_lines as l')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('a.company_id', $this->company->id)
            ->where('a.code', $code);

        if ($asOf) {
            $query->where('e.date', '<=', $asOf);
        }

        return round((float) $query->sum(DB::raw('l.debit - l.credit')), 2);
    }

    /** Closing value of every item in the stock ledger. */
    protected function stockLedgerValue(): float
    {
        $total = 0.0;
        $items = DB::table('inventory_stock_ledger')->where('company_id', $this->company->id)->distinct()->pluck('item_id');

        foreach ($items as $itemId) {
            $row = DB::table('inventory_stock_ledger')->where('item_id', $itemId)
                ->orderByDesc('date')->orderByDesc('id')->first();
            $total += (float) $row->ending_value;
        }

        return round($total, 2);
    }

    protected function stockQty(int $itemId): float
    {
        $row = DB::table('inventory_stock_ledger')->where('item_id', $itemId)
            ->orderByDesc('date')->orderByDesc('id')->first();

        return $row ? round((float) $row->ending_qty, 4) : 0.0;
    }

    protected function assertLedgerBalanced(): void
    {
        $bad = DB::table('journal_lines')->where('company_id', $this->company->id)
            ->groupBy('journal_entry_id')
            ->havingRaw('ABS(SUM(debit) - SUM(credit)) > 0.004')
            ->pluck('journal_entry_id');

        $this->assertCount(0, $bad, 'Unbalanced journal entries: '.$bad->implode(', '));
    }

    protected function assertMoney(float $expected, float $actual, string $message = ''): void
    {
        $this->assertSame(
            number_format($expected, 2, '.', ''),
            number_format($actual, 2, '.', ''),
            $message,
        );
    }

    protected function reports(): \App\Services\Reports\ReportDataService
    {
        return app(\App\Services\Reports\ReportDataService::class);
    }
}
