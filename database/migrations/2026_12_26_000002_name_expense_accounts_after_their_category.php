<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// ══════════════════════════════════════════════════════════════════
//  An expense account was named after its category once, in English
//  only, when it was first used. The Profit & Loss and the ledger
//  reports therefore showed "Rent" in Arabic too, and kept the old name
//  after a category was renamed. JournalService and Category keep both
//  names in line from now on; this names the accounts made before that.
// ══════════════════════════════════════════════════════════════════
return new class extends Migration
{
    public function up(): void
    {
        DB::table('accounts')
            ->join('categories', fn ($join) => $join
                ->on('categories.company_id', '=', 'accounts.company_id')
                ->on('accounts.code', '=', DB::raw("CONCAT('EXP-', categories.id)")))
            ->update([
                'accounts.name'    => DB::raw('categories.name'),
                'accounts.name_ar' => DB::raw('categories.name_ar'),
            ]);
    }

    public function down(): void
    {
        // Names only. There is nothing to put back.
    }
};
