<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Company;
use App\Models\Sale;
use App\Services\SaleOverpaymentService;
use App\Support\FinancialRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — RepairAuditFindings
//  Location: app/Console/Commands/RepairAuditFindings.php
//
//  `php artisan accounting:repair-audit-findings [--apply]`
//
//  One-off repair of the data the December 2026 accounting audit found
//  wrong. Without --apply it only reports what it would do.
//
//  Repaired:
//    R1 (F3) A sale whose payments add up to more than it now asks for
//       (it was corrected down after it was paid). The extra becomes
//       the customer's credit, or is handed back for a walk-in sale
//       (the shared Cash Customer), through SaleOverpaymentService,
//       the same code the Sales screen now uses.
//
//  Reported only, left as they are by decision (2026-12-08):
//    - a cash box, a bank or a wallet below zero: the real payment method of
//      the old payments is not known, so only the company can correct
//      them;
//    - sales whose posted cost is a cent away from their lines (F13),
//      and production runs whose material cost is a cent away from
//      their lines (F14).
//
//  Each company is repaired in its own transaction. A company that
//  fails is rolled back and reported, and the others carry on; the
//  command always ends with exit code 0 so a deploy is never stopped
//  by it (it runs from a migration). Running it again finds nothing
//  left to repair.
//
//  Runs without a signed-in user, so the company scope on the models
//  is off: every query here names its company.
// ══════════════════════════════════════════════════════════════════
class RepairAuditFindings extends Command
{
    protected $signature = 'accounting:repair-audit-findings {--apply : Write the repairs (default: report only)}';

    protected $description = 'Repair the data the December 2026 accounting audit found wrong (overpaid sales); report what is left by decision';

    public function __construct(
        private readonly SaleOverpaymentService $overpayments,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $log = ['started_at' => now()->toIso8601String(), 'apply' => $apply, 'repaired' => [], 'failed' => [], 'left' => []];

        $this->info($apply ? 'Repairing.' : 'Report only (dry run). Add --apply to write.');

        foreach (Company::query()->orderBy('id')->get() as $company) {
            $companyId = (int) $company->id;
            $overpaid = $this->overpaidSales($companyId);

            foreach ($overpaid as $sale) {
                $this->line(sprintf('R1 company %d sale %d: paid %.2f more than it asks for', $companyId, $sale->id, $this->overpayments->overpaidBy($sale)));
            }

            if ($apply && $overpaid->isNotEmpty()) {
                try {
                    $changes = DB::transaction(fn () => $overpaid
                        ->mapWithKeys(fn (Sale $sale) => [$sale->id => $this->overpayments->settle($sale)])
                        ->all());

                    $log['repaired'][] = ['company_id' => $companyId, 'sales' => $changes];
                } catch (\Throwable $e) {
                    $log['failed'][] = ['company_id' => $companyId, 'error' => $e->getMessage()];
                    $this->error("Company {$companyId} was not repaired: {$e->getMessage()}");
                    Log::error('accounting:repair-audit-findings failed for a company', ['company_id' => $companyId, 'error' => $e->getMessage()]);
                }
            }

            $left = $this->leftByDecision($companyId);

            if ($left !== []) {
                $log['left'][] = ['company_id' => $companyId] + $left;
                $this->line("Left by decision, company {$companyId}: ".json_encode($left));
            }
        }

        if ($apply && ($log['repaired'] !== [] || $log['failed'] !== [])) {
            $path = 'repairs/audit-findings-'.now()->format('Ymd-His').'.json';
            Storage::disk('local')->put($path, json_encode($log, JSON_PRETTY_PRINT));
            $this->info('Log written to '.Storage::disk('local')->path($path));
        }

        $this->info(sprintf('Done. Repaired %d compan%s, %d failed.', count($log['repaired']), count($log['repaired']) === 1 ? 'y' : 'ies', count($log['failed'])));

        return self::SUCCESS;
    }

    /** @return \Illuminate\Support\Collection<int, Sale> */
    private function overpaidSales(int $companyId): \Illuminate\Support\Collection
    {
        return Sale::query()
            ->where('sales.company_id', $companyId)
            ->whereNotNull('sales.customer_id')
            ->whereRaw(
                '(SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.payable_type = ? AND p.payable_id = sales.id) > sales.amount - COALESCE(sales.returns_applied, 0) + ?',
                [Sale::class, FinancialRules::AMOUNT_TOLERANCE]
            )
            ->orderBy('sales.id')
            ->get();
    }

    /** @return array<string, mixed> */
    private function leftByDecision(int $companyId): array
    {
        $left = [];

        // None of the cash box, the bank and the wallet may be below zero from now on;
        // money already missing is for the company to explain, not for a repair.
        foreach ([Account::CASH => 'negative_cash_box', Account::BANK => 'negative_bank', Account::WALLET => 'negative_wallet'] as $code => $label) {
            $balance = round((float) DB::table('journal_lines')
                ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
                ->where('accounts.company_id', $companyId)
                ->where('accounts.code', $code)
                ->sum(DB::raw('journal_lines.debit - journal_lines.credit')), 2);

            if ($balance < -FinancialRules::AMOUNT_TOLERANCE) {
                $left[$label] = $balance;
            }
        }

        $salesOffByCents = DB::select(
            "SELECT s.id,
                    (SELECT COALESCE(SUM(l.debit - l.credit), 0) FROM journal_lines l
                       JOIN journal_entries e ON e.id = l.journal_entry_id
                       JOIN accounts a ON a.id = l.account_id
                      WHERE a.code = ? AND e.source_type = ? AND e.source_id = s.id) AS posted,
                    (SELECT COALESCE(SUM(ROUND(sl.qty * COALESCE(sl.qty_per_uom, 1) * sl.unit_cost, 2)), 0)
                       FROM sale_lines sl WHERE sl.sale_id = s.id AND sl.unit_cost IS NOT NULL) AS from_lines
               FROM sales s
              WHERE s.company_id = ? AND s.is_opening_balance = 0",
            [Account::COST_OF_GOODS_SOLD, Sale::class, $companyId]
        );
        $salesOffByCents = collect($salesOffByCents)->filter(fn ($r) => abs((float) $r->posted - (float) $r->from_lines) > FinancialRules::AMOUNT_TOLERANCE);

        if ($salesOffByCents->isNotEmpty()) {
            $left['sales_cost_differs_from_lines'] = [
                'count' => $salesOffByCents->count(),
                'total' => round((float) $salesOffByCents->sum(fn ($r) => (float) $r->posted - (float) $r->from_lines), 2),
            ];
        }

        $runs = DB::select(
            'SELECT p.id, p.material_cost - (SELECT COALESCE(SUM(m.line_total), 0) FROM production_order_material_lines m WHERE m.production_order_id = p.id) AS diff
               FROM production_orders p WHERE p.company_id = ?',
            [$companyId]
        );
        $runs = collect($runs)->filter(fn ($r) => abs((float) $r->diff) > FinancialRules::AMOUNT_TOLERANCE);

        if ($runs->isNotEmpty()) {
            $left['production_material_cost_differs_from_lines'] = [
                'count' => $runs->count(),
                'total' => round((float) $runs->sum(fn ($r) => (float) $r->diff), 2),
            ];
        }

        return $left;
    }
}
