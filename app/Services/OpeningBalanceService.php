<?php

namespace App\Services;

use App\Models\Category;
use App\Models\EquipmentPurchase;
use App\Models\Expense;
use App\Models\InventoryPurchase;
use App\Models\InventoryPurchaseLine;
use App\Models\Item;
use App\Models\OpeningBalance;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\Vendor;
use App\Services\MovingAverageCostingService;
use App\Services\StockTimeline;
use App\Support\FinancialRules;
use Illuminate\Support\Facades\DB;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — OpeningBalanceService
//  Location: app/Services/OpeningBalanceService.php
//
//  Everything the Opening Balance wizard needs, in one place:
//    - data()   → what to show the wizard (posted or still draft).
//    - submit() → validated input in, real records + journal
//                 entries out, all in one transaction.
//    - reset()  → undoes every opening-balance record for a company
//                 exactly the way each screen already deletes its
//                 own records (reverse the journal entry, delete
//                 child rows, delete the row) — so the owner can
//                 redo the whole thing from scratch if the first
//                 attempt had mistakes, without a second, separate
//                 "editing" system having to be built and kept in
//                 sync with the real one.
//
//  Every asset/liability line's OTHER side is Owner's Equity — see
//  JournalService's "Opening balances" section for why. Cash/Bank/
//  Customers/Suppliers/Inventory/Equipment don't need to add up to
//  anything themselves; Owner's Equity is what makes the whole set
//  balance, exactly as a real accountant would open a new company's
//  books.
// ══════════════════════════════════════════════════════════════════
class OpeningBalanceService
{
    // Vendor used only for the referential-integrity requirement
    // that InventoryPurchase/EquipmentPurchase always have a
    // vendor_id — never shown to the user, never picked by them.
    private const SYSTEM_VENDOR_NAME = Vendor::SYSTEM_OPENING_NAME;

    // Category used only so Expense's required category_id has
    // something to point at. Doesn't drive any journal posting —
    // postOpeningBalancePayable() ignores it entirely.
    private const SYSTEM_EXPENSE_CATEGORY_NAME = Category::SYSTEM_OPENING_NAME;

    public function __construct(
        private readonly JournalService $journal,
        private readonly MovingAverageCostingService $costing,
    ) {}

    /**
     * What the wizard screen needs: the header (draft or posted),
     * and — only once posted — the actual lines that were entered,
     * read back from the real Sale/Expense/InventoryPurchase/
     * EquipmentPurchase/Payment rows (there is no separate copy of
     * this data anywhere, so it can never drift from what's on the
     * statements).
     */
    public function data(int $companyId): array
    {
        $header = OpeningBalance::query()->firstOrNew(
            ['company_id' => $companyId],
            ['opening_date' => now()->toDateString(), 'status' => 'draft']
        );

        if (! $header->isPosted()) {
            return ['header' => $this->headerArray($header), 'lines' => null];
        }

        $customers = Sale::query()
            ->where('is_opening_balance', true)
            ->with('customer:id,name')
            ->get()
            ->map(fn (Sale $s) => [
                'id' => $s->id, 'customer_id' => $s->customer_id,
                'customer_name' => $s->customer?->name, 'amount' => (float) $s->amount,
            ]);

        $suppliers = Expense::query()
            ->where('is_opening_balance', true)
            ->with('vendor:id,name')
            ->get()
            ->map(fn (Expense $e) => [
                'id' => $e->id, 'vendor_id' => $e->vendor_id,
                'vendor_name' => $e->vendor?->name, 'amount' => (float) $e->amount,
            ]);

        $inventory = InventoryPurchaseLine::query()
            ->whereHas('inventoryPurchase', fn ($q) => $q->where('is_opening_balance', true))
            ->with('item:id,name')
            ->get()
            ->map(fn (InventoryPurchaseLine $line) => [
                'id' => $line->id, 'item_id' => $line->item_id,
                'item_name' => $line->item?->name, 'qty' => (float) $line->qty,
                'unit_price' => (float) $line->unit_price, 'line_total' => (float) $line->line_total,
            ]);

        $equipment = EquipmentPurchase::query()
            ->where('is_opening_balance', true)
            ->with('category:id,name')
            ->get()
            ->map(fn (EquipmentPurchase $p) => [
                'id' => $p->id, 'name' => $p->name, 'category_id' => $p->category_id,
                'category_name' => $p->category?->name, 'amount' => (float) $p->amount,
                'date' => $p->date->toDateString(),
            ]);

        return [
            'header' => $this->headerArray($header),
            'lines' => [
                'customers' => $customers,
                'suppliers' => $suppliers,
                'inventory' => $inventory,
                'equipment' => $equipment,
            ],
        ];
    }

    /**
     * @param  array{
     *     opening_date: string,
     *     cash_amount: float, bank_amount: float,
     *     customers: list<array{customer_id:int, amount:float}>,
     *     suppliers: list<array{vendor_id:int, amount:float}>,
     *     inventory: list<array{item_id:int, qty:float, unit_price:float}>,
     *     equipment: list<array{name:string, category_id:int, amount:float, date:string}>,
     * }  $data
     */
    public function submit(int $companyId, array $data): OpeningBalance
    {
        $header = OpeningBalance::query()->where('company_id', $companyId)->first();

        if ($header?->isPosted()) {
            throw new \RuntimeException('Opening balance already posted for this company.');
        }

        return DB::transaction(function () use ($companyId, $data) {
            $date = $data['opening_date'];

            $header = OpeningBalance::query()->updateOrCreate(
                ['company_id' => $companyId],
                [
                    'opening_date' => $date,
                    'cash_amount'  => $data['cash_amount'] ?? 0,
                    'bank_amount'  => $data['bank_amount'] ?? 0,
                    'status'       => 'posted',
                    'posted_at'    => now(),
                    'posted_by'    => auth()->id(),
                ]
            );

            // ── Cash & Bank ──────────────────────────────────────
            foreach ([['cash', $data['cash_amount'] ?? 0], ['bank', $data['bank_amount'] ?? 0]] as [$method, $amount]) {
                if ((float) $amount <= 0) {
                    continue;
                }

                $payment = Payment::create([
                    'company_id' => $companyId,
                    'date' => $date, 'amount' => $amount, 'method' => $method,
                    'direction' => 'in', 'note' => 'Opening balance',
                    'is_opening_balance' => true,
                ]);

                $this->journal->postOpeningBalanceCash($payment);
            }

            // ── Customers who owe money ──────────────────────────
            foreach ($data['customers'] ?? [] as $row) {
                if ((float) ($row['amount'] ?? 0) <= 0) {
                    continue;
                }

                $sale = Sale::create([
                    'company_id' => $companyId, 'customer_id' => $row['customer_id'],
                    'date' => $date, 'subtotal' => $row['amount'], 'vat_rate' => 0,
                    'vat_amount' => 0, 'amount' => $row['amount'],
                    'is_opening_balance' => true,
                ]);

                $this->journal->postOpeningBalanceReceivable($sale);
            }

            // ── Suppliers still owed money ────────────────────────
            $expenseCategory = $this->systemExpenseCategory($companyId);

            foreach ($data['suppliers'] ?? [] as $row) {
                if ((float) ($row['amount'] ?? 0) <= 0) {
                    continue;
                }

                $expense = Expense::create([
                    'company_id' => $companyId, 'vendor_id' => $row['vendor_id'],
                    'category_id' => $expenseCategory->id, 'date' => $date,
                    'amount' => $row['amount'], 'is_opening_balance' => true,
                ]);

                $this->journal->postOpeningBalancePayable($expense);
            }

            // ── Starting inventory ────────────────────────────────
            $inventoryRows = collect($data['inventory'] ?? [])
                ->filter(fn ($row) => (float) ($row['qty'] ?? 0) > 0 && (float) ($row['unit_price'] ?? 0) > 0)
                ->values();

            if ($inventoryRows->isNotEmpty()) {
                $vendor = $this->systemVendor($companyId);
                $total = $inventoryRows->sum(fn ($row) => FinancialRules::money($row['qty'] * $row['unit_price']));

                $purchase = InventoryPurchase::create([
                    'company_id' => $companyId, 'vendor_id' => $vendor->id, 'date' => $date,
                    'subtotal' => $total, 'vat_rate' => 0, 'vat_amount' => 0, 'amount' => $total,
                    'is_opening_balance' => true,
                ]);

                foreach ($inventoryRows as $row) {
                    $item = Item::query()->findOrFail($row['item_id']);

                    // The screen asks for the quantity and the cost of ONE
                    // base unit (piece, kg). Stored as the item's packaging
                    // unit (a carton of 24), the costing multiplied the
                    // quantity by 24 and the cost per piece came out 24
                    // times too low (audit F2).
                    $purchase->lines()->create([
                        'item_id' => $item->id, 'qty' => $row['qty'],
                        'uom' => $item->base_unit_name ?? 'unit',
                        'qty_per_uom' => 1,
                        'base_unit_name' => $item->base_unit_name ?? 'unit',
                        'unit_price' => $row['unit_price'],
                        'line_total' => FinancialRules::money($row['qty'] * $row['unit_price']),
                    ]);
                }

                $this->journal->postOpeningBalanceInventory($purchase);

                // Starting inventory is stock the same as any other
                // purchase — without this, the item's moving-average
                // pool (InventoryStockLedger, see
                // MovingAverageCostingService) would never learn this
                // stock exists at all, and a later sale of it would
                // be priced as if it had never been bought.
                foreach ($inventoryRows as $row) {
                    $this->costing->onItemMovementChanged($companyId, (int) $row['item_id'], $date);
                }
            }

            // ── Already-owned equipment & tools ───────────────────
            $vendor = null;

            foreach ($data['equipment'] ?? [] as $row) {
                if ((float) ($row['amount'] ?? 0) <= 0) {
                    continue;
                }

                $vendor ??= $this->systemVendor($companyId);
                $category = Category::query()->findOrFail($row['category_id']);

                $assetDate  = $row['date'] ?? $date;
                $usefulLife = $category->default_useful_life_years
                    ?? Category::DEFAULT_EQUIPMENT_USEFUL_LIFE_YEARS;

                [$accumulated, $depreciatedThrough] = $this->openingDepreciation(
                    (float) $row['amount'], (int) $usefulLife, $assetDate, $date,
                    $row['accumulated_depreciation'] ?? null,
                );

                $purchase = EquipmentPurchase::create([
                    'company_id' => $companyId, 'vendor_id' => $vendor->id,
                    'category_id' => $category->id, 'name' => $row['name'],
                    'qty' => 1, 'unit_price' => $row['amount'], 'amount' => $row['amount'],
                    'date' => $assetDate,
                    'useful_life_years' => $usefulLife,
                    'accumulated_depreciation' => $accumulated,
                    'last_depreciated_through' => $depreciatedThrough,
                    'is_opening_balance' => true,
                ]);

                $this->journal->postOpeningBalanceEquipment($purchase);
            }

            return $header;
        });
    }

    /**
     * Undo every opening-balance record for a company (mirrors each
     * model's own destroy() controller action exactly) and reopen
     * the wizard as a fresh draft.
     */
    public function reset(int $companyId): void
    {
        DB::transaction(function () use ($companyId) {
            // One consolidated log entry for the whole wipe, rather
            // than one per row — a reset is a single deliberate
            // action ("start opening balance over"), not several
            // unrelated deletes, so the audit trail should read that
            // way too. Counts are taken before anything is touched.
            $header = OpeningBalance::query()->where('company_id', $companyId)->first();

            if ($header) {
                \App\Support\DeletionLogger::log(
                    $header,
                    'Opening balance reset — cash '.number_format((float) $header->cash_amount, 2)
                        .', bank '.number_format((float) $header->bank_amount, 2),
                    [
                        'sales_removed'               => Sale::query()->where('is_opening_balance', true)->count(),
                        'expenses_removed'            => Expense::query()->where('is_opening_balance', true)->count(),
                        'inventory_purchases_removed' => InventoryPurchase::query()->where('is_opening_balance', true)->count(),
                        'equipment_purchases_removed' => EquipmentPurchase::query()->where('is_opening_balance', true)->count(),
                        'payments_removed'            => Payment::query()->where('is_opening_balance', true)->count(),
                    ]
                );
            }

            Sale::query()->where('is_opening_balance', true)->get()->each(function (Sale $sale) {
                $this->journal->reverseAllForPayable($sale);
                $sale->payments()->delete();
                $sale->lines()->delete();
                $sale->delete();
            });

            Expense::query()->where('is_opening_balance', true)->get()->each(function (Expense $expense) {
                $this->journal->reverseAllForPayable($expense);
                $expense->payments()->delete();
                $expense->delete();
            });

            // Items whose opening stock is removed below, with the
            // earliest date each one loses stock — their cost ledgers
            // must be rebuilt from there once it is gone, exactly as
            // InventoryPurchaseController::destroy() does. Without
            // this the Inventory Statement kept showing the removed
            // opening stock and its value.
            $recalculateFrom = [];

            InventoryPurchase::query()->where('is_opening_balance', true)->get()->each(function (InventoryPurchase $purchase) use (&$recalculateFrom) {
                $date = $purchase->date->toDateString();

                foreach ($purchase->lines()->pluck('item_id')->filter()->unique() as $itemId) {
                    $recalculateFrom[(int) $itemId] = min($recalculateFrom[(int) $itemId] ?? $date, $date);
                }

                $this->journal->reverseAllForPayable($purchase);
                $purchase->payments()->delete();
                $purchase->lines()->delete();
                $purchase->delete();
            });

            foreach ($recalculateFrom as $itemId => $fromDate) {
                $this->costing->onItemMovementChanged($companyId, (int) $itemId, $fromDate);
            }

            EquipmentPurchase::query()->where('is_opening_balance', true)->get()->each(function (EquipmentPurchase $purchase) {
                $this->journal->reverseAllForPayable($purchase);
                $purchase->payments()->delete();
                $purchase->delete();
            });

            Payment::query()->where('is_opening_balance', true)->get()->each(function (Payment $payment) {
                $this->journal->reverseEntriesFor($payment);
                $payment->delete();
            });

            OpeningBalance::query()->where('company_id', $companyId)->update([
                'status' => 'draft', 'posted_at' => null, 'posted_by' => null,
            ]);
        });
    }

    /**
     * Why a reset must be refused because real money has already
     * moved against an opening balance, or null if it is safe.
     *
     * Reset used to delete every payment on the opening documents —
     * including real collections from customers and real payments to
     * suppliers recorded weeks later — while the screen promised it
     * "does not affect any other sales, expenses, or records" (audit
     * finding 4.1). Cash and bank then no longer matched the real
     * bank. Now those payments must be removed deliberately first,
     * one by one from the Payments screen, where each removal is
     * logged; only then can the opening balance be cleared.
     */
    public function resetPaymentProblem(int $companyId): ?string
    {
        $payables = [
            Sale::class, Expense::class, InventoryPurchase::class, EquipmentPurchase::class,
        ];

        $payments = Payment::query()
            ->where('company_id', $companyId)
            ->where('is_opening_balance', false)
            ->where(function ($q) use ($payables, $companyId) {
                foreach ($payables as $model) {
                    $q->orWhere(fn ($q2) => $q2
                        ->where('payable_type', $model)
                        ->whereIn('payable_id', $model::query()
                            ->where('company_id', $companyId)
                            ->where('is_opening_balance', true)
                            ->select('id')));
                }
            })
            ->orderBy('date')
            ->get();

        if ($payments->isEmpty()) {
            return null;
        }

        $first = $payments->first();

        return __('errors.ob_reset_has_payments', [
            'count'  => $payments->count(),
            'amount' => number_format((float) $first->amount, 2),
            'date'   => StockTimeline::readableDate($first->date->toDateString()),
        ]);
    }

    /**
     * Why a reset must be refused because of stock, or null if it is
     * safe: removing opening stock that has already been sold or used
     * in production would leave those sales with nothing to take a
     * cost from (see App\Services\StockTimeline).
     */
    public function resetStockProblem(int $companyId): ?string
    {
        $changesByItem = [];

        InventoryPurchase::query()
            ->where('company_id', $companyId)
            ->where('is_opening_balance', true)
            ->with('lines')
            ->get()
            ->each(function (InventoryPurchase $purchase) use (&$changesByItem) {
                $date = $purchase->date->toDateString();

                foreach ($purchase->lines as $line) {
                    $changesByItem[(int) $line->item_id][] = [$date, -((float) $line->qty * ((float) $line->qty_per_uom ?: 1))];
                }
            });

        return app(StockTimeline::class)->removalProblem($changesByItem);
    }

    /**
     * Depreciation an already-owned asset had taken BEFORE the
     * opening date, and the month the app's own depreciation should
     * continue from (audit finding 4.2).
     *
     * Before this, an opening asset came in at full original cost
     * and the daily catch-up then charged depreciation for every
     * month since it was bought — years of it, dumped into the first
     * P&L the app produced as a large, false loss. Depreciation from
     * before the opening date belongs to years this app never
     * recorded; it reduces the asset's opening book value (and so
     * Owner's Equity), never this period's profit.
     *
     *   - $given (what the user typed) wins when it was entered;
     *   - otherwise it is worked out straight-line: one month's
     *     depreciation for every full month from the purchase month
     *     up to (not including) the opening month, capped at cost;
     *   - the app's depreciation then resumes with the opening month.
     *
     * @return array{0: float, 1: ?string}  [accumulated, last_depreciated_through]
     */
    public function openingDepreciation(float $cost, int $usefulLifeYears, string $assetDate, string $openingDate, mixed $given): array
    {
        $openingMonth = \Illuminate\Support\Carbon::parse($openingDate)->startOfMonth();
        $assetMonth   = \Illuminate\Support\Carbon::parse($assetDate)->startOfMonth();

        // Bought in the opening month (or later): nothing happened
        // before the app, depreciation simply starts as normal.
        if ($assetMonth->greaterThanOrEqualTo($openingMonth)) {
            $accumulated = ($given !== null && $given !== '') ? (float) $given : 0.0;

            return [round(min($accumulated, $cost), 2), null];
        }

        $depreciatedThrough = $openingMonth->copy()->subMonthNoOverflow()->endOfMonth()->toDateString();

        if ($given !== null && $given !== '') {
            return [round(min((float) $given, $cost), 2), $depreciatedThrough];
        }

        if ($usefulLifeYears <= 0) {
            return [0.0, $depreciatedThrough];
        }

        $monthly       = round($cost / ($usefulLifeYears * 12), 2);
        $monthsElapsed = (int) $assetMonth->diffInMonths($openingMonth);

        return [round(min($cost, $monthly * $monthsElapsed), 2), $depreciatedThrough];
    }

    private function headerArray(OpeningBalance $header): array
    {
        return [
            'opening_date' => optional($header->opening_date)->toDateString() ?? now()->toDateString(),
            'cash_amount' => (float) $header->cash_amount,
            'bank_amount' => (float) $header->bank_amount,
            'status' => $header->status,
            'posted_at' => optional($header->posted_at)->toDateTimeString(),
        ];
    }

    private function systemVendor(int $companyId): Vendor
    {
        return Vendor::query()->firstOrCreate(
            ['company_id' => $companyId, 'name' => self::SYSTEM_VENDOR_NAME],
            ['type' => 'vendor']
        );
    }

    private function systemExpenseCategory(int $companyId): Category
    {
        return Category::query()->firstOrCreate(
            ['company_id' => $companyId, 'kind' => 'expense', 'name' => self::SYSTEM_EXPENSE_CATEGORY_NAME],
        );
    }
}
