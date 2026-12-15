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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — OpeningBalanceService
//  Location: app/Services/OpeningBalanceService.php
//
//  Everything the Opening Balance wizard needs, in one place:
//    - data()   → what to show the wizard (posted or still draft).
//    - submit() → validated input in, real records + journal
//                 entries out, all in one transaction.
//    - save*()/delete*() → correct a posted opening balance one line
//                 at a time, with everything that depends on it
//                 worked out again in the same request. Only from the
//                 Opening Balance screen: the other screens refuse to
//                 edit or delete an opening document.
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
        private readonly CashBalanceGuard $cash,
        private readonly DepreciationService $depreciation,
        private readonly SaleOverpaymentService $overpayments,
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
        $firstActivity = $this->firstActivityDate($companyId);

        // A company that already recorded sales or payments starts its
        // opening balance on the first of those days, the latest date it
        // may have (decision 2026-12-15).
        $header = OpeningBalance::query()->firstOrNew(
            ['company_id' => $companyId],
            ['opening_date' => $firstActivity ?? now()->toDateString(), 'status' => 'draft']
        );

        if (! $header->isPosted()) {
            return ['header' => $this->headerArray($header), 'lines' => null, 'firstActivityDate' => $firstActivity];
        }

        // `paid`: money already collected or paid on the line. The screen
        // uses it to keep the customer or supplier fixed and to say why
        // the line cannot be removed. `payments`: the same money one by
        // one, so a wrong collection or payment can be corrected or
        // removed in the line's Edit window (the lists no longer open
        // opening documents).
        $paymentRows = fn ($payments) => $payments->sortBy('id')->map(fn (Payment $payment) => [
            'id' => $payment->id,
            'date' => $payment->date->toDateString(),
            'amount' => (float) $payment->amount,
            'method' => $payment->method,
            'payment_channel_id' => $payment->payment_channel_id,
        ])->values();

        $customers = Sale::query()
            ->where('is_opening_balance', true)
            ->with(['customer:id,name', 'payments'])
            ->withSum('payments as paid', 'amount')
            ->orderBy('id')
            ->get()
            ->map(fn (Sale $s) => [
                'id' => $s->id, 'customer_id' => $s->customer_id,
                'customer_name' => $s->customer?->name, 'amount' => (float) $s->amount,
                'paid' => round((float) $s->paid, 2),
                'payments' => $paymentRows($s->payments),
            ]);

        $suppliers = Expense::query()
            ->where('is_opening_balance', true)
            ->with(['vendor:id,name', 'payments'])
            ->withSum('payments as paid', 'amount')
            ->orderBy('id')
            ->get()
            ->map(fn (Expense $e) => [
                'id' => $e->id, 'vendor_id' => $e->vendor_id,
                'vendor_name' => $e->vendor?->name, 'amount' => (float) $e->amount,
                'paid' => round((float) $e->paid, 2),
                'payments' => $paymentRows($e->payments),
            ]);

        $inventory = InventoryPurchaseLine::query()
            ->whereHas('inventoryPurchase', fn ($q) => $q->where('is_opening_balance', true))
            ->with('item:id,name')
            ->orderBy('id')
            ->get()
            ->map(fn (InventoryPurchaseLine $line) => [
                'id' => $line->id, 'item_id' => $line->item_id,
                'item_name' => $line->item?->name, 'qty' => (float) $line->qty,
                'base_unit_name' => $line->base_unit_name,
                'unit_price' => (float) $line->unit_price, 'line_total' => (float) $line->line_total,
            ]);

        $equipment = EquipmentPurchase::query()
            ->where('is_opening_balance', true)
            ->with('category:id,name,name_ar')
            ->orderBy('id')
            ->get()
            ->map(fn (EquipmentPurchase $p) => [
                'id' => $p->id, 'name' => $p->name, 'category_id' => $p->category_id,
                'category_name' => $p->category?->name, 'category_name_ar' => $p->category?->name_ar,
                'amount' => (float) $p->amount,
                'date' => $p->date->toDateString(),
                'accumulated_depreciation' => $this->beforeAppDepreciation($p),
            ]);

        return [
            'header' => $this->headerArray($header),
            'firstActivityDate' => $firstActivity,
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
        // Same locks as a correction: the depreciation lock outside, so the
        // daily catch-up cannot run halfway, and the company row inside, so
        // a sale saved by another request meanwhile is seen by the checks.
        return $this->depreciation->withCompanyLock($companyId, fn () => $this->cash->run($companyId, function () use ($companyId, $data) {
            $header = OpeningBalance::query()->where('company_id', $companyId)->first();

            // Saved meanwhile, for example from another tab still on the form.
            if ($header?->isPosted()) {
                $this->refuse('opening_date', __('errors.ob_already_posted'));
            }

            $date = $data['opening_date'];
            $firstActivity = $this->firstActivityDate($companyId);

            if ($firstActivity !== null && $date > $firstActivity) {
                $this->refuse('opening_date', __('errors.ob_date_after_first_activity', [
                    'date' => StockTimeline::readableDate($firstActivity),
                ]));
            }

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
            foreach ($data['equipment'] ?? [] as $row) {
                if ((float) ($row['amount'] ?? 0) <= 0) {
                    continue;
                }

                $asset = $this->createOpeningEquipment($companyId, $row, $date);

                // The daily catch-up may have run already today, before this
                // asset existed: the months since the opening date are
                // charged now, not tomorrow.
                $this->depreciation->catchUpAsset($asset->fresh(), Carbon::today());
            }

            return $header;
        }, 'cash_amount', 'errors.cash_not_enough_edit', suggestOpening: false));
    }

    // ══════════════════════════════════════════════════════════════
    //  Correcting a posted opening balance, one line at a time
    //  (request 2026-12-15; replaces "Clear and redo", which was
    //  refused as soon as opening stock was sold or an opening
    //  balance was collected).
    //
    //  Each correction runs under the cash guard: the company row is
    //  locked first, every check below is made after that lock, and
    //  the whole change is rolled back if it takes the cash box, the
    //  bank or the wallet below zero on any day. Everything that
    //  depends on the line is worked out again in the same request:
    //  the moving-average cost of the item (and with it every sale,
    //  return and production run that used it), customer credit, and
    //  equipment depreciation.
    // ══════════════════════════════════════════════════════════════

    public function updateCashBank(int $companyId, float $cash, float $bank): void
    {
        $this->cash->run($companyId, function () use ($companyId, $cash, $bank) {
            $header = $this->postedHeader($companyId);

            foreach (['cash' => $cash, 'bank' => $bank] as $method => $amount) {
                $amount = FinancialRules::money($amount);

                $payments = Payment::query()
                    ->where('is_opening_balance', true)
                    ->whereNull('payable_type')
                    ->where('method', $method)
                    ->orderBy('id')
                    ->get();

                if ($payments->count() === 1 && FinancialRules::amountsEqual((float) $payments->first()->amount, $amount)) {
                    continue;
                }

                foreach ($payments as $payment) {
                    $this->journal->reverseEntriesFor($payment);
                    $payment->delete();
                }

                if ($amount <= 0) {
                    continue;
                }

                $payment = Payment::create([
                    'company_id' => $companyId,
                    'date' => $header->opening_date->toDateString(), 'amount' => $amount, 'method' => $method,
                    'direction' => 'in', 'note' => 'Opening balance',
                    'is_opening_balance' => true,
                ]);

                $this->journal->postOpeningBalanceCash($payment);
            }

            $header->update(['cash_amount' => FinancialRules::money($cash), 'bank_amount' => FinancialRules::money($bank)]);
        }, ['cash' => 'cash_amount', 'bank' => 'bank_amount'], 'errors.cash_not_enough_edit', suggestOpening: false);
    }

    /** @param array{customer_id:int, amount:float} $row */
    public function saveCustomer(int $companyId, ?int $saleId, array $row): void
    {
        $this->cash->run($companyId, function () use ($companyId, $saleId, $row) {
            $header = $this->postedHeader($companyId);

            if ($saleId === null) {
                $sale = Sale::create([
                    'company_id' => $companyId, 'customer_id' => $row['customer_id'],
                    'date' => $header->opening_date->toDateString(), 'subtotal' => $row['amount'], 'vat_rate' => 0,
                    'vat_amount' => 0, 'amount' => $row['amount'],
                    'is_opening_balance' => true,
                ]);

                $this->journal->postOpeningBalanceReceivable($sale);

                return;
            }

            $sale = Sale::query()->where('is_opening_balance', true)->lockForUpdate()->findOrFail($saleId);

            // The collections recorded on this balance belong to this
            // customer: moving the balance to someone else would move
            // their payments with it.
            if ((int) $sale->customer_id !== (int) $row['customer_id'] && $sale->payments()->exists()) {
                $this->refuse('customer_id', __('errors.ob_line_has_payments_party'));
            }

            $this->journal->reverseEntriesFor($sale);

            $sale->update([
                'customer_id' => $row['customer_id'],
                'subtotal' => $row['amount'], 'vat_rate' => 0, 'vat_amount' => 0,
                'withholding_amount' => 0, 'amount' => $row['amount'],
            ]);

            $this->journal->postOpeningBalanceReceivable($sale->fresh());

            // Collected more than the corrected balance: the extra becomes
            // the customer's credit (the Cash Customer gets it back).
            $this->overpayments->settle($sale->fresh());
        }, 'amount', 'errors.cash_not_enough_edit', suggestOpening: false);
    }

    public function deleteCustomer(int $companyId, int $saleId): void
    {
        $this->cash->run($companyId, function () use ($companyId, $saleId) {
            $this->postedHeader($companyId);
            $sale = Sale::query()->where('is_opening_balance', true)->lockForUpdate()->findOrFail($saleId);

            if ($sale->payments()->exists()) {
                $this->refuse('amount', __('errors.ob_line_has_payments'));
            }

            \App\Support\DeletionLogger::log($sale, 'Opening balance — customer '.($sale->customer?->name ?? '').' — '.number_format((float) $sale->amount, 2));

            $this->journal->reverseEntriesFor($sale);
            $sale->lines()->delete();
            $sale->delete();
        }, 'amount', 'errors.cash_not_enough_delete', suggestOpening: false);
    }

    /** @param array{vendor_id:int, amount:float} $row */
    public function saveSupplier(int $companyId, ?int $expenseId, array $row): void
    {
        $this->cash->run($companyId, function () use ($companyId, $expenseId, $row) {
            $header = $this->postedHeader($companyId);

            if ($expenseId === null) {
                $expense = Expense::create([
                    'company_id' => $companyId, 'vendor_id' => $row['vendor_id'],
                    'category_id' => $this->systemExpenseCategory($companyId)->id,
                    'date' => $header->opening_date->toDateString(),
                    'amount' => $row['amount'], 'is_opening_balance' => true,
                ]);

                $this->journal->postOpeningBalancePayable($expense);

                return;
            }

            $expense = Expense::query()->where('is_opening_balance', true)->lockForUpdate()->findOrFail($expenseId);
            $paid = round((float) $expense->payments()->sum('amount'), 2);

            if ((int) $expense->vendor_id !== (int) $row['vendor_id'] && $paid > 0) {
                $this->refuse('vendor_id', __('errors.ob_line_has_payments_party'));
            }

            // The app has no supplier credit yet, so a supplier cannot
            // end up paid more than they were owed.
            if (! FinancialRules::amountAtLeast((float) $row['amount'], $paid)) {
                $this->refuse('amount', __('errors.ob_supplier_below_paid', ['paid' => number_format($paid, 2)]));
            }

            $this->journal->reverseEntriesFor($expense);
            $expense->update(['vendor_id' => $row['vendor_id'], 'amount' => $row['amount']]);
            $this->journal->postOpeningBalancePayable($expense->fresh());
        }, 'amount', 'errors.cash_not_enough_edit', suggestOpening: false);
    }

    public function deleteSupplier(int $companyId, int $expenseId): void
    {
        $this->cash->run($companyId, function () use ($companyId, $expenseId) {
            $this->postedHeader($companyId);
            $expense = Expense::query()->where('is_opening_balance', true)->lockForUpdate()->findOrFail($expenseId);

            if ($expense->payments()->exists()) {
                $this->refuse('amount', __('errors.ob_line_has_payments'));
            }

            \App\Support\DeletionLogger::log($expense, 'Opening balance — supplier '.($expense->vendor?->name ?? '').' — '.number_format((float) $expense->amount, 2));

            $this->journal->reverseEntriesFor($expense);
            $expense->installments()->delete();
            $expense->delete();
        }, 'amount', 'errors.cash_not_enough_delete', suggestOpening: false);
    }

    /**
     * Add or correct one line of opening stock. All opening stock lives
     * on one document, so its total and its entry are worked out again,
     * and the item's cost is recalculated from the opening date: every
     * sale, return and production run of it is priced again.
     *
     * @param  array{item_id:int, qty:float, unit_price:float}  $row
     */
    public function saveInventoryLine(int $companyId, ?int $lineId, array $row): void
    {
        $this->cash->run($companyId, function () use ($companyId, $lineId, $row) {
            $header = $this->postedHeader($companyId);
            $item = Item::query()->findOrFail($row['item_id']);

            if ($lineId === null) {
                $line = null;
                $purchase = InventoryPurchase::query()->where('is_opening_balance', true)->lockForUpdate()->first()
                    ?? InventoryPurchase::create([
                        'company_id' => $companyId, 'vendor_id' => $this->systemVendor($companyId)->id,
                        'date' => $header->opening_date->toDateString(),
                        'subtotal' => 0, 'vat_rate' => 0, 'vat_amount' => 0, 'amount' => 0,
                        'is_opening_balance' => true,
                    ]);
            } else {
                $line = $this->openingStockLine($lineId);
                $purchase = InventoryPurchase::query()->lockForUpdate()->findOrFail($line->inventory_purchase_id);
            }

            $date = $purchase->date->toDateString();

            // Stock already sold or used cannot be taken away.
            $changes = [];
            if ($line) {
                $changes[(int) $line->item_id][] = [$date, -$this->baseQty($line)];
            }
            $changes[(int) $item->id][] = [$date, (float) $row['qty']];

            if ($problem = app(StockTimeline::class)->removalProblem($changes)) {
                $this->refuse('qty', $problem);
            }

            // Counted in the base unit (audit F2), as the wizard does.
            $attributes = [
                'item_id' => $item->id, 'qty' => $row['qty'],
                'uom' => $item->base_unit_name ?? 'unit', 'qty_per_uom' => 1,
                'base_unit_name' => $item->base_unit_name ?? 'unit',
                'unit_price' => $row['unit_price'],
                'line_total' => FinancialRules::money($row['qty'] * $row['unit_price']),
            ];

            $oldItemId = $line?->item_id;
            $line ? $line->update($attributes) : $purchase->lines()->create($attributes);

            $this->repostOpeningStock($purchase, array_filter([(int) $oldItemId, (int) $item->id]));
        }, 'qty', 'errors.cash_not_enough_edit', suggestOpening: false);
    }

    public function deleteInventoryLine(int $companyId, int $lineId): void
    {
        $this->cash->run($companyId, function () use ($companyId, $lineId) {
            $this->postedHeader($companyId);
            $line = $this->openingStockLine($lineId);
            $purchase = InventoryPurchase::query()->lockForUpdate()->findOrFail($line->inventory_purchase_id);

            $problem = app(StockTimeline::class)->removalProblem([
                (int) $line->item_id => [[$purchase->date->toDateString(), -$this->baseQty($line)]],
            ]);

            if ($problem) {
                $this->refuse('qty', $problem);
            }

            \App\Support\DeletionLogger::log($purchase, 'Opening balance — stock '.($line->item?->name ?? '').' x '.$line->qty.' — '.number_format((float) $line->line_total, 2));

            $itemId = (int) $line->item_id;
            $line->delete();

            $this->repostOpeningStock($purchase, [$itemId]);
        }, 'qty', 'errors.cash_not_enough_delete', suggestOpening: false);
    }

    /**
     * Add or correct one piece of already-owned equipment.
     *
     * "Depreciation before the app" is shown filled in with what the
     * asset carries now. A figure the user changed is taken as typed. Left
     * as it was while the cost changed, it is scaled by new cost / old
     * cost (12,000 on a 30,000 van becomes 14,400 at 36,000; decision
     * 2026-12-08).
     *
     * @param  array{name:string, category_id:int, amount:float, date:?string, accumulated_depreciation:mixed}  $row
     */
    public function saveEquipment(int $companyId, ?int $purchaseId, array $row): void
    {
        // The depreciation lock goes around the transaction, so it is
        // released only after the commit: the daily catch-up of another
        // request cannot read the old figures in between.
        $this->depreciation->withCompanyLock($companyId, fn () => $this->cash->run($companyId, function () use ($companyId, $purchaseId, $row) {
            $header = $this->postedHeader($companyId);
            $openingDate = $header->opening_date->toDateString();

            if ($purchaseId === null) {
                $purchase = $this->createOpeningEquipment($companyId, $row, $openingDate);
                $this->depreciation->catchUpAsset($purchase->fresh(), Carbon::today());

                return;
            }

            $purchase = EquipmentPurchase::query()->where('is_opening_balance', true)->lockForUpdate()->findOrFail($purchaseId);
            $category = Category::query()->findOrFail($row['category_id']);
            $usefulLife = (int) ($category->default_useful_life_years ?? Category::DEFAULT_EQUIPMENT_USEFUL_LIFE_YEARS);
            $amount = FinancialRules::money($row['amount']);
            $date = $row['date'] ?? $openingDate;

            $beforeApp = $this->beforeAppDepreciation($purchase);
            $typed = $row['accumulated_depreciation'] ?? null;
            $blank = $typed === null || $typed === '';
            $retyped = ! $blank && ! FinancialRules::amountsEqual((float) $typed, $beforeApp);
            // A new purchase date or useful life changes how much was
            // used up before the app, so the old figure no longer holds.
            $scheduleChanged = $date !== $purchase->date->toDateString()
                || $usefulLife !== (int) $purchase->useful_life_years;

            $attributes = [
                'category_id' => $category->id, 'name' => $row['name'],
                'qty' => 1, 'unit_price' => $amount, 'amount' => $amount,
                'date' => $date, 'useful_life_years' => $usefulLife,
            ];

            $figuresChanged = $retyped || $blank
                || ! FinancialRules::amountsEqual($amount, (float) $purchase->amount)
                || $date !== $purchase->date->toDateString()
                || $usefulLife !== (int) $purchase->useful_life_years;

            if (! $figuresChanged) {
                $purchase->update($attributes);

                return;
            }

            if ($blank) {
                // Worked out from the purchase date, as on the first entry.
                $given = null;
            } elseif ($retyped || $scheduleChanged) {
                // The form empties the field when the date or the useful
                // life changes, so a figure sent with them was typed by the
                // user, even if it equals the old one.
                $given = (float) $typed;
            } else {
                $oldCost = (float) $purchase->amount;
                $given = $oldCost > 0 ? round($beforeApp * $amount / $oldCost, 2) : $beforeApp;
            }

            [$accumulated, $depreciatedThrough] = $this->openingDepreciation($amount, $usefulLife, $date, $openingDate, $given);

            // Reverses the opening entry and every month the app posted.
            $this->journal->reverseEntriesFor($purchase);

            $purchase->update($attributes + [
                'accumulated_depreciation' => $accumulated,
                'last_depreciated_through' => $depreciatedThrough,
            ]);

            $fresh = $purchase->fresh();
            $this->journal->postOpeningBalanceEquipment($fresh);
            $this->depreciation->catchUpAsset($fresh, Carbon::today());
        }, 'amount', 'errors.cash_not_enough_edit', suggestOpening: false));
    }

    public function deleteEquipment(int $companyId, int $purchaseId): void
    {
        $this->depreciation->withCompanyLock($companyId, fn () => $this->cash->run($companyId, function () use ($companyId, $purchaseId) {
            $this->postedHeader($companyId);
            $purchase = EquipmentPurchase::query()->where('is_opening_balance', true)->lockForUpdate()->findOrFail($purchaseId);

            \App\Support\DeletionLogger::log($purchase, 'Opening balance — equipment '.$purchase->name.' — '.number_format((float) $purchase->amount, 2));

            $this->journal->reverseAllForPayable($purchase);
            $purchase->payments()->delete();
            $purchase->installments()->delete();
            $purchase->delete();
        }, 'amount', 'errors.cash_not_enough_delete', suggestOpening: false));
    }

    /**
     * The first day anything was recorded in the company, other than the
     * opening balance itself, or null when nothing was. The opening
     * balance must be dated on or before it (decision 2026-12-15):
     * opening stock dated after a sale left that sale with no cost.
     */
    public function firstActivityDate(int $companyId): ?string
    {
        $dates = [
            Sale::query()->where('is_opening_balance', false)->min('date'),
            Expense::query()->where('is_opening_balance', false)->booked()->min('date'),
            InventoryPurchase::query()->where('is_opening_balance', false)->min('date'),
            EquipmentPurchase::query()->where('is_opening_balance', false)->min('date'),
            Payment::query()->where('is_opening_balance', false)->min('date'),
            DB::table('production_orders')->where('company_id', $companyId)->min('date'),
            DB::table('owner_transactions')->where('company_id', $companyId)->min('date'),
        ];

        $dates = array_filter($dates);

        return $dates === [] ? null : Carbon::parse(min($dates))->toDateString();
    }

    private function postedHeader(int $companyId): OpeningBalance
    {
        $header = OpeningBalance::query()->where('company_id', $companyId)->first();

        if (! $header?->isPosted()) {
            $this->refuse('amount', __('errors.ob_not_posted'));
        }

        return $header;
    }

    /** A line of the company's opening stock; the line itself has no company_id. */
    private function openingStockLine(int $lineId): InventoryPurchaseLine
    {
        return InventoryPurchaseLine::query()
            ->whereKey($lineId)
            ->whereHas('inventoryPurchase', fn ($q) => $q->where('is_opening_balance', true))
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function baseQty(InventoryPurchaseLine $line): float
    {
        return (float) $line->qty * ((float) $line->qty_per_uom ?: 1);
    }

    /**
     * New total and entry for the opening stock document, or remove it
     * once its last line is gone; then the cost of every item touched,
     * from the document's date.
     *
     * @param  list<int>  $itemIds
     */
    private function repostOpeningStock(InventoryPurchase $purchase, array $itemIds): void
    {
        $companyId = (int) $purchase->company_id;
        $date = $purchase->date->toDateString();

        $this->journal->reverseEntriesFor($purchase);

        if ($purchase->lines()->doesntExist()) {
            $purchase->delete();
        } else {
            $total = round((float) $purchase->lines()->sum('line_total'), 2);
            $purchase->update(['subtotal' => $total, 'amount' => $total]);
            $this->journal->postOpeningBalanceInventory($purchase->fresh());
        }

        foreach (array_unique($itemIds) as $itemId) {
            $this->costing->onItemMovementChanged($companyId, (int) $itemId, $date);
        }
    }

    /**
     * Depreciation the asset had taken before the company started using
     * the app: the stored total minus the months the app has posted.
     */
    public function beforeAppDepreciation(EquipmentPurchase $purchase): float
    {
        $postedByApp = (float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.source_type', EquipmentPurchase::class)
            ->where('journal_entries.source_id', $purchase->id)
            ->where('accounts.code', \App\Models\Account::DEPRECIATION_EXPENSE)
            ->selectRaw('COALESCE(SUM(journal_lines.debit) - SUM(journal_lines.credit), 0) as net')
            ->value('net');

        return max(0.0, round((float) $purchase->accumulated_depreciation - $postedByApp, 2));
    }

    /** @param array{name:string, category_id:int, amount:float, date:?string, accumulated_depreciation:mixed} $row */
    private function createOpeningEquipment(int $companyId, array $row, string $openingDate): EquipmentPurchase
    {
        $vendor = $this->systemVendor($companyId);
        $category = Category::query()->findOrFail($row['category_id']);

        $assetDate  = $row['date'] ?? $openingDate;
        $usefulLife = $category->default_useful_life_years
            ?? Category::DEFAULT_EQUIPMENT_USEFUL_LIFE_YEARS;

        [$accumulated, $depreciatedThrough] = $this->openingDepreciation(
            (float) $row['amount'], (int) $usefulLife, $assetDate, $openingDate,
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

        return $purchase;
    }

    /**
     * Refuse the change. Shown as the page message too, as the cash
     * guard does, so a refused Delete (which has no form) is seen.
     *
     * @throws ValidationException
     */
    private function refuse(string $field, string $message): never
    {
        session()->flash('error', $message);

        throw ValidationException::withMessages([$field => $message]);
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
