<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — one-time repair after the December 2026 audit
//
//  Runs `accounting:repair-audit-findings --apply` once, on the deploy
//  that ships the fixes, so the data is repaired with the new code
//  while the site is still in maintenance mode. See the command for
//  what it repairs and what it only reports.
//
//  It never throws: deploy.sh runs with `set -e`, and a failed
//  migrate would leave the site down (`artisan up` never runs). A
//  failure is written to the log instead, and the command can be run
//  again by hand; it only repairs what is still wrong.
// ══════════════════════════════════════════════════════════════════
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('companies')->exists()) {
            return;
        }

        try {
            Artisan::call('accounting:repair-audit-findings', ['--apply' => true]);
            Log::info('accounting:repair-audit-findings (migration)', ['output' => Artisan::output()]);
        } catch (\Throwable $e) {
            Log::error('accounting:repair-audit-findings (migration) failed', ['error' => $e->getMessage()]);
        }
    }

    public function down(): void
    {
        // Nothing to undo automatically. The log file in
        // storage/app/private/repairs lists every payment it changed.
    }
};
