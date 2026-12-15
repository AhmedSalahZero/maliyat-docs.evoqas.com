<?php

namespace App\Http\Requests\App;

use App\Support\FinancialRules;
use Illuminate\Foundation\Http\FormRequest;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — UpdateOpeningCashBankRequest
//
//  The cash box and bank figures of a posted opening balance, corrected
//  together from the Opening Balance screen. Zero is allowed: it removes
//  that opening amount.
// ══════════════════════════════════════════════════════════════════
class UpdateOpeningCashBankRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->company_id
            && $this->user()->isCompanyAdmin();
    }

    public function rules(): array
    {
        return [
            'cash_amount' => ['nullable', ...FinancialRules::amount(0)],
            'bank_amount' => ['nullable', ...FinancialRules::amount(0)],
        ];
    }
}
