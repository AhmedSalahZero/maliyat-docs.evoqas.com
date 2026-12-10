<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FeedbackMessage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — FeedbackController (super_admin side)
//  Location: app/Http/Controllers/Admin/FeedbackController.php
//
//  The inbox for Questions & Recommendations. The super admin sees
//  every message with the sender's company, email and mobile, sets a
//  follow-up status, and may write a reply. Saving a NEW reply marks
//  it unread for the user, who then sees it in their pop-up.
// ══════════════════════════════════════════════════════════════════
class FeedbackController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Request $request): Response
    {
        $status = $request->query('status');
        $status = in_array($status, FeedbackMessage::STATUSES, true) ? $status : null;
        $q      = trim((string) $request->query('q', ''));

        $rows = FeedbackMessage::query()
            ->with(['company:id,name', 'user:id,name'])
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($q !== '', function ($query) use ($q) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';
                $query->where(function ($w) use ($like) {
                    $w->where('email', 'like', $like)
                        ->orWhere('message', 'like', $like)
                        ->orWhereHas('company', fn ($c) => $c->where('name', 'like', $like))
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like));
                });
            })
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (FeedbackMessage $m) => [
                'id'         => $m->id,
                'company'    => $m->company?->name,
                'user'       => $m->user?->name,
                'email'      => $m->email,
                'mobile'     => $m->mobile,
                'message'    => $m->message,
                'status'     => $m->status,
                'created_at' => $m->created_at->format('Y-m-d H:i'),
                'reply'      => $m->admin_reply,
                'replied_at' => $m->replied_at?->format('Y-m-d H:i'),
                'seen'       => $m->user_seen_reply_at !== null,
            ]);

        return Inertia::render('Admin/Feedback/Index', [
            'rows'    => $rows,
            'counts'  => [
                'new'         => FeedbackMessage::where('status', 'new')->count(),
                'in_progress' => FeedbackMessage::where('status', 'in_progress')->count(),
                'done'        => FeedbackMessage::where('status', 'done')->count(),
            ],
            'filters' => ['status' => $status, 'q' => $q],
        ]);
    }

    public function update(Request $request, FeedbackMessage $feedbackMessage): RedirectResponse
    {
        $data = $request->validate([
            'status'      => ['required', Rule::in(FeedbackMessage::STATUSES)],
            'admin_reply' => ['nullable', 'string', 'max:2000'],
        ]);

        $reply   = trim((string) ($data['admin_reply'] ?? ''));
        $changes = ['status' => $data['status']];

        // A new or edited reply is unread for the user again.
        if ($reply !== '' && $reply !== $feedbackMessage->admin_reply) {
            $changes += [
                'admin_reply'        => $reply,
                'replied_at'         => now(),
                'replied_by'         => $request->user()->id,
                'user_seen_reply_at' => null,
            ];
        }

        $feedbackMessage->update($changes);

        return back()->with('success', 'Saved.');
    }
}
