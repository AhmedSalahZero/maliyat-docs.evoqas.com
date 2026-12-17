<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Questions & Recommendations (أسئلة و توصيات)
//
//  What a user sends from the top bar: a question, a request for
//  clarification or a recommendation. The super admin may write a
//  reply, which the user then sees in their own "My messages" list.
//  Status: new until a reply is sent, then done (in_progress was
//  dropped by 2026_12_17_000001_settle_feedback_statuses).
//
//  email is copied from the user at the time of sending, so the
//  message still reads correctly if the user later changes it or is
//  deleted (user_id and company_id then become null).
// ══════════════════════════════════════════════════════════════════

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedback_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('email');
            $table->string('mobile', 30)->nullable();
            $table->text('message');
            $table->string('status', 20)->default('new');
            $table->text('admin_reply')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->foreignId('replied_by')->nullable()->constrained('users')->nullOnDelete();
            // Set when the user has opened the reply; null = unread.
            $table->timestamp('user_seen_reply_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback_messages');
    }
};
