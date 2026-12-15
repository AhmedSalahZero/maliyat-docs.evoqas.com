<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// When a company admin ticked "Do not show this again" on the opening
// balance reminder (AppLayout). Null: the reminder may still be shown.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('opening_balance_prompt_dismissed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('opening_balance_prompt_dismissed_at');
        });
    }
};
