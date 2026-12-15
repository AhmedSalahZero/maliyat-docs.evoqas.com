<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Company;
use App\Models\OpeningBalance;
use App\Support\FinancialRules;
use App\Support\OpeningBalanceWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — CashBalanceGuard
//  Location: app/Services/CashBalanceGuard.php
//
//  The cash box (account 1000) can never hold less than nothing
//  (audit F7), and neither can the bank (account 1010: bank transfer,
//  InstaPay and Visa post there) or the electronic wallet (account
//  1020, from 2026-12-10; wallet payments made before then stay in
//  1010). The bank was allowed an overdraft until 2026-12-08, when
//  that decision was reversed; on 2026-12-10 the owner confirmed that
//  none of the three may go below zero, for any reason.
//
//  How: the change runs inside a transaction that first locks the
//  company row, so two people paying at the same moment are checked
//  one after the other (audit F8). Whatever the change posted to each
//  account is read back from the ledger, day by day, and the change
//  is rolled back if it takes that account below zero on its own date
//  or on any later day. Reading the change from the ledger makes the
//  check the same for every screen, whatever the change was: a new
//  payment, an edit that reverses and re-posts, a deleted receipt, a
//  moved date. When more than one account breaks, the first of cash
//  box, bank, wallet is named.
//
//  Only a change that LOWERS an account can be refused. A change that
//  adds money always goes through, also in a company whose account is
//  already negative.
//
//  The refusal ends with how money gets into that account: a customer
//  collection, money from a partner, or (for a company admin, the only
//  one who can enter it) the opening balance, while it can still be
//  entered or corrected: six months from the day the company was
//  created (OpeningBalanceWindow, decision 2026-12-15).
// ══════════════════════════════════════════════════════════════════
class CashBalanceGuard
{
    /** Money accounts that may never go below zero, in the order a refusal names them. */
    private const GUARDED = [Account::CASH => 'cash', Account::BANK => 'bank', Account::WALLET => 'wallet'];

    /**
     * Run $work and refuse it if it leaves the cash box, the bank or the wallet below zero.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @param  string|array<string,string>  $field  The form field the refusal is shown on, or one per account (cash, bank, wallet).
     * @param  string  $message  Translation key of the cash box refusal (deletes have their own); the bank's is the same key with bank_.
     * @param  bool  $suggestOpening  False on the opening balance page itself, where "correct the opening cash" points back at the screen in use.
     * @return T
     *
     * @throws ValidationException
     */
    public function run(int $companyId, callable $work, string|array $field = 'amount', string $message = 'errors.cash_not_enough', bool $suggestOpening = true): mixed
    {
        return DB::transaction(function () use ($companyId, $work, $field, $message, $suggestOpening) {
            // First statement of the transaction: the read snapshot is
            // taken after the lock, so the balance read below includes
            // everything a request that held the lock before committed.
            Company::query()->whereKey($companyId)->lockForUpdate()->value('id');

            $lastLineBefore = (int) DB::table('journal_lines')->max('id');

            $result = $work();

            foreach (self::GUARDED as $code => $account) {
                $available = $this->shortfall($companyId, $code, $lastLineBefore);

                if ($available) {
                    $this->refuse($companyId, $account, $available, $field, $message, $suggestOpening);
                }
            }

            return $result;
        });
    }

    /**
     * @param  array{date: string, available: float}  $available
     *
     * @throws ValidationException
     */
    private function refuse(int $companyId, string $account, array $available, string|array $field, string $message, bool $suggestOpening): never
    {
        $field = is_array($field) ? ($field[$account] ?? reset($field)) : $field;

        // No amount at all can be paid on that date: do not suggest
        // lowering it.
        if ($message === 'errors.cash_not_enough' && $available['available'] <= FinancialRules::AMOUNT_TOLERANCE) {
            $message = 'errors.cash_not_enough_empty';
        }

        // Callers name the cash box; the bank and the wallet have the same keys.
        if ($account !== 'cash') {
            $message = str_replace('errors.cash_', "errors.{$account}_", $message);
        }

        // The opening balance screen has no wallet line, so it is never
        // offered for the wallet.
        $offerOpening = $suggestOpening
            && $account !== 'wallet'
            && auth()->user()?->isCompanyAdmin() === true
            && $this->openingBalanceCanHelp($companyId, $available['date']);
        $ways = $offerOpening ? "errors.{$account}_ways_opening" : "errors.{$account}_ways";
        $params = ['date' => $available['date'], 'available' => number_format($available['available'], 2)];
        $text = __($message, $params).' '.__($ways, $params);

        session()->flash('error', $text);

        throw ValidationException::withMessages([$field => $text]);
    }

    /** The opening balance can still be entered or corrected (six months from the company's creation). */
    /**
     * Raising the opening cash or bank only helps on or after the opening
     * date: a day before it is short whatever the opening figure is.
     */
    private function openingBalanceCanHelp(int $companyId, string $shortDay): bool
    {
        $company = Company::query()->find($companyId);

        if ($company === null || ! OpeningBalanceWindow::isOpen($company)) {
            return false;
        }

        $header = OpeningBalance::query()->where('company_id', $companyId)->first();

        return ! $header?->isPosted() || $shortDay >= $header->opening_date->toDateString();
    }

    /**
     * Null when the account stays at or above zero (or the change did
     * not lower it); otherwise the first day the change takes it below
     * zero, and the most that can still be paid from it on the change's
     * first day: the lowest balance (not below zero) the account has from
     * that day on, without the change.
     *
     * @return array{date: string, available: float}|null
     */
    private function shortfall(int $companyId, string $code, int $lastLineBefore): ?array
    {
        $accountId = DB::table('accounts')
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->value('id');

        if (! $accountId) {
            return null;
        }

        // What this change posted to the account, per day.
        $changeByDay = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_id', $accountId)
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
            ->where('journal_lines.account_id', $accountId)
            ->where('journal_entries.date', '<', $from)
            ->sum(DB::raw('journal_lines.debit - journal_lines.credit'));

        $allByDay = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_id', $accountId)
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

    /** The change's total effect on the account up to and including $day. */
    private function changeUpTo(\Illuminate\Support\Collection $changeByDay, string $day): float
    {
        return (float) $changeByDay->filter(fn ($v, $d) => $d <= $day)->sum();
    }
}
