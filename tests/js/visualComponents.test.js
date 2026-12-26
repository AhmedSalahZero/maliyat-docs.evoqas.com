// ══════════════════════════════════════════════════════════════════
//  visualComponents.test.js — DonutChart3D, the sign-in frame
//  (IpLoginShell) and the install banner
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { openPage, state, signedIn, setPage } from './_pageHelpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import { router } from '@inertiajs/vue3'
import DonutChart3D from '@/Components/App/DonutChart3D.vue'
import IpLoginShell from '@/Components/Auth/IpLoginShell.vue'
import PwaInstallBanner from '@/Components/PwaInstallBanner.vue'

beforeEach(() => { localStorage.clear(); router.post.mockReset(); router.visit.mockReset() })
afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

describe('DonutChart3D', () => {
    const open = (props = {}) => openPage(DonutChart3D, { slices: [{ name: 'Cola', value: 60 }, { name: 'Water', value: 30 }, { name: 'Juice', value: 10 }], ...props })

    test('one slice per item, with its share as a percentage', () => {
        const slices = state(open()).computedSlices
        expect(slices.map((s) => [s.name, s.percent])).toEqual([['Cola', 60], ['Water', 30], ['Juice', 10]])
        expect(slices.reduce((a, s) => a + s.share, 0)).toBeCloseTo(1, 10)
    })

    test('the hover text carries the name and percentage', () => {
        expect(open().findAll('title').map((t) => t.text())).toContain('Cola — 60%')
    })

    test('each slice has its own colour, repeating after six', () => {
        const slices = state(open({ slices: Array.from({ length: 7 }, (_, i) => ({ name: `S${i}`, value: 1 })) })).computedSlices
        expect(new Set(slices.slice(0, 6).map((s) => s.color)).size).toBe(6)
        expect(slices[6].color).toBe(slices[0].color)
    })

    test('nothing to draw: no chart at all', () => {
        expect(open({ slices: [] }).find('svg').exists()).toBe(false)
        expect(open({ slices: [{ name: 'A', value: 0 }] }).find('svg').exists()).toBe(false)
    })

    test('negative and non-numeric values count as zero', () => {
        const s = state(open({ slices: [{ name: 'A', value: -5 }, { name: 'B', value: 'x' }, { name: 'C', value: 10 }] })).computedSlices
        expect(s.map((x) => x.value)).toEqual([0, 0, 10])
        expect(s[2].percent).toBe(100)
    })

    test('the centre shows the total and label when given', () => {
        const w = open({ centerValue: 'EGP 1.5M', centerLabel: 'Sales' })
        expect(w.text()).toContain('EGP 1.5M')
        expect(w.find('svg').attributes('aria-label')).toBe('Sales')
        expect(open().find('.donut3d__center-value').exists()).toBe(false)
    })

    test('each slice makes a closed shape', () => {
        for (const s of state(open()).computedSlices) {
            expect(s.topPath.startsWith('M ')).toBe(true)
            expect(s.topPath.endsWith('Z')).toBe(true)
            expect(s.wallPath).not.toBe(s.topPath)
        }
    })

    test('a single slice covering everything still draws', () => {
        const [s] = state(open({ slices: [{ name: 'All', value: 5 }] })).computedSlices
        expect(s.percent).toBe(100)
        expect(s.topPath).toContain('A')
    })
})

describe('IpLoginShell (frame of the sign-in screens)', () => {
    const open = (props = {}) => openPage(IpLoginShell, { title: 'Sign in', ...props }, {}, { stubs: { Link: { props: ['href'], template: '<a :href="href"><slot /></a>' } } })

    test('shows the title, subtitle and slot', () => {
        const w = openPage(IpLoginShell, { title: 'Sign in', subtitle: 'Welcome back' }, {}, { stubs: { Link: true } })
        expect(w.text()).toContain('Sign in')
        expect(w.text()).toContain('Welcome back')
    })

    test('starts in the saved theme and language; defaults to navy / English', async () => {
        const w = open()
        await flushPromises()
        expect(useAuthStore().theme).toBe('navy')
        expect(useAuthStore().locale).toBe('en')
        localStorage.setItem('ip_locale', 'ar'); localStorage.setItem('ip_theme', 'dark')
        const w2 = open(); await flushPromises()
        expect(useAuthStore().locale).toBe('ar')
        expect(w2.find('.ip-shell').attributes('dir')).toBe('rtl')
    })

    test('the language button switches and tells the server', async () => {
        const w = open(); await flushPromises()
        await w.findAll('.ip-shell__ctrl-btn')[0].trigger('click')
        expect(useAuthStore().locale).toBe('ar')
        expect(router.post).toHaveBeenCalledWith('/guest.locale', { locale: 'ar' })
    })

    test('the theme button flips between navy and dark', async () => {
        const w = open(); await flushPromises()
        await w.findAll('.ip-shell__ctrl-btn')[1].trigger('click')
        expect(useAuthStore().theme).toBe('dark')
        await w.findAll('.ip-shell__ctrl-btn')[1].trigger('click')
        expect(useAuthStore().theme).toBe('navy')
    })

    test('the brand name follows the language and links home', async () => {
        const w = open(); await flushPromises()
        expect(w.find('.ip-shell__brand-name').text()).toBe('Maliyat Docs')
        expect(w.find('.ip-shell__brand').attributes('href')).toBe('/home')
        useAuthStore().setLocaleLocal('ar'); await w.vm.$nextTick()
        expect(w.find('.ip-shell__brand-name').text()).toBe('ماليات دوكس')
    })
})

describe('PwaInstallBanner', () => {
    const setAgent = (ua) => Object.defineProperty(navigator, 'userAgent', { configurable: true, value: ua })
    const open = () => openPage(PwaInstallBanner, {})

    beforeEach(() => { setAgent('Mozilla/5.0 (Linux; Android 14) Chrome/120'); vi.stubGlobal('matchMedia', () => ({ matches: false })); delete window.__maliyat_pwa_prompt; localStorage.clear(); setPage({ __component: 'App/Dashboard' }) })

    test('nothing shows by default', () => {
        expect(open().find('.pwa-banner').exists()).toBe(false)
    })

    test('Samsung browser users are asked to open in Chrome, and can say later', async () => {
        setAgent('Mozilla/5.0 (Linux; Android 14) SamsungBrowser/23.0')
        const w = open()
        expect(w.find('.pwa-banner--chrome').text()).toContain('Open in Chrome')
        await w.find('.pwa-banner__btn--dismiss').trigger('click')
        expect(w.find('.pwa-banner').exists()).toBe(false)
    })

    test('the text follows the language', async () => {
        setAgent('Mozilla/5.0 (Linux; Android 14) SamsungBrowser/23.0')
        const w = open()
        useAuthStore().setLocaleLocal('ar'); await w.vm.$nextTick()
        expect(w.find('.pwa-banner').text()).toContain('افتح في Chrome')
    })

    test('Android: after a sign-in and a short wait the install banner shows; Install goes to the dashboard', async () => {
        vi.resetModules()
        vi.useFakeTimers()
        const { mount } = await import('@vue/test-utils')
        const { createPinia } = await import('pinia')
        const { setPwaLoginContext } = await import('@/composables/usePwaInstall.js')
        const Banner = (await import('@/Components/PwaInstallBanner.vue')).default
        const inertia = await import('@inertiajs/vue3')
        setPwaLoginContext(2)
        const w = mount(Banner, { global: { plugins: [createPinia()] } })
        const e = new Event('beforeinstallprompt', { cancelable: true })
        e.prompt = vi.fn(async () => {}); e.userChoice = Promise.resolve({ outcome: 'accepted' })
        window.dispatchEvent(e)
        await vi.advanceTimersByTimeAsync(1200)
        expect(w.find('.pwa-banner').text()).toContain('Install Maliyat Docs')
        await w.find('.pwa-banner__btn--install').trigger('click')
        await flushPromises()
        expect(e.prompt).toHaveBeenCalled()
        expect(inertia.router.visit).toHaveBeenCalledWith('/app/dashboard', { replace: true })
    })
})
