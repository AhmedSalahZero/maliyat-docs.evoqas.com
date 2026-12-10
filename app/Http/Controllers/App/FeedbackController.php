<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Http\Requests\App\StoreFeedbackMessageRequest;
use App\Models\FeedbackMessage;
use Illuminate\Http\JsonResponse;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — FeedbackController (company side)
//  Location: app/Http/Controllers/App/FeedbackController.php
//
//  Questions & Recommendations / أسئلة و توصيات. The pop-up in the
//  top bar talks to these three routes with plain JSON:
//
//    GET  /app/feedback        my messages, with any reply, + unread count
//    POST /app/feedback        send a new message
//    POST /app/feedback/seen   mark every reply I have as read
//
//  A user only ever sees their OWN messages (not colleagues').
// ══════════════════════════════════════════════════════════════════
class FeedbackController extends Controller
{
    public function index(): JsonResponse
    {
        $messages = FeedbackMessage::query()
            ->where('user_id', auth()->id())
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json([
            // The mobile number typed last time, so it can be offered again.
            'last_mobile' => $messages->first(fn ($m) => filled($m->mobile))?->mobile,
            'unread'   => $messages->filter(fn ($m) => $m->admin_reply !== null && $m->user_seen_reply_at === null)->count(),
            'messages' => $messages->map(fn (FeedbackMessage $m) => [
                'id'         => $m->id,
                'message'    => $m->message,
                'status'     => $m->status,
                'created_at' => $m->created_at->toDateTimeString(),
                'reply'      => $m->admin_reply,
                'replied_at' => $m->replied_at?->toDateTimeString(),
                'unread'     => $m->admin_reply !== null && $m->user_seen_reply_at === null,
            ])->values(),
        ]);
    }

    public function store(StoreFeedbackMessageRequest $request): JsonResponse
    {
        $user = $request->user();

        $message = FeedbackMessage::create([
            'company_id' => $user->company_id,
            'user_id'    => $user->id,
            'email'      => $user->email,
            'mobile'     => $request->validated('mobile') ?: null,
            'message'    => trim($request->validated('message')),
            'status'     => 'new',
        ]);

        return response()->json(['id' => $message->id], 201);
    }

    public function markSeen(): JsonResponse
    {
        FeedbackMessage::query()
            ->where('user_id', auth()->id())
            ->whereNotNull('admin_reply')
            ->whereNull('user_seen_reply_at')
            ->update(['user_seen_reply_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
