<?php

namespace App\Http\Requests\Concerns;

use App\Services\PaymentRecorderService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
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
//
//  A record paid in installments is due when its open installment is
//  due (PaymentRecorderService::syncDueDate()), so the due date typed on
//  the edit form must stay a date and must not pass the next installment.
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

    protected function rejectInstallmentDueDate(Validator $validator, ?Model $document): void
    {
        if (! $document || ! $this->exists('due_date')) {
            return;
        }

        $typed = $this->filled('due_date') ? Carbon::parse($this->input('due_date'))->toDateString() : null;
        $open  = $typed === $document->due_date?->toDateString()
            ? null
            : app(PaymentRecorderService::class)->openInstallment($document);

        if (! $open) {
            return;
        }

        if ($typed === null) {
            $validator->errors()->add('due_date', __('errors.installment_due_date_needed'));

            return;
        }

        $next = $document->installments()->where('sequence', '>', $open->sequence)->orderBy('sequence')->first();

        if ($next && $typed > $next->due_date->toDateString()) {
            $validator->errors()->add('due_date', __('errors.installment_due_date_after_next', [
                'date' => $next->due_date->toDateString(),
            ]));
        }
    }
}
