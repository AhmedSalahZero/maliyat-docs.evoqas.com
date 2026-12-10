<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StoreProductionOrderRequest;
use App\Http\Requests\App\UpdateProductionOrderRequest;
// Used only by the parked 'expenseCategories' prop below.
use App\Models\Category;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Services\CompanyLock;
use App\Services\ProductionOrderService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ProductionOrderController
//  Location: app/Http/Controllers/App/ProductionOrderController.php
//
//  "Day Production" — only reachable at all for a company with
//  Production checked in its Business Type (see routes/web.php and
//  the frontend's businessType composable; there is no server-side
//  gate beyond that today since the items it needs — 'product' /
//  'raw_material' typed items — simply won't exist for a company
//  that never turned Production on).
// ══════════════════════════════════════════════════════════════════
class ProductionOrderController extends Controller
{
    public function __construct(
        private readonly ProductionOrderService $productionOrders,
        private readonly CompanyLock $companyLock,
    ) {}

    public function index(): Response
    {
        $orders = ProductionOrder::query()
            ->with(['item:id,name,base_unit_name', 'materialLines.item:id,name,base_unit_name'])
            ->latest('date')
            ->latest('id')
            ->paginate(20)
            ->through(fn (ProductionOrder $order) => [
                'id'               => $order->id,
                'date'             => $order->date->toDateString(),
                'item_id'          => $order->item_id,
                'item'             => $order->item?->name,
                'qty_produced'     => (float) $order->qty_produced,
                'base_unit_name'   => $order->item?->base_unit_name,
                'material_cost'    => (float) $order->material_cost,
                'labor_cost'       => (float) $order->labor_cost,
                'other_cost_total' => (float) $order->other_cost_total,
                'total_cost'       => (float) $order->total_cost,
                'unit_cost'        => (float) $order->unit_cost,
                'materials'        => $order->materialLines->map(fn ($line) => [
                    'item_id'   => $line->item_id,
                    'item'      => $line->item?->name,
                    'qty'       => (float) $line->qty,
                    'unit'      => $line->item?->base_unit_name,
                    'line_total' => (float) $line->line_total,
                ]),
                // ── PARKED with the "other costs" repeater ────────
                // See ProductionOrderService's class doc comment.
                // other_cost_total stays above: a legacy run entered
                // before the repeater was parked still has one, and
                // hiding it would misstate what that run cost.
                //
                // 'other_costs'      => $order->otherCostLines->map(fn ($line) => [
                //     'category_id' => $line->category_id,
                //     'description' => $line->description,
                //     'amount'      => (float) $line->amount,
                // ]),
            ]);

        return Inertia::render('App/ProductionOrders/Index', [
            'products'         => Item::query()->product()->orderBy('name')->get(['id', 'name', 'base_unit_name']),
            'rawMaterials'     => Item::query()->rawMaterial()->orderBy('name')->get(['id', 'name', 'base_unit_name']),
            // PARKED with the "other costs" repeater — the form has
            // no category picker left to feed.
            // 'expenseCategories' => Category::query()->expenseKind()->orderBy('name')->get(['id', 'name', 'name_ar']),
            'orders'           => $orders,
            // Labor estimated on runs that no payroll has settled yet,
            // and the times the owner released some of it on purpose.
            'laborWaiting'     => app(\App\Services\JournalService::class)->productionLaborOutstanding((int) auth()->user()->company_id),
            'laborCloseouts'   => \App\Models\ProductionLaborCloseout::query()
                ->latest('date')->latest('id')->limit(10)
                ->get(['id', 'date', 'amount', 'note'])
                ->map(fn ($c) => [
                    'id' => $c->id, 'date' => $c->date->toDateString(),
                    'amount' => (float) $c->amount, 'note' => $c->note,
                ]),
        ]);
    }

    public function store(StoreProductionOrderRequest $request): RedirectResponse
    {
        // The raw-material check again, under the lock: a sale or
        // another run taking the same stock at once (audit F8).
        $this->companyLock->run(auth()->user()->company_id, function () use ($request) {
            $request->revalidateUnderLock();
            $this->productionOrders->create($request->validated());
        });

        return back()->with('success', 'Production order recorded.');
    }

    /**
     * Correct a run that was entered wrong.
     *
     * Deliberately NOT behind authorizeDelete(): an edit reverses and
     * re-posts, leaving the whole trail in the ledger, so an employee
     * fixing their own typo is a normal correction. Deleting is the
     * restricted action, because that is the one that destroys the
     * record — see Controller::authorizeDelete().
     */
    public function update(UpdateProductionOrderRequest $request, ProductionOrder $productionOrder): RedirectResponse
    {
        $problem = $this->companyLock->run((int) $productionOrder->company_id, function () use ($request, $productionOrder) {
            $request->revalidateUnderLock();
            $productionOrder->refresh();
            $data = $request->validated();

            // Read under the lock, so a close-out or payroll saved at
            // the same moment is counted.
            if ($problem = $this->productionOrders->laborSettledProblem($productionOrder, (float) ($data['labor_cost'] ?? 0), $data['date'])) {
                return $problem;
            }

            $this->productionOrders->update($productionOrder, $data);

            return null;
        });

        if ($problem !== null) {
            // On the field the user changed: the date when only the
            // date moved, the labor otherwise.
            $field = (float) $request->validated('labor_cost', 0) >= (float) $productionOrder->labor_cost
                && \Illuminate\Support\Carbon::parse($request->validated('date'))->toDateString() !== $productionOrder->date->toDateString()
                ? 'date' : 'labor_cost';

            return back()->with('error', $problem)->withErrors([$field => $problem]);
        }

        return back()->with('success', 'Production order updated.');
    }

    public function destroy(ProductionOrder $productionOrder): RedirectResponse
    {
        $this->authorizeDelete();

        // Refused if the product this run made was already sold —
        // those sales would be left with no stock and costed at zero
        // (see App\Services\StockTimeline). The raw materials going
        // back into stock can never cause that, so only the product
        // is checked.
        // Checked under the lock, so a sale of the product saved at
        // the same moment is counted (audit F8).
        return $this->companyLock->run((int) $productionOrder->company_id, function () use ($productionOrder) {
            $productionOrder->refresh();

            $problem = app(\App\Services\StockTimeline::class)->removalProblem([
                (int) $productionOrder->item_id => [[$productionOrder->date->toDateString(), -(float) $productionOrder->qty_produced]],
            ]);

            if ($problem) {
                return back()->with('error', $problem);
            }

            if ($problem = $this->productionOrders->laborSettledProblem($productionOrder, 0.0, $productionOrder->date->toDateString(), deleting: true)) {
                return back()->with('error', $problem);
            }

            $this->productionOrders->delete($productionOrder);

            return back()->with('success', 'Production order deleted.');
        });
    }
}
