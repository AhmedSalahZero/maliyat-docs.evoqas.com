<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Concerns\ReadsReportDates;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Owner;
use App\Models\Vendor;
use App\Services\Reports\ReportDataService;
use App\Support\FinancialRules;
use App\Support\Reports\ExcelReportExporter;
use App\Support\Reports\PdfReportExporter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — ReportExportController
//  Location: app/Http/Controllers/App/ReportExportController.php
//
//  One method per report, each doing the same three things:
//    1. Ask ReportDataService for the numbers (the exact same call
//       ReportController makes for the on-screen page).
//    2. Shape those numbers into the generic "report document"
//       array (title/subtitle/meta/stats/sections — see
//       ExcelReportExporter's doc comment for the exact shape).
//    3. Hand that array to ExcelReportExporter or PdfReportExporter
//       depending on the {format} route segment ("excel" or "pdf").
//
//  Labels are kept bilingual here (not pulled from the frontend's
//  appTranslations.js) since this controller never touches Vue —
//  see $this->labels(). Only the ~40 words a report file needs.
// ══════════════════════════════════════════════════════════════════
class ReportExportController extends Controller
{
    use ReadsReportDates;

    public function __construct(private readonly ReportDataService $reports) {}

    public function ledger(Request $request, string $format): Response
    {
        [$from, $to] = $this->reports->monthRange(...$this->reportRange($request));
        $entries = $this->reports->ledger($from, $to);
        $l = $this->labels();
        $currency = $this->currency();

        $statusLabel = fn (?string $s) => $s === null ? '—' : $l['status_'.$s];
        $typeLabel   = fn (string $t) => $l['type_'.$t];

        $rows = $entries->map(fn ($e) => [
            $e['date'],
            $typeLabel($e['type']),
            $e['party'] ?? '—',
            $this->money($e['amount'], $currency),
            $this->money($e['balance'], $currency),
            $statusLabel($e['status']),
        ])->all();

        $doc = $this->baseDoc($l['report_ledger'], $from, $to, [
            [
                'columns' => [
                    ['label' => $l['date']], ['label' => $l['type']], ['label' => $l['party']],
                    ['label' => $l['amount'], 'align' => 'end'], ['label' => $l['balance'], 'align' => 'end'], ['label' => $l['status']],
                ],
                'rows' => $rows,
            ],
        ]);

        return $this->respond($format, $doc, 'ledger-'.$from.'-to-'.$to);
    }

    public function profitAndLoss(Request $request, string $format): Response
    {
        [$from, $to] = $this->reports->monthRange(...$this->reportRange($request));
        $data = $this->reports->profitAndLoss($from, $to);
        $l = $this->labels();
        $currency = $this->currency();

        $pct = fn (float $v) => number_format($v, 1).'%';
        $amountCell = fn (float $v) => $this->money($v, $currency);

        // ONE table, top to bottom, exactly matching ProfitAndLoss.vue's
        // `rows` computed property — a section heading, its child
        // lines, a total, repeated for Revenue / Cost of Goods Sold /
        // Operating Expenses, with Gross Profit and Net Profit as
        // their own bold result rows in the flow. See
        // ExcelReportExporter's doc comment for the row shape.
        $rows = [];

        $rows[] = ['cells' => [$l['revenue'], '', ''], 'emphasis' => 'heading'];
        foreach ($data['income_by_item'] as $r) {
            $rows[] = ['cells' => [$r->item, $amountCell((float) $r->total), $pct((float) $r->percent_of_revenue)], 'indent' => true];
        }
        $rows[] = ['cells' => [$l['total_revenue'], $amountCell($data['revenue']), $pct($data['revenue_percent'])], 'emphasis' => 'total'];

        if ($data['show_cost_of_goods_sold_by_item']) {
            $rows[] = ['cells' => [$l['cost_of_goods_sold'], '', ''], 'emphasis' => 'heading'];
            foreach ($data['cost_of_goods_sold_by_item'] as $r) {
                $label = ($r->kind ?? null) === 'labor_variance' ? $l['cogs_labor_variance'] : $r->item;
                $rows[] = ['cells' => [$label, $amountCell((float) $r->total), $pct((float) $r->percent_of_revenue)], 'indent' => true];
            }
            $rows[] = ['cells' => [$l['total_cost_of_goods_sold'], $amountCell($data['cost_of_goods_sold']), $pct($data['cost_of_goods_sold_percent'])], 'emphasis' => 'total'];
            $rows[] = ['cells' => [$l['gross_profit'], $amountCell($data['gross_profit']), $pct($data['gross_profit_percent'])], 'emphasis' => 'result'];
        }

        $rows[] = ['cells' => [$l['operating_expenses'], '', ''], 'emphasis' => 'heading'];
        foreach ($data['expenses_by_category'] as $r) {
            $rows[] = ['cells' => [app()->getLocale() === 'ar' && $r->category_ar ? $r->category_ar : $r->category, $amountCell((float) $r->total), $pct((float) $r->percent_of_revenue)], 'indent' => true];
        }
        $rows[] = ['cells' => [$l['total_operating_expenses'], $amountCell($data['operating_expenses']), $pct($data['operating_expenses_percent'])], 'emphasis' => 'total'];

        $rows[] = ['cells' => [$l['net_profit'], $amountCell($data['net_profit']), $pct($data['net_profit_percent'])], 'emphasis' => 'result'];

        // Profit paid out to owners, under Net Profit, only when there
        // was any: the same rows ProfitAndLoss.vue shows (audit F19).
        if (abs((float) $data['owners_profit_pay']) > FinancialRules::AMOUNT_TOLERANCE) {
            $rows[] = ['cells' => [$l['use_of_profit'], '', ''], 'emphasis' => 'heading'];
            $rows[] = ['cells' => [$l['use_of_profit_note'], '', ''], 'indent' => true];
            $rows[] = ['cells' => [$l['owners_profit_pay'], $amountCell((float) $data['owners_profit_pay']), $pct((float) $data['owners_profit_pay_percent'])], 'indent' => true];
            $rows[] = ['cells' => [$l['net_profit_after_owners_draw'], $amountCell((float) $data['net_profit_after_owners_draw']), $pct((float) $data['net_profit_after_owners_draw_percent'])], 'emphasis' => 'total'];
        }

        $doc = $this->baseDoc($l['report_pl'], $from, $to, [
            [
                'columns' => [
                    ['label' => $l['description']],
                    ['label' => $l['amount'], 'align' => 'end'],
                    ['label' => $l['percent_of_revenue'], 'align' => 'end'],
                ],
                'rows' => $rows,
            ],
        ]);

        return $this->respond($format, $doc, 'profit-and-loss-'.$from.'-to-'.$to);
    }

    public function customerStatement(Request $request, Customer $customer, string $format): Response
    {
        [$from, $to] = $this->statementRange($request);

        $data = $this->reports->customerStatement($customer, $from, $to);
        $l = $this->labels();
        $currency = $this->currency();

        $rows = $data['entries']->map(fn ($e) => [
            $e['date'],
            $e['ref'],
            $e['debit'] > 0 ? $this->money($e['debit'], $currency) : '—',
            $e['credit'] > 0 ? $this->money($e['credit'], $currency) : '—',
            $this->money($e['running_balance'], $currency),
        ])->all();

        // The brought-forward figure leads the table when a range is
        // in play, or the first running balance appears to come from
        // nowhere.
        if ($from) {
            array_unshift($rows, [
                $from, $l['balance_brought_forward'], '—', '—',
                $this->money($data['opening_balance'], $currency),
            ]);
        }

        $doc = $this->baseDoc($l['report_customer_statement'].' — '.$customer->name, $from, $to, [
            [
                'columns' => [
                    ['label' => $l['date']], ['label' => $l['reference']],
                    ['label' => $l['debit'], 'align' => 'end'], ['label' => $l['credit'], 'align' => 'end'],
                    ['label' => $l['running_balance'], 'align' => 'end'],
                ],
                'rows' => $rows,
                'totals' => ['', '', '', $l['total_balance'], $this->money($data['balance'], $currency)],
            ],
        ]);

        return $this->respond($format, $doc, 'customer-statement-'.str($customer->name)->slug());
    }

    public function supplierStatement(Request $request, Vendor $vendor, string $format): Response
    {
        [$from, $to] = $this->statementRange($request);

        $data = $this->reports->supplierStatement($vendor, $from, $to);
        $l = $this->labels();
        $currency = $this->currency();

        $rows = $data['entries']->map(fn ($e) => [
            $e['date'],
            $e['ref'],
            $e['debit'] > 0 ? $this->money($e['debit'], $currency) : '—',
            $e['credit_owed'] > 0 ? $this->money($e['credit_owed'], $currency) : '—',
            $this->money($e['running_balance'], $currency),
        ])->all();

        if ($from) {
            array_unshift($rows, [
                $from, $l['balance_brought_forward'], '—', '—',
                $this->money($data['opening_balance'], $currency),
            ]);
        }

        $doc = $this->baseDoc($l['report_supplier_statement'].' — '.$vendor->name, $from, $to, [
            [
                'columns' => [
                    ['label' => $l['date']], ['label' => $l['reference']],
                    ['label' => $l['paid'], 'align' => 'end'], ['label' => $l['owed'], 'align' => 'end'],
                    ['label' => $l['running_balance'], 'align' => 'end'],
                ],
                'rows' => $rows,
                'totals' => ['', '', '', $l['total_balance'], $this->money($data['balance'], $currency)],
            ],
        ]);

        return $this->respond($format, $doc, 'supplier-statement-'.str($vendor->name)->slug());
    }

    public function inventoryStatement(Request $request, string $format): Response
    {
        $itemId = $request->filled('item_id') ? $request->integer('item_id') : null;
        [$from, $to] = $this->statementRange($request);
        $data   = $this->reports->inventoryStatement($itemId, $from, $to);
        $l = $this->labels();
        $currency = $this->currency();

        if ($data['selected']) {
            $item = $data['selected'];

            $historyTypeLabels = [
                'purchase' => $l['type_inventory_purchase'],
                'sale'     => $l['type_sale'],
                'produced' => $l['type_produced'],
                'consumed' => $l['type_consumed'],
                'sale_return'     => $l['type_sale_return'],
                'purchase_return' => $l['type_purchase_return'],
            ];

            $rows = $data['history']->map(fn ($h) => [
                $h['date'],
                $historyTypeLabels[$h['type']] ?? $h['type'],
                $h['ref'],
                ($h['qty'] >= 0 ? '+' : '').$this->qty($h['qty']).' '.$item['base_unit_name'],
                $this->money($h['unit_price'], $currency),
                $this->qty($h['stock_after']).' '.$item['base_unit_name'],
            ])->all();

            $doc = $this->baseDoc($l['report_inventory_statement'].' — '.$item['name'], $from, $to, [
                [
                    'columns' => [
                        ['label' => $l['date']], ['label' => $l['type']], ['label' => $l['reference']],
                        ['label' => $l['qty'], 'align' => 'end'], ['label' => $l['unit_price'], 'align' => 'end'],
                        ['label' => $l['stock_after'], 'align' => 'end'],
                    ],
                    'rows' => $rows,
                ],
            ]);

            $doc['stats'] = [
                ['label' => $l['total_in'], 'value' => $this->qty($item['total_in_base']).' '.$item['base_unit_name'], 'tone' => 'income'],
                ['label' => $l['total_out'], 'value' => $this->qty($item['total_out_base']).' '.$item['base_unit_name'], 'tone' => 'expense'],
                ['label' => $l['current_stock'], 'value' => $this->qty($item['current_stock']).' '.$item['base_unit_name'], 'tone' => 'primary'],
            ];

            return $this->respond($format, $doc, 'inventory-'.str($item['name'])->slug());
        }

        $rows = collect($data['items'])->map(fn ($it) => [
            $it['name'],
            $this->qty($it['total_in_base']).' '.$it['base_unit_name'],
            $this->qty($it['total_out_base']).' '.$it['base_unit_name'],
            $this->qty($it['current_stock']).' '.$it['base_unit_name'],
            $it['avg_purchase_cost'] !== null ? $this->money($it['avg_purchase_cost'], $currency) : '—',
            $this->money($it['stock_value'], $currency),
        ])->all();

        $doc = $this->baseDoc($l['report_inventory_statement'], $from, $to, [
            [
                'columns' => [
                    ['label' => $l['item']], ['label' => $l['total_in'], 'align' => 'end'],
                    ['label' => $l['total_out'], 'align' => 'end'], ['label' => $l['current_stock'], 'align' => 'end'],
                    ['label' => $l['avg_cost'], 'align' => 'end'], ['label' => $l['stock_value'], 'align' => 'end'],
                ],
                'rows' => $rows,
                'totals' => ['', '', '', '', $l['total_stock_value'], $this->money($data['total_stock_value'], $currency)],
            ],
        ]);

        return $this->respond($format, $doc, 'inventory-statement');
    }

    public function cashFlow(Request $request, string $format): Response
    {
        [$from, $to] = $this->reports->monthRange(...$this->reportRange($request));
        $data = $this->reports->cashFlow($from, $to);
        $l = $this->labels();
        $currency = $this->currency();

        $byMethod = collect($data['by_method'])->groupBy('method')->map(function ($rows, $method) {
            return [
                'method' => $method,
                'in'     => (float) $rows->firstWhere('direction', 'in')?->total ?? 0,
                'out'    => (float) $rows->firstWhere('direction', 'out')?->total ?? 0,
            ];
        })->values();

        // Each amount with its currency, and the difference from the total
        // above only when there is one, as on the screen.
        $byAccount = collect($data['by_account'])->map(fn ($a) => [
            $l['place_'.$a['account']],
            ...array_map(fn (string $key) => $this->money($a[$key], $currency), ['opening', 'in', 'out', 'transfers', 'closing']),
        ]);

        if (abs($data['account_difference']) > FinancialRules::AMOUNT_TOLERANCE) {
            $byAccount->push([$l['account_difference'], '', '', '', '', $this->money($data['account_difference'], $currency)]);
        }

        $doc = $this->baseDoc($l['report_cashflow'], $from, $to, [
            [
                'heading' => $l['by_account'],
                'columns' => [
                    ['label' => $l['account_place']], ['label' => $l['account_opening'], 'align' => 'end'],
                    ['label' => $l['cash_in'], 'align' => 'end'], ['label' => $l['cash_out'], 'align' => 'end'],
                    ['label' => $l['account_transfers'], 'align' => 'end'], ['label' => $l['account_closing'], 'align' => 'end'],
                ],
                'rows'    => $byAccount->all(),
            ],
            [
                'heading' => $l['by_method'],
                'columns' => [['label' => $l['method']], ['label' => $l['cash_in'], 'align' => 'end'], ['label' => $l['cash_out'], 'align' => 'end']],
                'rows'    => $byMethod->map(fn ($m) => [$l['method_'.$m['method']] ?? ucfirst($m['method']), $this->money($m['in'], $currency), $this->money($m['out'], $currency)])->all(),
            ],
            [
                'heading' => $l['movements'],
                'columns' => [
                    ['label' => $l['date']], ['label' => $l['party']], ['label' => $l['method']],
                    ['label' => $l['direction']], ['label' => $l['amount'], 'align' => 'end'],
                ],
                'rows' => collect($data['movements'])->map(fn ($m) => [
                    $m['date'], $m['party'], $l['method_'.$m['method']] ?? ucfirst($m['method']),
                    $m['direction'] === 'in' ? $l['cash_in'] : $l['cash_out'],
                    ($m['direction'] === 'in' ? '+' : '-').$this->money($m['amount'], $currency),
                ])->all(),
            ],
        ]);

        $doc['stats'] = [
            ['label' => $l['beginning_cash'], 'value' => $this->money($data['beginning_cash'], $currency), 'tone' => 'primary'],
            ['label' => $l['cash_in'], 'value' => $this->money($data['cash_in'], $currency), 'tone' => 'income'],
            ['label' => $l['cash_out'], 'value' => $this->money($data['cash_out'], $currency), 'tone' => 'expense'],
            ['label' => $l['current_cash'], 'value' => $this->money($data['current_cash'], $currency), 'tone' => 'primary'],
        ];

        return $this->respond($format, $doc, 'cash-flow-'.$from.'-to-'.$to);
    }

    /**
     * Owner Statement — Withdrawals or Profit Pay, for one owner
     * (?owner=) or all owners — the same figures, range and brought-
     * forward balance the screen shows (audit finding M7).
     */
    public function ownerStatement(Request $request, string $format): Response
    {
        [$from, $to] = $this->statementRange($request);

        $type  = $request->string('type')->value() === 'profit' ? 'profit' : 'withdrawals';
        // Company-scoped lookup: another company's owner is simply not found.
        $owner = $request->filled('owner') ? Owner::query()->findOrFail($request->integer('owner')) : null;

        $data = $this->reports->ownerStatement($owner, $type, $from, $to);
        $l = $this->labels();
        $currency = $this->currency();

        $columns = [['label' => $l['date']]];
        if (! $owner) {
            $columns[] = ['label' => $l['owner']];
        }
        $columns[] = ['label' => $l['reference']];
        $columns[] = ['label' => $l['amount_in'], 'align' => 'end'];
        $columns[] = ['label' => $l['amount_out'], 'align' => 'end'];
        if ($data['running_balance']) {
            $columns[] = ['label' => $l['running_balance'], 'align' => 'end'];
        }

        $rows = $data['entries']->map(function ($e) use ($owner, $data, $currency) {
            $row = [$e['date']];
            if (! $owner) {
                $row[] = $e['owner'];
            }
            $row[] = $e['ref'].($e['note'] ? ' — '.$e['note'] : '');
            $row[] = $e['amount_in'] > 0 ? $this->money($e['amount_in'], $currency) : '—';
            $row[] = $e['amount_out'] > 0 ? $this->money($e['amount_out'], $currency) : '—';
            if ($data['running_balance']) {
                $row[] = $this->money($e['balance'], $currency);
            }

            return $row;
        })->all();

        // Brought-forward figure first, as on the customer statement.
        if ($from && $data['running_balance']) {
            array_unshift($rows, [$from, $l['balance_brought_forward'], '—', '—', $this->money($data['opening_balance'], $currency)]);
        }

        $totals = array_fill(0, count($columns), '');
        $inIndex = $owner ? 2 : 3;
        $totals[$inIndex - 1] = $l['totals'];
        $totals[$inIndex]     = $this->money($data['total_in'], $currency);
        $totals[$inIndex + 1] = $this->money($data['total_out'], $currency);
        if ($data['running_balance']) {
            $totals[$inIndex + 2] = $this->money($data['closing_balance'], $currency);
        }

        $title = ($type === 'profit' ? $l['report_owner_profit'] : $l['report_owner_withdrawals'])
            .($owner ? ' — '.$owner->name : ' — '.$l['all_owners']);

        $doc = $this->baseDoc($title, $from, $to, [
            ['columns' => $columns, 'rows' => $rows, 'totals' => $totals],
        ]);

        $doc['stats'] = [
            ['label' => $l['amount_in'], 'value' => $this->money($data['total_in'], $currency), 'tone' => 'income'],
            ['label' => $l['amount_out'], 'value' => $this->money($data['total_out'], $currency), 'tone' => 'expense'],
            [
                'label' => $data['running_balance'] ? $l['closing_balance'] : $l['net_flow'],
                'value' => $this->money($data['running_balance'] ? $data['closing_balance'] : $data['net'], $currency),
                'tone'  => 'primary',
            ],
        ];

        return $this->respond($format, $doc, 'owner-statement-'.$type.($owner ? '-'.str($owner->name)->slug() : ''));
    }

    /**
     * Trial Balance — every account's Opening Balance, this period's
     * Total Debit / Total Credit, and End Balance. Meant for the
     * company's auditor; see ReportDataService::trialBalance().
     */
    public function trialBalance(Request $request, string $format): Response
    {
        [$from, $to] = $this->reports->yearRange(...$this->reportRange($request, 'tb_from', 'tb_to'));
        $data = $this->reports->trialBalance($from, $to);
        $l = $this->labels();
        $currency = $this->currency();

        $rows = collect($data['rows'])->map(fn ($row) => [
            $row['code'],
            (app()->getLocale() === 'ar' && $row['name_ar']) ? $row['name_ar'] : $row['name'],
            $row['opening_debit'] > 0 ? $this->money($row['opening_debit'], $currency) : '—',
            $row['opening_credit'] > 0 ? $this->money($row['opening_credit'], $currency) : '—',
            $row['period_debit'] > 0 ? $this->money($row['period_debit'], $currency) : '—',
            $row['period_credit'] > 0 ? $this->money($row['period_credit'], $currency) : '—',
            $row['closing_debit'] > 0 ? $this->money($row['closing_debit'], $currency) : '—',
            $row['closing_credit'] > 0 ? $this->money($row['closing_credit'], $currency) : '—',
        ])->all();

        $doc = $this->baseDoc($l['report_trial_balance'], $from, $to, [
            [
                'columns' => [
                    ['label' => $l['code']], ['label' => $l['account']],
                    ['label' => $l['opening_balance'].' — '.$l['debit'], 'align' => 'end'],
                    ['label' => $l['opening_balance'].' — '.$l['credit'], 'align' => 'end'],
                    ['label' => $l['debit'], 'align' => 'end'], ['label' => $l['credit'], 'align' => 'end'],
                    ['label' => $l['closing_balance'].' — '.$l['debit'], 'align' => 'end'],
                    ['label' => $l['closing_balance'].' — '.$l['credit'], 'align' => 'end'],
                ],
                'rows' => $rows,
                'totals' => [
                    '', $l['total_balance'],
                    $this->money($data['total_opening_debit'], $currency), $this->money($data['total_opening_credit'], $currency),
                    $this->money($data['total_period_debit'], $currency), $this->money($data['total_period_credit'], $currency),
                    $this->money($data['total_closing_debit'], $currency), $this->money($data['total_closing_credit'], $currency),
                ],
            ],
        ]);

        return $this->respond($format, $doc, 'trial-balance-'.$from.'-to-'.$to);
    }

    /**
     * Balance Sheet — Assets, Liabilities, and Equity as of a single
     * date. Meant for the company's auditor; see
     * ReportDataService::balanceSheet() for why "Net Profit (to
     * date)" appears as its own line inside Equity.
     */
    public function balanceSheet(Request $request, string $format): Response
    {
        $asOf = $this->reportDate($request, 'bs_as_of') ?? now()->toDateString();
        $data = $this->reports->balanceSheet($asOf);
        $l = $this->labels();
        $currency = $this->currency();

        $accountRow = fn ($row) => [
            $row['code'],
            (app()->getLocale() === 'ar' && $row['name_ar']) ? $row['name_ar'] : $row['name'],
            $this->money($row['balance'], $currency),
        ];

        $equityRows = collect($data['equity'])->map($accountRow)->push([
            '', $l['net_profit_to_date'], $this->money($data['net_profit_to_date'], $currency),
        ])->all();

        $doc = $this->baseDoc($l['balance_sheet'].' — '.$l['as_of'].' '.$asOf, null, null, [
            [
                'heading' => $l['assets'],
                'columns' => [['label' => $l['code']], ['label' => $l['account']], ['label' => $l['amount'], 'align' => 'end']],
                'rows'    => collect($data['assets'])->map($accountRow)->all(),
                'totals'  => ['', $l['total_assets'], $this->money($data['total_assets'], $currency)],
            ],
            [
                'heading' => $l['liabilities'],
                'columns' => [['label' => $l['code']], ['label' => $l['account']], ['label' => $l['amount'], 'align' => 'end']],
                'rows'    => collect($data['liabilities'])->map($accountRow)->all(),
                'totals'  => ['', $l['liabilities'], $this->money($data['total_liabilities'], $currency)],
            ],
            [
                'heading' => $l['equity'],
                'columns' => [['label' => $l['code']], ['label' => $l['account']], ['label' => $l['amount'], 'align' => 'end']],
                'rows'    => $equityRows,
                'totals'  => ['', $l['equity'], $this->money($data['total_equity'], $currency)],
            ],
        ]);

        $doc['stats'] = [
            ['label' => $l['total_assets'], 'value' => $this->money($data['total_assets'], $currency), 'tone' => 'primary'],
            ['label' => $l['total_liabilities_equity'], 'value' => $this->money($data['total_liabilities'] + $data['total_equity'], $currency), 'tone' => 'primary'],
        ];

        return $this->respond($format, $doc, 'balance-sheet-'.$asOf);
    }

    /**
     * Journal — every posted double-entry in the range, one section
     * per entry so each entry's own lines stay visually grouped.
     */
    public function journal(Request $request, string $format): Response
    {
        [$from, $to] = $this->reports->monthRange(...$this->reportRange($request));
        $entries = $this->reports->journalReport($from, $to);
        $l = $this->labels();
        $currency = $this->currency();
        $ar = app()->getLocale() === 'ar';

        $sections = $entries->map(function ($entry) use ($l, $currency, $ar) {
            $heading = $entry['date'].' — '.$entry['memo'].($entry['is_reversal'] ? ' ('.$l['reversal'].')' : '');

            return [
                'heading' => $heading,
                'columns' => [
                    ['label' => $l['account']], ['label' => $l['debit'], 'align' => 'end'], ['label' => $l['credit'], 'align' => 'end'],
                ],
                'rows' => collect($entry['lines'])->map(fn ($line) => [
                    ($ar && $line['account_name_ar']) ? $line['account_name_ar'] : $line['account_name'],
                    $line['debit'] > 0 ? $this->money($line['debit'], $currency) : '—',
                    $line['credit'] > 0 ? $this->money($line['credit'], $currency) : '—',
                ])->all(),
            ];
        })->all();

        $doc = $this->baseDoc($l['report_journal'], $from, $to, $sections);

        return $this->respond($format, $doc, 'journal-'.$from.'-to-'.$to);
    }

    /**
     * Account Statement — one account's Opening Balance, every
     * movement (with the customer / supplier it was about and a
     * running balance) and End Balance, over the same range the
     * screen was showing. See ReportDataService::accountStatement().
     */
    public function accountStatement(Request $request, string $format): Response
    {
        [$from, $to] = $this->reports->yearRange(...$this->reportRange($request, 'st_from', 'st_to'));

        $account = Account::query()->findOrFail($request->integer('account_id'));
        $data = $this->reports->accountStatement($account, $from, $to);
        $l = $this->labels();
        $currency = $this->currency();
        $ar = app()->getLocale() === 'ar';

        $accountName = ($ar && $account->name_ar) ? $account->name_ar : $account->name;

        // "1,250.00 Dr" / "1,250.00 Cr" — the balance on the side it falls.
        $balance = fn (float $amount, ?string $side) => $this->money($amount, $currency)
            .($side === 'debit' ? ' '.$l['dr'] : ($side === 'credit' ? ' '.$l['cr'] : ''));

        $rows = [[
            $from, $l['balance_brought_forward'], '', '—', '—',
            $balance($data['opening_amount'], $data['opening_side']),
        ]];

        foreach ($data['rows'] as $row) {
            $rows[] = [
                $row['date'],
                $row['memo'].($row['is_reversal'] ? ' ('.$l['reversal'].')' : ''),
                $row['party'] ?? '',
                $row['debit'] > 0 ? $this->money($row['debit'], $currency) : '—',
                $row['credit'] > 0 ? $this->money($row['credit'], $currency) : '—',
                $balance($row['balance_amount'], $row['balance_side']),
            ];
        }

        $doc = $this->baseDoc(
            $l['report_account_statement'].' — '.$account->code.' '.$accountName,
            $from,
            $to,
            [[
                'columns' => [
                    ['label' => $l['date']], ['label' => $l['description']], ['label' => $l['customer_supplier']],
                    ['label' => $l['debit'], 'align' => 'end'], ['label' => $l['credit'], 'align' => 'end'],
                    ['label' => $l['balance'], 'align' => 'end'],
                ],
                'rows'   => $rows,
                'totals' => [
                    '', $l['total_balance'], '',
                    $this->money($data['total_debit'], $currency), $this->money($data['total_credit'], $currency),
                    $balance($data['closing_amount'], $data['closing_side']),
                ],
            ]]
        );

        $doc['stats'] = [
            ['label' => $l['opening_balance'], 'value' => $balance($data['opening_amount'], $data['opening_side']), 'tone' => 'primary'],
            ['label' => $l['debit'], 'value' => $this->money($data['total_debit'], $currency), 'tone' => 'income'],
            ['label' => $l['credit'], 'value' => $this->money($data['total_credit'], $currency), 'tone' => 'expense'],
            ['label' => $l['closing_balance'], 'value' => $balance($data['closing_amount'], $data['closing_side']), 'tone' => 'primary'],
        ];

        return $this->respond($format, $doc, 'account-statement-'.$account->code.'-'.$from.'-to-'.$to);
    }

    // ── Shared helpers ──────────────────────────────────────────

    private function respond(string $format, array $doc, string $filename): Response
    {
        abort_unless(in_array($format, ['excel', 'pdf'], true), 404);

        return $format === 'excel'
            ? ExcelReportExporter::stream($doc, $filename)
            : PdfReportExporter::stream($doc, $filename);
    }

    /**
     * A statement's date window, read the same way
     * ReportController::statementRange() reads it — the export must
     * cover exactly the range the screen was showing when the button
     * was pressed, or the file and the page disagree.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function statementRange(Request $request): array
    {
        return $this->reportRange($request);
    }

    private function baseDoc(string $title, ?string $from, ?string $to, array $sections): array
    {
        $l = $this->labels();
        $rtl = app()->getLocale() === 'ar';
        $company = auth()->user()?->company;
        $companyName = $company ? ($rtl && $company->name_ar ? $company->name_ar : $company->name) : '—';

        $subtitle = $from && $to ? "{$l['period']}: {$from} → {$to}" : null;

        return [
            'title'    => $title,
            'subtitle' => $subtitle,
            'rtl'      => $rtl,
            'meta'     => [
                ['label' => $l['company'], 'value' => $companyName],
                ['label' => $l['generated_at'], 'value' => now()->format('Y-m-d H:i')],
            ],
            'sections'    => $sections,
            'empty_label' => $l['no_data'],
            'footer'      => 'MaliyatDocs',
        ];
    }

    private function currency(): string
    {
        return auth()->user()?->company?->currency ?? 'EGP';
    }

    private function money(float $value, string $currency): string
    {
        return $currency.' '.number_format($value, 2);
    }

    private function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.') ?: '0';
    }

    /**
     * Small, self-contained bilingual label set for export files —
     * deliberately not shared with resources/js/lang/appTranslations.js
     * (this controller never touches the frontend bundle), just the
     * ~40 words a report file needs, in the user's current locale.
     */
    private function labels(): array
    {
        $ar = app()->getLocale() === 'ar';

        $en = [
            'company' => 'Company', 'generated_at' => 'Generated at', 'period' => 'Period', 'no_data' => 'No data for this period.',
            'date' => 'Date', 'type' => 'Type', 'party' => 'Party', 'amount' => 'Amount', 'balance' => 'Balance', 'status' => 'Status',
            'reference' => 'Reference', 'debit' => 'Debit', 'credit' => 'Credit', 'paid' => 'Paid', 'owed' => 'Owed',
            'running_balance' => 'Running balance', 'total_balance' => 'Total balance',
            'item' => 'Item', 'category' => 'Category', 'qty' => 'Quantity', 'unit_price' => 'Unit price', 'stock_after' => 'Stock after',
            'total_purchased' => 'Total purchased', 'total_sold' => 'Total sold', 'current_stock' => 'Current stock',
            'total_in' => 'Total received', 'total_out' => 'Total issued',
            'avg_cost' => 'Avg. cost / unit', 'stock_value' => 'Stock value', 'total_stock_value' => 'Total stock value',
            'revenue' => 'Revenue', 'cost_of_goods_sold' => 'Cost of goods sold', 'gross_profit' => 'Gross profit',
            'operating_expenses' => 'Operating expenses', 'net_profit' => 'Net profit',
            'income_by_item' => 'Income by item', 'expenses_by_category' => 'Expenses by category',
            'percent_of_revenue' => '% of revenue', 'cost_of_goods_sold_by_item' => 'Cost of goods sold by item',
            'cogs_labor_variance' => 'Production labor: paid vs estimated',
            'use_of_profit' => 'What was done with the profit', 'use_of_profit_note' => 'Not an expense — this is part of the net profit above, paid out to the owners.',
            'owners_profit_pay' => 'Profit paid to owners', 'net_profit_after_owners_draw' => 'Profit kept in the business',
            'description' => 'Description', 'total_revenue' => 'Total Revenue',
            'total_cost_of_goods_sold' => 'Total Cost of Goods Sold', 'total_operating_expenses' => 'Total Operating Expenses',
            'cash_in' => 'Cash in', 'cash_out' => 'Cash out', 'net_flow' => 'Net flow', 'by_method' => 'By payment method',
            'movements' => 'Movements', 'method' => 'Method', 'direction' => 'Direction',
            'balance_brought_forward' => 'Balance brought forward',
            'method_cash' => 'Cash', 'method_bank' => 'Bank', 'method_visa' => 'Visa', 'method_instapay' => 'InstaPay', 'method_wallet' => 'Electronic wallet',
            'status_paid' => 'Paid', 'status_partial' => 'Partial', 'status_unpaid' => 'Unpaid', 'status_returned' => 'Returned',
            'type_sale' => 'Sale', 'type_expense' => 'Expense', 'type_inventory_purchase' => 'Inventory purchase', 'type_equipment_purchase' => 'Equipment purchase',
            'type_produced' => 'Produced', 'type_consumed' => 'Consumed',
            'type_sale_return' => 'Sales return', 'type_purchase_return' => 'Purchase return',
            'by_account' => 'Cash, bank and wallet', 'account_place' => 'Account', 'account_opening' => 'Opening', 'account_transfers' => 'Transfers', 'account_closing' => 'Closing', 'account_difference' => 'Payments not in the ledger',
            'place_cash' => 'Safe', 'place_bank' => 'Bank (with Visa and InstaPay)', 'place_wallet' => 'Electronic wallet',
            'type_opening_balance_receivable' => 'Opening balance: customer', 'type_opening_balance_payable' => 'Opening balance: supplier', 'type_opening_balance_inventory' => 'Opening balance: stock', 'type_opening_balance_equipment' => 'Opening balance: equipment',
            'type_opening_balance_cash' => 'Opening balance: cash', 'type_opening_balance_bank' => 'Opening balance: bank',
            'type_payment_in' => 'Money received', 'type_payment_out' => 'Money paid', 'type_credit_applied' => 'Customer credit used',
            'type_transfer_bank_to_cash' => 'Transfer: bank to safe', 'type_transfer_cash_to_bank' => 'Transfer: safe to bank', 'type_transfer_bank_to_wallet' => 'Transfer: bank to wallet',
            'type_transfer_wallet_to_bank' => 'Transfer: wallet to bank', 'type_transfer_cash_to_wallet' => 'Transfer: safe to wallet', 'type_transfer_wallet_to_cash' => 'Transfer: wallet to safe',
            'type_custody_given' => 'Custody given', 'type_custody_settled' => 'Custody settled', 'type_owner_in' => 'Received from owner', 'type_owner_out' => 'Paid to owner',
            'type_production_order' => 'Production run', 'type_production_labor_closeout' => 'Production labor closed out',
            'report_ledger' => 'All Entries', 'report_pl' => 'Profit & Loss', 'report_customer_statement' => 'Customer Statement',
            'report_supplier_statement' => 'Supplier Statement', 'report_inventory_statement' => 'Inventory Statement', 'report_cashflow' => 'Cash Flow',
            'report_trial_balance' => 'Trial Balance', 'report_journal' => 'Journal',
            'as_of' => 'as of', 'code' => 'Code', 'account' => 'Account', 'reversal' => 'Reversal',
            'opening_balance' => 'Opening Balance', 'closing_balance' => 'End Balance',
            'balance_sheet' => 'Balance Sheet', 'assets' => 'Assets', 'liabilities' => 'Liabilities',
            'equity' => 'Equity', 'net_profit_to_date' => 'Net Profit (to date)',
            'total_assets' => 'Total Assets', 'total_liabilities_equity' => 'Total Liabilities & Equity',
            'beginning_cash' => 'Beginning Cash & Banks', 'current_cash' => 'Current Cash & Banks',
            'report_account_statement' => 'Account Statement', 'customer_supplier' => 'Customer / Supplier', 'dr' => 'Dr', 'cr' => 'Cr',
            'owner' => 'Owner', 'all_owners' => 'All owners', 'amount_in' => 'In', 'amount_out' => 'Out', 'totals' => 'Totals',
            'report_owner_withdrawals' => 'Owner Statement — Withdrawals', 'report_owner_profit' => 'Owner Statement — Profit Pay',
        ];

        if (! $ar) {
            return $en;
        }

        return [
            'company' => 'الشركة', 'generated_at' => 'تاريخ الإصدار', 'period' => 'الفترة', 'no_data' => 'لا توجد بيانات لهذه الفترة.',
            'date' => 'التاريخ', 'type' => 'النوع', 'party' => 'الطرف', 'amount' => 'المبلغ', 'balance' => 'الرصيد', 'status' => 'الحالة',
            'reference' => 'المرجع', 'debit' => 'مدين', 'credit' => 'دائن', 'paid' => 'مدفوع', 'owed' => 'مستحق',
            'running_balance' => 'الرصيد التراكمي', 'total_balance' => 'إجمالي الرصيد',
            'item' => 'الصنف', 'category' => 'الفئة', 'qty' => 'الكمية', 'unit_price' => 'سعر الوحدة', 'stock_after' => 'الرصيد بعد الحركة',
            'total_purchased' => 'إجمالي المُشترى', 'total_sold' => 'إجمالي المُباع', 'current_stock' => 'المخزون الحالي',
            'total_in' => 'إجمالي الوارد', 'total_out' => 'إجمالي المنصرف',
            'avg_cost' => 'متوسط تكلفة الوحدة', 'stock_value' => 'قيمة المخزون', 'total_stock_value' => 'إجمالي قيمة المخزون',
            'revenue' => 'الإيرادات', 'cost_of_goods_sold' => 'تكلفة البضاعة المباعة', 'gross_profit' => 'مجمل الربح',
            'operating_expenses' => 'المصروفات التشغيلية', 'net_profit' => 'صافي الربح',
            'income_by_item' => 'الإيرادات حسب الصنف', 'expenses_by_category' => 'المصروفات حسب الفئة',
            'percent_of_revenue' => '% من الإيرادات', 'cost_of_goods_sold_by_item' => 'تكلفة البضاعة المباعة حسب الصنف',
            'cogs_labor_variance' => 'فرق أجور عمالة الإنتاج عن التقدير',
            'use_of_profit' => 'التصرف في الربح', 'use_of_profit_note' => 'ليس مصروفاً — هذا جزء من صافي الربح أعلاه تم توزيعه على الملاك.',
            'owners_profit_pay' => 'أرباح موزعة للملاك', 'net_profit_after_owners_draw' => 'الربح المحتجز في الشركة',
            'description' => 'الوصف', 'total_revenue' => 'إجمالي الإيرادات',
            'total_cost_of_goods_sold' => 'إجمالي تكلفة البضاعة المباعة', 'total_operating_expenses' => 'إجمالي المصروفات التشغيلية',
            'cash_in' => 'النقد الداخل', 'cash_out' => 'النقد الخارج', 'net_flow' => 'صافي التدفق', 'by_method' => 'حسب طريقة الدفع',
            'movements' => 'الحركات', 'method' => 'الطريقة', 'direction' => 'الاتجاه',
            'balance_brought_forward' => 'رصيد مُرحَّل',
            'method_cash' => 'نقدي', 'method_bank' => 'بنك', 'method_visa' => 'فيزا', 'method_instapay' => 'إنستاباي', 'method_wallet' => 'محفظة إلكترونية',
            'status_paid' => 'مدفوع', 'status_partial' => 'مدفوع جزئياً', 'status_unpaid' => 'غير مدفوع', 'status_returned' => 'مرتجع',
            'type_sale' => 'بيع', 'type_expense' => 'مصروف', 'type_inventory_purchase' => 'شراء مخزون', 'type_equipment_purchase' => 'شراء معدات',
            'type_produced' => 'إنتاج', 'type_consumed' => 'استهلاك',
            'type_sale_return' => 'مرتجع مبيعات', 'type_purchase_return' => 'مرتجع مشتريات',
            'by_account' => 'الخزينة والبنك والمحفظة', 'account_place' => 'الحساب', 'account_opening' => 'أول المدة', 'account_transfers' => 'التحويلات', 'account_closing' => 'آخر المدة', 'account_difference' => 'مدفوعات غير مسجلة في القيود',
            'place_cash' => 'الخزينة', 'place_bank' => 'البنك (مع فيزا وإنستاباي)', 'place_wallet' => 'المحفظة الإلكترونية',
            'type_opening_balance_receivable' => 'رصيد افتتاحي: عميل', 'type_opening_balance_payable' => 'رصيد افتتاحي: مورد', 'type_opening_balance_inventory' => 'رصيد افتتاحي: مخزون', 'type_opening_balance_equipment' => 'رصيد افتتاحي: معدات',
            'type_opening_balance_cash' => 'رصيد افتتاحي: الخزينة', 'type_opening_balance_bank' => 'رصيد افتتاحي: البنك',
            'type_payment_in' => 'تحصيل', 'type_payment_out' => 'سداد', 'type_credit_applied' => 'استخدام رصيد عميل',
            'type_transfer_bank_to_cash' => 'تحويل من البنك للخزينة', 'type_transfer_cash_to_bank' => 'تحويل من الخزينة للبنك', 'type_transfer_bank_to_wallet' => 'تحويل من البنك للمحفظة',
            'type_transfer_wallet_to_bank' => 'تحويل من المحفظة للبنك', 'type_transfer_cash_to_wallet' => 'تحويل من الخزينة للمحفظة', 'type_transfer_wallet_to_cash' => 'تحويل من المحفظة للخزينة',
            'type_custody_given' => 'تسليم عهدة', 'type_custody_settled' => 'تسوية عهدة', 'type_owner_in' => 'استلام من مالك', 'type_owner_out' => 'صرف لمالك',
            'type_production_order' => 'أمر إنتاج', 'type_production_labor_closeout' => 'تسوية أجور إنتاج',
            'report_ledger' => 'كل القيود', 'report_pl' => 'الأرباح والخسائر', 'report_customer_statement' => 'كشف حساب عميل',
            'report_supplier_statement' => 'كشف حساب مورد', 'report_inventory_statement' => 'كشف حساب المخزون', 'report_cashflow' => 'التدفق النقدي',
            'report_trial_balance' => 'ميزان المراجعة', 'report_journal' => 'دفتر اليومية',
            'as_of' => 'حتى تاريخ', 'code' => 'الرمز', 'account' => 'الحساب', 'reversal' => 'عكس قيد',
            'opening_balance' => 'الرصيد الافتتاحي', 'closing_balance' => 'الرصيد النهائي',
            'balance_sheet' => 'الميزانية العمومية', 'assets' => 'الأصول', 'liabilities' => 'الخصوم',
            'equity' => 'حقوق الملكية', 'net_profit_to_date' => 'صافي الربح (حتى تاريخه)',
            'total_assets' => 'إجمالي الأصول', 'total_liabilities_equity' => 'إجمالي الخصوم وحقوق الملكية',
            'beginning_cash' => 'النقدية والبنوك أول المدة', 'current_cash' => 'النقدية والبنوك الحالية',
            'report_account_statement' => 'كشف حساب الأستاذ', 'customer_supplier' => 'العميل / المورد', 'dr' => 'مدين', 'cr' => 'دائن',
            'owner' => 'المالك', 'all_owners' => 'كل الملاك', 'amount_in' => 'وارد', 'amount_out' => 'صادر', 'totals' => 'الإجماليات',
            'report_owner_withdrawals' => 'كشف حساب الملاك — كشف السحوبات', 'report_owner_profit' => 'كشف حساب الملاك — كشف توزيع الأرباح',
        ];
    }
}
