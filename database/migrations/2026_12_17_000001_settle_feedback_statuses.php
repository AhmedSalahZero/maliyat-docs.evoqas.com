<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// ══════════════════════════════════════════════════════════════════
//  Questions & Recommendations: the status now follows the reply.
//  A message is new until a reply is sent and done once it is, and
//  "in progress" is gone. Old rows are settled the same way:
//    • any message with a reply        -> done
//    • in progress without a reply     -> new
//  A message the super admin closed as done without a reply (for
//  example answered by phone) stays done.
// ══════════════════════════════════════════════════════════════════
return new class extends Migration
{
    public function up(): void
    {
        DB::table('feedback_messages')
            ->whereNotNull('admin_reply')
            ->where('status', '!=', 'done')
            ->update(['status' => 'done']);

        DB::table('feedback_messages')
            ->whereNull('admin_reply')
            ->where('status', 'in_progress')
            ->update(['status' => 'new']);
    }

    public function down(): void
    {
        // Which messages were "in progress" is not kept, so nothing to restore.
    }
};
