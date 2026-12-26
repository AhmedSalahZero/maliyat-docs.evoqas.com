<?php

namespace App\Services\Reports;

use App\Models\Account;
use App\Models\Custody;
use App\Models\Customer;
use App\Models\EquipmentPurchase;
use App\Models\Expense;
use App\Models\InternalTransfer;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseLine;
use App\Models\InventoryStockLedger;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Owner;
use App\Models\OwnerTransaction;
use App\Models\Payment;
use App\Models\ProductionLaborCloseout;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterialLine;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SaleReturn;
use App\Models\SaleReturnLine;
use App\Models\Vendor;
use App\Support\FinancialRules;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ReportDataService
//  Location: app/Services/Reports/ReportDataService.php
//
//  Every number shown in a report — on screen (ReportController),
//  in a downloaded Excel file, or in a downloaded PDF (both via
//  ReportExportController) — is computed by ONE of the methods
//  below. Nothing queries Sale/Expense/Payment/etc. a second way
//  anywhere else. That's deliberate: the moment the on-screen table
//  and the exported file each ran their own query, they were free
//  to quietly drift apart (a filter added to one place and not the
//  other, a rounding difference, a forgotten where-clause) — this
//  service exists so that can't happen. Screen and file are always
//  reading the same numbers.
//
//  Profit & Loss, the Trial Balance, and every statement/ledger
//  report are ACCRUAL — read from the general ledger (JournalLine),
//  which is itself posted at invoice/bill/production date throughout
//  the app (see JournalService). Cash movement — what actually came
//  into or left the till/bank — is a separate, genuinely different
//  question, answered by cashFlow() alone.
// ══════════════════════════════════════════════════════════════════
class ReportDataService
{
    /**
     * @return array{0:string,1:string} [from, to] as Y-m-d, defaulting to the current month.
     */
    public function monthRange(?string $from, ?string $to): array
    {
        $fromDate = $from ? Carbon::parse($from) : now()->startOfMonth();
        $toDate   = $to ? Carbon::parse($to) : now()->endOfMonth();

        // Only one end given and it lands past the default other end
        // (e.g. From in December while this month is September):
        // read the range the right way round rather than showing nothing.
        if ($fromDate->gt($toDate)) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        return [$fromDate->toDateString(), $toDate->toDateString()];
    }

    /**
     * Same shape as monthRange(), but defaulting to the current
     * calendar YEAR-to-date instead of the current month. Used by
     * the Trial Balance: an external auditor almost always wants
     * "this year so far", not "everything since the company's very
     * first transaction" nor "just this month" — see trialBalance()
     * for why Opening Balance still carries the full pre-$from
     * history forward regardless of this default.
     *
     * @return array{0:string,1:string} [from, to] as Y-m-d
     */
    public function yearRange(?string $from, ?string $to): array
    {
        $fromDate = $from ? Carbon::parse($from) : now()->startOfYear();
        $toDate   = $to ? Carbon::parse($to) : now();

        if ($fromDate->gt($toDate)) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }

        return [$fromDate->toDateString(), $toDate->toDateString()];
    }

    /**
     * "All Entries" — everything recorded in the period in one
     * chronological list: sales, bills and returns, money received and
     * paid, transfers, custody, owners, production runs and the opening
     * balance. Money that belongs to a record listed on its own row (a
     * custody, an owner transaction, the refund of a return) is not
     * repeated as a payment.
     */
    public function ledger(string $from, string $to): Collection
    {
        $rows = collect();

        Sale::query()->whereBetween('date', [$from, $to])->with(['customer:id,name', 'payments'])->get()
            ->each(fn (Sale $s) => $rows->push([
                'type' => $s->is_opening_balance ? 'opening_balance_receivable' : 'sale',
                'id' => $s->id, 'date' => $s->date->toDateString(),
                'party' => $s->customer?->name, 'amount' => (float) $s->amount,
                'balance' => $s->balance(), 'status' => $this->status($s),
            ]));

        Expense::query()->booked()->whereBetween('date', [$from, $to])->with(['vendor:id,name', 'payments'])->get()
            ->each(fn (Expense $e) => $rows->push([
                'type' => $e->is_opening_balance ? 'opening_balance_payable' : 'expense',
                'id' => $e->id, 'date' => $e->date->toDateString(),
                'party' => $e->vendor?->name, 'amount' => (float) $e->amount,
                'balance' => $e->balance(), 'status' => $this->status($e),
            ]));

        InventoryPurchase::query()->whereBetween('date', [$from, $to])->with(['vendor:id,name', 'payments'])->get()
            ->each(fn (InventoryPurchase $p) => $rows->push([
                'type' => $p->is_opening_balance ? 'opening_balance_inventory' : 'inventory_purchase',
                'id' => $p->id, 'date' => $p->date->toDateString(),
                'party' => $p->vendor?->name, 'amount' => (float) $p->amount,
                'balance' => $p->balance(), 'status' => $this->status($p),
            ]));

        EquipmentPurchase::query()->whereBetween('date', [$from, $to])->with(['vendor:id,name', 'payments'])->get()
            ->each(fn (EquipmentPurchase $p) => $rows->push([
                'type' => $p->is_opening_balance ? 'opening_balance_equipment' : 'equipment_purchase',
                'id' => $p->id, 'date' => $p->date->toDateString(),
                'party' => $p->vendor?->name, 'amount' => (float) $p->amount,
                'balance' => $p->balance(), 'status' => $this->status($p),
            ]));

        // Goods sent back — each is its own dated row (a return a
        // month after the sale is listed in the month it happened).
        SaleReturn::query()->whereBetween('date', [$from, $to])->with('customer:id,name')->get()
            ->each(fn (SaleReturn $r) => $rows->push([
                'type' => 'sale_return',
                'id' => $r->id, 'date' => $r->date->toDateString(),
                'party' => $r->customer?->name, 'amount' => (float) $r->amount,
                'balance' => 0.0, 'status' => 'returned',
            ]));

        PurchaseReturn::query()->whereBetween('date', [$from, $to])->with('vendor:id,name')->get()
            ->each(fn (PurchaseReturn $r) => $rows->push([
                'type' => 'purchase_return',
                'id' => $r->id, 'date' => $r->date->toDateString(),
                'party' => $r->vendor?->name, 'amount' => (float) $r->amount,
                'balance' => 0.0, 'status' => 'returned',
            ]));

        // Rows below only move money or stock: nothing stays owed on them.
        $push = fn (string $type, $model, $date, ?string $party, $amount) => $rows->push([
            'type' => $type, 'id' => $model->id, 'date' => $date->toDateString(),
            'party' => $party, 'amount' => (float) $amount, 'balance' => 0.0, 'status' => null,
        ]);

        Payment::query()->whereBetween('date', [$from, $to])
            ->where(fn ($q) => $q->whereNull('payable_type')
                ->orWhereIn('payable_type', [Sale::class, Expense::class, InventoryPurchase::class, EquipmentPurchase::class]))
            ->with([
                'customer:id,name', 'vendor:id,name',
                'payable' => fn ($morphTo) => $morphTo->morphWith([
                    Sale::class              => ['customer:id,name'],
                    Expense::class           => ['vendor:id,name'],
                    InventoryPurchase::class => ['vendor:id,name'],
                    EquipmentPurchase::class => ['vendor:id,name'],
                ]),
            ])->get()
            ->each(fn (Payment $p) => $push(match (true) {
                $p->is_opening_balance && $p->payable_type === null => $p->method === 'cash' ? 'opening_balance_cash' : 'opening_balance_bank',
                $p->method === \App\Services\CustomerCreditService::METHOD => 'credit_applied',
                $p->direction === 'in' => 'payment_in',
                default => 'payment_out',
            }, $p, $p->date, $this->paymentParty($p), $p->amount));

        InternalTransfer::query()->whereBetween('date', [$from, $to])->get()
            ->each(fn (InternalTransfer $t) => $push('transfer_'.$t->type, $t, $t->date, null, $t->amount));

        Custody::query()->whereBetween('given_at', [$from, $to])->with('holder:id,name')->get()
            ->each(fn (Custody $c) => $push('custody_given', $c, $c->given_at, $c->holder?->name, $c->amount));

        Custody::query()->where('settled', true)->whereBetween('settlement_date', [$from, $to])->with('holder:id,name')->get()
            ->each(fn (Custody $c) => $push('custody_settled', $c, $c->settlement_date, $c->holder?->name, $c->settlement_total));

        OwnerTransaction::query()->whereBetween('date', [$from, $to])->with('owner:id,name')->get()
            ->each(fn (OwnerTransaction $o) => $push('owner_'.$o->direction, $o, $o->date, $o->owner?->name, $o->amount));

        ProductionOrder::query()->whereBetween('date', [$from, $to])->with('item:id,name')->get()
            ->each(fn (ProductionOrder $o) => $push('production_order', $o, $o->date, $o->item?->name, $o->total_cost));

        ProductionLaborCloseout::query()->whereBetween('date', [$from, $to])->get()
            ->each(fn (ProductionLaborCloseout $c) => $push('production_labor_closeout', $c, $c->date, null, $c->amount));

        return $rows->sortByDesc('date')->values();
    }

    /**
     * Who a payment came from or went to. A payment made against a sale
     * or a bill has no customer or supplier of its own, so the record it
     * belongs to is asked.
     */
    private function paymentParty(Payment $payment): ?string
    {
        return $payment->customer?->name
            ?? $payment->vendor?->name
            ?? $payment->payable?->customer?->name
            ?? $payment->payable?->vendor?->name
            ?? $payment->payable?->owner?->name
            ?? $payment->payable?->holder?->name;
    }

    /**
     * Revenue earned vs. expenses incurred, ACCRUAL basis — this is
     * the company's real Income Statement, and it is read straight
     * off the general ledger (JournalLine/JournalEntry/Account), the
     * exact same rows the Trial Balance is built from. That is a
     * deliberate design choice, not just a convenient shortcut:
     *
     *   - Every entry in this system is already posted at the
     *     invoice/bill/production date, never the payment date (see
     *     JournalService — postSaleInvoice(), postExpenseInvoice(),
     *     postCustodySettlement(), postProductionLaborExpense() all
     *     date their entry from the underlying document, not from
     *     any later payment). So reading the ledger for a date range
     *     IS reading accrual activity for that range.
     *   - Opening balances never touch an income or expense account
     *     — the "other side" of every opening-balance entry is
     *     Owner's Equity (see the opening-balance block in
     *     JournalService). Filtering to account type income/expense
     *     therefore excludes them automatically, with no separate
     *     is_opening_balance flag to remember to check.
     *   - Every expense category already has its own ledger account
     *     (JournalService::expenseAccountFor() creates one per
     *     Category, code "EXP-{id}"), and a settled custody debits
     *     that same account on its settlement date. So the category
     *     breakdown below falls out of the same query as the
     *     headline — one source, not two that can quietly drift
     *     apart (which is exactly what the cash-basis version of
     *     this report used to risk).
     *
     * This report used to be cash basis ("income received" / "expenses
     * paid", built from Payment rows) while the rest of the system —
     * revenue recognised at invoice date, expenses recognised at bill
     * date, COGS at sale date — was accrual throughout. That made this
     * one report the odd one out, and its numbers could not be
     * reconciled against the Trial Balance. Cash movement in/out is a
     * genuinely different, still-useful question — it has its own
     * report, see cashFlow() below — but it does not belong here
     * twice.
     */
    public function profitAndLoss(string $from, string $to): array
    {
        $accountTotals = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->whereBetween('journal_entries.date', [$from, $to])
            ->whereIn('accounts.type', ['income', 'expense'])
            ->groupBy('accounts.id', 'accounts.code', 'accounts.name', 'accounts.name_ar', 'accounts.type')
            ->selectRaw('accounts.id, accounts.code, accounts.name, accounts.name_ar, accounts.type,
                SUM(journal_lines.debit) as total_debit, SUM(journal_lines.credit) as total_credit')
            ->get();

        $revenue = 0.0;
        $cogs    = 0.0;
        $expensesByCategory = collect();

        foreach ($accountTotals as $row) {
            $debit  = (float) $row->total_debit;
            $credit = (float) $row->total_credit;

            if ($row->type === 'income') {
                // Income accounts are credit-normal.
                $revenue += $credit - $debit;

                continue;
            }

            // Expense accounts (including Cost of Goods Sold) are
            // debit-normal.
            $net = $debit - $credit;

            if ($row->code === Account::COST_OF_GOODS_SOLD) {
                // Kept apart from the category breakdown so Gross
                // Profit can be shown on its own line — COGS already
                // carries both the per-sale cost (postCostOfGoodsSold())
                // and any production-labor variance
                // (postProductionLaborExpense()), exactly as in the
                // worked example in production-cycle_EN.md §10.
                $cogs += $net;

                continue;
            }

            $expensesByCategory->push((object) [
                'category' => $row->name,
                'category_ar' => $row->name_ar,
                'total'    => round($net, 2),
            ]);
        }

        $expensesByCategory = $expensesByCategory->sortByDesc('total')->values();

        // Summed from the rounded category totals rather than the raw
        // ledger sums, so the headline is exactly what the bars
        // underneath it add up to — not a cent adrift of them.
        $operatingExpenses = round((float) $expensesByCategory->sum('total'), 2);

        $revenue     = round($revenue, 2);
        $cogs        = round($cogs, 2);
        $grossProfit = round($revenue - $cogs, 2);
        $netProfit   = round($grossProfit - $operatingExpenses, 2);

        // Profit actually paid out to owners this period — a
        // separate appropriation line BELOW Net Profit, not a
        // component of it: Net Profit is what the business earned;
        // this is what it then chose to hand out from that. Read
        // straight off OWNER_PROFIT_DISTRIBUTIONS (an equity account,
        // credit-normal) rather than looped in with the income/expense
        // accounts above, since it isn't either of those — see
        // JournalService::postOwnerTransaction().
        $ownersProfitPay = round((float) JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.code', Account::OWNER_PROFIT_DISTRIBUTIONS)
            ->whereBetween('journal_entries.date', [$from, $to])
            ->selectRaw('COALESCE(SUM(journal_lines.debit) - SUM(journal_lines.credit), 0) as net')
            ->value('net'), 2);

        $netProfitAfterOwnersDraw = round($netProfit - $ownersProfitPay, 2);

        // Per-item revenue breakdown — built the same way it always
        // was, straight from the sales invoices themselves. This was
        // already accrual before today's change (it never looked at
        // Payment rows), and sale_lines.line_total sums to exactly
        // the same figure the ledger's Sales Revenue account shows,
        // so it ties to $revenue above.
        $incomeByItem = Sale::query()
            ->whereBetween('sales.date', [$from, $to])
            ->where('sales.is_opening_balance', false)
            ->join('sale_lines', 'sale_lines.sale_id', '=', 'sales.id')
            ->leftJoin('items', 'items.id', '=', 'sale_lines.item_id')
            ->selectRaw("COALESCE(items.name, 'Other') as item, SUM(sale_lines.line_total) as total")
            ->groupBy('item')
            ->get();

        // Goods sent back in the period come off the item they belong
        // to (dated by the RETURN, like the ledger's Sales Revenue), so
        // this breakdown still adds up to the revenue headline.
        $returnedByItem = SaleReturn::query()
            ->whereBetween('sale_returns.date', [$from, $to])
            ->join('sale_return_lines', 'sale_return_lines.sale_return_id', '=', 'sale_returns.id')
            ->leftJoin('items', 'items.id', '=', 'sale_return_lines.item_id')
            ->selectRaw("COALESCE(items.name, 'Other') as item, SUM(sale_return_lines.line_total) as total")
            ->groupBy('item')
            ->pluck('total', 'item');

        $incomeByItem = $incomeByItem
            ->keyBy('item')
            ->map(fn ($row) => (object) ['item' => $row->item, 'total' => (float) $row->total - (float) ($returnedByItem[$row->item] ?? 0)])
            ->union($returnedByItem->reject(fn ($t, $item) => $incomeByItem->contains('item', $item))
                ->map(fn ($t, $item) => (object) ['item' => $item, 'total' => -(float) $t]))
            ->sortByDesc('total')
            ->values();

        // % of total revenue on both breakdowns — read as a standard
        // common-size income statement, revenue = 100%. $revenue == 0
        // (no sales in range at all) would divide by zero, so every
        // row just reads 0% instead — there's nothing to be a
        // percentage OF.
        $percentOf = fn (float $amount) => $revenue > 0 ? round(($amount / $revenue) * 100, 1) : 0.0;

        $incomeByItem = $incomeByItem->map(fn ($row) => (object) [
            'item'  => $row->item,
            'total' => round((float) $row->total, 2),
            'percent_of_revenue' => $percentOf((float) $row->total),
        ]);

        $expensesByCategory = $expensesByCategory->map(fn ($row) => (object) [
            'category' => $row->category,
            'category_ar' => $row->category_ar,
            'total'    => $row->total,
            'percent_of_revenue' => $percentOf((float) $row->total),
        ]);

        // Cost of Goods Sold, broken down by product — Trading and
        // Production companies only (a Service company carries no
        // inventory, so this is always empty for them). Built from
        // the per-line unit_cost MovingAverageCostingService stamps
        // onto each sale line at pricing time, which is the exact
        // number already summed into $cogs above via the ledger. The
        // headline also carries the production labour variance
        // (payroll minus the labour estimated on production runs,
        // JournalService::postProductionLaborExpense()), which
        // belongs to no product, so it gets its own row at the end
        // and the rows add up to the headline (audit F16). A line with no
        // unit_cost yet (sold before this engine existed, or a
        // free-text/service line) contributes nothing here, same as
        // it always contributed nothing to COGS.
        $businessTypes = auth()->user()?->company?->businessTypes() ?? [];
        $showCogsByItem = in_array('trading', $businessTypes, true) || in_array('production', $businessTypes, true);

        $costOfGoodsSoldByItem = collect();

        if ($showCogsByItem) {
            $costOfGoodsSoldByItem = Sale::query()
                ->whereBetween('sales.date', [$from, $to])
                ->where('sales.is_opening_balance', false)
                ->join('sale_lines', 'sale_lines.sale_id', '=', 'sales.id')
                ->leftJoin('items', 'items.id', '=', 'sale_lines.item_id')
                ->whereNotNull('sale_lines.unit_cost')
                // unit_cost is per BASE unit — qty * qty_per_uom
                // converts a Carton-priced line back to the base
                // units it actually cost, same as repriceSaleCogs().
                ->selectRaw("COALESCE(items.name, 'Other') as item, SUM(sale_lines.qty * sale_lines.qty_per_uom * sale_lines.unit_cost) as total")
                ->groupBy('item')
                ->get();

            // The cost of goods that came back is taken off too.
            $returnedCostByItem = SaleReturn::query()
                ->whereBetween('sale_returns.date', [$from, $to])
                ->join('sale_return_lines', 'sale_return_lines.sale_return_id', '=', 'sale_returns.id')
                ->leftJoin('items', 'items.id', '=', 'sale_return_lines.item_id')
                ->whereNotNull('sale_return_lines.unit_cost')
                ->selectRaw("COALESCE(items.name, 'Other') as item, SUM(sale_return_lines.qty * sale_return_lines.qty_per_uom * sale_return_lines.unit_cost) as total")
                ->groupBy('item')
                ->pluck('total', 'item');

            $costOfGoodsSoldByItem = $costOfGoodsSoldByItem
                ->keyBy('item')
                ->map(fn ($row) => (float) $row->total - (float) ($returnedCostByItem[$row->item] ?? 0))
                ->union($returnedCostByItem->reject(fn ($t, $item) => $costOfGoodsSoldByItem->contains('item', $item))->map(fn ($t) => -(float) $t))
                ->map(fn ($total, $item) => (object) [
                    'item'  => $item,
                    'total' => round((float) $total, 2),
                    'percent_of_revenue' => $percentOf((float) $total),
                ])
                ->sortByDesc('total')
                ->values();

            $laborVariance = $this->productionLaborVariance($from, $to);

            if (abs($laborVariance) > FinancialRules::AMOUNT_TOLERANCE) {
                // item null: the page and the export label it.
                $costOfGoodsSoldByItem->push((object) [
                    'item'  => null,
                    'kind'  => 'labor_variance',
                    'total' => $laborVariance,
                    'percent_of_revenue' => $percentOf($laborVariance),
                ]);
            }
        }

        return [
            'from' => $from, 'to' => $to,
            'revenue'              => $revenue,
            'cost_of_goods_sold'   => $cogs,
            'gross_profit'         => $grossProfit,
            'operating_expenses'   => $operatingExpenses,
            'net_profit'           => $netProfit,
            // Appropriation of the period's profit — see the
            // computation above. `net_profit` above is unaffected by
            // either of these; they exist purely as the two extra
            // rows requested below it.
            'owners_profit_pay'              => $ownersProfitPay,
            'owners_profit_pay_percent'      => $percentOf($ownersProfitPay),
            'net_profit_after_owners_draw'   => $netProfitAfterOwnersDraw,
            'net_profit_after_owners_draw_percent' => $percentOf($netProfitAfterOwnersDraw),
            // % of revenue for the summary/total rows themselves —
            // the table's Vue page and its export both need these to
            // render the Total Revenue / Total COGS / Gross Profit /
            // Total Operating Expenses / Net Profit rows inline with
            // everything else, all in the one table (see
            // ProfitAndLoss.vue — this report is a single nested
            // table now, not separate summary cards).
            'revenue_percent'            => $revenue > 0 ? 100.0 : 0.0,
            'cost_of_goods_sold_percent' => $percentOf($cogs),
            'gross_profit_percent'       => $percentOf($grossProfit),
            'operating_expenses_percent' => $percentOf($operatingExpenses),
            'net_profit_percent'         => $percentOf($netProfit),
            'expenses_by_category' => $expensesByCategory,
            'income_by_item'       => $incomeByItem,
            'cost_of_goods_sold_by_item' => $costOfGoodsSoldByItem,
            'show_cost_of_goods_sold_by_item' => $showCogsByItem,
        ];
    }

    /**
     * What payroll ticked "Production Labor" put into Cost of Goods
     * Sold in the period beyond the labour estimated on production
     * runs, less any estimate released with "Close out remaining
     * labor estimate" (negative).
     */
    private function productionLaborVariance(string $from, string $to): float
    {
        return round((float) JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.code', Account::COST_OF_GOODS_SOLD)
            ->whereIn('journal_entries.source_type', [Expense::class, \App\Models\ProductionLaborCloseout::class])
            ->whereBetween('journal_entries.date', [$from, $to])
            ->selectRaw('COALESCE(SUM(journal_lines.debit) - SUM(journal_lines.credit), 0) as net')
            ->value('net'), 2);
    }

    /**
     * @return array{entries: Collection, balance: float}
     */
    public function customerStatement(?Customer $customer, ?string $from = null, ?string $to = null): array
    {
        if (! $customer) {
            return ['entries' => collect(), 'balance' => 0.0, 'opening_balance' => 0.0];
        }

        $entries = collect();

        $customer->sales()->with('payments')->orderBy('date')->get()->each(function (Sale $sale) use (&$entries) {
            $entries->push([
                'date' => $sale->date->toDateString(),
                'type' => $sale->is_opening_balance ? 'opening_balance' : 'sale',
                'ref' => $sale->is_opening_balance ? 'Opening Balance' : 'Sale',
                // The invoice as it reads on paper (subtotal + VAT) —
                // the Debit Withholding Tax the customer keeps back
                // is shown right below as its own credit line, so the
                // statement tells the whole story and the balance is
                // still exactly what the customer really owes.
                'debit' => $sale->grossAmount(), 'credit' => 0,
            ]);

            if ((float) $sale->withholding_amount > 0) {
                $entries->push([
                    'date' => $sale->date->toDateString(),
                    'type' => 'withholding_tax',
                    'ref'  => 'Withholding Tax — Sale',
                    'debit' => 0, 'credit' => (float) $sale->withholding_amount,
                ]);
            }

            foreach ($sale->payments as $payment) {
                // Credit USED on an invoice is not new money: the
                // credit already reduced their balance on the day it
                // was received (the receipt below). Listing it again
                // would count the same money twice (audit 4.6).
                if ($payment->method === \App\Services\CustomerCreditService::METHOD) {
                    continue;
                }

                $entries->push([
                    'date' => $payment->date->toDateString(), 'type' => 'payment',
                    'ref' => 'Payment', 'debit' => 0, 'credit' => (float) $payment->amount,
                ]);
            }
        });

        // Goods sent back. A return reduces what the customer owes by
        // its value (shown like an invoice: subtotal + VAT, with the
        // withholding it reverses on its own line). If they had already
        // paid, money handed back is a debit; credit kept on their
        // account needs no extra line — the balance simply stays in
        // their favour.
        $customer->saleReturns()->orderBy('date')->get()->each(function (SaleReturn $return) use (&$entries) {
            $gross = round((float) $return->amount + (float) $return->withholding_amount, 2);

            $entries->push([
                'date' => $return->date->toDateString(), 'type' => 'sale_return',
                'ref' => 'Sales return', 'debit' => 0, 'credit' => $gross,
            ]);

            if ((float) $return->withholding_amount > 0) {
                $entries->push([
                    'date' => $return->date->toDateString(), 'type' => 'withholding_tax',
                    'ref'  => 'Withholding Tax — Sales return',
                    'debit' => (float) $return->withholding_amount, 'credit' => 0,
                ]);
            }

            if ((float) $return->refund_amount > 0 && ! $return->isCreditRefund()) {
                $entries->push([
                    'date' => $return->date->toDateString(), 'type' => 'refund',
                    'ref' => 'Refund', 'debit' => (float) $return->refund_amount, 'credit' => 0,
                ]);
            }
        });

        // Payments tagged to this customer that settle no invoice.
        //
        // Only a receipt kept as CUSTOMER CREDIT (account 2300) really
        // changes what this customer owes in the ledger, so only that
        // moves the balance here (audit M1). Anything else tagged to
        // them — an older "cash receipt" booked straight to revenue,
        // or money paid out booked as an expense — was settled on the
        // spot and never touched their account. It is still listed so
        // nothing is hidden, but with the same amount in both columns,
        // so the balance stays exactly what the ledger says.
        $customer->standalonePayments()->orderBy('date')->get()
            ->each(function (Payment $payment) use (&$entries) {
                $amount = (float) $payment->amount;
                $isCredit = $payment->direction === 'in' && $payment->is_customer_credit;
                $settledOnSpot = ! $isCredit;

                $entries->push([
                    'date'   => $payment->date->toDateString(),
                    'type'   => $settledOnSpot ? 'settled_on_spot' : 'receipt',
                    'ref'    => $payment->note ?: ($payment->direction === 'in' ? 'Receipt' : 'Refund'),
                    'debit'  => $settledOnSpot ? $amount : 0,
                    'credit' => $amount,
                ]);
            });

        return $this->windowStatement($entries, $from, $to, 'debit', 'credit');
    }

    /**
     * Cut a statement down to a date window without losing the story.
     *
     * A statement filtered by simply dropping everything outside the
     * range would be wrong, not just shorter: a customer who owed
     * 5,000 coming into March and paid 2,000 during March would show
     * a closing balance of -2,000. So everything BEFORE the window is
     * collapsed into a single brought-forward figure, the window's
     * own movements run on top of it, and the closing balance is what
     * they actually owe on the last day of the range. That is how a
     * statement of account is supposed to read, and it is what makes
     * the range usable for "what happened last quarter" without
     * misrepresenting the position.
     *
     * With no range given, the behaviour is exactly what it was
     * before: the whole history, opening at zero.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return array{entries: Collection, balance: float, opening_balance: float}
     */
    private function windowStatement(Collection $entries, ?string $from, ?string $to, string $plus, string $minus): array
    {
        $entries = $entries->sortBy('date')->values();

        $opening = 0.0;

        if ($from) {
            $before  = $entries->filter(fn (array $e) => $e['date'] < $from);
            $opening = round($before->sum($plus) - $before->sum($minus), 2);
            $entries = $entries->reject(fn (array $e) => $e['date'] < $from)->values();
        }

        if ($to) {
            $entries = $entries->reject(fn (array $e) => $e['date'] > $to)->values();
        }

        $running = $opening;
        $entries = $entries->map(function (array $entry) use (&$running, $plus, $minus) {
            $running += $entry[$plus] - $entry[$minus];
            $entry['running_balance'] = round($running, 2);

            return $entry;
        });

        return [
            'entries'         => $entries,
            'balance'         => round($running, 2),
            'opening_balance' => $opening,
        ];
    }

    /**
     * Plain-words name of a bill type for the supplier statement
     * ("Inventory purchase", not "Inventory_purchase #8841"). The
     * internal record number is deliberately NOT shown: it is shared
     * by every company on the system, so it jumps around and means
     * nothing to the person reading the statement.
     */
    private function billLabel(string $label): string
    {
        return ucfirst(str_replace('_', ' ', $label));
    }

    /**
     * @return array{entries: Collection, balance: float, opening_balance: float}
     */
    public function supplierStatement(?Vendor $vendor, ?string $from = null, ?string $to = null): array
    {
        if (! $vendor) {
            return ['entries' => collect(), 'balance' => 0.0, 'opening_balance' => 0.0];
        }

        $entries = collect();

        $addBills = function ($bills, string $label) use (&$entries) {
            foreach ($bills as $bill) {
                $isOpening = (bool) ($bill->is_opening_balance ?? false);
                // Only inventory purchases can carry a Credit
                // Withholding Tax. The bill is shown as it reads on
                // paper (subtotal + VAT) and the withholding we keep
                // back is its own line right below, so the balance is
                // still exactly what we really owe the supplier.
                $withholding = (float) ($bill->withholding_amount ?? 0);
                $gross = $withholding > 0 ? $bill->grossAmount() : (float) $bill->amount;

                $entries->push([
                    'date' => $bill->date->toDateString(),
                    'type' => $isOpening ? 'opening_balance' : $label,
                    'ref' => $isOpening ? 'Opening Balance' : $this->billLabel($label),
                    'debit' => 0, 'credit_owed' => $gross,
                ]);

                if ($withholding > 0) {
                    $entries->push([
                        'date' => $bill->date->toDateString(),
                        'type' => 'withholding_tax',
                        'ref'  => 'Withholding Tax — '.$this->billLabel($label),
                        'debit' => $withholding, 'credit_owed' => 0,
                    ]);
                }

                foreach ($bill->payments as $payment) {
                    $entries->push([
                        'date' => $payment->date->toDateString(), 'type' => 'payment',
                        'ref' => 'Payment', 'debit' => (float) $payment->amount, 'credit_owed' => 0,
                    ]);
                }
            }
        };

        // A recurring occurrence whose date has not come yet is not owed
        // yet (audit F9).
        $addBills($vendor->expenses()->booked()->with('payments')->orderBy('date')->get(), 'expense');
        // Opening stock/equipment was already owned (booked against
        // Owner's Equity) — nothing is owed to anyone for it, so it
        // never belongs on a supplier statement (audit finding 3.3).
        $addBills($vendor->inventoryPurchases()->where('is_opening_balance', false)->with('payments')->orderBy('date')->get(), 'inventory_purchase');
        $addBills($vendor->equipmentPurchases()->where('is_opening_balance', false)->with('payments')->orderBy('date')->get(), 'equipment_purchase');

        // Goods sent back to this supplier: a return reduces what we
        // owe by its value (its withholding on its own line), and money
        // the supplier gives back is shown as a refund. Credit kept
        // with the supplier needs no extra line — the balance simply
        // stays in our favour.
        $vendor->purchaseReturns()->orderBy('date')->get()->each(function (PurchaseReturn $return) use (&$entries) {
            $gross = round((float) $return->amount + (float) $return->withholding_amount, 2);

            $entries->push([
                'date' => $return->date->toDateString(), 'type' => 'purchase_return',
                'ref' => 'Purchase return', 'debit' => $gross, 'credit_owed' => 0,
            ]);

            if ((float) $return->withholding_amount > 0) {
                $entries->push([
                    'date' => $return->date->toDateString(), 'type' => 'withholding_tax',
                    'ref'  => 'Withholding Tax — Purchase return',
                    'debit' => 0, 'credit_owed' => (float) $return->withholding_amount,
                ]);
            }

            if ((float) $return->refund_amount > 0 && ! $return->isCreditRefund()) {
                $entries->push([
                    'date' => $return->date->toDateString(), 'type' => 'refund',
                    'ref' => 'Refund', 'debit' => 0, 'credit_owed' => (float) $return->refund_amount,
                ]);
            }
        });

        // Payments tagged to this supplier that settle no bill. The
        // ledger books these as a cash expense — they never touched
        // Accounts Payable — so they must not change what the
        // statement says is owed (audit M1). They are listed, with
        // the same amount in both columns, so nothing is hidden.
        // (New ones can no longer be created: StorePaymentOutRequest
        // requires a bill when a supplier is named.)
        $vendor->standalonePayments()->orderBy('date')->get()
            ->each(fn (Payment $payment) => $entries->push([
                'date'  => $payment->date->toDateString(),
                'type'  => 'settled_on_spot',
                'ref'   => $payment->note ?: ($payment->direction === 'out' ? 'Payment' : 'Refund'),
                'debit' => (float) $payment->amount,
                'credit_owed' => (float) $payment->amount,
            ]));

        return $this->windowStatement($entries, $from, $to, 'credit_owed', 'debit');
    }

    /**
     * Owner Injection/Withdrawal activity — either the Withdrawals
     * Statement (capital in: capital_injection/repay_withdrawal, and
     * capital out: withdrawal) or the Profit Pay Statement (only
     * profit_distribution rows), for one owner or, with $owner null,
     * every owner at once.
     *
     * Like customerStatement()/supplierStatement(), a range carries a
     * "brought forward" figure: an owner's contributed capital is a
     * running balance that predates any window you might ask for, so
     * everything before $from is summed into opening_balance and the
     * running `balance` continues from it (audit finding M7). With
     * $owner null (every owner combined), a single
     * running balance would mix unrelated owners' equity into one
     * meaningless number, so entries carry the owner's name instead
     * and only the period's totals are returned.
     *
     * @return array{
     *     entries: Collection,
     *     total_in: float, total_out: float, net: float,
     *     opening_balance: float, closing_balance: float,
     *     owner: ?array, running_balance: bool,
     * }
     */
    public function ownerStatement(?Owner $owner, string $type, ?string $from = null, ?string $to = null): array
    {
        $categories = $type === 'profit'
            ? ['profit_distribution']
            : ['capital_injection', 'repay_withdrawal', 'withdrawal'];

        $labels = [
            'capital_injection'   => 'Capital Injection',
            'repay_withdrawal'    => 'Repay Withdrawal',
            'withdrawal'          => 'Withdrawal',
            'profit_distribution' => 'Profit Distribution',
        ];

        $query = OwnerTransaction::query()
            ->with('owner:id,name')
            ->whereIn('category', $categories)
            ->when($owner, fn ($q) => $q->where('owner_id', $owner->id))
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to))
            ->orderBy('date')
            ->orderBy('id');

        // Balance brought forward (audit finding M7): everything this
        // owner put in or took out BEFORE the chosen range, so the
        // running balance inside the range is their true position,
        // not one that starts again from zero on the first day shown.
        $opening = 0.0;

        if ($from) {
            $before = OwnerTransaction::query()
                ->whereIn('category', $categories)
                ->when($owner, fn ($q) => $q->where('owner_id', $owner->id))
                ->whereDate('date', '<', $from)
                ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE 0 END), 0) as total_in")
                ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'out' THEN amount ELSE 0 END), 0) as total_out")
                ->first();

            $opening = round((float) ($before->total_in ?? 0) - (float) ($before->total_out ?? 0), 2);
        }

        $running = $opening;
        $totalIn = 0.0;
        $totalOut = 0.0;

        $entries = $query->get()->map(function (OwnerTransaction $tx) use (&$running, &$totalIn, &$totalOut, $labels) {
            $amountIn  = $tx->direction === 'in' ? (float) $tx->amount : 0.0;
            $amountOut = $tx->direction === 'out' ? (float) $tx->amount : 0.0;

            $totalIn  += $amountIn;
            $totalOut += $amountOut;
            $running  += $amountIn - $amountOut;

            return [
                'date'       => $tx->date->toDateString(),
                'owner'      => $tx->owner?->name,
                'type'       => $tx->category,
                'ref'        => $labels[$tx->category] ?? ucfirst($tx->category),
                'note'       => $tx->note,
                'amount_in'  => round($amountIn, 2),
                'amount_out' => round($amountOut, 2),
                'balance'    => round($running, 2),
            ];
        });

        return [
            'entries'         => $entries,
            'total_in'        => round($totalIn, 2),
            'total_out'       => round($totalOut, 2),
            'net'             => round($totalIn - $totalOut, 2),
            // Brought forward + the range's own movements = where the
            // owner actually stands on the last day shown.
            'opening_balance' => $opening,
            'closing_balance' => round($opening + $totalIn - $totalOut, 2),
            'owner'           => $owner?->only(['id', 'name']),
            // The frontend only shows the running `balance` column
            // when one specific owner is selected — see this method's
            // doc comment for why it's meaningless combined.
            'running_balance' => (bool) $owner,
        ];
    }

    /**
     * Per-item stock levels (quantity + weighted-average value).
     * When $itemId is given, also returns that one item's full
     * activity history — purchases, sales, and Production Order
     * output/consumption — with a running stock balance; this is the
     * drill-down the prototype had (renderInvItemDetail) that the
     * summary-only table dropped, now extended to cover Production.
     *
     * @return array{items: Collection, total_stock_value: float, selected: ?array, history: Collection}
     */
    public function inventoryStatement(?int $itemId = null, ?string $from = null, ?string $to = null): array
    {
        // Quantities (purchased/produced/sold/consumed base units) are
        // plain counts — correct no matter which costing method is
        // used, so they're still read straight from the source
        // tables exactly as before.
        //
        // The COST figures (avg_purchase_cost, stock_value) are NOT
        // computed here anymore. They used to be calculated the same
        // way the legacy Item::averagePurchaseCost() worked — total
        // money ever spent ÷ total units ever bought, never
        // subtracting what had already been sold. That's now removed
        // (see Item.php). This report reads those two figures
        // straight from InventoryStockLedger instead — the same
        // day-by-day moving-average ledger MovingAverageCostingService
        // maintains and actually prices every real sale's Cost of
        // Goods Sold against (see that service's class doc comment).
        // So the number shown here is now, by construction, the same
        // number driving the accounting — not a second, separately
        // -computed guess at it.
        $itemIds = Item::query()->pluck('id');

        $beforeFrom = $from ? $this->dayBefore($from) : null;

        $asOf   = $this->itemStockTotals($itemIds, $to);
        $before = $from ? $this->itemStockTotals($itemIds, $beforeFrom) : null;
        $ledger = $this->latestLedgerRows($itemIds, $to);

        $items = Item::query()
            ->orderBy('name')
            ->get()
            ->map(function (Item $item) use ($asOf, $before, $from, $ledger) {
                $t = $asOf->get($item->id);

                // Goods a customer sent back are stock in; goods sent back
                // to a supplier are stock out.
                $stockIn  = round($t->purchased + $t->produced + $t->sale_returned, 2);
                $stockOut = round($t->sold + $t->consumed + $t->purchase_returned, 2);
                $stock    = round($stockIn - $stockOut, 2);

                // Null when the item has no ledger row yet (never
                // bought, made, or sold as of this date), so the
                // report shows a blank rather than a fabricated zero
                // cost — same rule the old calculation followed.
                $ledgerRow  = $ledger->get($item->id);
                $avgCost    = $ledgerRow ? (float) $ledgerRow->average_cost : null;
                $stockValue = $ledgerRow ? (float) $ledgerRow->ending_value : 0.0;

                $openingStock = 0.0;
                $periodIn     = $stockIn;
                $periodOut    = $stockOut;

                if ($from) {
                    $b = $before->get($item->id);
                    $openingStock = round(($b->purchased + $b->produced + $b->sale_returned) - ($b->sold + $b->consumed + $b->purchase_returned), 2);
                    $periodIn     = round($stockIn - round($b->purchased + $b->produced + $b->sale_returned, 2), 2);
                    $periodOut    = round($stockOut - round($b->sold + $b->consumed + $b->purchase_returned, 2), 2);
                }

                return [
                    'id'                => $item->id,
                    'name'              => $item->name,
                    'total_in_base'     => $stockIn,
                    'total_out_base'    => $stockOut,
                    'current_stock'     => $stock,
                    'opening_stock'     => $openingStock,
                    'period_in_base'    => $periodIn,
                    'period_out_base'   => $periodOut,
                    'avg_purchase_cost' => $avgCost,
                    'stock_value'       => $stockValue,
                    'base_unit_name'    => $item->base_unit_name,
                    // Flags the summary table can badge without the
                    // Vue layer re-deriving thresholds of its own.
                    'is_negative'       => $stock < 0,
                    'is_out_of_stock'   => $stock <= 0 && $stockIn > 0,
                ];
            });

        $selected = null;
        $history  = collect();

        if ($itemId) {
            $item = $items->firstWhere('id', $itemId);

            if ($item) {
                $selected = $item;
                $history  = $this->inventoryItemHistory($itemId, $from, $to);
            }
        }

        return [
            'items'              => $items,
            'total_stock_value'  => round($items->sum('stock_value'), 2),
            'selected'           => $selected,
            'history'            => $history,
        ];
    }

    /**
     * Purchased/produced/sold/consumed base-unit quantities AND cost,
     * for every item id given, optionally only activity on or before
     * $asOf — four grouped queries regardless of how many items are
     * in $itemIds. This is the batch form of exactly what
     * Item::totalPurchasedBase() / totalProducedBase() / totalSoldBase() /
     * totalConsumedInProductionBase() compute one item at a time; see
     * the doc comment on inventoryStatement() for why both exist and
     * what keeps them from drifting apart.
     *
     * @param  \Illuminate\Support\Collection<int, int>  $itemIds
     * @return \Illuminate\Support\Collection<int, object{purchased: float, purchase_cost: float, produced: float, produced_cost: float, sold: float, consumed: float}>
     */
    private function itemStockTotals(Collection $itemIds, ?string $asOf): Collection
    {
        $purchased = InventoryPurchaseLine::query()
            ->whereIn('inventory_purchase_lines.item_id', $itemIds)
            ->join('inventory_purchases', 'inventory_purchases.id', '=', 'inventory_purchase_lines.inventory_purchase_id')
            ->when($asOf, fn ($q) => $q->where('inventory_purchases.date', '<=', $asOf))
            ->groupBy('inventory_purchase_lines.item_id')
            ->selectRaw('inventory_purchase_lines.item_id as item_id,
                SUM(inventory_purchase_lines.qty * inventory_purchase_lines.qty_per_uom) as base,
                SUM(inventory_purchase_lines.line_total) as cost')
            ->get()->keyBy('item_id');

        $produced = ProductionOrder::query()
            ->whereIn('item_id', $itemIds)
            ->when($asOf, fn ($q) => $q->where('date', '<=', $asOf))
            ->groupBy('item_id')
            ->selectRaw('item_id, SUM(qty_produced) as base, SUM(total_cost) as cost')
            ->get()->keyBy('item_id');

        $sold = SaleLine::query()
            ->whereIn('sale_lines.item_id', $itemIds)
            ->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->when($asOf, fn ($q) => $q->where('sales.date', '<=', $asOf))
            ->groupBy('sale_lines.item_id')
            ->selectRaw('sale_lines.item_id as item_id, SUM(sale_lines.qty * sale_lines.qty_per_uom) as base')
            ->get()->keyBy('item_id');

        $consumed = ProductionOrderMaterialLine::query()
            ->whereIn('production_order_material_lines.item_id', $itemIds)
            ->join('production_orders', 'production_orders.id', '=', 'production_order_material_lines.production_order_id')
            ->when($asOf, fn ($q) => $q->where('production_orders.date', '<=', $asOf))
            ->groupBy('production_order_material_lines.item_id')
            ->selectRaw('production_order_material_lines.item_id as item_id, SUM(production_order_material_lines.qty) as base')
            ->get()->keyBy('item_id');

        $saleReturned = SaleReturnLine::query()
            ->whereIn('sale_return_lines.item_id', $itemIds)
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_lines.sale_return_id')
            ->when($asOf, fn ($q) => $q->where('sale_returns.date', '<=', $asOf))
            ->groupBy('sale_return_lines.item_id')
            ->selectRaw('sale_return_lines.item_id as item_id, SUM(sale_return_lines.qty * sale_return_lines.qty_per_uom) as base')
            ->get()->keyBy('item_id');

        $purchaseReturned = PurchaseReturnLine::query()
            ->whereIn('purchase_return_lines.item_id', $itemIds)
            ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_lines.purchase_return_id')
            ->when($asOf, fn ($q) => $q->where('purchase_returns.date', '<=', $asOf))
            ->groupBy('purchase_return_lines.item_id')
            ->selectRaw('purchase_return_lines.item_id as item_id, SUM(purchase_return_lines.qty * purchase_return_lines.qty_per_uom) as base')
            ->get()->keyBy('item_id');

        return $itemIds->mapWithKeys(fn ($id) => [$id => (object) [
            'sale_returned'     => (float) ($saleReturned->get($id)->base ?? 0),
            'purchase_returned' => (float) ($purchaseReturned->get($id)->base ?? 0),
            'purchased'     => (float) ($purchased->get($id)->base ?? 0),
            'purchase_cost' => (float) ($purchased->get($id)->cost ?? 0),
            'produced'      => (float) ($produced->get($id)->base ?? 0),
            'produced_cost' => (float) ($produced->get($id)->cost ?? 0),
            'sold'          => (float) ($sold->get($id)->base ?? 0),
            'consumed'      => (float) ($consumed->get($id)->base ?? 0),
        ]]);
    }

    /**
     * The most recent InventoryStockLedger row on or before $asOf,
     * per item — this item's real moving-average cost and stock
     * value AS OF that date, straight from the same table
     * MovingAverageCostingService maintains and actually prices
     * every sale's Cost of Goods Sold against. An item with no row
     * at all (never bought, made, or sold as of this date) simply
     * has no entry in the returned collection, so callers can tell
     * "genuinely no data yet" apart from "cost happens to be zero".
     *
     * Grouped and reduced in PHP rather than a database-specific
     * "latest row per group" query, since ledger rows are one per
     * item per day WITH movement (not per calendar day), so the
     * result set stays small even for a long-running company.
     *
     * @param  \Illuminate\Support\Collection<int, int>  $itemIds
     * @return \Illuminate\Support\Collection<int, InventoryStockLedger>
     */
    private function latestLedgerRows(Collection $itemIds, ?string $asOf): Collection
    {
        return InventoryStockLedger::query()
            ->whereIn('item_id', $itemIds)
            ->when($asOf, fn ($q) => $q->where('date', '<=', $asOf))
            ->orderBy('date')
            ->get()
            ->groupBy('item_id')
            ->map(fn ($rows) => $rows->last());
    }

    private function dayBefore(string $date): string
    {
        return Carbon::parse($date)->subDay()->toDateString();
    }

    /**
     * One item's full activity — purchases, sales, and (new) Production
     * Order output/consumption — merged into a single chronological
     * ledger with a running stock balance. Every quantity here is in
     * base units so the running total lines up with `current_stock`
     * above; it has to, since both are now built from the same
     * relations on Item (purchaseLines/saleLines/producedBatches/
     * consumedInProduction), not two independently-written queries.
     */
    private function inventoryItemHistory(int $itemId, ?string $from = null, ?string $to = null): Collection
    {
        $purchases = InventoryPurchaseLine::query()
            ->where('inventory_purchase_lines.item_id', $itemId)
            ->join('inventory_purchases', 'inventory_purchases.id', '=', 'inventory_purchase_lines.inventory_purchase_id')
            ->select([
                'inventory_purchases.id as doc_id',
                'inventory_purchases.date as date',
                'inventory_purchase_lines.qty as qty',
                'inventory_purchase_lines.qty_per_uom as qty_per_uom',
                'inventory_purchase_lines.unit_price as unit_price',
            ])
            ->get()
            ->map(function ($row) {
                $qtyPerUom = (float) $row->qty_per_uom ?: 1.0;
                $baseQty   = (float) $row->qty * $qtyPerUom;

                return [
                    'date'          => Carbon::parse($row->date)->toDateString(),
                    'type'          => 'purchase',
                    'ref'           => "Purchase #{$row->doc_id}",
                    'qty'           => $baseQty,
                    'unit_price'    => $qtyPerUom > 0 ? (float) $row->unit_price / $qtyPerUom : (float) $row->unit_price,
                ];
            });

        $sales = SaleLine::query()
            ->where('sale_lines.item_id', $itemId)
            ->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->select([
                'sales.id as doc_id',
                'sales.date as date',
                'sale_lines.qty as qty',
                'sale_lines.qty_per_uom as qty_per_uom',
                'sale_lines.unit_price as unit_price',
            ])
            ->get()
            ->map(function ($row) {
                $qtyPerUom = (float) $row->qty_per_uom ?: 1.0;
                $baseQty   = (float) $row->qty * $qtyPerUom;

                return [
                    'date'       => Carbon::parse($row->date)->toDateString(),
                    'type'       => 'sale',
                    'ref'        => "Sale #{$row->doc_id}",
                    'qty'        => -1 * $baseQty,
                    // Shown per base unit, same as the purchase row
                    // above, so a mixed history of Cartons and kg
                    // reads on one consistent unit price scale.
                    'unit_price' => $qtyPerUom > 0 ? (float) $row->unit_price / $qtyPerUom : (float) $row->unit_price,
                ];
            });

        // NEW — this item made via a Production Order (stock in), at
        // the batch's own unit cost. Only meaningful for a 'product'
        // item; simply empty for anything else.
        $produced = ProductionOrder::query()
            ->where('item_id', $itemId)
            ->select(['id as doc_id', 'date', 'qty_produced', 'unit_cost'])
            ->get()
            ->map(fn ($row) => [
                'date'       => Carbon::parse($row->date)->toDateString(),
                'type'       => 'produced',
                'ref'        => "Production order #{$row->doc_id}",
                'qty'        => (float) $row->qty_produced,
                'unit_price' => (float) $row->unit_cost,
            ]);

        // NEW — this item consumed as a raw material by a Production
        // Order (stock out), at the cost it was actually costed at
        // that day (unit_cost_snapshot — see the migration's note on
        // why this is stored, not recalculated). Only meaningful for
        // a 'raw_material' item.
        $consumed = ProductionOrderMaterialLine::query()
            ->where('production_order_material_lines.item_id', $itemId)
            ->join('production_orders', 'production_orders.id', '=', 'production_order_material_lines.production_order_id')
            ->select([
                'production_orders.id as doc_id',
                'production_orders.date as date',
                'production_order_material_lines.qty as qty',
                'production_order_material_lines.unit_cost_snapshot as unit_price',
            ])
            ->get()
            ->map(fn ($row) => [
                'date'       => Carbon::parse($row->date)->toDateString(),
                'type'       => 'consumed',
                'ref'        => "Production order #{$row->doc_id}",
                'qty'        => -1 * (float) $row->qty,
                'unit_price' => (float) $row->unit_price,
            ]);

        // Goods sent back: a customer's return puts stock back (at the
        // price they paid), a return to a supplier takes it out (at the
        // price we paid). Dated by the return.
        $saleReturns = SaleReturnLine::query()
            ->where('sale_return_lines.item_id', $itemId)
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_lines.sale_return_id')
            ->select(['sale_returns.id as doc_id', 'sale_returns.date as date', 'sale_return_lines.qty as qty',
                'sale_return_lines.qty_per_uom as qty_per_uom', 'sale_return_lines.unit_price as unit_price'])
            ->get()
            ->map(function ($row) {
                $qtyPerUom = (float) $row->qty_per_uom ?: 1.0;

                return [
                    'date'       => Carbon::parse($row->date)->toDateString(),
                    'type'       => 'sale_return',
                    'ref'        => "Sales return #{$row->doc_id}",
                    'qty'        => (float) $row->qty * $qtyPerUom,
                    'unit_price' => (float) $row->unit_price / $qtyPerUom,
                ];
            });

        $purchaseReturns = PurchaseReturnLine::query()
            ->where('purchase_return_lines.item_id', $itemId)
            ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_lines.purchase_return_id')
            ->select(['purchase_returns.id as doc_id', 'purchase_returns.date as date', 'purchase_return_lines.qty as qty',
                'purchase_return_lines.qty_per_uom as qty_per_uom', 'purchase_return_lines.unit_price as unit_price'])
            ->get()
            ->map(function ($row) {
                $qtyPerUom = (float) $row->qty_per_uom ?: 1.0;

                return [
                    'date'       => Carbon::parse($row->date)->toDateString(),
                    'type'       => 'purchase_return',
                    'ref'        => "Purchase return #{$row->doc_id}",
                    'qty'        => -1 * (float) $row->qty * $qtyPerUom,
                    'unit_price' => (float) $row->unit_price / $qtyPerUom,
                ];
            });

        $rows = $purchases->concat($sales)->concat($produced)->concat($consumed)
            ->concat($saleReturns)->concat($purchaseReturns)
            ->sortBy('date')->values();

        // The running stock has to start from what was already on the
        // shelf when the window opened, not from zero — otherwise a
        // drill-down filtered to March would show an item going
        // negative on its first sale of the month even though there
        // was plenty in stock.
        $running = 0.0;

        if ($from) {
            $running = round($rows->filter(fn (array $row) => $row['date'] < $from)->sum('qty'), 2);
            $rows    = $rows->reject(fn (array $row) => $row['date'] < $from)->values();
        }

        if ($to) {
            $rows = $rows->reject(fn (array $row) => $row['date'] > $to)->values();
        }

        return $rows->map(function (array $row) use (&$running) {
            $running += $row['qty'];
            $row['stock_after'] = round($running, 2);

            return $row;
        });
    }

    public function cashFlow(string $from, string $to): array
    {
        // Same reasoning as profitAndLoss() — an opening balance is
        // a starting position, not a cash movement that happened
        // during this period, so it's excluded here throughout.
        // Customer credit used against an invoice (method 'credit')
        // moved no money — the cash arrived when the credit was
        // received — so it never appears in cash figures (audit 4.6).
        $credit = \App\Services\CustomerCreditService::METHOD;

        $byMethod = Payment::query()
            ->whereBetween('date', [$from, $to])
            ->where('is_opening_balance', false)
            ->where('method', '!=', $credit)
            ->selectRaw('method, direction, SUM(amount) as total')
            ->groupBy('method', 'direction')
            ->get();

        $cashIn  = (float) Payment::query()->whereBetween('date', [$from, $to])->where('direction', 'in')->where('is_opening_balance', false)->where('method', '!=', $credit)->sum('amount');
        $cashOut = (float) Payment::query()->whereBetween('date', [$from, $to])->where('direction', 'out')->where('is_opening_balance', false)->where('method', '!=', $credit)->sum('amount');

        // Beginning Cash & Banks — all the money the company held on
        // the From date, before any movement of this period: every
        // payment dated before $from (in minus out, every method —
        // cash, bank, cards, wallets — the same basis as Cash in and
        // Cash out above), INCLUDING the cash and bank balances typed
        // in as the opening balance.
        //
        // An opening balance dated INSIDE the period is a starting
        // position too, not money earned this period (it is left out
        // of Cash in above), so it is counted here — otherwise the
        // equation  Beginning + Cash in - Cash out = Current  would
        // quietly miss it for a company that started inside the range.
        $beginningCash = round((float) Payment::query()
            ->where('method', '!=', $credit)
            ->where(fn ($q) => $q
                ->where('date', '<', $from)
                ->orWhere(fn ($q2) => $q2->where('is_opening_balance', true)->whereBetween('date', [$from, $to])))
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) AS net")
            ->value('net'), 2);

        $movements = Payment::query()
            ->whereBetween('date', [$from, $to])
            ->where('is_opening_balance', false)
            ->where('method', '!=', $credit)
            ->with([
                'customer:id,name',
                'vendor:id,name',
                // A payment recorded against an actual sale/bill
                // never gets its own customer_id/vendor_id filled in
                // (only a true standalone receipt/payment does — see
                // PaymentRecorderService::apply() and
                // PaymentController::storeReceipt()/storePayment()),
                // even though the sale/bill it belongs to always
                // knows its customer or vendor. Falling back to that
                // is what actually fixes "Party" always showing "—"
                // for the vast majority of real payments.
                'payable' => fn ($morphTo) => $morphTo->morphWith([
                    Sale::class              => ['customer:id,name'],
                    Expense::class           => ['vendor:id,name'],
                    InventoryPurchase::class => ['vendor:id,name'],
                    EquipmentPurchase::class => ['vendor:id,name'],
                    OwnerTransaction::class  => ['owner:id,name'],
                    SaleReturn::class        => ['customer:id,name'],
                    PurchaseReturn::class    => ['vendor:id,name'],
                    Custody::class           => ['holder:id,name'],
                ]),
            ])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Payment $p) => [
                'date'      => $p->date->toDateString(),
                'amount'    => (float) $p->amount,
                'method'    => $p->method,
                'direction' => $p->direction,
                'party'     => $this->paymentParty($p) ?? '—',
            ]);

        $currentCash = round($beginningCash + $cashIn - $cashOut, 2);
        $byAccount   = $this->cashByAccount($from, $to);

        return [
            'from' => $from, 'to' => $to,
            // Beginning Cash & Banks + Cash in - Cash out = Current
            // Cash & Banks (the money held on the To date).
            'beginning_cash' => $beginningCash,
            'cash_in'   => $cashIn,
            'cash_out'  => $cashOut,
            'net_flow'  => round($cashIn - $cashOut, 2),
            'current_cash' => $currentCash,
            'by_method' => $byMethod,
            'by_account' => $byAccount,
            // The accounts come from the ledger and the figures above from
            // the payments. They agree unless a payment has no entry in
            // the ledger, and then the report says by how much.
            'account_difference' => round($currentCash - array_sum(array_column($byAccount, 'closing')), 2),
            'movements' => $movements,
        ];
    }

    /**
     * The safe, the bank and the electronic wallet one by one, read from
     * the ledger: what each held on the From date, what came in and went
     * out, what was moved between them, and what each holds on the To
     * date. A corrected entry and its reversal are both left out, so a
     * payment that was edited counts once.
     *
     * An opening balance dated inside the period is opening money here
     * too, the same as Beginning Cash in cashFlow().
     *
     * @return list<array{account: string, opening: float, in: float, out: float, transfers: float, closing: float}>
     */
    private function cashByAccount(string $from, string $to): array
    {
        $opening  = '(journal_entries.date < ? OR COALESCE(payments.is_opening_balance, 0) = 1)';
        $transfer = 'journal_entries.source_type = ?';
        $sum      = fn (string $when, string $what) => "COALESCE(SUM(CASE WHEN {$when} THEN {$what} ELSE 0 END), 0)";

        $rows = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->leftJoin('payments', fn ($join) => $join
                ->on('payments.id', '=', 'journal_entries.source_id')
                ->where('journal_entries.source_type', Payment::class))
            ->whereIn('accounts.code', [Account::CASH, Account::BANK, Account::WALLET])
            ->where('journal_entries.date', '<=', $to)
            ->whereNull('journal_entries.reverses_id')
            ->whereNotExists(fn ($q) => $q->from('journal_entries as reversals')
                ->whereColumn('reversals.reverses_id', 'journal_entries.id'))
            ->groupBy('accounts.code')
            ->selectRaw('accounts.code,'
                .$sum($opening, 'journal_lines.debit - journal_lines.credit').' AS opening,'
                .$sum("NOT {$opening} AND {$transfer}", 'journal_lines.debit - journal_lines.credit').' AS transfers,'
                .$sum("NOT {$opening} AND NOT {$transfer}", 'journal_lines.debit').' AS money_in,'
                .$sum("NOT {$opening} AND NOT {$transfer}", 'journal_lines.credit').' AS money_out',
                [$from, $from, InternalTransfer::class, $from, InternalTransfer::class, $from, InternalTransfer::class])
            ->get()
            ->keyBy('code');

        return collect(['cash' => Account::CASH, 'bank' => Account::BANK, 'wallet' => Account::WALLET])
            ->map(function (string $code, string $account) use ($rows) {
                $row       = $rows->get($code);
                $opening   = round((float) $row?->opening, 2);
                $in        = round((float) $row?->money_in, 2);
                $out       = round((float) $row?->money_out, 2);
                $transfers = round((float) $row?->transfers, 2);

                return [
                    'account' => $account, 'opening' => $opening, 'in' => $in, 'out' => $out,
                    'transfers' => $transfers, 'closing' => round($opening + $in - $out + $transfers, 2),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Trial Balance — every account's Opening Balance, this period's
     * Total Debit / Total Credit movement, and the resulting End
     * Balance, for the auditor.
     *
     * Opening Balance is NOT "zero" or "skipped" — it's everything
     * ever posted strictly before $from, netted per account. That
     * matters for balance-sheet accounts (cash, bank, customers,
     * suppliers, inventory, equipment, equity): their real balance
     * is cumulative since day one, so a customer who owed 10,000
     * before $from and paid 3,000 during the period must still show
     * an End Balance of 7,000 owed — not 3,000. Filtering those
     * accounts to the period alone (i.e. dropping Opening Balance)
     * would show a number that doesn't match reality and would
     * mislead an auditor rather than help them.
     *
     * Revenue/expense accounts get the same treatment for
     * consistency, even though in a system with formal year-end
     * closing entries their Opening Balance would normally be zero.
     * This app never posts closing entries (see JournalService), so
     * their Opening Balance is genuinely "everything before $from"
     * too — which is what makes End Balance = Opening + this
     * period's movement always hold, for every account, without
     * exception.
     *
     * @return array{
     *   from: string, to: string, rows: Collection,
     *   total_opening_debit: float, total_opening_credit: float,
     *   total_period_debit: float, total_period_credit: float,
     *   total_closing_debit: float, total_closing_credit: float,
     *   is_balanced: bool,
     * }
     */
    public function trialBalance(string $from, string $to): array
    {
        $sumsByAccount = function (?string $before, ?array $between) {
            $query = JournalLine::query()
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id');

            if ($before !== null) {
                $query->where('journal_entries.date', '<', $before);
            }
            if ($between !== null) {
                $query->whereBetween('journal_entries.date', $between);
            }

            return $query
                ->groupBy('journal_lines.account_id')
                ->selectRaw('journal_lines.account_id, SUM(journal_lines.debit) as total_debit, SUM(journal_lines.credit) as total_credit')
                ->get()
                ->keyBy('account_id');
        };

        // Everything strictly before $from, netted — this account's
        // real balance walking into the period.
        $opening = $sumsByAccount($from, null);

        // Just this period's movement — this is "Total Debit" /
        // "Total Credit" on screen.
        $period = $sumsByAccount(null, [$from, $to]);

        $accountIds = $opening->keys()->merge($period->keys())->unique();

        $rows = Account::query()
            ->whereIn('id', $accountIds)
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($opening, $period) {
                $openingNet = round(
                    (float) ($opening[$account->id]->total_debit ?? 0)
                    - (float) ($opening[$account->id]->total_credit ?? 0),
                    2
                );

                $periodDebit  = round((float) ($period[$account->id]->total_debit ?? 0), 2);
                $periodCredit = round((float) ($period[$account->id]->total_credit ?? 0), 2);

                $closingNet = round($openingNet + $periodDebit - $periodCredit, 2);

                return [
                    'code'    => $account->code,
                    'name'    => $account->name,
                    'name_ar' => $account->name_ar,
                    'type'    => $account->type,

                    // Net, shown on whichever side it actually falls —
                    // same reasoning as the old single-date version:
                    // don't force an abnormal balance onto its
                    // "textbook" side, show it where it really is.
                    'opening_debit'  => $openingNet > 0 ? $openingNet : 0.0,
                    'opening_credit' => $openingNet < 0 ? -$openingNet : 0.0,

                    'period_debit'  => $periodDebit,
                    'period_credit' => $periodCredit,

                    'closing_debit'  => $closingNet > 0 ? $closingNet : 0.0,
                    'closing_credit' => $closingNet < 0 ? -$closingNet : 0.0,
                ];
            })
            // Drop accounts with no activity at all in any column —
            // an account that had a balance before $from, moved
            // during the period, or still carries a balance after,
            // stays; a truly untouched account doesn't clutter the
            // report.
            ->filter(fn (array $r) => $r['opening_debit'] || $r['opening_credit']
                || $r['period_debit'] || $r['period_credit']
                || $r['closing_debit'] || $r['closing_credit'])
            ->values();

        return [
            'from' => $from,
            'to'   => $to,
            'rows' => $rows,

            'total_opening_debit'  => round((float) $rows->sum('opening_debit'), 2),
            'total_opening_credit' => round((float) $rows->sum('opening_credit'), 2),
            'total_period_debit'   => round((float) $rows->sum('period_debit'), 2),
            'total_period_credit'  => round((float) $rows->sum('period_credit'), 2),
            'total_closing_debit'  => round((float) $rows->sum('closing_debit'), 2),
            'total_closing_credit' => round((float) $rows->sum('closing_credit'), 2),

            // Every real journal entry balances (debit = credit), so
            // opening, period and closing each balance on their own —
            // checking closing is enough to catch any real problem.
            'is_balanced' => FinancialRules::amountsEqual((float) $rows->sum('closing_debit'), (float) $rows->sum('closing_credit')),
        ];
    }

    /**
     * Balance Sheet — Assets, Liabilities, and Equity as of a single
     * date. Same audience/shape convention as the Trial Balance
     * above: real account names/codes, not simplified language,
     * because this is written for the auditor.
     *
     * The one tricky part: this app never posts formal year-end
     * "closing entries" — Income and Expense accounts just
     * accumulate forever (see JournalService's opening-balance doc
     * comment, and trialBalance()'s doc comment for the same point).
     * That means Retained Earnings (account 3900) sits at zero
     * forever; it's never actually the thing that makes
     * Assets = Liabilities + Equity hold.
     *
     * So this method computes Net Profit itself — every Income
     * account minus every Expense account, from day one through
     * $asOf — and shows it as its own line inside Equity. That's
     * exactly what "closing the year into Retained Earnings" would
     * have produced anyway, just computed live instead of posted and
     * stored — see the earlier decision not to build a year-end
     * closing feature, since the live query is fast enough that
     * there's nothing closing would have bought except this number,
     * and this number is just as correct computed on the fly.
     *
     * @return array{
     *   as_of: string,
     *   assets: Collection, liabilities: Collection, equity: Collection,
     *   net_profit_to_date: float,
     *   total_assets: float, total_liabilities: float, total_equity: float,
     *   is_balanced: bool,
     * }
     */
    public function balanceSheet(string $asOf): array
    {
        $sums = JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.date', '<=', $asOf)
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, SUM(journal_lines.debit) as total_debit, SUM(journal_lines.credit) as total_credit')
            ->get()
            ->keyBy('account_id');

        $accounts = Account::query()
            ->whereIn('id', $sums->keys())
            ->orderBy('code')
            ->get()
            ->map(function (Account $account) use ($sums) {
                $debit  = (float) ($sums[$account->id]->total_debit ?? 0);
                $credit = (float) ($sums[$account->id]->total_credit ?? 0);

                // Each type's own "normal" direction — asset/expense
                // shown positive when net debit, liability/equity/
                // income shown positive when net credit. Unlike the
                // Trial Balance (which deliberately shows whichever
                // side a balance actually falls on, abnormal or not),
                // a Balance Sheet has no second column to put an
                // abnormal balance in — a liability that ended up net
                // debit (overpaid) is still shown under Liabilities,
                // just as a negative number, exactly as any real
                // balance sheet would.
                $balance = $account->isDebitNormal()
                    ? round($debit - $credit, 2)
                    : round($credit - $debit, 2);

                return [
                    'code'    => $account->code,
                    'name'    => $account->name,
                    'name_ar' => $account->name_ar,
                    'type'    => $account->type,
                    'balance' => $balance,
                ];
            });

        $noActivity = fn (array $a) => $a['balance'] == 0.0;

        $assets      = $accounts->where('type', 'asset')->reject($noActivity)->values();
        $liabilities = $accounts->where('type', 'liability')->reject($noActivity)->values();
        $equity      = $accounts->where('type', 'equity')->reject($noActivity)->values();

        $netProfit = round(
            (float) $accounts->where('type', 'income')->sum('balance')
            - (float) $accounts->where('type', 'expense')->sum('balance'),
            2
        );

        $totalAssets      = round((float) $assets->sum('balance'), 2);
        $totalLiabilities = round((float) $liabilities->sum('balance'), 2);
        $totalEquity      = round((float) $equity->sum('balance') + $netProfit, 2);

        return [
            'as_of' => $asOf,

            'assets'      => $assets,
            'liabilities' => $liabilities,
            'equity'      => $equity,

            'net_profit_to_date' => $netProfit,

            'total_assets'      => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'total_equity'      => $totalEquity,

            'is_balanced' => FinancialRules::amountsEqual($totalAssets, $totalLiabilities + $totalEquity),
        ];
    }

    /**
     * Journal — every posted entry in a date range with its lines,
     * for the auditor to trace any figure on the Trial Balance back
     * to the transaction(s) that produced it. Reversed/reversing
     * entries are included (they're real, dated postings) so the
     * journal always reconciles to the Trial Balance above.
     */
    public function journalReport(string $from, string $to): Collection
    {
        return JournalEntry::query()
            ->whereBetween('date', [$from, $to])
            ->with('lines.account:id,code,name,name_ar')
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->map(fn (JournalEntry $entry) => [
                'id'   => $entry->id,
                'date' => $entry->date->toDateString(),
                'memo' => $entry->memo,
                'is_reversal' => (bool) $entry->reverses_id,
                'lines' => $entry->lines->map(fn (JournalLine $line) => [
                    'account_code' => $line->account->code,
                    'account_name' => $line->account->name,
                    'account_name_ar' => $line->account->name_ar,
                    'debit'  => (float) $line->debit,
                    'credit' => (float) $line->credit,
                ])->values(),
            ]);
    }

    /**
     * Account Statement — one account's movements in a date range:
     * Opening Balance, every posting (Debit / Credit, with a running
     * balance and the customer / supplier it was about), and End
     * Balance. Meant for the company's auditor (External Audit tab).
     *
     * It reads the same posted journal lines as trialBalance(), with
     * the same rules (opening = everything strictly before $from,
     * netted; end = opening + debits - credits), so for any account
     * the four figures here equal that account's row on the Trial
     * Balance. ExternalAuditAccountStatementTest asserts exactly that.
     *
     * Balances are shown on the side they really fall on (Debit or
     * Credit), never forced onto the account's "textbook" side.
     *
     * @return array{
     *     account: array<string, mixed>, from: string, to: string,
     *     opening_debit: float, opening_credit: float,
     *     total_debit: float, total_credit: float,
     *     closing_debit: float, closing_credit: float,
     *     opening_amount: float, opening_side: ?string,
     *     closing_amount: float, closing_side: ?string,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function accountStatement(Account $account, string $from, string $to): array
    {
        $lines = fn () => JournalLine::query()
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_id', $account->id);

        $before = $lines()
            ->where('journal_entries.date', '<', $from)
            ->selectRaw('COALESCE(SUM(journal_lines.debit), 0) as total_debit, COALESCE(SUM(journal_lines.credit), 0) as total_credit')
            ->first();

        $openingNet = round((float) $before->total_debit - (float) $before->total_credit, 2);

        $movements = $lines()
            ->whereBetween('journal_entries.date', [$from, $to])
            ->orderBy('journal_entries.date')
            ->orderBy('journal_entries.id')
            ->orderBy('journal_lines.id')
            ->get([
                'journal_lines.id as line_id', 'journal_lines.debit', 'journal_lines.credit',
                'journal_entries.date', 'journal_entries.memo', 'journal_entries.reverses_id',
                'journal_entries.source_type', 'journal_entries.source_id',
            ]);

        $parties = $this->journalParties($movements);

        $side = fn (float $net): ?string => $net > 0 ? 'debit' : ($net < 0 ? 'credit' : null);

        $running = $openingNet;
        $totalDebit = 0.0;
        $totalCredit = 0.0;

        $rows = $movements->map(function ($m) use (&$running, &$totalDebit, &$totalCredit, $parties, $side) {
            $debit  = round((float) $m->debit, 2);
            $credit = round((float) $m->credit, 2);

            $running = round($running + $debit - $credit, 2);
            $totalDebit += $debit;
            $totalCredit += $credit;

            return [
                'date'          => substr((string) $m->date, 0, 10),
                'memo'          => $m->memo,
                'party'         => $parties["{$m->source_type}:{$m->source_id}"] ?? null,
                'is_reversal'   => (bool) $m->reverses_id,
                'debit'         => $debit,
                'credit'        => $credit,
                'balance_amount' => abs($running),
                'balance_side'  => $side($running),
            ];
        })->values()->all();

        $totalDebit  = round($totalDebit, 2);
        $totalCredit = round($totalCredit, 2);
        $closingNet  = round($openingNet + $totalDebit - $totalCredit, 2);

        return [
            'account' => [
                'id' => $account->id, 'code' => $account->code,
                'name' => $account->name, 'name_ar' => $account->name_ar, 'type' => $account->type,
            ],
            'from' => $from,
            'to'   => $to,

            'opening_debit'  => $openingNet > 0 ? $openingNet : 0.0,
            'opening_credit' => $openingNet < 0 ? -$openingNet : 0.0,
            'opening_amount' => abs($openingNet),
            'opening_side'   => $side($openingNet),

            'total_debit'  => $totalDebit,
            'total_credit' => $totalCredit,

            'closing_debit'  => $closingNet > 0 ? $closingNet : 0.0,
            'closing_credit' => $closingNet < 0 ? -$closingNet : 0.0,
            'closing_amount' => abs($closingNet),
            'closing_side'   => $side($closingNet),

            'rows' => $rows,
        ];
    }

    /**
     * Who each posting was about — the customer or supplier behind
     * the document (sale, bill, payment, ...) that produced a journal
     * entry. Loaded one query per document type for the whole list,
     * never one per row.
     *
     * @param  Collection<int, object>  $movements  rows with source_type / source_id
     * @return array<string, string>  "SourceClass:id" => name; absent when there is nobody to name
     */
    private function journalParties(Collection $movements): array
    {
        $byType = $movements
            ->filter(fn ($m) => $m->source_type && $m->source_id)
            ->groupBy('source_type')
            ->map(fn ($group) => $group->pluck('source_id')->unique()->values()->all());

        $names = [];
        $put = function (string $type, int $id, ?string $name) use (&$names) {
            if ($name !== null && $name !== '') {
                $names["{$type}:{$id}"] = $name;
            }
        };

        foreach ($byType as $type => $ids) {
            switch ($type) {
                case Sale::class:
                    Sale::with('customer:id,name')->whereIn('id', $ids)->get()
                        ->each(fn (Sale $s) => $put($type, $s->id, $s->customer?->name));
                    break;

                case SaleReturn::class:
                    SaleReturn::with('customer:id,name')->whereIn('id', $ids)->get()
                        ->each(fn (SaleReturn $r) => $put($type, $r->id, $r->customer?->name));
                    break;

                case PurchaseReturn::class:
                    PurchaseReturn::with('vendor:id,name')->whereIn('id', $ids)->get()
                        ->each(fn (PurchaseReturn $r) => $put($type, $r->id, $r->vendor?->name));
                    break;

                case Expense::class:
                case InventoryPurchase::class:
                case EquipmentPurchase::class:
                    $type::with('vendor:id,name')->whereIn('id', $ids)->get()
                        ->each(fn ($b) => $put($type, $b->id, $b->vendor?->name));
                    break;

                case Payment::class:
                    Payment::with([
                        'customer:id,name',
                        'vendor:id,name',
                        'payable' => fn (MorphTo $morph) => $morph->morphWith([
                            Sale::class              => ['customer:id,name'],
                            Expense::class           => ['vendor:id,name'],
                            InventoryPurchase::class => ['vendor:id,name'],
                            EquipmentPurchase::class => ['vendor:id,name'],
                            SaleReturn::class        => ['customer:id,name'],
                            PurchaseReturn::class    => ['vendor:id,name'],
                        ]),
                    ])->whereIn('id', $ids)->get()->each(function (Payment $p) use ($put, $type) {
                        $payable = $p->payable;

                        $name = match (true) {
                            $payable instanceof Sale, $payable instanceof SaleReturn => $payable->customer?->name,
                            $payable !== null        => $payable->vendor?->name,
                            default                  => null,
                        };

                        // A receipt / payment with no document behind
                        // it is tagged straight to the party.
                        $put($type, $p->id, $name ?? $p->customer?->name ?? $p->vendor?->name);
                    });
                    break;

                case OwnerTransaction::class:
                    OwnerTransaction::with('owner:id,name')->whereIn('id', $ids)->get()
                        ->each(fn ($tx) => $put($type, $tx->id, $tx->owner?->name));
                    break;

                case Custody::class:
                    Custody::with('holder:id,name')->whereIn('id', $ids)->get()
                        ->each(fn ($c) => $put($type, $c->id, $c->holder?->name));
                    break;
            }
        }

        return $names;
    }

    /**
     * @param  Sale|Expense|InventoryPurchase|EquipmentPurchase  $record
     */
    private function status($record): string
    {
        if ($record->isPaid()) {
            return 'paid';
        }

        return $record->paidAmount() > 0 ? 'partial' : 'unpaid';
    }
}
