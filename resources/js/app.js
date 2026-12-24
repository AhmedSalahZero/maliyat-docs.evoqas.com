import '../css/app.css';
import '@tabler/icons-webfont/dist/tabler-icons.min.css';
import './bootstrap';

import { createApp, h, Fragment } from 'vue';
import PwaInstallBanner from '@/Components/PwaInstallBanner.vue';
import { createPinia } from 'pinia';
import { createInertiaApp, router } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { ZiggyVue } from '../../vendor/tightenco/ziggy';
import { createI18n } from 'vue-i18n';
import { initPwaInstallListener, registerServiceWorker, setPwaLoginContext } from '@/composables/usePwaInstall';
import { markPwaColdStart, routePwaEntry } from '@/composables/usePwaEntry';
import { forceScrollToTop, shouldResetScroll } from '@/composables/useScrollToTop';
import { syncCsrfMetaFromPage } from '@/Utils/csrf';
import { handleInvalid } from '@/Utils/staleDelete';
import { handleExpiredLogout } from '@/Utils/expiredLogout';

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — Main JS Entry Point
//
//  Boots the Vue application with:
//    - Inertia.js  → connects Vue to Laravel
//    - Pinia       → global state management
//    - ZiggyVue    → Laravel named routes in Vue
//    - vue-i18n    → English / Arabic language switching
//    - PWA prompt  → captures install event for the install banner
// ══════════════════════════════════════════════════════════════════

const appName = import.meta.env.VITE_APP_NAME || 'Maliyat Docs';

let lastVisitPreserveScroll = false;

function syncPwaAuthContext(page) {
    setPwaLoginContext(page?.props?.auth?.user?.login_count ?? 0);
}

function resetMobileScrollAfterVisit(visit) {
    if (!shouldResetScroll(visit)) return;

    forceScrollToTop();
}

router.on('before', (event) => {
    const visit = event.detail.visit;

    lastVisitPreserveScroll = visit.preserveScroll === true;

    if (!lastVisitPreserveScroll) {
        visit.preserveScroll = false;
    }
});

// A delete of something already deleted answers 404; show a friendly
// line instead of Inertia's raw error popup (see Utils/staleDelete.js).
router.on('invalid', (event) => {
    handleInvalid(event, {
        locale: localStorage.getItem('ip_locale') ?? 'en',
        notify: (message, type) => window.dispatchEvent(new CustomEvent('maliyat:toast', { detail: { message, type } })),
        refresh: () => router.reload({ preserveScroll: true }),
    });

    // Any page answer renews the token cookie; /login is the lightest one.
    handleExpiredLogout(event, {
        refreshToken: () => fetch('/login', { credentials: 'same-origin', cache: 'no-store' }),
        retry: (headers) => router.post('/logout', {}, { headers }),
        goHome: () => { window.location.href = '/'; },
    });
});

// ── Apply theme and locale before Vue boots ────────────────────
const savedTheme  = localStorage.getItem('ip_theme')  ?? 'navy';
const savedLocale = localStorage.getItem('ip_locale') ?? 'en';
document.documentElement.setAttribute('data-theme', savedTheme);
document.documentElement.setAttribute('lang', savedLocale);
document.documentElement.setAttribute('dir', savedLocale === 'ar' ? 'rtl' : 'ltr');

// ── PWA — service worker + install prompt (before Vue mounts) ───
registerServiceWorker();

// Earlier builds saved whole signed-in pages on the device (the
// "inertia-pages" cache — see vite.config.js for why that was
// removed). Delete any such copy left behind, rather than waiting
// for each user to log out. Harmless if it does not exist.
if (typeof window !== 'undefined' && 'caches' in window) {
    window.caches.delete('inertia-pages').catch(() => {});
}

window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    window.__maliyat_pwa_prompt = e;
    window.dispatchEvent(new CustomEvent('maliyat-pwa-installable'));
});

markPwaColdStart();
initPwaInstallListener();

// ── i18n Setup ─────────────────────────────────────────────────
const i18n = createI18n({
    legacy: false,
    locale: savedLocale,
    fallbackLocale: 'en',
    messages: {},
});

// ── Inertia App ────────────────────────────────────────────────
createInertiaApp({
    title: (title) => `${title} — ${appName}`,

    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.vue`,
            import.meta.glob('./Pages/**/*.vue'),
        ),

    setup({ el, App, props, plugin }) {
        const pinia = createPinia();

        const vueApp = createApp({
            render: () => h(Fragment, null, [
                h(App, props),
                h(PwaInstallBanner),
            ]),
        })
            .use(plugin)
            .use(ZiggyVue)
            .use(pinia)
            .use(i18n)
            .mount(el);

        syncPwaAuthContext(props.initialPage);
        syncCsrfMetaFromPage(props.initialPage);
        routePwaEntry(props.initialPage);

        document.addEventListener('inertia:finish', (event) => {
            const page = event.detail?.page;
            const visit = event.detail?.visit;

            syncCsrfMetaFromPage(page);
            syncPwaAuthContext(page);
            resetMobileScrollAfterVisit(visit);
        });

        document.addEventListener('inertia:success', () => {
            if (!lastVisitPreserveScroll) {
                resetMobileScrollAfterVisit({ preserveScroll: false });
            }
        });

        return vueApp;
    },

    progress: {
        color: '#1D9E75',
    },
});
