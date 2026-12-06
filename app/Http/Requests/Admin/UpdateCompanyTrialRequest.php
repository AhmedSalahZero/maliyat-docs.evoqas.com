<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — UpdateCompanyTrialRequest
//  Location: app/Http/Requests/Admin/UpdateCompanyTrialRequest.php
//  Used by App\Http\Controllers\Admin\CompanyController::updateTrial()
//
//  Either a new last day of access, or "unlimited" (a company that
//  has paid). The upper bound exists because trial_ends_at is a
//  MySQL TIMESTAMP, which cannot hold dates past January 2038.
// ══════════════════════════════════════════════════════════════════
class UpdateCompanyTrialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->isSuperAdmin();
    }

    public function rules(): array
    {
        return [
            'unlimited'     => ['sometimes', 'boolean'],
            'trial_ends_at' => ['exclude_if:unlimited,true', 'required', 'date', 'after_or_equal:today', 'before:2038-01-01'],
        ];
    }

    /**
     * Worded like the form (the admin area is English only). The
     * 2038 limit is the column's, not something the admin chose.
     */
    public function messages(): array
    {
        return [
            'trial_ends_at.required'       => 'Choose the last day of the subscription.',
            'trial_ends_at.date'           => 'Choose the last day of the subscription.',
            'trial_ends_at.after_or_equal' => 'The last day can\'t be before today.',
            'trial_ends_at.before'         => 'The last day is too far ahead. For a company with no end date, tick "No end date (paid)".',
        ];
    }
}
