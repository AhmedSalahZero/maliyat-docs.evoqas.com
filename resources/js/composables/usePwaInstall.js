import { ref, readonly } from 'vue'

const deferredPrompt = ref(null)
const showBanner     = ref(false)
const showIosBanner  = ref(false)
// True once Maliyat runs as an installed app (home-screen icon) —
// the Settings "Install app" item hides itself then.
const isInstalled    = ref(false)
const snoozed        = ref(false)

// Short pause before the install banner appears, so it doesn't pop
// up mid-render. Was 4000 ms; customer feedback (Sep 2026) said the
// wait after signing in was too long, so it is now ~1 second. The
// rest of any wait is the browser itself getting ready
// (beforeinstallprompt), which the app does not control — the
// Settings → "Install app" item covers that case.
const DELAY_MS            = 1000
const DISMISS_SNOOZE_MS   = 30 * 24 * 60 * 60 * 1000
const STORAGE_INSTALLED   = 'mm_pwa_installed'
// When the user last closed the offer. It stays closed for 30 days,
// whatever the device (it used to come back after 10 seconds).
const STORAGE_DISMISSED_AT = 'mm_pwa_dismissed_at'

let timer            = null
let timerElapsed     = false
let listenerAttached = false
let currentLoginCount = 0

// A guest has 0. Anyone who has signed in at least once may be asked.
const MIN_LOGINS_BEFORE_OFFER = 1

export function setPwaLoginContext(loginCount) {
    const previous = currentLoginCount
    currentLoginCount = Number(loginCount) || 0

    // Signing in changes the answer to canOfferInstall(), so re-check
    // rather than waiting for the next beforeinstallprompt — the
    // browser only fires that once per page load.
    if (previous !== currentLoginCount) {
        tryShowBanner()
    }
}

// ── Device detection ──────────────────────────────────────────────

/**
 * iPhone / iPad — Safari or any iOS browser.
 * iOS never fires beforeinstallprompt — needs its own install guide.
 */
export function isIosDevice() {
    if (typeof window === 'undefined') return false
    return (
        /iPad|iPhone|iPod/.test(navigator.userAgent) ||
        (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
    )
}

/**
 * Android browsers that may fire beforeinstallprompt.
 */
export function isAndroidDevice() {
    if (typeof window === 'undefined') return false
    return /Android/.test(navigator.userAgent)
}

function syncSnooze() {
    const dismissedAt = Number(localStorage.getItem(STORAGE_DISMISSED_AT)) || 0
    snoozed.value = Date.now() - dismissedAt < DISMISS_SNOOZE_MS
}

function snooze() {
    localStorage.setItem(STORAGE_DISMISSED_AT, String(Date.now()))
    snoozed.value = true
    showBanner.value = false
    showIosBanner.value = false
}

function isStandaloneDisplay() {
    if (typeof window === 'undefined') return false
    // A very old browser or embedded viewer may not have matchMedia; the
    // delayed install-banner timer must then do nothing, not throw.
    const media = typeof window.matchMedia === 'function'
        ? (query) => window.matchMedia(query)?.matches === true
        : () => false
    return (
        media('(display-mode: standalone)') ||
        media('(display-mode: fullscreen)') ||
        window.navigator.standalone === true
    )
}

/** Detect uninstall: was marked installed but opened again in the browser. */
export function syncPwaInstallState() {
    if (typeof window === 'undefined') return

    if (isStandaloneDisplay()) {
        localStorage.setItem(STORAGE_INSTALLED, '1')
        isInstalled.value = true
        return
    }
    isInstalled.value = false

    if (localStorage.getItem(STORAGE_INSTALLED)) {
        localStorage.removeItem(STORAGE_INSTALLED)
        localStorage.removeItem(STORAGE_DISMISSED_AT)
        timerElapsed = false
    }

    syncSnooze()
}

function canOfferInstall() {
    if (typeof window === 'undefined') return false
    syncPwaInstallState()
    if (isStandaloneDisplay()) return false
    if (snoozed.value) return false

    // Only offer the install to someone who has actually signed in.
    //
    // setPwaLoginContext() has always recorded this, but nothing ever
    // read it — so the banner was being shown to guests too, floating
    // over the login form and covering its buttons. Asking a stranger
    // to install the app before they can even sign in is the wrong
    // moment to ask, quite apart from what it was sitting on top of.
    if (currentLoginCount < MIN_LOGINS_BEFORE_OFFER) return false

    return true
}

function captureDeferredPrompt() {
    const existing = window.__maliyat_pwa_prompt
    if (!existing) return

    // Capture unconditionally. Whether we may SHOW the banner is a
    // separate question, answered by tryShowBanner() — see the note
    // on onBeforeInstallPrompt below.
    deferredPrompt.value = existing
    showIosBanner.value  = false
    tryShowBanner()
}

function tryShowBanner() {
    if (!canOfferInstall()) {
        showBanner.value    = false
        showIosBanner.value = false
        return
    }

    // Android — native install prompt (Chrome / Edge)
    if (!isIosDevice() && deferredPrompt.value && timerElapsed) {
        showBanner.value    = true
        showIosBanner.value = false
        return
    }

    showBanner.value = false

    // iOS — manual install guide (no beforeinstallprompt)
    if (isIosDevice() && timerElapsed) {
        showIosBanner.value = true
        return
    }

    showIosBanner.value = false
}

function onBeforeInstallPrompt(e) {
    // ALWAYS capture, then decide separately whether to show.
    //
    // The browser fires this once per page load and hands over the
    // only object that can trigger an install. Bailing out here —
    // which is what the login-count gate used to do — threw that
    // object away: a guest lands on /login, the event fires, it is
    // discarded, and then they sign in by SPA navigation with no page
    // reload, so no second event ever comes. The banner could never
    // appear again for the rest of that session.
    //
    // preventDefault() also has to happen here or the browser shows
    // its own mini-infobar over the page.
    e.preventDefault()
    window.__maliyat_pwa_prompt = e
    deferredPrompt.value = e
    showIosBanner.value  = false

    // canOfferInstall() is consulted inside tryShowBanner(), so a
    // guest still sees nothing — the prompt is merely kept until they
    // are someone we may ask.
    tryShowBanner()
}

export function registerServiceWorker() {
    if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return

    // Register straight away instead of waiting for window 'load'.
    // The browser only offers the install once the service worker is
    // in place, and 'load' waits for every image and font first —
    // part of the "noticeable wait" customers saw after signing in.
    // (Also covers the case where 'load' had already fired, which
    // meant the listener never ran at all.)
    const register = () => navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {})

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', register, { once: true })
    } else {
        register()
    }
}

/** Samsung Internet — installs through its own menu, not a prompt. */
export function isSamsungBrowser() {
    if (typeof navigator === 'undefined') return false
    return /SamsungBrowser/i.test(navigator.userAgent || '')
}

export function initPwaInstallListener() {
    syncPwaInstallState()
    captureDeferredPrompt()

    if (!listenerAttached) {
        window.addEventListener('beforeinstallprompt', onBeforeInstallPrompt)
        window.addEventListener('maliyat-pwa-installable', captureDeferredPrompt)

        window.addEventListener('pageshow', () => {
            syncPwaInstallState()
            captureDeferredPrompt()
            tryShowBanner()
        })

        // Installed through the browser's own menu (or our prompt):
        // hide every install offer from now on.
        window.addEventListener('appinstalled', () => {
            localStorage.setItem(STORAGE_INSTALLED, '1')
            isInstalled.value    = true
            showBanner.value     = false
            showIosBanner.value  = false
            deferredPrompt.value = null
        })

        document.addEventListener('inertia:finish', () => {
            syncPwaInstallState()
            captureDeferredPrompt()
            tryShowBanner()
        })

        listenerAttached = true
    }

    if (!timer) {
        timer = setTimeout(() => {
            timerElapsed = true
            tryShowBanner()
        }, DELAY_MS)
    }
}

export function usePwaInstall() {
    return {
        showBanner:    readonly(showBanner),
        showIosBanner: readonly(showIosBanner),
        canInstall:    readonly(deferredPrompt),
        isInstalled:   readonly(isInstalled),
        isSnoozed:     readonly(snoozed),
        isSamsung:     isSamsungBrowser(),
        isIos:         isIosDevice(),
        isAndroid:     isAndroidDevice(),

        async install() {
            const prompt = deferredPrompt.value
            if (!prompt) return null

            await prompt.prompt()
            const choice = await prompt.userChoice

            showBanner.value     = false
            deferredPrompt.value = null

            if (choice?.outcome === 'accepted') {
                localStorage.setItem(STORAGE_INSTALLED, '1')
                isInstalled.value = true
            } else {
                // Cancelled in the browser's own window: the same as Later.
                snooze()
            }

            return choice
        },

        dismiss: snooze,
    }
}
