<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — GuardsDocumentDate
//  Location: app/Http/Requests/Concerns/GuardsDocumentDate.php
//
//  An invoice or bill that already has payments cannot be moved to a
//  date after its first payment (audit F5). Moved past it, the money
//  looked received before anything was owed, and every report dated
//  in between showed Receivables or Payables on the wrong side.
//  The payment side of the same rule is in GuardsPaymentAmount.
// ══════════════════════════════════════════════════════════════════
trait GuardsDocumentDate
{
    protected function rejectDateAfterPayments(Validator $validator, ?Model $document): void
    {
        $date = (string) $this->input('date');

        if (! $document || $date === '') {
            return;
        }

        $firstPayment = $document->payments()->min('date');

        if ($firstPayment && $date > substr((string) $firstPayment, 0, 10)) {
            $validator->errors()->add('date', __('errors.document_after_payment', [
                'date' => substr((string) $firstPayment, 0, 10),
            ]));
        }
    }
}
