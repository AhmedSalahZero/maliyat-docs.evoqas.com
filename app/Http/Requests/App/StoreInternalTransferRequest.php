<?php

namespace App\Http\Requests\App;

use App\Models\InternalTransfer;
use App\Support\FinancialRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — StoreInternalTransferRequest
//  Location: app/Http/Requests/App/StoreInternalTransferRequest.php
//  Used by InternalTransferController::store()
//
//  The form shape only. Whether the source actually holds the amount
//  is checked by InternalTransferService, inside the same locked
//  transaction that saves the transfer.
// ══════════════════════════════════════════════════════════════════
class StoreInternalTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->company_id;
    }

    public function rules(): array
    {
        return [
            'type'   => ['required', Rule::in(array_keys(InternalTransfer::TYPES))],
            'amount' => ['required', ...FinancialRules::amount()],
            'date'   => ['required', ...FinancialRules::date()],
            'note'   => ['nullable', 'string', 'max:255'],
        ];
    }

    /** "type" means the transfer type only on this form. */
    public function attributes(): array
    {
        return ['type' => __('validation.attributes.transfer_type')];
    }

    /** The general Arabic "in" text would read «الـنوع التحويل». */
    public function messages(): array
    {
        return ['type.in' => __('errors.transfer_type_invalid')];
    }
}
