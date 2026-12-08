<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StoreSaleRequest;
use App\Http\Requests\App\UpdateSaleRequest;
use App\Models\Customer;
use App\Models\Item;
use App\Models\PaymentChannel;
use App\Models\Sale;
use App\Models\SaleDraft;
use App\Models\SalesChannel;
use App\Services\CashBalanceGuard;
use App\Services\CompanyLock;
use App\Support\LineTax;
use App\Services\JournalService;
use App\Services\MovingAverageCostingService;
use App\Services\PaymentRecorderService;
use App\Services\SaleOverpaymentService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — SaleController
//  Location: app/Http/Controllers/App/SaleController.php
//
//  "Sell to {customer}: {item} x{qty} @ {price} ... for {total},
//   paid {mode}." — the Sales tab of the guided entry form, plus a
//   recent-sales list underneath it with Edit/Delete.
//
//  EDIT & DELETE — both allowed even after payments exist, but both
//  are consequential and both require the frontend to warn the user
//  first (see Sales/Index.vue's confirm dialogs):
//    - Deleting a sale ALSO deletes its payment records (the cash
//      that was received against it) — that's real money history
//      disappearing, not just the invoice.
//    - Editing a sale's total after it's been partly/fully paid
//      changes what's owed. A deficit (still owed more) stays on the
//      invoice. A surplus (customer now overpaid) is moved off the
//      invoice to the customer's credit by SaleOverpaymentService,
//      so they can use it on a later invoice (audit F3).
//  Both operations reverse the old journal entry/entries (see
//  JournalService::reverseAllForPayable()/reverse()) rather than
//  silently rewriting accounting history — the GL keeps a full
//  trail of every correction even though the user only ever sees
//  a normal Vue confirm dialog, never any accounting language.
// ══════════════════════════════════════════════════════════════════
class SaleController extends Controller
{
    public function __construct(
        private readonly PaymentRecorderService $paymentRecorder,
        private readonly JournalService $journal,
        private readonly MovingAverageCostingService $costing,
        private readonly SaleOverpaymentService $overpayments,
        private readonly CashBalanceGuard $cash,
        private readonly CompanyLock $companyLock,
    ) {}

    public function index(): Response
    {
        // Self-heal for companies created before Sales Channels
        // existed — only seeds a company with no channels at all, and
        // makes sure the default channel is known (see
        // SalesChannel::seedDefaults()).
        SalesChannel::seedDefaults(auth()->user()->company_id);

        $sales = Sale::query()
            ->with(['customer:id,name', 'salesChannel:id,name,name_ar', 'lines.item:id,name', 'lines.returnLines:id,sale_line_id,qty', 'returns:id,sale_id,date,amount,refund_amount,refund_method', 'payments'])
            ->latest('date')
            ->latest('id')
            ->paginate(20)
            ->through(fn (Sale $sale) => [
                'id'          => $sale->id,
                'date'        => $sale->date->toDateString(),
                'due_date'    => $sale->due_date?->toDateString(),
                'customer_id' => $sale->customer_id,
                'customer'    => $sale->customer?->name,
                'sales_channel_id' => $sale->sales_channel_id,
                'sales_channel'    => $sale->salesChannel?->name,
                'sales_channel_ar' => $sale->salesChannel?->name_ar,
                'lines'       => $sale->lines->map(fn ($line) => [
                    // Needed by the "Apply quantity return" pop-up: which
                    // line, and how much of it can still come back.
                    'id'             => $line->id,
                    'returned_qty'   => round((float) $line->returnLines->sum('qty'), 2),
                    'item_id'        => $line->item_id,
                    'item'           => $line->item?->name,
                    'qty'            => (float) $line->qty,
                    'uom'            => $line->uom,
                    'qty_per_uom'    => (float) $line->qty_per_uom,
                    'base_unit_name' => $line->base_unit_name,
                    'unit_price'     => (float) $line->unit_price,
                    // VAT % and Debit Withholding % of THIS line.
                    'vat_rate'         => (float) $line->vat_rate,
                    'withholding_rate' => (float) $line->withholding_rate,
                ]),
                // Goods sent back after this sale — shown under it, and
                // they lock the sale against edit/delete.
                'is_opening_balance' => (bool) $sale->is_opening_balance,
                'returns'       => $sale->returns->map(fn ($r) => [
                    'id'            => $r->id,
                    'date'          => $r->date->toDateString(),
                    'amount'        => (float) $r->amount,
                    'refund_amount' => (float) $r->refund_amount,
                    'refund_method' => $r->refund_method,
                ])->values(),
                'vat_rate'      => (float) $sale->vat_rate,
                'subtotal'      => (float) $sale->subtotal,
                'vat_amount'    => (float) $sale->vat_amount,
                'withholding_amount' => (float) $sale->withholding_amount,
                // `amount` = what the customer actually owes
                // (subtotal + VAT - withholding).
                'amount'        => (float) $sale->amount,
                'paid_amount'   => $sale->paidAmount(),
                'balance'       => $sale->balance(),
                'is_paid'       => $sale->isPaid(),
                'payments_count' => $sale->payments->count(),
                // Individual payments so the edit view can show and
                // remove them — see PaymentController::destroy().
                'payments'       => $sale->payments->map(fn ($payment) => [
                    'id'     => $payment->id,
                    'date'   => $payment->date->toDateString(),
                    'amount' => (float) $payment->amount,
                    'method' => $payment->method,
                    // Needed so the edit form can prefill the bank /
                    // operator the payment actually went through.
                    'payment_channel_id' => $payment->payment_channel_id,
                ])->values(),
            ]);

        return Inertia::render('App/Sales/Index', [
            'customers'      => Customer::query()->orderBy('name')->get(['id', 'name']),
            // Raw materials are consumed by Production Orders, not
            // sold directly — see the Item type note in Item.php.
            // uom/qty_per_uom/base_unit_name — the item's own last-
            // used unit pair (e.g. "Carton" = 10 "kg") — is what lets
            // the Sales form offer a unit choice per line at all; see
            // Sales/Index.vue's saleUnitOptions().
            'items'          => Item::query()->whereIn('type', ['trading', 'product'])->orderBy('name')->get(['id', 'name', 'uom', 'qty_per_uom', 'base_unit_name']),
            'paymentChannels'=> PaymentChannel::query()->orderBy('name')->get(['id', 'name']),
            'salesChannels'  => SalesChannel::query()->orderBy('id')->get(['id', 'name', 'name_ar']),
            // The channel a new sale starts on — by id, never by name
            // (audit finding M11).
            'defaultSalesChannelId' => SalesChannel::defaultChannel(auth()->user()->company_id)->id,
            // Walk-in sales: an edit below what was paid hands the extra
            // back instead of keeping it as credit (SaleOverpaymentService).
            'cashCustomerId' => auth()->user()->company?->cash_customer_id,
            'sales'          => $sales,
            // Unfinished sales, shared by the whole team — see
            // SaleDraftController. Newest first.
            'drafts'         => SaleDraft::query()
                ->with(['creator:id,name', 'updater:id,name'])
                ->latest('updated_at')
                ->latest('id')
                ->limit(50)
                ->get()
                ->map(fn (SaleDraft $draft) => [
                    'id'         => $draft->id,
                    'data'       => $draft->data,
                    'created_by' => $draft->creator?->name,
                    'updated_by' => $draft->updater?->name,
                    'updated_at' => $draft->updated_at?->toIso8601String(),
                ])
                ->values(),
        ]);
    }

    public function store(StoreSaleRequest $request): RedirectResponse
    {
        $data = $request->validated();

        // VAT and Debit Withholding Tax are worked out per product
        // line (see LineTax). `total` is what the customer actually
        // owes: subtotal + VAT - withholding.
        $tax = LineTax::compute($data['lines'], (float) ($data['vat_rate'] ?? 0));

        $subtotal    = $tax['subtotal'];
        $vatRate     = $tax['effective_vat_rate'];
        $vatAmount   = $tax['vat_amount'];
        $withholding = $tax['withholding_amount'];
        $total       = $tax['total'];

        $dueDate  = null;
        $schedule = [];

        if ($data['mode'] === 'installment') {
            $schedule = $this->paymentRecorder->buildInstallmentSchedule(
                $total, $data['date'], (int) $data['installment_count'], (int) $data['installment_interval_days']
            );
            $dueDate = $schedule[0]['due_date'];
        } elseif ($data['mode'] !== 'now') {
            $dueDate = $this->paymentRecorder->dueDate($data['due_date'] ?? null, $data['due_in_days'] ?? null, $data['date']);
        }

        // The invoice row, its lines, the journal entries and the
        // opening payment are one business fact — they commit
        // together or not at all. Previously the transaction closed
        // before any of the posting ran, so a failure there left a
        // sale on the books with nothing in the general ledger.
        $this->companyLock->run(auth()->user()->company_id, function () use ($request, $data, $tax, $subtotal, $vatRate, $vatAmount, $withholding, $total, $dueDate, $schedule) {
            // The stock check again, under the lock: two cashiers selling
            // the last bottles at once (audit F8).
            $request->revalidateUnderLock();

            $sale = Sale::create([
                // Cash Sales submit no customer_id at all — filed
                // under the one reusable "Cash Customer" instead of
                // asking the person to pick one. See
                // Customer::cashCustomer()'s doc comment.
                'customer_id' => $data['customer_id'] ?? Customer::cashCustomer(auth()->user()->company_id)->id,
                // Same idea for the sales channel — the form always
                // sends one (it defaults to "Direct Sales" client
                // side), but this is the safety net if it's ever
                // missing. See SalesChannel::defaultChannel().
                'sales_channel_id' => $data['sales_channel_id'] ?? SalesChannel::defaultChannel(auth()->user()->company_id)->id,
                'date'        => $data['date'],
                'subtotal'    => $subtotal,
                'vat_rate'    => $vatRate,
                'vat_amount'  => $vatAmount,
                'withholding_amount' => $withholding,
                'amount'      => $total,
                'due_date'    => $dueDate,
                'created_by'  => auth()->id(),
            ]);

            foreach (array_values($data['lines']) as $i => $line) {
                $sale->lines()->create($this->lineAttributes($line, $tax['lines'][$i]));
            }

            $this->journal->postSaleInvoice($sale);
            $this->recalculateCostsFor($sale->company_id, $data['lines'], $sale->date->toDateString());

            $payment = $this->paymentRecorder->apply($sale, 'in', $data['mode'], [
                'date'       => $data['date'],
                'method'     => $data['method'] ?? 'cash',
                'amount_now' => $data['amount_now'] ?? null,
                'payment_channel_id' => $data['payment_channel_id'] ?? null,
            ], $schedule);

            if ($payment) {
                $this->journal->postSaleReceipt($payment);
            }

            // Recorded from a draft? The draft has done its job.
            // Inside the transaction so a failed sale keeps its
            // draft. A draft somebody else already removed is simply
            // not found — not an error.
            if (! empty($data['draft_id'])) {
                SaleDraft::query()->whereKey($data['draft_id'])->delete();
            }
        });

        return back()->with('success', 'Sale recorded.');
    }

    /**
     * Edit an existing sale's customer/lines/VAT. Existing payments
     * stay on the invoice, except a surplus over the new total, which
     * becomes the customer's credit — see class doc comment.
     */
    public function update(UpdateSaleRequest $request, Sale $sale): RedirectResponse
    {
        // A sale with returns on it is part of those returns' history
        // (their quantities, values and cost) — it can no longer be
        // changed. Delete the returns first if it was entered wrongly.
        if ($sale->returns()->exists()) {
            return back()->with('error', __('errors.sale_has_returns'));
        }

        $data = $request->validated();

        if ($sale->is_opening_balance) {
            return $this->updateOpeningBalance($sale, $data);
        }

        $tax = LineTax::compute($data['lines'], (float) ($data['vat_rate'] ?? 0));

        $subtotal    = $tax['subtotal'];
        $vatRate     = $tax['effective_vat_rate'];
        $vatAmount   = $tax['vat_amount'];
        $withholding = $tax['withholding_amount'];
        $total       = $tax['total'];

        // Through the cash guard: a walk-in sale corrected below what was
        // paid hands the extra back from the cash box (audit F3, F7).
        $refusal = $this->cash->run((int) $sale->company_id, function () use ($request, $sale, $data, $tax, $subtotal, $vatRate, $vatAmount, $withholding, $total) {
            // A return recorded while this edit waited for the lock
            // would lose its lines below (audit F8).
            if ($sale->returns()->exists()) {
                return __('errors.sale_has_returns');
            }

            // The stock check again, under the lock (audit F8).
            $request->revalidateUnderLock();

            // Captured before anything changes, so the moving-average
            // recalculation below knows every item and every date
            // this edit could possibly affect — including an item
            // that's being REMOVED from the sale entirely, which
            // still needs its ledger recalculated to remove this
            // sale's outbound movement from it.
            $oldItemIds = $sale->lines()->pluck('item_id')->filter()->unique();
            $oldDate    = $sale->date->toDateString();

            // The old invoice entry no longer reflects reality once
            // the total changes — reverse it before posting the
            // corrected one, rather than editing it in place.
            // Payments stay as they are — real money that was received —
            // apart from any surplus over the new total, which
            // SaleOverpaymentService moves to the customer's credit
            // (or hands back, for a walk-in sale) at the end.
            // Reversing the sale's entries also reverses any
            // previously-posted Cost of Goods Sold entry (it shares
            // source = this sale) — re-posted below against the new
            // line quantities, same as the invoice entry itself.
            $this->journal->reverseEntriesFor($sale);

            $sale->update([
                'customer_id' => $data['customer_id'],
                'sales_channel_id' => $data['sales_channel_id'] ?? SalesChannel::defaultChannel(auth()->user()->company_id)->id,
                'date'        => $data['date'],
                'subtotal'    => $subtotal,
                'vat_rate'    => $vatRate,
                'vat_amount'  => $vatAmount,
                'withholding_amount' => $withholding,
                'amount'      => $total,
                // Correctable now — see the note in the Update*Request.
                'due_date'    => array_key_exists('due_date', $data) ? $data['due_date'] : $sale->due_date,
            ]);

            $sale->lines()->delete();
            foreach (array_values($data['lines']) as $i => $line) {
                $sale->lines()->create($this->lineAttributes($line, $tax['lines'][$i]));
            }

            $freshSale = $sale->fresh();
            $this->journal->postSaleInvoice($freshSale);

            // Recalculate from whichever is earlier — the sale's old
            // date or its new one — across every item that was on
            // the old lines OR the new lines, so a backdated edit,
            // a forward-dated edit, and a changed item mix are all
            // handled the same way: nothing downstream is left
            // pricing against a version of this sale that no longer
            // exists.
            $newItemIds = collect($data['lines'])->pluck('item_id')->filter()->unique();
            $itemIds    = $oldItemIds->merge($newItemIds)->unique();
            $fromDate   = min($oldDate, $freshSale->date->toDateString());

            foreach ($itemIds as $itemId) {
                $this->costing->onItemMovementChanged((int) $freshSale->company_id, (int) $itemId, $fromDate);
            }

            $this->overpayments->settle($freshSale);
            $this->paymentRecorder->rescaleInstallments($freshSale->fresh());

            return null;
        }, 'amount', 'errors.cash_not_enough_sale_edit');

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        return back()->with('success', 'Sale updated.');
    }

    /**
     * Correct a customer's opening balance from the Sales screen.
     *
     * The amount was owed before the company started using the app, so
     * it is booked against Owner's Equity exactly as the Opening Balance
     * screen books it, never as a sale: no revenue, no VAT, no lines.
     * Correcting it through the normal invoice path used to turn the
     * whole balance into Sales Revenue (audit F1).
     */
    private function updateOpeningBalance(Sale $sale, array $data): RedirectResponse
    {
        $total = LineTax::compute($data['lines'], (float) ($data['vat_rate'] ?? 0))['total'];

        // Through the cash guard: a walk-in opening balance corrected below
        // what was paid hands the extra back from the cash box (F3, F7).
        $this->cash->run((int) $sale->company_id, function () use ($sale, $data, $total) {
            $this->journal->reverseEntriesFor($sale);

            $sale->update([
                'customer_id' => $data['customer_id'],
                'date'        => $data['date'],
                'subtotal'    => $total,
                'vat_rate'    => 0,
                'vat_amount'  => 0,
                'withholding_amount' => 0,
                'amount'      => $total,
                'due_date'    => array_key_exists('due_date', $data) ? $data['due_date'] : $sale->due_date,
            ]);

            $this->journal->postOpeningBalanceReceivable($sale->fresh());

            $this->overpayments->settle($sale->fresh());
        }, 'amount', 'errors.cash_not_enough_edit');

        return back()->with('success', 'Sale updated.');
    }

    /**
     * Delete a sale entirely, including every payment recorded
     * against it. The frontend has already shown exactly what will
     * be deleted and required explicit confirmation before this
     * request is ever sent — see Sales/Index.vue.
     */
    public function destroy(Sale $sale): RedirectResponse
    {
        $this->authorizeDelete();

        if ($sale->returns()->exists()) {
            return back()->with('error', __('errors.sale_has_returns'));
        }

        $refusal = $this->cash->run(auth()->user()->company_id, function () use ($sale) {
            // Checked again under the lock: a return recorded at the same
            // moment (audit F8).
            if ($sale->returns()->exists()) {
                return __('errors.sale_has_returns');
            }

            // Captured before anything is touched, so the snapshot
            // reflects exactly what existed the instant before
            // deletion — including the lines, which are gone from
            // the row itself by the time anyone reads this back.
            $this->logDeletion(
                $sale,
                "Sale #{$sale->id} — ".($sale->customer?->name ?? 'Unknown customer').' — '.number_format((float) $sale->amount, 2),
                ['lines' => $sale->lines->toArray()]
            );

            // Captured before the lines are gone, so the item(s) this
            // sale drew stock from can have their moving-average
            // ledger recalculated forward from this date — removing
            // this sale's outbound movement is exactly as much a
            // change to that ledger as adding one was.
            $itemIds  = $sale->lines()->pluck('item_id')->filter()->unique();
            $date     = $sale->date->toDateString();
            $companyId = (int) $sale->company_id;

            $this->journal->reverseAllForPayable($sale);
            $sale->payments()->delete();
            $sale->installments()->delete();
            $sale->lines()->delete();
            $sale->delete();

            foreach ($itemIds as $itemId) {
                $this->costing->onItemMovementChanged($companyId, (int) $itemId, $date);
            }

            return null;
        }, 'amount', 'errors.cash_not_enough_delete');

        if ($refusal !== null) {
            return back()->with('error', $refusal);
        }

        return back()->with('success', 'Sale deleted.');
    }

    /**
     * Builds one sale line's row attributes. qty/unit_price stay in
     * whatever unit was actually chosen on the form (e.g. 5 Carton
     * @ 200/Carton) — line_total is simply qty * unit_price, exactly
     * as before. uom/qty_per_uom/base_unit_name are the unit that
     * was chosen; defaulting to "1 base unit" (qty_per_uom = 1) for
     * a free-text line or one submitted with no unit info at all, so
     * qty is then read as already being in base units — the same
     * behavior this app had before unit choice existed.
     *
     * VAT and Debit Withholding Tax come from LineTax (the amounts
     * are already rounded there), so the line stored here is exactly
     * what the invoice total was built from.
     *
     * @param  array{item_id?:int|null, qty:float, uom?:string|null, qty_per_uom?:float|null, base_unit_name?:string|null, unit_price:float}  $line
     * @param  array{line_total:float, vat_rate:float, vat_amount:float, withholding_rate:float, withholding_amount:float}  $tax
     */
    private function lineAttributes(array $line, array $tax): array
    {
        return [
            'item_id'        => $line['item_id'] ?? null,
            'qty'            => $line['qty'],
            'uom'            => $line['uom'] ?? 'unit',
            'qty_per_uom'    => $line['qty_per_uom'] ?? 1,
            'base_unit_name' => $line['base_unit_name'] ?? 'unit',
            'unit_price'     => $line['unit_price'],
            'line_total'     => $tax['line_total'],
            'vat_rate'           => $tax['vat_rate'],
            'vat_amount'         => $tax['vat_amount'],
            'withholding_rate'   => $tax['withholding_rate'],
            'withholding_amount' => $tax['withholding_amount'],
        ];
    }

    /**
     * Prices every line that references a tracked item at the
     * moving average — see MovingAverageCostingService — and
     * corrects Cost of Goods Sold for this sale, and for anything
     * downstream, to match. Replaces the old direct call to
     * Item::averagePurchaseCost() (removed Sep 2026): that method
     * summed EVERY purchase ever made for the item, never removing
     * what had already been sold; this recalculates the item's
     * actual day-by-day stock pool instead. Lines with no item_id
     * (a free-text/service line) are simply not part of any item's
     * pool and contribute nothing.
     *
     * @param  array<int, array{item_id?:int|null, qty:float}>  $lines
     */
    private function recalculateCostsFor(int $companyId, array $lines, string $fromDate): void
    {
        $itemIds = collect($lines)->pluck('item_id')->filter()->unique();

        foreach ($itemIds as $itemId) {
            $this->costing->onItemMovementChanged($companyId, (int) $itemId, $fromDate);
        }
    }
}