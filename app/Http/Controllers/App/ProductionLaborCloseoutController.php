<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\ProductionLaborCloseout;
use App\Services\CompanyLock;
use App\Services\JournalService;
use App\Support\DeletionLogger;
use App\Support\FinancialRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — "Close out remaining labor estimate"
//
//  Labor is estimated on every production run and settled when the
//  real payroll is ticked "This is Production Labor". A payroll only
//  settles up to its own amount (see ExpenseController), so an estimate
//  that will never be paid stays waiting. This is the deliberate,
//  recorded way to release it — and the only way Cost of Goods Sold is
//  ever credited for labor. Deleting the record puts the estimate back.
// ══════════════════════════════════════════════════════════════════
class ProductionLaborCloseoutController extends Controller
{
    public function __construct(
        private readonly JournalService $journal,
        private readonly CompanyLock $companyLock,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $companyId = (int) auth()->user()->company_id;

        $data = $request->validate([
            'date'   => ['required', ...FinancialRules::date()],
            'amount' => ['required', ...FinancialRules::amount()],
            'note'   => ['nullable', 'string', 'max:255'],
        ]);

        return $this->companyLock->run($companyId, function () use ($data, $companyId) {
            // Under the lock, so two people closing out at once cannot
            // release the same estimate twice.
            $waiting = $this->journal->productionLaborOutstanding($companyId, $data['date']);

            if ((float) $data['amount'] > $waiting + FinancialRules::AMOUNT_TOLERANCE) {
                return back()->withErrors([
                    'amount' => __('errors.labor_closeout_too_high', ['waiting' => number_format($waiting, 2)]),
                ]);
            }

            DB::transaction(function () use ($data, $companyId) {
                $closeout = ProductionLaborCloseout::create([
                    'company_id' => $companyId,
                    'date'       => $data['date'],
                    'amount'     => $data['amount'],
                    'note'       => $data['note'] ?? null,
                    'created_by' => auth()->id(),
                ]);

                $this->journal->postProductionLaborCloseout($closeout);
            });

            return back()->with('success', __('common.labor_closeout_recorded'));
        });
    }

    public function destroy(ProductionLaborCloseout $productionLaborCloseout): RedirectResponse
    {
        $this->authorizeDelete();

        $gone = $this->companyLock->run((int) $productionLaborCloseout->company_id, function () use ($productionLaborCloseout) {
            // Read again under the lock: someone else may have deleted
            // it while this request waited.
            $productionLaborCloseout = ProductionLaborCloseout::query()->whereKey($productionLaborCloseout->id)->first();

            if (! $productionLaborCloseout) {
                return true;
            }

            DB::transaction(function () use ($productionLaborCloseout) {
                DeletionLogger::log(
                    $productionLaborCloseout,
                    'Labor estimate close-out — '.number_format((float) $productionLaborCloseout->amount, 2),
                );

                $this->journal->reverseEntriesFor($productionLaborCloseout);
                $productionLaborCloseout->delete();
            });

            return false;
        });

        if ($gone) {
            return back()->with('error', __('errors.already_deleted'));
        }

        return back()->with('success', __('common.labor_closeout_deleted'));
    }
}
