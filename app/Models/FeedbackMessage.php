<?php

namespace App\Models;

use App\Support\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — FeedbackMessage
//  Location: app/Models/FeedbackMessage.php
//
//  A question, request for clarification or recommendation sent by a
//  company user (the "Questions & Recommendations" button). The
//  super admin reads them on /admin/feedback and may reply.
//  Status: new until the super admin sends a reply, then done.
// ══════════════════════════════════════════════════════════════════
class FeedbackMessage extends Model
{
    use BelongsToCompany;

    public const STATUSES = ['new', 'done'];

    protected $fillable = [
        'company_id', 'user_id', 'email', 'mobile', 'message',
        'status', 'admin_reply', 'replied_at', 'replied_by', 'user_seen_reply_at',
    ];

    protected $casts = [
        'replied_at'         => 'datetime',
        'user_seen_reply_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
