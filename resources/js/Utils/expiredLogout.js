// ══════════════════════════════════════════════════════════════════
//  expiredLogout.js
//
//  A page left open longer than the session lasts holds an old
//  security token, so the server refuses its logout with a 419 and
//  Inertia shows that answer as a raw popup. The person asked to
//  leave, so get a fresh token and send the logout once more.
//
//  Opening the login page alone is not enough: with "Remember me"
//  ticked the server would sign them straight back in.
// ══════════════════════════════════════════════════════════════════

/** Marks the second attempt, so a second refusal is not retried for ever. */
export const RETRY_HEADER = 'X-Logout-Retry';

/** The longest to wait for a fresh token: nothing moves on screen meanwhile. */
const TOKEN_LIMIT_MS = 5000;

function pathOf(url) {
    try {
        return new URL(url, window.location.origin).pathname;
    } catch {
        return '';
    }
}

/** True for a "page expired" answer to the logout request. */
export function isExpiredLogout(detail) {
    const config = detail?.response?.config;

    return detail?.response?.status === 419
        && String(config?.method ?? '').toLowerCase() === 'post'
        && pathOf(config?.url) === '/logout';
}

/**
 * Hook for router.on('invalid'). Resolves to true when it handled the event.
 * `refreshToken()` fetches a new token, `retry(headers)` sends the logout
 * again, and `goHome()` opens the site afresh when that did not work.
 */
export async function handleExpiredLogout(event, { refreshToken, retry, goHome }) {
    if (!isExpiredLogout(event?.detail)) return false;

    event.preventDefault();

    if (event.detail.response.config.headers?.[RETRY_HEADER]) {
        goHome();
        return true;
    }

    try {
        await Promise.race([
            refreshToken(),
            new Promise((_, reject) => setTimeout(reject, TOKEN_LIMIT_MS)),
        ]);
    } catch {
        goHome();
        return true;
    }

    retry({ [RETRY_HEADER]: '1' });

    return true;
}

/** What the app passes to handleExpiredLogout(). */
export const expiredLogoutHooks = (router) => ({
    // Any page answer renews the token cookie; /login is the lightest one.
    refreshToken: () => fetch('/login', { credentials: 'same-origin', cache: 'no-store' }),
    retry: (headers) => router.post('/logout', {}, { headers }),
    goHome: () => { window.location.href = '/'; },
});
