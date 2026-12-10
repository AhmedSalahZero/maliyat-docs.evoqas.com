<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Sale;
use App\Support\FinancialRules;
use Illuminate\Support\Facades\DB;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — SaleOverpaymentService
//  Location: app/Services/SaleOverpaymentService.php
//
//  When an invoice is corrected to less than the customer already
//  paid, the extra is the customer's money: it becomes their credit
//  (account 2300), which they can use on a later invoice (audit F3).
//
//  Before, the payments stayed on the invoice as they were. The
//  invoice showed a negative balance and Accounts Receivable went
//  negative, while the customer had no credit they could use.
//
//  Which payments give up the extra:
//    1. Payments made from the customer's credit (method 'credit'),
//       newest first. Taking them back simply makes that credit
//       available again: no money moved, none moves now.
//    2. Then real receipts, newest first. The part taken off a receipt
//       is recorded as a credit receipt from the same customer, same
//       date, method and bank. The cash or bank balance does not move.
//
//  A walk-in sale (the company's shared "Cash Customer") is different:
//  credit on that customer could be spent by any later walk-in, so the
//  extra is handed back instead. The receipt is simply lowered, and
//  the cash box or bank gives the money back (decision 2026-12-08).
//
//  Used by SaleController::update() and by the one-off data repair
//  (accounting:repair-audit-findings).
// ══════════════════════════════════════════════════════════════════
class SaleOverpaymentService
{
    public const CREDIT_NOTE = 'Paid more than the corrected invoice — kept as customer credit';

    public function __construct(
        private readonly JournalService $journal,
    ) {}

    /** What the customer paid on this invoice beyond what it now asks for. */
    public function overpaidBy(Sale $sale): float
    {
        $owed = (float) $sale->amount - (float) ($sale->returns_applied ?? 0);
        $paid = (float) $sale->payments()->sum('amount');

        return round($paid - $owed, 2);
    }

    /**
     * Move the overpaid part of this invoice's payments to the
     * customer's credit. Does nothing when the invoice is not overpaid.
     *
     * @return list<array{payment_id: int, old_amount: float, new_amount: float, credit_payment_id: ?int}>
     */
    public function settle(Sale $sale): array
    {
        $extra = $this->overpaidBy($sale);

        if ($extra <= FinancialRules::AMOUNT_TOLERANCE || ! $sale->customer_id) {
            return [];
        }

        return DB::transaction(function () use ($sale, $extra) {
            $changes = [];
            $refund = $this->isWalkIn($sale);

            $payments = $sale->payments()
                ->lockForUpdate()
                ->orderByRaw('CASE WHEN method = ? THEN 0 ELSE 1 END', [CustomerCreditService::METHOD])
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->get();

            foreach ($payments as $payment) {
                if ($extra <= FinancialRules::AMOUNT_TOLERANCE) {
                    break;
                }

                $take = round(min($extra, (float) $payment->amount), 2);
                $changes[] = $this->takeFrom($sale, $payment, $take, $refund);
                $extra = round($extra - $take, 2);
            }

            return $changes;
        });
    }

    /** The company's shared "Cash Customer", used for walk-in sales. */
    private function isWalkIn(Sale $sale): bool
    {
        $cashCustomerId = DB::table('companies')->where('id', $sale->company_id)->value('cash_customer_id');

        return $cashCustomerId !== null && (int) $cashCustomerId === (int) $sale->customer_id;
    }

    private function takeFrom(Sale $sale, Payment $payment, float $take, bool $refund): array
    {
        $oldAmount = (float) $payment->amount;
        $newAmount = round($oldAmount - $take, 2);
        $usedCredit = $payment->method === CustomerCreditService::METHOD;

        $this->journal->reverseEntriesFor($payment);

        if ($newAmount > FinancialRules::AMOUNT_TOLERANCE) {
            $payment->update(['amount' => $newAmount]);
            $fresh = $payment->fresh();

            $usedCredit
                ? $this->journal->postCustomerCreditApplied($fresh)
                : $this->journal->postSaleReceipt($fresh);
        } else {
            $payment->delete();
        }

        $creditId = null;

        if (! $usedCredit && ! $refund) {
            $credit = Payment::create([
                'company_id'         => $sale->company_id,
                'payable_type'       => null,
                'payable_id'         => null,
                'customer_id'        => $sale->customer_id,
                'date'               => $payment->date->toDateString(),
                'amount'             => $take,
                'method'             => $payment->method,
                'payment_channel_id' => $payment->payment_channel_id,
                'note'               => self::CREDIT_NOTE,
                'direction'          => 'in',
                'is_customer_credit' => true,
            ]);

            $this->journal->postCustomerCreditReceipt($credit, $payment);
            $creditId = $credit->id;
        }

        return [
            'payment_id'        => (int) $payment->id,
            'old_amount'        => $oldAmount,
            'new_amount'        => max(0.0, $newAmount),
            'credit_payment_id' => $creditId,
        ];
    }
}
