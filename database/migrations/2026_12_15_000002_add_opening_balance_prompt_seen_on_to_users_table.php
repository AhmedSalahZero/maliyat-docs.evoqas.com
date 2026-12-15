<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The day (app time zone) a company admin last closed the opening balance
// reminder. It is shown again on the first page opened on a later day.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('opening_balance_prompt_seen_on')->nullable()->after('opening_balance_prompt_dismissed_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('opening_balance_prompt_seen_on');
        });
    }
};
