<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Company;
use App\Services\CompanyLock;
use App\Services\MovingAverageCostingService;
use App\Support\FinancialRules;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — RecalculateSupplierReturnCosts
//  Location: app/Console/Commands/RecalculateSupplierReturnCosts.php
//
//  `php artisan accounting:recalculate-supplier-return-costs [--company=] [--apply]`
//
//  Since December 2026 goods sent back to a supplier leave the stock
//  before that day's average cost is worked out (see
//  MovingAverageCostingService). Costs stored before that still follow
//  the old order. This works them out again, per item, from its first
//  supplier return on.
//
//  Without --apply nothing is saved: each company is recalculated in a
//  transaction that is rolled back, so the list shown is what --apply
//  would really change. Run it right after the deploy: any later change
//  with an old date recalculates that item with the new order anyway.
//
//  A company with an old production run that cannot be posted again
//  (one that carries "other costs", see postProductionOrder()) is left
//  as it is and listed. A company that fails is rolled back and listed,
//  and the others carry on.
//
//  Runs without a signed-in user, so every query here names its company.
// ══════════════════════════════════════════════════════════════════
class RecalculateSupplierReturnCosts extends Command
{
    protected $signature = 'accounting:recalculate-supplier-return-costs
        {--company= : Only this company id}
        {--apply : Save the new costs (default: only show the differences)}';

    protected $description = 'Recalculate old costs with supplier returns taken out before the day is averaged';

    public function __construct(
        private readonly MovingAverageCostingService $costing,
        private readonly CompanyLock $companyLock,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        $runs = [];
        $notDone = 0;

        $this->info($apply ? 'Saving the new costs.' : 'Showing the differences only. Add --apply to save them.');

        $companies = Company::query()
            ->when($this->option('company'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('id')
            ->get();

        foreach ($companies as $company) {
            $companyId = (int) $company->id;
            $items = $this->itemsWithSupplierReturns($companyId);

            if ($items->isEmpty()) {
                continue;
            }

            if ($this->hasRunWithOtherCosts($companyId)) {
                $notDone++;
                $this->warn("Company {$companyId} ({$company->name}) left as it is: an old production run has other costs and cannot be posted again.");

                continue;
            }

            try {
                [[$before, $runsBefore], [$after, $runsAfter]] = $this->recalculate($companyId, $items, $apply);
            } catch (\Throwable $e) {
                $notDone++;
                $this->error("Company {$companyId} ({$company->name}) left as it is: {$e->getMessage()}");
                Log::error('accounting:recalculate-supplier-return-costs failed for a company', ['company_id' => $companyId, 'error' => $e->getMessage()]);

                continue;
            }

            foreach ($after->keys()->merge($before->keys())->unique()->sort() as $month) {
                $old = (float) ($before[$month] ?? 0);
                $new = (float) ($after[$month] ?? 0);

                if (abs($new - $old) > FinancialRules::AMOUNT_TOLERANCE) {
                    $rows[] = [$companyId, $company->name, $month, number_format($old, 2), number_format($new, 2), number_format($old - $new, 2)];
                }
            }

            foreach ($runsAfter as $id => $run) {
                $old = (float) ($runsBefore[$id]->total_cost ?? 0);
                $new = (float) $run->total_cost;

                if (abs($new - $old) > FinancialRules::AMOUNT_TOLERANCE) {
                    $runs[] = [$companyId, $company->name, $id, $run->item, substr((string) $run->date, 0, 10), number_format($old, 2), number_format($new, 2)];
                }
            }
        }

        if ($rows !== []) {
            $this->table(['Company', 'Name', 'Month', 'Cost of goods sold before', 'After', 'Profit change'], $rows);
        }

        // A run whose product is not sold yet changes no month above, only
        // the value of what it made.
        if ($runs !== []) {
            $this->table(['Company', 'Name', 'Production run', 'Product', 'Date', 'Cost before', 'After'], $runs);
        }

        if ($rows === [] && $runs === []) {
            $this->info('No change in the cost of goods sold or in production runs.');
            $this->line('The average cost shown for an item on a return day can still change.');
        }

        if ($apply && ($rows !== [] || $runs !== [])) {
            Log::info('accounting:recalculate-supplier-return-costs saved', ['rows' => $rows, 'production_runs' => $runs]);
        }

        return $notDone === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return Collection<int, string> item id => date of its first supplier return */
    private function itemsWithSupplierReturns(int $companyId): Collection
    {
        return DB::table('purchase_return_lines')
            ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_lines.purchase_return_id')
            ->where('purchase_returns.company_id', $companyId)
            ->whereNotNull('purchase_return_lines.item_id')
            ->groupBy('purchase_return_lines.item_id')
            ->selectRaw('purchase_return_lines.item_id, MIN(purchase_returns.date) AS first_return')
            ->orderBy('first_return')
            ->pluck('first_return', 'item_id');
    }

    private function hasRunWithOtherCosts(int $companyId): bool
    {
        return DB::table('production_orders')
            ->where('company_id', $companyId)
            ->where('other_cost_total', '>', 0)
            ->exists();
    }

    /**
     * @param  Collection<int, string>  $items
     * @return array{0: array{0: Collection<string, float>, 1: Collection<int, object>}, 1: array{0: Collection<string, float>, 1: Collection<int, object>}}
     *         cost of goods sold per month and the production runs, before and after
     */
    private function recalculate(int $companyId, Collection $items, bool $apply): array
    {
        DB::beginTransaction();

        try {
            $result = $this->companyLock->run($companyId, function () use ($companyId, $items) {
                $before = [$this->costByMonth($companyId), $this->productionRuns($companyId)];

                foreach ($items as $itemId => $firstReturn) {
                    $this->costing->onItemMovementChanged($companyId, (int) $itemId, substr((string) $firstReturn, 0, 10));
                }

                return [$before, [$this->costByMonth($companyId), $this->productionRuns($companyId)]];
            });
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $apply ? DB::commit() : DB::rollBack();

        return $result;
    }

    /** @return Collection<int, object> run id => product, date and total cost */
    private function productionRuns(int $companyId): Collection
    {
        return DB::table('production_orders')
            ->leftJoin('items', 'items.id', '=', 'production_orders.item_id')
            ->where('production_orders.company_id', $companyId)
            ->orderBy('production_orders.id')
            ->get(['production_orders.id', 'items.name as item', 'production_orders.date', 'production_orders.total_cost'])
            ->keyBy('id');
    }

    /** @return Collection<string, float> 'YYYY-MM' => cost of goods sold */
    private function costByMonth(int $companyId): Collection
    {
        return DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.company_id', $companyId)
            ->where('accounts.company_id', $companyId)
            ->where('accounts.code', Account::COST_OF_GOODS_SOLD)
            ->groupBy(DB::raw("DATE_FORMAT(journal_entries.date, '%Y-%m')"))
            ->selectRaw("DATE_FORMAT(journal_entries.date, '%Y-%m') AS month, SUM(journal_lines.debit - journal_lines.credit) AS cost")
            ->pluck('cost', 'month')
            ->map(fn ($cost) => round((float) $cost, 2));
    }
}
