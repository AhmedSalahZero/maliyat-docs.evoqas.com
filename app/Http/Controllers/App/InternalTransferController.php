<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StoreInternalTransferRequest;
use App\Models\InternalTransfer;
use App\Services\InternalTransferService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — InternalTransferController
//  Location: app/Http/Controllers/App/InternalTransferController.php
//
//  Internal Money Transfer / تحويل داخلي للنقدية — move money between
//  the cash box (safe), the bank and the electronic wallet. A wrong
//  transfer is deleted and entered again (there is no edit), so the
//  history always shows what really happened.
// ══════════════════════════════════════════════════════════════════
class InternalTransferController extends Controller
{
    public function __construct(private readonly InternalTransferService $transfers) {}

    public function index(): Response
    {
        $companyId = auth()->user()->company_id;

        $rows = InternalTransfer::query()
            ->latest('date')
            ->latest('id')
            ->paginate(20)
            ->through(fn (InternalTransfer $t) => [
                'id'     => $t->id,
                'type'   => $t->type,
                'amount' => (float) $t->amount,
                'date'   => $t->date->toDateString(),
                'note'   => $t->note,
            ]);

        return Inertia::render('App/InternalTransfers/Index', [
            'balances'  => $this->transfers->balances($companyId),
            'transfers' => $rows,
        ]);
    }

    public function store(StoreInternalTransferRequest $request): RedirectResponse
    {
        $this->transfers->create(auth()->user()->company_id, $request->validated());

        return back()->with('success', __('common.transfer_recorded'));
    }

    public function destroy(InternalTransfer $internalTransfer): RedirectResponse
    {
        $this->authorizeDelete();

        $this->transfers->delete($internalTransfer, function (InternalTransfer $t) {
            $this->logDeletion($t, "Internal transfer #{$t->id} — {$t->type} — ".number_format((float) $t->amount, 2));
        });

        return back()->with('success', __('common.transfer_deleted'));
    }
}
