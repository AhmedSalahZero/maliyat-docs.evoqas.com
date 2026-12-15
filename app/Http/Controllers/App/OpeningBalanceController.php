<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\SaveOpeningBalanceLineRequest;
use App\Http\Requests\App\StoreOpeningBalanceRequest;
use App\Http\Requests\App\UpdateOpeningCashBankRequest;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Item;
use App\Models\PaymentChannel;
use App\Models\Vendor;
use App\Services\OpeningBalanceService;
use App\Support\OpeningBalanceWindow;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — OpeningBalanceController
//  Location: app/Http/Controllers/App/OpeningBalanceController.php
//
//  One screen, one submission: cash/bank + any customers who owe
//  money + any suppliers still owed money + starting inventory +
//  already-owned equipment, all entered once and posted together
//  by OpeningBalanceService. Once posted, a company admin corrects it
//  line by line here, for six months from the day the company was
//  created (OpeningBalanceWindow).
// ══════════════════════════════════════════════════════════════════
class OpeningBalanceController extends Controller
{
    public function __construct(
        private readonly OpeningBalanceService $openingBalances,
    ) {}

    public function index(): Response
    {
        $companyId = auth()->user()->company_id;
        $company = Company::query()->findOrFail($companyId);

        // Self-heal for companies created before the default
        // equipment-category list existed — same as
        // EquipmentPurchaseController::index().
        Category::seedDefaults($companyId);

        return Inertia::render('App/Settings/OpeningBalance', [
            ...$this->openingBalances->data($companyId),
            'customers'  => Customer::query()->orderBy('name')->get(['id', 'name']),
            'vendors'    => Vendor::query()->selectable()->orderBy('name')->get(['id', 'name']),
            'items'      => Item::query()->orderBy('name')->get(['id', 'name', 'uom', 'qty_per_uom', 'base_unit_name']),
            // With the useful life: the Edit window empties the depreciation
            // field only when a new type changes it.
            'equipmentCategories' => Category::query()->equipmentKind()->orderBy('name')
                ->get(['id', 'name', 'name_ar', 'default_useful_life_years'])
                ->map(fn (Category $c) => [
                    'id' => $c->id, 'name' => $c->name, 'name_ar' => $c->name_ar,
                    'useful_life_years' => (int) ($c->default_useful_life_years ?? Category::DEFAULT_EQUIPMENT_USEFUL_LIFE_YEARS),
                ]),
            'paymentChannels' => PaymentChannel::query()->orderBy('name')->get(['id', 'name']),
            'canManage'  => auth()->user()->isCompanyAdmin(),
            'windowOpen' => OpeningBalanceWindow::isOpen($company),
            'lastDay'    => OpeningBalanceWindow::lastDay($company)->toDateString(),
        ]);
    }

    public function store(StoreOpeningBalanceRequest $request): RedirectResponse
    {
        if ($closed = OpeningBalanceWindow::refusal(auth()->user())) {
            return back()->with('error', $closed);
        }

        $this->openingBalances->submit(auth()->user()->company_id, $request->validated());

        return redirect()
            ->route('app.opening-balance.index')
            ->with('success', 'Opening balance posted.');
    }

    public function updateCashBank(UpdateOpeningCashBankRequest $request): RedirectResponse
    {
        if ($closed = OpeningBalanceWindow::refusal(auth()->user())) {
            return back()->with('error', $closed);
        }

        $data = $request->validated();
        $this->openingBalances->updateCashBank(
            auth()->user()->company_id,
            (float) ($data['cash_amount'] ?? 0),
            (float) ($data['bank_amount'] ?? 0),
        );

        return back()->with('success', 'Opening balance updated.');
    }

    /** Add a line to a posted opening balance. */
    public function storeLine(SaveOpeningBalanceLineRequest $request, string $kind): RedirectResponse
    {
        return $this->saveLine($request, $kind, null);
    }

    public function updateLine(SaveOpeningBalanceLineRequest $request, string $kind, int $id): RedirectResponse
    {
        return $this->saveLine($request, $kind, $id);
    }

    public function destroyLine(string $kind, int $id): RedirectResponse
    {
        abort_unless(auth()->user()->isCompanyAdmin(), 403);

        if ($closed = OpeningBalanceWindow::refusal(auth()->user())) {
            return back()->with('error', $closed);
        }

        $companyId = auth()->user()->company_id;

        match ($kind) {
            'customers' => $this->openingBalances->deleteCustomer($companyId, $id),
            'suppliers' => $this->openingBalances->deleteSupplier($companyId, $id),
            'inventory' => $this->openingBalances->deleteInventoryLine($companyId, $id),
            'equipment' => $this->openingBalances->deleteEquipment($companyId, $id),
        };

        return back()->with('success', 'Opening balance updated.');
    }

    private function saveLine(SaveOpeningBalanceLineRequest $request, string $kind, ?int $id): RedirectResponse
    {
        if ($closed = OpeningBalanceWindow::refusal(auth()->user())) {
            return back()->with('error', $closed);
        }

        $companyId = auth()->user()->company_id;
        $row = $request->validated();

        match ($kind) {
            'customers' => $this->openingBalances->saveCustomer($companyId, $id, $row),
            'suppliers' => $this->openingBalances->saveSupplier($companyId, $id, $row),
            'inventory' => $this->openingBalances->saveInventoryLine($companyId, $id, $row),
            'equipment' => $this->openingBalances->saveEquipment($companyId, $id, $row),
        };

        return back()->with('success', 'Opening balance updated.');
    }
}
