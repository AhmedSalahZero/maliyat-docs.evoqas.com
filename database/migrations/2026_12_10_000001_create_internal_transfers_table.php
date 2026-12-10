<?php

use App\Models\Account;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Internal Money Transfer
//
//  1) The table that remembers each transfer between the cash box
//     (safe), the bank and the electronic wallet.
//  2) A new account 1020 "Electronic Wallet" for every company that
//     already exists. New companies get it from Account::STANDARD_CODES.
//
//  Wallet payments made BEFORE this update stay in the bank account:
//  they were booked there at the time and are left untouched.
// ══════════════════════════════════════════════════════════════════

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('internal_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('type', 30);
            $table->decimal('amount', 12, 2);
            $table->date('date');
            $table->string('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'date']);
        });

        $now = now();

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $exists = DB::table('accounts')->where('company_id', $companyId)->where('code', Account::WALLET)->exists();

            if (! $exists) {
                DB::table('accounts')->insert([
                    'company_id' => $companyId,
                    'code'       => Account::WALLET,
                    'name'       => 'Electronic Wallet',
                    'name_ar'    => 'محفظة إلكترونية',
                    'type'       => 'asset',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_transfers');
    }
};
