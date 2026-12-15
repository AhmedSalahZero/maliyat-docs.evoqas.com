// ══════════════════════════════════════════════════════════════════
//  appLayout.test.js — the frame around every company screen
//
//  Top bar (company name, language, theme, questions button with its
//  unread dot, profile menu), step menu with the current screen
//  highlighted, bottom bar on phones, the subscription countdown and
//  its renew links, and the pop-up messages.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { setPage, freshPinia, route as baseRoute, inertiaMock } from './_pageHelpers.js'
const { router } = inertiaMock
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

import axios from 'axios'
import AppLayout from '@/Layouts/AppLayout.vue'

let current = 'app.dashboard'
const matches = (pattern) => (pattern.endsWith('.*') ? current.startsWith(pattern.slice(0, -1)) : current === pattern)
const route = Object.assign((name, params) => (name === undefined ? { current: matches } : baseRoute(name, params)), { current: matches })

const user = (over = {}) => ({ id: 1, name: 'Hana Mostafa', email: 'h@x.com', role: 'company_admin', locale: 'en', theme: 'light',
    company: { id: 1, name: 'Nile Star', name_ar: 'نجم النيل', currency: 'EGP', business_types: ['trading'], trial_expiring: false, trial_days_left: 30 }, ...over })

const open = async (props = {}, extra = {}) => {
    setPage({ auth: { user: user(props) }, flash: {}, support: {}, ...extra })
    const pinia = freshPinia()
    globalThis.route = route
    const w = mount(AppLayout, {
        slots: { default: '<p class="content">Hello</p>' },
        global: {
            plugins: [pinia], mocks: { route },
            stubs: { Link: { props: ['href'], template: '<a :href="href"><slot /></a>' }, QuickRecordSheet: true, MenuSheet: true, SettingsSheet: true, FeedbackModal: true },
        },
    })
    await flushPromises()
    return w
}
const state = (w) => w.vm.$.setupState

beforeEach(() => {
    localStorage.clear(); delete window.__feedbackChecked
    current = 'app.dashboard'
    axios.get.mockReset(); axios.get.mockResolvedValue({ data: { unread: 0 } })
})
afterEach(() => { vi.useRealTimers() })

describe('top bar', () => {
    test('shows the page content and the company name', async () => {
        const w = await open()
        expect(w.find('.content').text()).toBe('Hello')
        expect(w.find('.app-header__company').text()).toBe('Nile Star')
    })

    test('the company name is shown in Arabic when the screen is Arabic, English if it has no Arabic name', async () => {
        const w = await open({ locale: 'ar' })
        expect(w.find('.app-header__company').text()).toBe('نجم النيل')
        const w2 = await open({ locale: 'ar', company: { ...user().company, name_ar: null } })
        expect(w2.find('.app-header__company').text()).toBe('Nile Star')
    })

    test('initials: two names, one name, no name', async () => {
        expect((await open()).find('.avatar').text()).toBe('HM')
        expect((await open({ name: 'Hana' })).find('.avatar').text()).toBe('HA')
        expect((await open({ name: '' })).find('.avatar').text()).toBe('MD')
    })

    test('the avatar opens the menu', async () => {
        const w = await open()
        await w.find('.avatar').trigger('click')
        expect(state(w).menuOpen).toBe(true)
    })

    test('the language button switches both ways and remembers it', async () => {
        const w = await open()
        expect(w.find('.lang-btn').text()).toBe('ع')
        await w.find('.lang-btn').trigger('click')
        expect(useAuthStore().locale).toBe('ar')
        expect(w.find('.lang-btn').text()).toBe('EN')
        await w.find('.lang-btn').trigger('click')
        expect(useAuthStore().locale).toBe('en')
    })

    test('the theme button switches light and dark', async () => {
        const w = await open()
        await w.find('.theme-toggle').trigger('click')
        expect(useAuthStore().isDark).toBe(true)
        await w.find('.theme-toggle').trigger('click')
        expect(useAuthStore().isDark).toBe(false)
    })
})

describe('questions and recommendations button', () => {
    test('opens the pop-up', async () => {
        const w = await open()
        await w.find('.feedback-btn').trigger('click')
        expect(state(w).feedbackOpen).toBe(true)
    })

    test('no dot when nothing is unread; a dot when a reply is waiting', async () => {
        expect((await open()).find('.feedback-btn__dot').exists()).toBe(false)
        delete window.__feedbackChecked
        axios.get.mockResolvedValue({ data: { unread: 2 } })
        expect((await open()).find('.feedback-btn__dot').exists()).toBe(true)
    })

    test('it asks the server at most once a minute', async () => {
        axios.get.mockResolvedValue({ data: { unread: 1 } })
        await open()
        await open()
        expect(axios.get).toHaveBeenCalledTimes(1)
        expect((await open()).find('.feedback-btn__dot').exists()).toBe(true)
    })

    test('another user signing in on the same tab does not see the last user\'s dot', async () => {
        axios.get.mockResolvedValueOnce({ data: { unread: 2 } })
        expect((await open({ id: 1 })).find('.feedback-btn__dot').exists()).toBe(true)

        axios.get.mockResolvedValueOnce({ data: { unread: 0 } })
        const other = await open({ id: 2, email: 'k@x.com' })
        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(other.find('.feedback-btn__dot').exists()).toBe(false)
    })

    test('a failed check is ignored quietly', async () => {
        axios.get.mockRejectedValue(new Error('offline'))
        const w = await open()
        expect(w.find('.feedback-btn__dot').exists()).toBe(false)
    })
})

describe('menus and navigation', () => {
    test('the step menu has Home first and a link per quick action; the current one is highlighted', async () => {
        const w = await open()
        const steps = w.findAll('.app-header__stepnav .step')
        expect(steps[0].attributes('href')).toBe('/app.dashboard')
        expect(steps[0].classes()).toContain('active')
        expect(steps.filter((s) => s.classes().includes('active'))).toHaveLength(1)
    })

    test('moving to another screen moves the highlight', async () => {
        current = 'app.reports.ledger'
        const w = await open()
        const active = w.findAll('.app-header__stepnav .step.active')
        expect(active).toHaveLength(1)
        expect(active[0].attributes('href')).toBe('/app.reports.ledger')
    })

    test('a service business sees fewer entry steps than a trading business', async () => {
        const trading = (await open()).findAll('.app-header__stepnav .step').length
        const service = (await open({ company: { ...user().company, business_types: ['service'] } })).findAll('.app-header__stepnav .step').length
        expect(service).toBeLessThan(trading)
    })

    test('Settings is highlighted while on a list screen, and opens the settings sheet', async () => {
        current = 'app.customers.index'
        const w = await open()
        const settings = w.findAll('.app-header__stepnav button.step')[0]
        expect(settings.classes()).toContain('active')
        await settings.trigger('click')
        expect(state(w).settingsOpen).toBe(true)
    })

    test('the + button on the bottom bar opens quick record', async () => {
        const w = await open()
        await w.find('.bottom-nav__item--fab').trigger('click')
        expect(state(w).quickRecordOpen).toBe(true)
    })

    test('the bottom bar has Home, +, Reports and Settings', async () => {
        const w = await open()
        expect(w.findAll('.bottom-nav__item')).toHaveLength(4)
        expect(w.findAll('.bottom-nav a').map((a) => a.attributes('href'))).toEqual(['/app.dashboard', '/app.reports.index'])
    })
})

describe('subscription countdown', () => {
    const expiring = (days, extra = {}) => ({ company: { ...user().company, trial_expiring: true, trial_days_left: days, ...extra } })

    test('hidden when the subscription is not near its end', async () => {
        expect((await open()).find('.trial-banner').exists()).toBe(false)
    })

    test('says how many days are left', async () => {
        expect((await open(expiring(5))).find('.trial-banner').text()).toContain('ends in 5 days')
    })

    test('says "today" on the last day', async () => {
        expect((await open(expiring(0))).find('.trial-banner').text()).toContain('ends today')
    })

    test('renew buttons appear only when contact details are set', async () => {
        expect((await open(expiring(5))).find('.trial-banner__actions').exists()).toBe(false)
        const w = await open(expiring(5), { support: { phone: '+20 100 123 4567', email: 'help@x.com' } })
        const links = w.findAll('.trial-banner__actions a')
        expect(links).toHaveLength(2)
        expect(links[0].attributes('href')).toMatch(/^https:\/\/wa\.me\/201001234567\?text=/)
        expect(links[0].attributes('href')).toContain(encodeURIComponent('Nile Star'))
        expect(links[1].attributes('href')).toMatch(/^mailto:help@x\.com\?subject=/)
    })

    test('a phone with no digits gives no WhatsApp link', async () => {
        const w = await open(expiring(5), { support: { phone: 'n/a' } })
        expect(state(w).renewWhatsApp).toBeNull()
    })

    test('WhatsApp opens in a new tab safely', async () => {
        const w = await open(expiring(5), { support: { phone: '0100' } })
        const a = w.find('.trial-banner__actions a')
        expect(a.attributes('target')).toBe('_blank')
        expect(a.attributes('rel')).toContain('noopener')
    })
})

describe('pop-up messages', () => {
    test('a success message from the server is shown, then fades', async () => {
        vi.useFakeTimers()
        const w = await open({}, { flash: { success: 'Saved!' } })
        expect(w.find('.toast').text()).toBe('Saved!')
        expect(w.find('.toast').classes()).toContain('success')
        await vi.advanceTimersByTimeAsync(3600)
        expect(w.find('.toast').exists()).toBe(false)
    })

    test('an error message is shown in the danger style', async () => {
        const w = await open({}, { flash: { error: 'Nope' } })
        expect(w.find('.toast').classes()).toContain('danger')
    })

    test('a message sent from anywhere in the app (toast event) is shown', async () => {
        const w = await open()
        window.dispatchEvent(new CustomEvent('maliyat:toast', { detail: { message: 'Import done', type: 'success' } }))
        await w.vm.$nextTick()
        expect(w.find('.toast').text()).toBe('Import done')
    })

    test('an event without a message shows nothing', async () => {
        const w = await open()
        window.dispatchEvent(new CustomEvent('maliyat:toast', { detail: {} }))
        await w.vm.$nextTick()
        expect(w.find('.toast').exists()).toBe(false)
    })

    test('after the page is closed, events are no longer listened to', async () => {
        const w = await open()
        w.unmount()
        window.dispatchEvent(new CustomEvent('maliyat:toast', { detail: { message: 'late' } }))
        expect(document.body.textContent).not.toContain('late')
    })
})

describe('questions and tutorials buttons', () => {
    test('the questions button has its name on it: full on wide screens, short on phones', async () => {
        const w = await open()
        const b = w.find('.feedback-btn')
        expect(b.find('.header-pill__wide').text()).toBe('Questions & Recommendations')
        expect(b.find('.header-pill__narrow').text()).toBe('Recommendations')
    })

    test('Arabic screen: أسئلة وتوصيات / توصيات', async () => {
        const w = await open({ locale: 'ar' })
        expect(w.find('.feedback-btn .header-pill__wide').text()).toBe('أسئلة وتوصيات')
        expect(w.find('.feedback-btn .header-pill__narrow').text()).toBe('توصيات')
    })

    test('Tutorials opens the video playlist in a new tab safely; on phones only the icon shows', async () => {
        const w = await open()
        const a = w.find('a.tutorials-btn')
        expect(a.attributes('href')).toBe('https://www.youtube.com/playlist?list=PLInHv_zdcbRY')
        expect(a.attributes('target')).toBe('_blank')
        expect(a.attributes('rel')).toContain('noopener')
        expect(a.attributes('aria-label')).toBe('Tutorials')
        expect(a.find('.header-pill__wide').text()).toBe('Tutorials')
        expect(a.find('.header-pill__narrow').exists()).toBe(false)
    })
})

describe('opening balance reminder', () => {
    const reminded = (props = {}, prompt = { show: true, last_day: '2027-06-14' }) => open(props, { openingBalancePrompt: prompt })
    beforeEach(() => { router.patch.mockReset(); router.visit.mockReset() })

    test('a new company\'s admin is invited, with the last day', async () => {
        const w = await reminded()
        const box = w.find('.ob-prompt')
        expect(box.text()).toContain('Enter your opening balances')
        expect(box.text()).toContain('14 Jun 2027')
    })

    test('a click outside the box does not close it', async () => {
        const w = await reminded()
        await w.find('.modal-backdrop').trigger('click')
        expect(w.find('.ob-prompt').exists()).toBe(true)
        expect(router.patch).not.toHaveBeenCalled()
    })

    test('nothing when the server says not to', async () => {
        expect((await reminded({}, { show: false, last_day: null })).find('.ob-prompt').exists()).toBe(false)
        expect((await open()).find('.ob-prompt').exists()).toBe(false)
    })

    test('not on the opening balance page itself', async () => {
        current = 'app.opening-balance.index'
        expect((await reminded()).find('.ob-prompt').exists()).toBe(false)
    })

    test('Later closes it and tells the server, so it stays away for the rest of the day', async () => {
        const w = await reminded()
        await w.find('.ob-prompt .btn-ghost').trigger('click')
        expect(w.find('.ob-prompt').exists()).toBe(false)
        expect(router.patch).toHaveBeenCalledWith('/app.preferences.opening-balance-prompt', { dont_show: false }, expect.objectContaining({ preserveScroll: true }))
    })

    test('"Do not show this again" is saved on the server when it is closed', async () => {
        const w = await reminded()
        await w.find('.ob-prompt input[type=checkbox]').setValue(true)
        await w.find('.ob-prompt .btn-ghost').trigger('click')
        expect(router.patch).toHaveBeenCalledWith('/app.preferences.opening-balance-prompt', { dont_show: true }, expect.objectContaining({ preserveScroll: true }))
    })

    test('the button saves today\'s close first, then goes to the opening balance page', async () => {
        const w = await reminded()
        await w.find('.ob-prompt .btn-primary').trigger('click')
        expect(w.find('.ob-prompt').exists()).toBe(false)
        expect(router.patch).toHaveBeenCalledWith('/app.preferences.opening-balance-prompt', { dont_show: false }, expect.anything())
        expect(router.visit).not.toHaveBeenCalled()
        router.patch.mock.calls[0][2].onFinish()
        expect(router.visit).toHaveBeenCalledWith('/app.opening-balance.index')
    })

    test('going to the page with the box ticked saves the choice first, then goes', async () => {
        const w = await reminded()
        await w.find('.ob-prompt input[type=checkbox]').setValue(true)
        await w.find('.ob-prompt .btn-primary').trigger('click')
        expect(router.patch).toHaveBeenCalledTimes(1)
        expect(router.visit).not.toHaveBeenCalled()
        router.patch.mock.calls[0][2].onFinish()
        expect(router.visit).toHaveBeenCalledWith('/app.opening-balance.index')
    })
})
