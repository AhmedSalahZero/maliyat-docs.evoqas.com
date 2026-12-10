<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — InternalTransfer
//  Location: app/Models/InternalTransfer.php
//
//  Money moved between the company's own cash box (the safe), bank
//  and electronic wallet. It is not income and not an expense, so it
//  never appears on the Profit & Loss; it only changes where the
//  money is held. Posted to the books by
//  JournalService::postInternalTransfer().
// ══════════════════════════════════════════════════════════════════
class InternalTransfer extends Model
{
    use BelongsToCompany;

    /** type => [money account it leaves, money account it enters] */
    public const TYPES = [
        'bank_to_cash'   => [Account::BANK, Account::CASH],
        'cash_to_bank'   => [Account::CASH, Account::BANK],
        'bank_to_wallet' => [Account::BANK, Account::WALLET],
        'wallet_to_bank' => [Account::WALLET, Account::BANK],
        'cash_to_wallet' => [Account::CASH, Account::WALLET],
        'wallet_to_cash' => [Account::WALLET, Account::CASH],
    ];

    protected $fillable = ['company_id', 'type', 'amount', 'date', 'note', 'created_by'];

    protected $casts = [
        'date'   => 'date',
        'amount' => 'decimal:2',
    ];

    /** @return array{0: string, 1: string} [from account code, to account code] */
    public static function accountsFor(string $type): array
    {
        return self::TYPES[$type];
    }

    /** Translation key of the money account, as the user knows it. */
    public static function accountLabelKey(string $code): string
    {
        return match ($code) {
            Account::CASH   => 'transfer_place_cash',
            Account::WALLET => 'transfer_place_wallet',
            default         => 'transfer_place_bank',
        };
    }
}
