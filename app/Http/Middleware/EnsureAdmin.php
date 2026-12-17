<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — EnsureAdmin Middleware
//  (kept its InPractice filename/alias — 'admin' — to avoid touching
//  bootstrap/app.php; in this app it means "platform super_admin":
//  the person who onboards companies, not a company's own admin
//  user — see App\Enums\UserRole for the three roles.)
//
//  Protects every /admin/* route. Applied AFTER the 'auth' middleware.
//
//  If the user is not a super_admin they are sent to their own Home
//  (/app/dashboard), the same way a super_admin opening /app is sent
//  to /admin. Nothing under /admin runs for them.
// ══════════════════════════════════════════════════════════════════

class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! auth()->check()) {
            return redirect()->route('login');
        }

        if (! auth()->user()->isSuperAdmin()) {
            return redirect()->route('app.dashboard');
        }

        return $next($request);
    }
}
