<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — SecurityHeaders
//  Location: app/Http/Middleware/SecurityHeaders.php
//
//  Adds the standard browser protections to every web response:
//
//    X-Content-Type-Options   the browser must not "guess" a file type
//                             (stops an uploaded/odd file being run as script)
//    X-Frame-Options          the site cannot be shown inside another
//                             site's page (stops click-jacking)
//    Referrer-Policy          other sites do not see our page addresses
//    Permissions-Policy       camera, microphone, location, payment are
//                             switched off — the app never needs them
//    Strict-Transport-Security  (only on https) the browser must always
//                             use https for this site afterwards
//
//  A Content-Security-Policy is intentionally NOT set here: the app
//  uses inline styles and the Vite dev server, and a half-working
//  policy gives false comfort. Add it as its own, tested step.
// ══════════════════════════════════════════════════════════════════
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');

        // Only over https: sending it on plain http is ignored by browsers,
        // and would make local development look broken.
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
