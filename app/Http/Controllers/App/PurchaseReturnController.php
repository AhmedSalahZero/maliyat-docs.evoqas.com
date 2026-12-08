<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StorePurchaseReturnRequest;
use App\Models\InventoryPurchase;
use App\Models\PurchaseReturn;
use App\Services\CashBalanceGuard;
use App\Services\CompanyLock;
use App\Services\PurchaseReturnService;
use Illuminate\Http\RedirectResponse;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — PurchaseReturnController
//  Location: app/Http/Controllers/App/PurchaseReturnController.php
//
//  "Apply quantity return" on an inventory purchase: goods sent back
//  to the supplier. All the accounting lives in PurchaseReturnService.
//
//    store    record a return against one purchase
//    destroy  take a return back out (entered by mistake) —
//             company-admin only, logged in the deletion log.
// ══════════════════════════════════════════════════════════════════
class PurchaseReturnController extends Controller
{
    public function __construct(
        private readonly PurchaseReturnService $returns,
        private readonly CashBalanceGuard $cash,
        private readonly CompanyLock $companyLock,
    ) {}

    public function store(StorePurchaseReturnRequest $request, InventoryPurchase $inventoryPurchase): RedirectResponse
    {
        // Under the company lock, so the stock check inside record()
        // counts a sale of the same item saved at the same moment (audit F8).
        $this->companyLock->run((int) $inventoryPurchase->company_id, fn () => $this->returns->record($inventoryPurchase, $request->validated()));

        return back()->with('success', __('common.purchase_return_recorded'));
    }

    public function destroy(PurchaseReturn $purchaseReturn): RedirectResponse
    {
        $this->authorizeDelete();

        $this->cash->run(auth()->user()->company_id, function () use ($purchaseReturn) {
            $this->logDeletion(
                $purchaseReturn,
                "Purchase return #{$purchaseReturn->id} — purchase #{$purchaseReturn->inventory_purchase_id} — ".number_format((float) $purchaseReturn->amount, 2),
                ['lines' => $purchaseReturn->lines->toArray()]
            );

            $this->returns->delete($purchaseReturn);
        }, 'amount', 'errors.cash_not_enough_delete');

        return back()->with('success', __('common.purchase_return_deleted'));
    }
}
