<?php

namespace App\Http\Requests\App;

use App\Models\EquipmentPurchase;
use App\Models\OpeningBalance;
use App\Services\OpeningBalanceService;
use App\Support\FinancialRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — SaveOpeningBalanceLineRequest
//
//  One line of a posted opening balance, added or corrected from the
//  Opening Balance screen: a customer, a supplier, a stock line or a
//  piece of equipment (the {kind} in the route). The rules are those of
//  StoreOpeningBalanceRequest for one row, except that an amount must be
//  above zero: a line is removed with Delete, not set to zero.
// ══════════════════════════════════════════════════════════════════
class SaveOpeningBalanceLineRequest extends FormRequest
{
    /** Company admins only, as for the first submission. */
    public function authorize(): bool
    {
        return (bool) $this->user()?->company_id
            && $this->user()->isCompanyAdmin();
    }

    public function rules(): array
    {
        $companyId = $this->user()->company_id;

        return match ($this->route('kind')) {
            'customers' => [
                'customer_id' => ['required', Rule::exists('customers', 'id')->where('company_id', $companyId)],
                'amount'      => ['required', ...FinancialRules::amount()],
            ],
            'suppliers' => [
                'vendor_id' => ['required', Rule::exists('vendors', 'id')->where('company_id', $companyId)],
                'amount'    => ['required', ...FinancialRules::amount()],
            ],
            'inventory' => [
                'item_id'    => ['required', Rule::exists('items', 'id')->where('company_id', $companyId)],
                'qty'        => ['required', ...FinancialRules::qty()],
                'unit_price' => ['required', ...FinancialRules::amount()],
            ],
            'equipment' => [
                'name'        => ['required', 'string', 'max:150'],
                'category_id' => ['required', Rule::exists('categories', 'id')->where('company_id', $companyId)],
                'amount'      => ['required', ...FinancialRules::amount()],
                // Not later than the opening date. The date is the posted
                // one, read here: this form does not send it.
                'date'        => ['nullable', ...FinancialRules::date(), ...$this->notAfterOpeningDate($companyId)],
                'accumulated_depreciation' => ['nullable', ...FinancialRules::amount(0)],
            ],
        };
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->route('kind') !== 'equipment' || $validator->errors()->isNotEmpty()) {
                return;
            }

            $accumulated = $this->input('accumulated_depreciation');

            // The figure the form showed, left as it was: the service scales
            // it with a new cost, so it can never end above that cost.
            if ($accumulated !== null && $accumulated !== '' && $this->isTheShownFigure((float) $accumulated)) {
                return;
            }

            if ($accumulated !== null && $accumulated !== ''
                && (float) $accumulated > (float) $this->input('amount') + FinancialRules::AMOUNT_TOLERANCE) {
                $validator->errors()->add('accumulated_depreciation', __('errors.ob_accumulated_depreciation_too_high'));
            }
        });
    }

    private function isTheShownFigure(float $accumulated): bool
    {
        $id = $this->route('id');
        $asset = $id ? EquipmentPurchase::query()->where('is_opening_balance', true)->find($id) : null;

        return $asset !== null
            && FinancialRules::amountsEqual($accumulated, app(OpeningBalanceService::class)->beforeAppDepreciation($asset));
    }

    /** @return list<string> */
    private function notAfterOpeningDate(int $companyId): array
    {
        $openingDate = OpeningBalance::query()->where('company_id', $companyId)->value('opening_date');

        return $openingDate ? ['before_or_equal:'.\Illuminate\Support\Carbon::parse($openingDate)->toDateString()] : [];
    }
}
