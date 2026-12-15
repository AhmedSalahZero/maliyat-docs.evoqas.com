<?php

namespace App\Support;

use App\Models\Company;
use App\Models\User;
use App\Services\StockTimeline;
use Illuminate\Support\Carbon;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — OpeningBalanceWindow
//
//  A company can enter and correct its opening balance for six months
//  from the day it was created (decision 2026-12-15). After that the
//  Opening Balance screen is read-only. Only a company admin may enter
//  or correct it at all.
// ══════════════════════════════════════════════════════════════════
class OpeningBalanceWindow
{
    public const MONTHS = 6;

    /**
     * The last day the opening balance can be entered or corrected: six
     * months to the day after the company was created (created 15 Dec,
     * last day 15 Jun).
     */
    public static function lastDay(Company $company): Carbon
    {
        $created = $company->created_at ?? Carbon::now();

        return $created->copy()->startOfDay()->addMonthsNoOverflow(self::MONTHS);
    }

    public static function isOpen(Company $company): bool
    {
        return Carbon::today()->lessThanOrEqualTo(self::lastDay($company));
    }

    /** The refusal shown once the six months are over. */
    public static function closedMessage(Company $company): string
    {
        return __('errors.ob_window_closed', ['date' => StockTimeline::readableDate(self::lastDay($company)->toDateString())]);
    }

    /**
     * Null when this user may enter or correct the opening balance now,
     * otherwise why not. A user who is not a company admin is answered
     * with a 403 by the caller, so only the window is explained here.
     */
    public static function refusal(User $user): ?string
    {
        // Read on its own, so the user's loaded relations stay as they were.
        $company = Company::query()->find($user->company_id);

        if (! $company) {
            return null;
        }

        return self::isOpen($company) ? null : self::closedMessage($company);
    }
}
