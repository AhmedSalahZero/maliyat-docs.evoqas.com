<?php

namespace Tests\Feature\Concerns;

use App\Services\OpeningBalanceService;

/**
 * The cash box cannot go below zero (audit F7), and since 2026-12-08
 * neither can the bank, so a test that pays needs money there first. This posts it the way a real
 * company does: an opening balance, through the opening balance
 * service, dated long before anything the test records.
 */
trait StartsWithCash
{
    protected function startWithCash(float $amount = 1000000, string $date = '2020-01-01', float $bank = 0): void
    {
        app(OpeningBalanceService::class)->submit($this->company->id, [
            'opening_date' => $date,
            'cash_amount'  => $amount,
            'bank_amount'  => $bank,
        ]);
    }
}
