<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StoreEquipmentPurchaseRequest;
use App\Http\Requests\App\UpdateEquipmentPurchaseRequest;
use App\Models\Account;
use App\Models\Category;
use App\Models\EquipmentPurchase;
use App\Models\OpeningBalance;
use App\Models\PaymentChannel;
use App\Models\Vendor;
use App\Services\CashBalanceGuard;
use App\Services\DepreciationService;
use App\Services\JournalService;
use App\Services\OpeningBalanceService;
use App\Services\PaymentRecorderService;
use App\Support\FinancialRules;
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
//  DEPRECIATION — entirely invisible here and in the UI. Every
//  purchase snapshots a useful_life_years figure from its category
//  (Category::default_useful_life_years — Machine 10yr, Vehicle
//  5yr, Mobile/Computer 3yr, Furniture 5yr, anything else 5yr) at
//  the moment it's bought, so a later change to the category's
//  default never retroactively changes an already-purchased
//  asset's depreciation. The actual monthly posting is a separate
//  scheduled process — see app/Console/Commands/RunDepreciation.php.
//  Nothing about useful life, accumulated depreciation, or a
//  depreciation expense is ever shown to the user.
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
        private readonly OpeningBalanceService $openingBalances,
        private readonly CashBalanceGuard $cash,
    ) {}

    public function index(): Response
    {
        // Self-heal for companies created before the default category
        // list (and its useful-life years) existed.
        Category::seedDefaults(auth()->user()->company_id);

        $purchases = EquipmentPurchase::query()
            ->with(['vendor:id,name', 'category:id,name', 'payments'])
            ->latest('date')
            ->latest('id')
            ->paginate(20)
            ->through(fn (EquipmentPurchase $purchase) => [
                'id'             => $purchase->id,
                'date'           => $purchase->date->toDateString(),
                'due_date'    => $purchase->due_date?->toDateString(),
                'vendor_id'      => $purchase->vendor_id,
                'vendor'         => $purchase->vendor?->name,
                'category_id'    => $purchase->category_id,
                'category'       => $purchase->category?->name,
                'name'           => $purchase->name,
                'qty'            => (float) $purchase->qty,
                'unit_price'     => (float) $purchase->unit_price,
                'amount'         => (float) $purchase->amount,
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
            'categories'      => Category::query()->equipmentKind()->orderBy('name')->get(['id', 'name', 'name_ar']),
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
        $this->cash->run(auth()->user()->company_id, function () use ($data, $qty, $amount, $dueDate, $schedule) {
            $purchase = EquipmentPurchase::create([
                'vendor_id'         => $data['vendor_id'],
                'category_id'       => $data['category_id'],
                'name'              => $data['name'],
                'qty'               => $qty,
                'unit_price'        => $data['unit_price'],
                'amount'            => $amount,
                'date'              => $data['date'],
                'due_date'          => $dueDate,
                'useful_life_years' => $this->usefulLifeFor($data['category_id']),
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
        }, 'amount_now');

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
     * Equipment from the Opening Balance screen keeps its opening
     * entry against Owner's Equity and the depreciation it had already
     * taken before the opening date (audit F1).
     */
    public function update(UpdateEquipmentPurchaseRequest $request, EquipmentPurchase $equipmentPurchase): RedirectResponse
    {
        $data = $request->validated();

        $qty        = (float) ($data['qty'] ?? 1);
        $amount     = FinancialRules::money($qty * $data['unit_price']);
        $usefulLife = $this->usefulLifeFor($data['category_id']);

        $figuresChanged = abs($amount - (float) $equipmentPurchase->amount) > FinancialRules::AMOUNT_TOLERANCE
            || $data['date'] !== $equipmentPurchase->date->toDateString()
            || $usefulLife !== (int) $equipmentPurchase->useful_life_years;

        $attributes = [
            // The Opening Balance screen files opening equipment under
            // its own system vendor: it was never bought from anyone.
            'vendor_id'         => $equipmentPurchase->is_opening_balance ? $equipmentPurchase->vendor_id : $data['vendor_id'],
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
            $equipmentPurchase->update($attributes);
            $this->paymentRecorder->rescaleInstallments($equipmentPurchase->fresh());

            return back()->with('success', 'Equipment purchase updated.');
        }

        $companyId = (int) $equipmentPurchase->company_id;

        $this->depreciation->withCompanyLock($companyId, function () use ($equipmentPurchase, $attributes) {
            DB::transaction(function () use ($equipmentPurchase, $attributes) {
                $purchase = EquipmentPurchase::query()->lockForUpdate()->findOrFail($equipmentPurchase->id);

                [$accumulated, $depreciatedThrough] = $purchase->is_opening_balance
                    ? $this->openingDepreciationAfterEdit($purchase, $attributes)
                    : [0.0, null];

                $this->journal->reverseEntriesFor($purchase);

                $purchase->update($attributes + [
                    'accumulated_depreciation' => $accumulated,
                    'last_depreciated_through' => $depreciatedThrough,
                ]);

                $fresh = $purchase->fresh();

                if ($fresh->is_opening_balance) {
                    $this->journal->postOpeningBalanceEquipment($fresh);
                } else {
                    $this->journal->postEquipmentPurchaseInvoice($fresh);
                }

                $this->depreciation->catchUpAsset($fresh, Carbon::today());
                $this->paymentRecorder->rescaleInstallments($fresh);
            });
        });

        return back()->with('success', 'Equipment purchase updated.');
    }

    /**
     * The depreciation an opening asset had already taken before the
     * company started using the app, for its new figures. It is the
     * stored total minus the months the app has posted since, scaled
     * by the new cost over the old one.
     *
     * @return array{0: float, 1: ?string}
     */
    private function openingDepreciationAfterEdit(EquipmentPurchase $purchase, array $attributes): array
    {
        $postedByApp = (float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.source_type', EquipmentPurchase::class)
            ->where('journal_entries.source_id', $purchase->id)
            ->where('accounts.code', Account::DEPRECIATION_EXPENSE)
            ->selectRaw('COALESCE(SUM(journal_lines.debit) - SUM(journal_lines.credit), 0) as net')
            ->value('net');

        $beforeApp = max(0.0, round((float) $purchase->accumulated_depreciation - $postedByApp, 2));

        // A corrected cost scales what was taken before the app in the
        // same proportion: 12,000 on a 30,000 van becomes 14,400 when
        // the van really cost 36,000 (decision 2026-12-08).
        $oldCost = (float) $purchase->amount;
        if ($oldCost > 0) {
            $beforeApp = round($beforeApp * (float) $attributes['amount'] / $oldCost, 2);
        }

        $openingDate = OpeningBalance::query()
            ->where('company_id', $purchase->company_id)
            ->value('opening_date');

        return $this->openingBalances->openingDepreciation(
            (float) $attributes['amount'],
            (int) $attributes['useful_life_years'],
            $attributes['date'],
            $openingDate ? Carbon::parse($openingDate)->toDateString() : $attributes['date'],
            $beforeApp,
        );
    }

    public function destroy(EquipmentPurchase $equipmentPurchase): RedirectResponse
    {
        $this->authorizeDelete();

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
