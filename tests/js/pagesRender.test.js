// ══════════════════════════════════════════════════════════════════
//  pagesRender.test.js — every screen opens
//
//  Opens each page of the app with typical data, once in English and
//  once in Arabic, and checks that:
//    · it draws something (not a blank page),
//    · Vue reports no warnings (a missing prop, a bad binding…),
//    · no raw label key such as "tab_transfer" is shown to the user,
//    · the page direction follows the language.
//
//  A new page that nobody added here fails the "every page is listed"
//  test, so a screen cannot slip through untested.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'
import { config } from '@vue/test-utils'
import { nextTick } from 'vue'
import { openPage, signedIn, setPage, freshPinia } from './_pageHelpers.js'
import { JS_DIR, walk, rel } from './_helpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'
import { appTranslations } from '@/lang/appTranslations.js'
import { authTranslations } from '@/lang/authTranslations.js'
import { fixtures } from './_pageFixtures.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
// No screen may reach the network in a test; lists simply come back empty.
vi.mock('axios', () => ({ default: { get: vi.fn(async () => ({ data: { data: [], items: [], rows: [] } })), post: vi.fn(async () => ({ data: {} })), patch: vi.fn(), delete: vi.fn() } }))

const pages = import.meta.glob('/resources/js/Pages/**/*.vue', { eager: true })

const layouts = {
    AppLayout: { template: '<div class="app-layout-stub"><slot /></div>' },
    AdminLayout: { template: '<div class="admin-layout-stub"><slot /></div>' },
}

const pageNames = Object.keys(pages).map((p) => p.replace('/resources/js/Pages/', '').replace('.vue', ''))

let warnings
beforeEach(() => {
    warnings = []
    config.global.config = { warnHandler: (msg) => { warnings.push(msg) } }
    vi.spyOn(console, 'error').mockImplementation((...a) => warnings.push(`console.error: ${a.join(' ')}`))
    localStorage.clear()
})
afterEach(() => { config.global.config = {} })

describe('the page list', () => {
    test('finds all the pages', () => {
        expect(pageNames.length).toBeGreaterThan(30)
    })

    test('every page has a fixture in _pageFixtures.js (add one for a new page)', () => {
        const missing = pageNames.filter((n) => !(n in fixtures))
        expect(missing, `Pages with no test data: ${missing.join(', ')}`).toEqual([])
    })

    test('no fixture is left for a page that no longer exists', () => {
        const stale = Object.keys(fixtures).filter((n) => !pageNames.includes(n))
        expect(stale, `Fixtures for missing pages: ${stale.join(', ')}`).toEqual([])
    })
})

const rawKeys = (text, keys) => keys.filter((k) => k.length > 6 && /_/.test(k) && new RegExp(`(^|\\s)${k}(\\s|$)`).test(text))

describe.each(['en', 'ar'])('every page opens in %s', (lang) => {
    test.each(pageNames.filter((n) => n in fixtures))('%s', async (name) => {
        const { props = {}, role = 'company_admin', businessTypes = ['trading', 'production'], page = {} } = fixtures[name]

        signedIn({ role, businessTypes, extra: page })
        freshPinia()
        useAuthStore().setLocaleLocal(lang)

        const wrapper = openPage(pages[`/resources/js/Pages/${name}.vue`].default, props, layouts)
        await nextTick()
        await nextTick()

        expect(wrapper.html().length, `${name} drew nothing`).toBeGreaterThan(40)
        expect(warnings, `Warnings on ${name}:\n${warnings.join('\n')}`).toEqual([])

        const shown = wrapper.text()
        const allKeys = Object.keys(appTranslations.en).concat(Object.keys(authTranslations.en))
        expect(rawKeys(shown, allKeys), `${name} shows a label key instead of text`).toEqual([])

        expect(document.documentElement.getAttribute('dir')).toBe(lang === 'ar' ? 'rtl' : 'ltr')
        wrapper.unmount()
    })
})
