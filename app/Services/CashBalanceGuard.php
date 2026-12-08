<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Company;
use App\Support\FinancialRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — CashBalanceGuard
//  Location: app/Services/CashBalanceGuard.php
//
//  The cash box (account 1000) can never hold less than nothing
//  (audit F7). A bank account can go below zero (an overdraft), so
//  account 1010 is not checked.
//
//  How: the change runs inside a transaction that first locks the
//  company row, so two people paying cash at the same moment are
//  checked one after the other (audit F8). Whatever the change posted
//  to account 1000 is read back from the ledger, day by day, and the
//  change is rolled back if it takes the cash box below zero on its
//  own date or on any later day. Reading the change from the ledger
//  makes the check the same for every screen, whatever the change
//  was: a new payment, an edit that reverses and re-posts, a deleted
//  receipt, a moved date.
//
//  Only a change that LOWERS the cash box can be refused. A change
//  that adds cash, or moves a payment from cash to bank, always goes
//  through, also in a company whose cash box is already negative.
// ══════════════════════════════════════════════════════════════════
class CashBalanceGuard
{
    /**
     * Run $work and refuse it if it leaves the cash box below zero.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @param  string  $field  The form field the refusal is shown on.
     * @param  string  $message  Translation key of the refusal (deletes have their own).
     * @return T
     *
     * @throws ValidationException
     */
    public function run(int $companyId, callable $work, string $field = 'amount', string $message = 'errors.cash_not_enough'): mixed
    {
        return DB::transaction(function () use ($companyId, $work, $field, $message) {
            // First statement of the transaction: the read snapshot is
            // taken after the lock, so the balance read below includes
            // everything a request that held the lock before committed.
            Company::query()->whereKey($companyId)->lockForUpdate()->value('id');

            $lastLineBefore = (int) DB::table('journal_lines')->max('id');

            $result = $work();

            if ($available = $this->shortfall($companyId, $lastLineBefore)) {
                // No cash amount at all can be paid on that date: do not
                // suggest lowering it.
                if ($message === 'errors.cash_not_enough' && $available['available'] <= FinancialRules::AMOUNT_TOLERANCE) {
                    $message = 'errors.cash_not_enough_empty';
                }

                $text = __($message, ['date' => $available['date'], 'available' => number_format($available['available'], 2)]);
                session()->flash('error', $text);

                throw ValidationException::withMessages([$field => $text]);
            }

            return $result;
        });
    }

    /**
     * Null when the cash box stays at or above zero (or the change did
     * not lower it); otherwise the first day the change takes it below
     * zero, and the most that can still be paid in cash on the change's
     * first day: the lowest balance (not below zero) the box has from
     * that day on, without the change.
     *
     * @return array{date: string, available: float}|null
     */
    private function shortfall(int $companyId, int $lastLineBefore): ?array
    {
        $cashAccountId = DB::table('accounts')
            ->where('company_id', $companyId)
            ->where('code', Account::CASH)
            ->value('id');

        if (! $cashAccountId) {
            return null;
        }

        // What this change posted to the cash box, per day.
        $changeByDay = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_id', $cashAccountId)
            ->where('journal_lines.id', '>', $lastLineBefore)
            ->groupBy('journal_entries.date')
            ->selectRaw('journal_entries.date as day, SUM(journal_lines.debit - journal_lines.credit) as net')
            ->pluck('net', 'day')
            ->map(fn ($v) => (float) $v)
            ->filter(fn (float $v) => abs($v) > FinancialRules::AMOUNT_TOLERANCE);

        if ($changeByDay->isEmpty()) {
            return null;
        }

        $from = $changeByDay->keys()->min();

        $before = (float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_id', $cashAccountId)
            ->where('journal_entries.date', '<', $from)
            ->sum(DB::raw('journal_lines.debit - journal_lines.credit'));

        $allByDay = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_id', $cashAccountId)
            ->where('journal_entries.date', '>=', $from)
            ->groupBy('journal_entries.date')
            ->orderBy('journal_entries.date')
            ->selectRaw('journal_entries.date as day, SUM(journal_lines.debit - journal_lines.credit) as net')
            ->pluck('net', 'day');

        // Walk the days with and without this change. Refused when the
        // change makes some day's balance negative and lower than it
        // would have been without the change.
        $with = $before;
        $without = $before;
        $lowestWithout = null;
        $firstNegativeDay = null;

        foreach ($allByDay as $day => $net) {
            $with = round($with + (float) $net, 2);
            $without = round($with - $this->changeUpTo($changeByDay, $day), 2);
            $lowestWithout = $lowestWithout === null ? $without : min($lowestWithout, $without);

            if ($firstNegativeDay === null && $with < -FinancialRules::AMOUNT_TOLERANCE && $with < $without - FinancialRules::AMOUNT_TOLERANCE) {
                $firstNegativeDay = (string) $day;
            }
        }

        return $firstNegativeDay === null
            ? null
            : ['date' => $firstNegativeDay, 'available' => max(0.0, (float) $lowestWithout)];
    }

    /** The change's total effect on the cash box up to and including $day. */
    private function changeUpTo(\Illuminate\Support\Collection $changeByDay, string $day): float
    {
        return (float) $changeByDay->filter(fn ($v, $d) => $d <= $day)->sum();
    }
}
