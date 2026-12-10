<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Company;
use App\Models\InternalTransfer;
use App\Support\FinancialRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — InternalTransferService
//  Location: app/Services/InternalTransferService.php
//
//  Moves money between the cash box (safe), the bank and the
//  electronic wallet, and refuses a transfer that asks for more than
//  the source holds.
//
//  "Holds" is read from the books, day by day. A transfer is refused
//  when the source would be below zero on the transfer's own date OR
//  on any later day, so a back-dated transfer cannot quietly break a
//  payment that was recorded afterwards.
//
//  Two people pressing Save at the same moment are checked one after
//  the other: the company row is locked first, the same way
//  CashBalanceGuard does it.
// ══════════════════════════════════════════════════════════════════
class InternalTransferService
{
    public function __construct(private readonly JournalService $journal) {}

    /**
     * What each money place holds today.
     *
     * @return array{cash: float, bank: float, wallet: float}
     */
    public function balances(int $companyId): array
    {
        $sums = DB::table('journal_lines')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('accounts.company_id', $companyId)
            ->whereIn('accounts.code', [Account::CASH, Account::BANK, Account::WALLET])
            ->groupBy('accounts.code')
            ->selectRaw('accounts.code as code, SUM(journal_lines.debit - journal_lines.credit) as net')
            ->pluck('net', 'code');

        return [
            'cash'   => round((float) ($sums[Account::CASH] ?? 0), 2),
            'bank'   => round((float) ($sums[Account::BANK] ?? 0), 2),
            'wallet' => round((float) ($sums[Account::WALLET] ?? 0), 2),
        ];
    }

    /**
     * @param  array{type: string, amount: float|int|string, date: string, note?: ?string}  $data
     *
     * @throws ValidationException
     */
    public function create(int $companyId, array $data): InternalTransfer
    {
        return DB::transaction(function () use ($companyId, $data) {
            Company::query()->whereKey($companyId)->lockForUpdate()->value('id');

            [$from] = InternalTransfer::accountsFor($data['type']);
            $amount = round((float) $data['amount'], 2);
            $room   = $this->room($companyId, $from, $data['date']);

            if ($amount > $room + FinancialRules::AMOUNT_TOLERANCE) {
                $this->refuse('errors.transfer_not_enough', [
                    'source'    => __('errors.'.InternalTransfer::accountLabelKey($from)),
                    'date'      => $data['date'],
                    'available' => number_format($room, 2),
                ]);
            }

            $transfer = InternalTransfer::create([
                'type'       => $data['type'],
                'amount'     => $amount,
                'date'       => $data['date'],
                'note'       => $data['note'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $this->journal->postInternalTransfer($transfer);

            return $transfer;
        });
    }

    /**
     * Removing a transfer takes the money back out of where it went,
     * so the same check runs on the receiving side.
     *
     * @throws ValidationException
     */
    public function delete(InternalTransfer $transfer, callable $beforeDelete): void
    {
        DB::transaction(function () use ($transfer, $beforeDelete) {
            Company::query()->whereKey($transfer->company_id)->lockForUpdate()->value('id');

            // Read again under the lock: someone else may have deleted
            // it while this request waited.
            $transfer = InternalTransfer::query()->whereKey($transfer->id)->first()
                ?? $this->refuse('errors.already_deleted', []);

            [, $to] = InternalTransfer::accountsFor($transfer->type);
            $amount = round((float) $transfer->amount, 2);
            $date   = $transfer->date->toDateString();
            $room   = $this->room($transfer->company_id, $to, $date);

            if ($amount > $room + FinancialRules::AMOUNT_TOLERANCE) {
                $this->refuse('errors.transfer_delete_blocked', [
                    'place' => __('errors.'.InternalTransfer::accountLabelKey($to)),
                    'date'  => $date,
                ]);
            }

            $beforeDelete($transfer);

            $this->journal->reverseEntriesFor($transfer);
            $transfer->delete();
        });
    }

    /**
     * The most that can leave an account on $date: the lowest end-of-day
     * balance from that date onward (never below zero).
     */
    public function room(int $companyId, string $accountCode, string $date): float
    {
        $accountId = DB::table('accounts')
            ->where('company_id', $companyId)
            ->where('code', $accountCode)
            ->value('id');

        if (! $accountId) {
            return 0.0;
        }

        $before = (float) DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_id', $accountId)
            ->where('journal_entries.date', '<', $date)
            ->sum(DB::raw('journal_lines.debit - journal_lines.credit'));

        $days = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_lines.account_id', $accountId)
            ->where('journal_entries.date', '>=', $date)
            ->groupBy('journal_entries.date')
            ->orderBy('journal_entries.date')
            ->selectRaw('journal_entries.date as day, SUM(journal_lines.debit - journal_lines.credit) as net')
            ->pluck('net', 'day');

        $running    = $before;
        $candidates = [];

        // No entry on the day itself: the balance that day is what came before.
        if (! $days->has($date)) {
            $candidates[] = $before;
        }

        foreach ($days as $net) {
            $running      = round($running + (float) $net, 2);
            $candidates[] = $running;
        }

        return max(0.0, round(min($candidates), 2));
    }

    private function refuse(string $key, array $replace): never
    {
        $text = __($key, $replace);
        session()->flash('error', $text);

        throw ValidationException::withMessages(['amount' => $text]);
    }
}
