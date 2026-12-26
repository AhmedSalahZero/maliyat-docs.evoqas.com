// ══════════════════════════════════════════════════════════════════
//  appHelpers.test.js — behind-the-scenes helpers
//
//  Clearing saved pages on sign-out (so the next person on the same
//  phone never sees someone else's books), where the installed app
//  opens, scrolling to a form, and the "install the app" offer.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import { router } from '@inertiajs/vue3'

beforeEach(() => { localStorage.clear(); router.visit.mockReset(); vi.resetModules() })
afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

describe('sign-out clean-up (usePrivateCache)', () => {
    const fakeCaches = (names) => {
        const deleted = []
        Object.defineProperty(window, 'caches', {
            configurable: true,
            value: { keys: async () => names, delete: async (n) => { deleted.push(n); return true } },
        })
        return deleted
    }
    const fakeWorkers = (n) => {
        const unregister = vi.fn(async () => true)
        Object.defineProperty(navigator, 'serviceWorker', {
            configurable: true,
            value: { getRegistrations: async () => Array.from({ length: n }, () => ({ unregister })) },
        })
        return unregister
    }

    test('every saved page cache is deleted, whatever its name', async () => {
        const { clearPrivateCaches } = await import('@/composables/usePrivateCache.js')
        const deleted = fakeCaches(['inertia-pages', 'workbox-precache', 'mystery-old-build'])
        await clearPrivateCaches()
        expect(deleted).toEqual(['inertia-pages', 'workbox-precache', 'mystery-old-build'])
    })

    test('a browser without cache storage is fine', async () => {
        const { clearPrivateCaches } = await import('@/composables/usePrivateCache.js')
        delete window.caches
        await expect(clearPrivateCaches()).resolves.toBeUndefined()
    })

    test('a browser that refuses cache access does not block sign-out', async () => {
        const { clearPrivateCaches } = await import('@/composables/usePrivateCache.js')
        Object.defineProperty(window, 'caches', { configurable: true, value: { keys: async () => { throw new Error('blocked') } } })
        await expect(clearPrivateCaches()).resolves.toBeUndefined()
    })

    test('every background worker is switched off', async () => {
        const { unregisterServiceWorkers } = await import('@/composables/usePrivateCache.js')
        const unregister = fakeWorkers(2)
        await unregisterServiceWorkers()
        expect(unregister).toHaveBeenCalledTimes(2)
    })

    test('purge does both, and one failing does not stop the other', async () => {
        const { purgeSessionArtifacts } = await import('@/composables/usePrivateCache.js')
        const deleted = fakeCaches(['a'])
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistrations: async () => { throw new Error('x') } } })
        await purgeSessionArtifacts()
        expect(deleted).toEqual(['a'])
    })

    // The browser holds unregister() until the worker has finished
    // installing, which means downloading every file of the app first.
    test('sign-out does not wait for a worker that is still installing', async () => {
        const { purgeSessionArtifacts } = await import('@/composables/usePrivateCache.js')
        const deleted = fakeCaches(['inertia-pages'])
        const unregister = vi.fn(() => new Promise(() => {}))
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistrations: async () => [{ unregister }] } })
        const done = vi.fn()
        purgeSessionArtifacts().then(done)
        await new Promise((r) => setTimeout(r, 50))
        expect(done).toHaveBeenCalled()
        expect(deleted).toEqual(['inertia-pages'])
        expect(unregister).toHaveBeenCalledTimes(1)
    })

    test('saved pages are gone before sign-out goes on', async () => {
        const { purgeSessionArtifacts } = await import('@/composables/usePrivateCache.js')
        fakeWorkers(0)
        let gone = false
        Object.defineProperty(window, 'caches', { configurable: true, value: {
            keys: async () => ['inertia-pages'],
            delete: () => new Promise((r) => setTimeout(() => { gone = true; r(true) }, 100)),
        } })
        await purgeSessionArtifacts()
        expect(gone).toBe(true)
    })

    test('clearing saved pages holds sign-out for one second at most', async () => {
        vi.useFakeTimers()
        const { purgeSessionArtifacts } = await import('@/composables/usePrivateCache.js')
        fakeWorkers(0)
        Object.defineProperty(window, 'caches', { configurable: true, value: { keys: () => new Promise(() => {}) } })
        const done = vi.fn()
        purgeSessionArtifacts().then(done)
        await vi.advanceTimersByTimeAsync(900)
        expect(done).not.toHaveBeenCalled()
        await vi.advanceTimersByTimeAsync(100)
        expect(done).toHaveBeenCalled()
    })
})

describe('where the installed app opens (usePwaEntry)', () => {
    const standalone = (on) => vi.stubGlobal('matchMedia', (q) => ({ matches: on && q.includes('standalone') }))
    const at = (path) => window.history.replaceState({}, '', path)

    test('signed-out people go to login; members to the dashboard; the platform owner to admin', async () => {
        const { resolvePwaEntryUrl } = await import('@/composables/usePwaEntry.js')
        globalThis.route = (n) => `/${n}`
        expect(resolvePwaEntryUrl({})).toBe('/login')
        expect(resolvePwaEntryUrl({ auth: { user: { role: 'company_admin' } } })).toBe('/app.dashboard')
        expect(resolvePwaEntryUrl({ auth: { user: { role: 'super_admin' } } })).toBe('/admin.dashboard')
    })

    test('works even before route() exists', async () => {
        const { resolvePwaEntryUrl } = await import('@/composables/usePwaEntry.js')
        const saved = globalThis.route; delete globalThis.route
        expect(resolvePwaEntryUrl({})).toBe('/login')
        expect(resolvePwaEntryUrl({ auth: { user: { role: 'employee' } } })).toBe('/app/dashboard')
        globalThis.route = saved
    })

    test('in a normal browser tab nothing is redirected', async () => {
        const { routePwaEntry } = await import('@/composables/usePwaEntry.js')
        standalone(false); at('/')
        routePwaEntry({ props: {} })
        expect(router.visit).not.toHaveBeenCalled()
    })

    test('installed app opened at "/" while signed out goes to login, replacing history', async () => {
        const { routePwaEntry } = await import('@/composables/usePwaEntry.js')
        globalThis.route = (n) => `/${n}`
        standalone(true); at('/')
        routePwaEntry({ props: {} })
        expect(router.visit).toHaveBeenCalledWith('/login', { replace: true })
    })

    test('signed-in member at "/app" goes to the dashboard', async () => {
        const { routePwaEntry } = await import('@/composables/usePwaEntry.js')
        globalThis.route = (n) => `/${n}`
        standalone(true); at('/app')
        routePwaEntry({ props: { auth: { user: { role: 'company_admin' } } } })
        expect(router.visit).toHaveBeenCalledWith('/app.dashboard', { replace: true })
    })

    test('the login page itself is left alone, and so is any deep link', async () => {
        const { routePwaEntry } = await import('@/composables/usePwaEntry.js')
        standalone(true)
        at('/login'); routePwaEntry({ props: {} })
        at('/app/reports'); routePwaEntry({ props: { auth: { user: { role: 'company_admin' } } } })
        expect(router.visit).not.toHaveBeenCalled()
    })

    test('a cold start of the installed app leaves a short-lived marker cookie', async () => {
        const { markPwaColdStart } = await import('@/composables/usePwaEntry.js')
        standalone(true)
        markPwaColdStart()
        expect(document.cookie).toContain('pwa_open=1')
    })
})

describe('scrolling', () => {
    test('scrollToForm lands just under the sticky header', async () => {
        const { scrollToForm } = await import('@/composables/useScrollToForm.js')
        vi.stubGlobal('requestAnimationFrame', (fn) => fn())
        window.scrollTo = vi.fn()
        Object.defineProperty(window, 'scrollY', { configurable: true, value: 500 })
        const header = document.createElement('div'); header.className = 'app-header'
        header.getBoundingClientRect = () => ({ height: 60 })
        document.body.appendChild(header)
        const el = { getBoundingClientRect: () => ({ top: 300 }) }
        scrollToForm({ value: el })
        expect(window.scrollTo).toHaveBeenCalledWith({ top: 500 + 300 - 60 - 12, behavior: 'smooth' })
        header.remove()
    })

    test('never scrolls above the top, and ignores a missing form', async () => {
        const { scrollToForm } = await import('@/composables/useScrollToForm.js')
        vi.stubGlobal('requestAnimationFrame', (fn) => fn())
        window.scrollTo = vi.fn()
        Object.defineProperty(window, 'scrollY', { configurable: true, value: 0 })
        scrollToForm({ value: { getBoundingClientRect: () => ({ top: -50 }) } })
        expect(window.scrollTo).toHaveBeenCalledWith({ top: 0, behavior: 'smooth' })
        window.scrollTo.mockClear()
        scrollToForm({ value: null })
        expect(window.scrollTo).not.toHaveBeenCalled()
    })

    test('a visit resets scroll unless it asked to keep it', async () => {
        const { shouldResetScroll } = await import('@/composables/useScrollToTop.js')
        expect(shouldResetScroll({})).toBe(true)
        expect(shouldResetScroll({ preserveScroll: false })).toBe(true)
        expect(shouldResetScroll({ preserveScroll: true })).toBe(false)
        expect(shouldResetScroll(undefined)).toBe(true)
    })

    test('forceScrollToTop jumps instantly, repeats, then restores smooth scrolling', async () => {
        const { forceScrollToTop } = await import('@/composables/useScrollToTop.js')
        vi.useFakeTimers()
        vi.stubGlobal('requestAnimationFrame', (fn) => setTimeout(fn, 0))
        window.scrollTo = vi.fn()
        document.documentElement.style.scrollBehavior = 'smooth'
        forceScrollToTop()
        expect(document.documentElement.style.scrollBehavior).toBe('auto')
        expect(window.scrollTo).toHaveBeenCalledWith(0, 0)
        vi.advanceTimersByTime(200)
        expect(window.scrollTo.mock.calls.length).toBeGreaterThan(3)
        expect(document.documentElement.style.scrollBehavior).toBe('smooth')
    })
})

describe('"install the app" offer (usePwaInstall)', () => {
    const load = async () => import('@/composables/usePwaInstall.js')
    const setAgent = (ua, platform = 'Linux', touch = 0) => {
        Object.defineProperty(navigator, 'userAgent', { configurable: true, value: ua })
        Object.defineProperty(navigator, 'platform', { configurable: true, value: platform })
        Object.defineProperty(navigator, 'maxTouchPoints', { configurable: true, value: touch })
    }
    const browser = (standalone = false) => vi.stubGlobal('matchMedia', (q) => ({ matches: standalone && q.includes('standalone') }))
    const promptEvent = (outcome = 'accepted') => {
        const e = new Event('beforeinstallprompt', { cancelable: true })
        e.prompt = vi.fn(async () => {}); e.userChoice = Promise.resolve({ outcome })
        return e
    }

    beforeEach(() => { delete window.__maliyat_pwa_prompt; browser(false); setAgent('Mozilla/5.0 (Linux; Android 14) Chrome/120') })

    test('device kinds are recognised', async () => {
        const m = await load()
        expect(m.isAndroidDevice()).toBe(true)
        expect(m.isIosDevice()).toBe(false)
        setAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Safari', 'iPhone')
        expect(m.isIosDevice()).toBe(true)
        setAgent('Mozilla/5.0 (Macintosh)', 'MacIntel', 5)
        expect(m.isIosDevice()).toBe(true)   // iPad pretending to be a Mac
        setAgent('Mozilla/5.0 (Macintosh)', 'MacIntel', 0)
        expect(m.isIosDevice()).toBe(false)
        setAgent('Mozilla/5.0 SamsungBrowser/23.0')
        expect(m.isSamsungBrowser()).toBe(true)
    })

    test('a browser without matchMedia is treated as "not installed", never an error', async () => {
        vi.stubGlobal('matchMedia', undefined)
        const m = await load()
        expect(() => m.syncPwaInstallState()).not.toThrow()
    })

    test('nothing is offered to someone who has never signed in', async () => {
        vi.useFakeTimers()
        const m = await load()
        m.initPwaInstallListener()
        window.dispatchEvent(promptEvent())
        await vi.advanceTimersByTimeAsync(1500)
        expect(m.usePwaInstall().showBanner.value).toBe(false)
    })

    test('after a sign-in and a short wait, Android gets the install banner', async () => {
        vi.useFakeTimers()
        const m = await load()
        m.setPwaLoginContext(3)
        m.initPwaInstallListener()
        window.dispatchEvent(promptEvent())
        expect(m.usePwaInstall().showBanner.value).toBe(false)   // too early
        await vi.advanceTimersByTimeAsync(1100)
        expect(m.usePwaInstall().showBanner.value).toBe(true)
        expect(m.usePwaInstall().canInstall.value).not.toBeNull()
    })

    test('Install shows the browser prompt; accepting remembers it and hides the banner', async () => {
        vi.useFakeTimers()
        const m = await load()
        m.setPwaLoginContext(1); m.initPwaInstallListener()
        const e = promptEvent('accepted')
        window.dispatchEvent(e)
        await vi.advanceTimersByTimeAsync(1100)
        const choice = await m.usePwaInstall().install()
        expect(e.prompt).toHaveBeenCalled()
        expect(choice.outcome).toBe('accepted')
        expect(localStorage.getItem('mm_pwa_installed')).toBe('1')
        expect(m.usePwaInstall().showBanner.value).toBe(false)
    })

    test('refusing the browser prompt does not mark it installed', async () => {
        vi.useFakeTimers()
        const m = await load()
        m.setPwaLoginContext(1); m.initPwaInstallListener()
        window.dispatchEvent(promptEvent('dismissed'))
        await vi.advanceTimersByTimeAsync(1100)
        await m.usePwaInstall().install()
        expect(localStorage.getItem('mm_pwa_installed')).toBeNull()
        // Cancelled there is the same as Later: not again for 30 days.
        window.dispatchEvent(promptEvent())
        expect(m.usePwaInstall().showBanner.value).toBe(false)
    })

    test('install with no prompt available does nothing', async () => {
        const m = await load()
        expect(await m.usePwaInstall().install()).toBeNull()
    })

    test('Later hides the banner for 30 days', async () => {
        vi.useFakeTimers()
        const m = await load()
        m.setPwaLoginContext(1); m.initPwaInstallListener()
        window.dispatchEvent(promptEvent())
        await vi.advanceTimersByTimeAsync(1100)
        m.usePwaInstall().dismiss()
        expect(m.usePwaInstall().showBanner.value).toBe(false)
        const day = 24 * 60 * 60 * 1000
        await vi.advanceTimersByTimeAsync(29 * day)
        window.dispatchEvent(new Event('pageshow'))
        expect(m.usePwaInstall().showBanner.value).toBe(false)
        await vi.advanceTimersByTimeAsync(day)
        window.dispatchEvent(new Event('pageshow'))
        expect(m.usePwaInstall().showBanner.value).toBe(true)
    })

    test('inside the installed app the banner never shows', async () => {
        vi.useFakeTimers()
        browser(true)
        const m = await load()
        m.setPwaLoginContext(1); m.initPwaInstallListener()
        window.dispatchEvent(promptEvent())
        await vi.advanceTimersByTimeAsync(1100)
        expect(m.usePwaInstall().showBanner.value).toBe(false)
        expect(m.usePwaInstall().isInstalled.value).toBe(true)
    })

    test('if the app was installed and then removed, the offer comes back', async () => {
        localStorage.setItem('mm_pwa_installed', '1'); localStorage.setItem('mm_pwa_dismissed_at', String(Date.now()))
        const m = await load()
        m.syncPwaInstallState()
        expect(localStorage.getItem('mm_pwa_installed')).toBeNull()
        expect(localStorage.getItem('mm_pwa_dismissed_at')).toBeNull()
    })

    test('iPhone gets the "Add to Home Screen" guide, and dismissing it is remembered', async () => {
        vi.useFakeTimers()
        setAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0) Safari', 'iPhone')
        const m = await load()
        m.setPwaLoginContext(1); m.initPwaInstallListener()
        await vi.advanceTimersByTimeAsync(1100)
        expect(m.usePwaInstall().showIosBanner.value).toBe(true)
        expect(m.usePwaInstall().showBanner.value).toBe(false)
        m.usePwaInstall().dismiss()
        expect(m.usePwaInstall().showIosBanner.value).toBe(false)
        expect(Number(localStorage.getItem('mm_pwa_dismissed_at'))).toBe(Date.now())
    })

    test('the app is installed through the browser event "appinstalled"', async () => {
        const m = await load()
        m.initPwaInstallListener()
        window.dispatchEvent(new Event('appinstalled'))
        expect(localStorage.getItem('mm_pwa_installed')).toBe('1')
        expect(m.usePwaInstall().isInstalled.value).toBe(true)
    })

    test('the background worker is registered once the page is ready', async () => {
        const register = vi.fn(async () => {})
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { register } })
        const m = await load()
        m.registerServiceWorker()
        expect(register).toHaveBeenCalledWith('/sw.js', { scope: '/' })
    })
})
