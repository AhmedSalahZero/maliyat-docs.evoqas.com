<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — OpeningBalanceDocument
//
//  A customer, supplier, stock or equipment line of the opening balance
//  is stored as an ordinary sale, expense, purchase or equipment
//  purchase. It is corrected only on Settings > Opening Balance, where
//  the admin-only rule, the six-month window and the checks for money
//  already collected or stock already sold apply (decision 2026-12-15).
//  The other screens refuse to edit or delete it.
// ══════════════════════════════════════════════════════════════════
class OpeningBalanceDocument
{
    /** @throws HttpResponseException when $document is part of the opening balance */
    public static function refuseChange(?Model $document): void
    {
        if ($document?->getAttribute('is_opening_balance')) {
            throw new HttpResponseException(back()->with('error', __('errors.opening_balance_edit_there')));
        }
    }
}
