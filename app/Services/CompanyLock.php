<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\DB;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — CompanyLock
//  Location: app/Services/CompanyLock.php
//
//  Two people pressing Save at the same moment (audit F8). The form
//  checks (stock on hand, "paid <= owed") ran before the write and
//  nothing made the second request wait, so both passed the check
//  against the same figures and both were saved: five bottles sold
//  twice, one invoice paid twice.
//
//  A write that depends on such a check runs inside run(): a
//  transaction whose FIRST statement locks the company's row. MySQL
//  (REPEATABLE READ) takes a transaction's read snapshot at its
//  first plain read, so every read after the lock sees what the
//  request that held the lock before committed. The check is then
//  run again inside (FormRequest::revalidateUnderLock()) and the
//  second request is refused with the same message as the form.
//
//  One row per company, always the same row, so two of these can
//  never wait on each other the wrong way round. CashBalanceGuard
//  takes the same lock first, so the two can be nested.
// ══════════════════════════════════════════════════════════════════
class CompanyLock
{
    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function run(int $companyId, callable $work): mixed
    {
        return DB::transaction(function () use ($companyId, $work) {
            Company::query()->whereKey($companyId)->lockForUpdate()->value('id');

            return $work();
        });
    }
}
