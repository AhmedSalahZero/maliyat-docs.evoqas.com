<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — PreventDuplicateSubmission
//  Location: app/Http/Middleware/PreventDuplicateSubmission.php
//
//  Stops the same form submission being recorded twice.
//
//  Nothing prevented it before. A double-click on "Record sale", a
//  phone that resends on a flaky connection, or an impatient second
//  tap while the first request was still in flight each produced two
//  invoices AND two payments — real money counted twice, in a
//  system whose whole job is counting money accurately. The user
//  sees two identical rows and has to work out which one is the
//  mistake, and deleting the wrong one takes its payment with it.
//
//  How it works: a fingerprint of (user + route + body) is held in
//  the cache for a few seconds. A second request carrying the same
//  fingerprint inside that window is sent back untouched, with a
//  message explaining why, rather than being written.
//
//  Why a time window rather than a token per form: a token means
//  every form in the app has to remember to send one, and the one
//  that forgets is silently unprotected — the same shape of problem
//  as the missing delete checks. A window protects every write route
//  the moment it exists, including ones not written yet.
//
//  Two phases, so a SLOW connection cannot get round it:
//    1. While the first request is still being processed its
//       fingerprint is held as "running" (up to IN_FLIGHT_SECONDS),
//       however long that takes. A repeat that arrives 20 seconds in,
//       because the phone gave up waiting and the person pressed Save
//       again, is refused instead of writing a second copy.
//    2. Once the first request has FINISHED SUCCESSFULLY, the
//       fingerprint is held for WINDOW_SECONDS more, counted from the
//       moment it finished, not the moment it started.
//  A request that FAILED (a validation error, a refusal, a crash)
//  releases its fingerprint at once: nothing was saved, so the
//  person must be free to correct it and send it again.
//
//  The window is deliberately short. Entering the same figure twice
//  on purpose is a real thing people do — two identical 50 EGP cash
//  sales in a row — and after WINDOW_SECONDS that goes through
//  normally. What it cannot survive is the same body arriving twice
//  within a few seconds, which is not something a human does by
//  hand.
// ══════════════════════════════════════════════════════════════════
class PreventDuplicateSubmission
{
    /** How long a fingerprint blocks its own repeat AFTER the first one was saved. */
    private const WINDOW_SECONDS = 15;

    /** The longest a single save is assumed to take. Only a safety net: the lock is released as soon as the request ends. */
    private const IN_FLIGHT_SECONDS = 120;

    /**
     * Fields that differ between two otherwise identical submissions
     * without changing what gets recorded, and so must not go into
     * the fingerprint.
     */
    private const IGNORED_FIELDS = ['_token', '_method'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shouldGuard($request)) {
            return $next($request);
        }

        $key = $this->fingerprint($request);

        // add() is atomic — it writes only if the key is absent and
        // reports whether it did. Two requests arriving together
        // therefore cannot both believe they were first, which a
        // has()-then-put() pair would allow.
        if (! Cache::add($key, 'running', self::IN_FLIGHT_SECONDS)) {
            // Flashed rather than thrown as a validation error: there
            // is no field on any of these forms this belongs to, and
            // every page already renders flashed errors as a toast
            // (see AppLayout). The user gets told what happened
            // wherever they were, without a stray error hanging off
            // an unrelated input.
            return back()->with('error', __('errors.duplicate_submission'));
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            // Nothing was saved, so a retry must be allowed.
            Cache::forget($key);

            throw $e;
        }

        if ($this->wasSaved($request, $response)) {
            // Start the "just saved" window from NOW, not from when
            // the request began, so a slow save is covered too.
            Cache::put($key, 'done', self::WINDOW_SECONDS);
        } else {
            Cache::forget($key);
        }

        return $response;
    }

    /**
     * Did this request actually save something?
     *
     * A failed request answers with an error status, or redirects
     * back carrying validation errors or a flashed "error" (this app
     * refuses many things that way). Those saved nothing, so they must
     * not block the corrected resend.
     */
    private function wasSaved(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() >= 400) {
            return false;
        }

        if ($request->hasSession()) {
            // Only what THIS request flashed (_flash.new). Plain has()
            // would also see an error left over from the previous
            // request, and wrongly call a good save a failure.
            $flashedNow = (array) $request->session()->get('_flash.new', []);

            if (in_array('errors', $flashedNow, true) || in_array('error', $flashedNow, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Only writes, only from a signed-in user, and never DELETE.
     *
     * DELETE is left out on purpose: deleting the same record twice
     * is already harmless (the second attempt 404s once the row is
     * gone), and blocking it would stop somebody legitimately
     * clearing several rows in quick succession.
     */
    private function shouldGuard(Request $request): bool
    {
        return $request->user()
            && in_array($request->method(), ['POST', 'PUT', 'PATCH'], true);
    }

    /**
     * Identical body + same user + same endpoint = same submission.
     *
     * The body is sorted before hashing so that two requests whose
     * fields arrive in a different order still fingerprint the same.
     */
    private function fingerprint(Request $request): string
    {
        $payload = $request->except(self::IGNORED_FIELDS);

        $this->sortRecursive($payload);

        return 'dup:'.hash('xxh128', implode('|', [
            $request->user()->id,
            $request->method(),
            $request->path(),
            json_encode($payload),
        ]));
    }

    private function sortRecursive(array &$data): void
    {
        foreach ($data as &$value) {
            if (is_array($value)) {
                $this->sortRecursive($value);
            }
        }

        unset($value);

        ksort($data);
    }
}
