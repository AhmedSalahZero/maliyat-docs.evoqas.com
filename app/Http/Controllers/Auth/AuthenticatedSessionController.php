<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        // A logout, a session that ran out and an account switched off
        // all end here. Lock the pages they left in the browser, so
        // Back cannot show them to the next person.
        Inertia::clearHistory();

        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            // Different every time. Back after a logout lands here on the
            // old page's address, and Inertia corrects the address only
            // when the page differs from the one on screen. A refused
            // login sent from the old address would lose its message.
            'opened_at' => microtime(true),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $user = $request->user();

        // After a logout, forget the saved page. It is usually the last
        // person's.
        if ($request->session()->pull('signed_out')) {
            $request->session()->forget('url.intended');
        }

        if ($user->isSuperAdmin()) {
            return redirect()->intended(route('admin.dashboard', absolute: false));
        }

        // The page saved before the login screen may be an /admin page
        // left in the same browser (a super admin's session ran out
        // there). A company user would land on a 403, so send them to
        // their own dashboard instead.
        if ($this->isAdminPath($request->session()->get('url.intended'))) {
            $request->session()->forget('url.intended');
        }

        return redirect()->intended(route('app.dashboard', absolute: false));
    }

    private function isAdminPath(mixed $url): bool
    {
        if (! is_string($url)) {
            return false;
        }

        $path = '/'.ltrim((string) parse_url($url, PHP_URL_PATH), '/');

        return $path === '/admin' || str_starts_with($path, '/admin/');
    }


    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        // This route skips the token check (bootstrap/app.php), so stop
        // another site from logging somebody out.
        abort_if($request->header('Sec-Fetch-Site') === 'cross-site', 419);

        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        $request->session()->put('signed_out', true); // read by store()

        return redirect('/');
    }
}