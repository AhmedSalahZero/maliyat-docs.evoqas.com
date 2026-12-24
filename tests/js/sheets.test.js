// ══════════════════════════════════════════════════════════════════
//  sheets.test.js — the slide-up panels: Menu (profile), Quick
//  record (+), Settings (lists / install the app)
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { openPage, signedIn, state } from './_pageHelpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import { router } from '@inertiajs/vue3'
import MenuSheet from '@/Components/App/MenuSheet.vue'
import QuickRecordSheet from '@/Components/App/QuickRecordSheet.vue'
import SettingsSheet from '@/Components/App/SettingsSheet.vue'

const link = { Link: { props: ['href'], template: '<a :href="href"><slot /></a>' } }
const open = (C, props = { open: true }) => openPage(C, props, link)
const hrefs = (w) => w.findAll('a').map((a) => a.attributes('href'))
const closed = (w) => w.emitted('update:open')?.at(-1)?.[0] === false

beforeEach(() => {
    localStorage.clear(); router.post.mockReset()
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
})

describe.each([['Menu', MenuSheet], ['Quick record', QuickRecordSheet], ['Settings', SettingsSheet]])('%s sheet — opening and closing', (_n, Sheet) => {
    test('nothing is drawn while closed', () => {
        expect(open(Sheet, { open: false }).find('.modal-sheet').exists()).toBe(false)
    })

    test('the X button asks to close', async () => {
        const w = open(Sheet)
        await w.find('.sheet-close-btn').trigger('click')
        expect(closed(w)).toBe(true)
    })

    test('pressing the dark area outside closes it, but pressing inside does not', async () => {
        const w = open(Sheet)
        await w.find('.modal-sheet').trigger('click')
        expect(w.emitted('update:open')).toBeUndefined()
        await w.find('.modal-backdrop').trigger('click')
        expect(closed(w)).toBe(true)
    })

    test('choosing any link closes it', async () => {
        const w = open(Sheet)
        await w.find('a').trigger('click')
        expect(closed(w)).toBe(true)
    })
})

describe('Menu sheet', () => {
    const openMenu = (role = 'company_admin') => {
        signedIn({ role, currency: 'EGP', businessTypes: ['trading'], extra: {} })
        return open(MenuSheet)
    }

    test('shows who is signed in', () => {
        const w = open(MenuSheet)
        expect(w.find('.menu-sheet__name').text()).toBe('Test User')
        expect(w.find('.menu-sheet__avatar').text()).toBe('TE')
    })

    test('the company admin sees Team and Profile; an employee sees only Profile', () => {
        expect(hrefs(openMenu('company_admin'))).toEqual(['/app.team.index', '/app.profile.index'])
        expect(hrefs(openMenu('employee'))).toEqual(['/app.profile.index'])
    })

    test('theme and language buttons switch and the labels follow', async () => {
        const w = open(MenuSheet)
        const [theme, lang] = w.findAll('.menu-sheet__pref-btn')
        expect(theme.text()).toContain('Light')
        await theme.trigger('click')
        expect(useAuthStore().theme).toBe('dark')
        expect(w.findAll('.menu-sheet__pref-btn')[0].text()).toContain('Dark')
        expect(lang.text()).toContain('English')
        await lang.trigger('click')
        expect(useAuthStore().locale).toBe('ar')
        expect(w.findAll('.menu-sheet__pref-btn')[1].text()).toContain('العربية')
    })

    test('Log out closes the sheet, clears saved pages, then signs out', async () => {
        const deleted = []
        Object.defineProperty(window, 'caches', { configurable: true, value: { keys: async () => ['x'], delete: async (n) => { deleted.push(n); return true } } })
        const w = open(MenuSheet)
        await w.find('.menu-sheet__logout').trigger('click')
        await flushPromises()
        expect(closed(w)).toBe(true)
        expect(deleted).toEqual(['x'])
        expect(router.post).toHaveBeenCalledWith('/logout')
    })

    test('Log out is sent while the background worker is still installing', async () => {
        Object.defineProperty(window, 'caches', { configurable: true, value: { keys: async () => [] } })
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistrations: async () => [{ unregister: () => new Promise(() => {}) }] } })
        const w = open(MenuSheet)
        await w.find('.menu-sheet__logout').trigger('click')
        await flushPromises()
        delete navigator.serviceWorker
        expect(router.post).toHaveBeenCalledWith('/logout')
    })

    test('sign-out still happens if clearing fails', async () => {
        Object.defineProperty(window, 'caches', { configurable: true, value: { keys: async () => { throw new Error('x') } } })
        const w = open(MenuSheet)
        await w.find('.menu-sheet__logout').trigger('click')
        await flushPromises()
        expect(router.post).toHaveBeenCalledWith('/logout')
    })
})

describe('Quick record sheet', () => {
    test('offers every entry screen for a trading business', () => {
        const h = hrefs(open(QuickRecordSheet))
        for (const r of ['sales', 'expenses', 'inventory-purchases', 'payments']) expect(h.some((x) => x.includes(r))).toBe(true)
    })

    test('a service business is not offered stock screens', () => {
        const trading = hrefs(open(QuickRecordSheet))
        signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['service'] })
        const service = hrefs(open(QuickRecordSheet))
        expect(service.length).toBeLessThan(trading.length)
        expect(service.some((x) => x.includes('inventory-purchases'))).toBe(false)
    })

    test('a production business is offered Production', () => {
        signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['production'] })
        expect(hrefs(open(QuickRecordSheet)).some((x) => x.includes('production'))).toBe(true)
        expect(hrefs(open(QuickRecordSheet, { open: true })).length).toBeGreaterThan(0)
    })
})

describe('Settings sheet', () => {
    test('trading: customers, suppliers, owners, items, opening balance', () => {
        expect(hrefs(open(SettingsSheet))).toEqual([
            '/app.customers.index', '/app.vendors.index', '/app.owners.index', '/app.items.index', '/app.opening-balance.index',
        ])
    })

    test('service business has no items list', () => {
        signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['service'] })
        expect(hrefs(open(SettingsSheet))).not.toContain('/app.items.index')
    })

    test('the install item shows, and with no browser prompt it gives written help instead', async () => {
        const w = open(SettingsSheet)
        expect(w.find('.sheet-item--install').exists()).toBe(true)
        await w.find('.sheet-item--install').trigger('click')
        expect(state(w).installHelp).toBe('manual')
        expect(w.find('.install-help').exists()).toBe(true)
        await w.find('.install-help .btn').trigger('click')
        expect(state(w).installHelp).toBeNull()
    })

    test('the help disappears when the sheet is closed', async () => {
        const w = open(SettingsSheet)
        await w.find('.sheet-item--install').trigger('click')
        await w.setProps({ open: false })
        expect(state(w).installHelp).toBeNull()
    })
})
