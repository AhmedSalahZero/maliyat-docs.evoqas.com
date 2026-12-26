<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StoreEquipmentPurchaseRequest;
use App\Http\Requests\App\UpdateEquipmentPurchaseRequest;
use App\Models\Category;
use App\Models\EquipmentPurchase;
use App\Models\PaymentChannel;
use App\Models\Vendor;
use App\Services\CashBalanceGuard;
use App\Services\DepreciationService;
use App\Services\JournalService;
use App\Services\PaymentRecorderService;
use App\Support\FinancialRules;
use App\Support\OpeningBalanceDocument;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — EquipmentPurchaseController
//  Location: app/Http/Controllers/App/EquipmentPurchaseController.php
//
//  "Buy from {vendor}: {type} {name} x{qty} @ {price} for {total},
//   paid {mode}."
//
//  DEPRECIATION — every purchase keeps its own useful_life_years.
//  The form starts it from the category's default (Machine 10yr,
//  Vehicle 5yr, Mobile/Computer 3yr, Furniture 5yr, anything else
//  5yr) and the user can change it, so a later change to the
//  category's default never changes an asset already bought. The
//  months that have already closed are posted as soon as the asset
//  is saved; the following months are posted by DepreciationService's
//  daily catch-up.
//
//  Edit/Delete follow the same pattern as Sales/Expenses/Inventory
//  — see SaleController's class doc comment. Editing the cost, date
//  or useful life re-posts the depreciation from the new figures
//  straight away (see update()).
// ══════════════════════════════════════════════════════════════════
class EquipmentPurchaseController extends Controller
{
    public function __construct(
        private readonly PaymentRecorderService $paymentRecorder,
        private readonly JournalService $journal,
        private readonly DepreciationService $depreciation,
        private readonly CashBalanceGuard $cash,
    ) {}

    public function index(): Response
    {
        // Self-heal for companies created before the default category
        // list (and its useful-life years) existed.
        Category::seedDefaults(auth()->user()->company_id);

        $purchases = EquipmentPurchase::query()
            ->withExists('installments')
            ->with(['vendor:id,name', 'category:id,name,name_ar', 'payments'])
            ->latest('date')
            ->latest('id')
            ->paginate(20)
            ->through(fn (EquipmentPurchase $purchase) => [
                'id'             => $purchase->id,
                'is_opening_balance' => (bool) $purchase->is_opening_balance,
                'date'           => $purchase->date->toDateString(),
                'due_date'    => $purchase->due_date?->toDateString(),
                'has_installments' => (bool) $purchase->installments_exists,
                'vendor_id'      => $purchase->vendor_id,
                'vendor'         => $purchase->vendor?->name,
                'category_id'    => $purchase->category_id,
                'category'       => $purchase->category?->name,
                'category_ar'    => $purchase->category?->name_ar,
                'name'           => $purchase->name,
                'qty'            => (float) $purchase->qty,
                'unit_price'     => (float) $purchase->unit_price,
                'amount'         => (float) $purchase->amount,
                'useful_life_years' => (int) $purchase->useful_life_years,
                'paid_amount'    => $purchase->paidAmount(),
                'balance'        => $purchase->balance(),
                'is_paid'        => $purchase->isPaid(),
                'payments_count' => $purchase->payments->count(),
                // Individual payments so the edit view can show and
                // remove them — see PaymentController::destroy().
                'payments'       => $purchase->payments->map(fn ($payment) => [
                    'id'     => $payment->id,
                    'date'   => $payment->date->toDateString(),
                    'amount' => (float) $payment->amount,
                    'method' => $payment->method,
                    // Needed so the edit form can prefill the bank /
                    // operator the payment actually went through.
                    'payment_channel_id' => $payment->payment_channel_id,
                ])->values(),
            ]);

        return Inertia::render('App/EquipmentPurchases/Index', [
            'vendors'         => Vendor::query()->selectable()->orderBy('name')->get(['id', 'name']),
            'categories'      => Category::query()->equipmentKind()->orderBy('name')->get(['id', 'name', 'name_ar', 'default_useful_life_years']),
            'paymentChannels' => PaymentChannel::query()->orderBy('name')->get(['id', 'name']),
            'purchases'       => $purchases,
        ]);
    }

    public function store(StoreEquipmentPurchaseRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $qty    = (float) ($data['qty'] ?? 1);
        $amount = FinancialRules::money($qty * $data['unit_price']);

        $dueDate  = null;
        $schedule = [];

        if ($data['mode'] === 'installment') {
            $schedule = $this->paymentRecorder->buildInstallmentSchedule(
                $amount, $data['date'], (int) $data['installment_count'], (int) $data['installment_interval_days']
            );
            $dueDate = $schedule[0]['due_date'];
        } elseif ($data['mode'] !== 'now') {
            $dueDate = $this->paymentRecorder->dueDate($data['due_date'] ?? null, $data['due_in_days'] ?? null, $data['date']);
        }

        // Had no transaction either — same fix as
        // ExpenseController::store().
        //
        // The depreciation lock stays outside, so the daily catch-up
        // cannot post this asset's first months at the same moment
        // (same order as OpeningBalanceService::submit()).
        $companyId = (int) auth()->user()->company_id;

        $this->depreciation->withCompanyLock($companyId, fn () => $this->cash->run($companyId, function () use ($data, $qty, $amount, $dueDate, $schedule) {
            $purchase = EquipmentPurchase::create([
                'vendor_id'         => $data['vendor_id'],
                'category_id'       => $data['category_id'],
                'name'              => $data['name'],
                'qty'               => $qty,
                'unit_price'        => $data['unit_price'],
                'amount'            => $amount,
                'date'              => $data['date'],
                'due_date'          => $dueDate,
                'useful_life_years' => $data['useful_life_years'] ?? $this->usefulLifeFor($data['category_id']),
                'created_by'        => auth()->id(),
            ]);

            $this->journal->postEquipmentPurchaseInvoice($purchase);

            $payment = $this->paymentRecorder->apply($purchase, 'out', $data['mode'], [
                'date'       => $data['date'],
                'method'     => $data['method'] ?? 'cash',
                'amount_now' => $data['amount_now'] ?? null,
                'payment_channel_id' => $data['payment_channel_id'] ?? null,
            ], $schedule);

            if ($payment) {
                $this->journal->postBillPayment($payment);
            }

            // Bought in an earlier month: the closed months are posted
            // now, so the reports are right as soon as it is saved.
            $this->depreciation->catchUpAsset($purchase->fresh(), Carbon::today());
        }, 'amount_now'));

        return back()->with('success', 'Equipment purchase recorded.');
    }

    /**
     * Edit an equipment purchase.
     *
     * A change that leaves the cost, the date and the useful life as
     * they were (a new name, another vendor or category with the same
     * life) touches no ledger entry: the depreciation already posted is
     * still right. It used to reverse every entry and zero the
     * accumulated depreciation, so the balance sheet showed the asset at
     * full cost until the next day's catch-up (audit F12).
     *
     * A change to the cost, the date or the useful life reverses the
     * purchase and every depreciation month, then posts them again from
     * the new figures straight away, inside the same lock the daily
     * catch-up takes. Payments are left untouched, as elsewhere.
     *
     * Equipment from the Opening Balance screen is corrected there
     * (UpdateEquipmentPurchaseRequest refuses it here).
     */
    public function update(UpdateEquipmentPurchaseRequest $request, EquipmentPurchase $equipmentPurchase): RedirectResponse
    {
        $data = $request->validated();

        $qty        = (float) ($data['qty'] ?? 1);
        $amount     = FinancialRules::money($qty * $data['unit_price']);

        // The asset keeps its own life unless the user types another one.
        // Another category without a typed life starts from its default.
        $usefulLife = (int) ($data['useful_life_years'] ?? ((int) $data['category_id'] === (int) $equipmentPurchase->category_id
            ? $equipmentPurchase->useful_life_years
            : $this->usefulLifeFor($data['category_id'])));

        $figuresChanged = abs($amount - (float) $equipmentPurchase->amount) > FinancialRules::AMOUNT_TOLERANCE
            || $data['date'] !== $equipmentPurchase->date->toDateString()
            || $usefulLife !== (int) $equipmentPurchase->useful_life_years;

        $attributes = [
            'vendor_id'         => $data['vendor_id'],
            'category_id'       => $data['category_id'],
            'name'              => $data['name'],
            'qty'               => $qty,
            'unit_price'        => $data['unit_price'],
            'amount'            => $amount,
            'date'              => $data['date'],
            // Correctable now — see the note in the Update*Request.
            'due_date'          => array_key_exists('due_date', $data) ? $data['due_date'] : $equipmentPurchase->due_date,
            'useful_life_years' => $usefulLife,
        ];

        if (! $figuresChanged) {
            DB::transaction(function () use ($equipmentPurchase, $attributes, $data) {
                $this->paymentRecorder->moveOpenInstallment($equipmentPurchase, $data['due_date'] ?? null);
                $equipmentPurchase->update($attributes);
                $this->paymentRecorder->rescaleInstallments($equipmentPurchase->fresh());
            });

            return back()->with('success', 'Equipment purchase updated.');
        }

        $companyId = (int) $equipmentPurchase->company_id;

        $this->depreciation->withCompanyLock($companyId, function () use ($equipmentPurchase, $attributes, $data) {
            DB::transaction(function () use ($equipmentPurchase, $attributes, $data) {
                $purchase = EquipmentPurchase::query()->lockForUpdate()->findOrFail($equipmentPurchase->id);
                // Compared with the date the form was checked against: a payment
                // saved since then may have moved the one on the locked row.
                $this->paymentRecorder->moveOpenInstallment($equipmentPurchase, $data['due_date'] ?? null);

                $this->journal->reverseEntriesFor($purchase);

                $purchase->update($attributes + [
                    'accumulated_depreciation' => 0,
                    'last_depreciated_through' => null,
                ]);

                $fresh = $purchase->fresh();

                $this->journal->postEquipmentPurchaseInvoice($fresh);

                $this->depreciation->catchUpAsset($fresh, Carbon::today());
                $this->paymentRecorder->rescaleInstallments($fresh);
            });
        });

        return back()->with('success', 'Equipment purchase updated.');
    }

    public function destroy(EquipmentPurchase $equipmentPurchase): RedirectResponse
    {
        $this->authorizeDelete();
        OpeningBalanceDocument::refuseChange($equipmentPurchase);

        DB::transaction(function () use ($equipmentPurchase) {
            $this->logDeletion(
                $equipmentPurchase,
                "Equipment purchase #{$equipmentPurchase->id} — ".($equipmentPurchase->vendor?->name ?? 'Unknown vendor').' — '.number_format((float) $equipmentPurchase->amount, 2)
            );

            $this->journal->reverseAllForPayable($equipmentPurchase);
            $equipmentPurchase->payments()->delete();
            $equipmentPurchase->installments()->delete();
            $equipmentPurchase->delete();
        });

        return back()->with('success', 'Equipment purchase deleted.');
    }

    private function usefulLifeFor(int $categoryId): int
    {
        return Category::find($categoryId)?->default_useful_life_years
            ?? Category::DEFAULT_EQUIPMENT_USEFUL_LIFE_YEARS;
    }
}
