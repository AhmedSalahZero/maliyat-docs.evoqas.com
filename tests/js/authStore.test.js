// ══════════════════════════════════════════════════════════════════
//  authStore.test.js — stores/useAuthStore.js
//
//  The signed-in user, the theme (light / dark) and the language
//  (English / Arabic). The page's lang and dir follow the language,
//  and the browser's own saved choice wins over the server's.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { freshPinia } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)

import { router } from '@inertiajs/vue3'
import { useAuthStore } from '@/stores/useAuthStore.js'

const html = document.documentElement
let store

beforeEach(() => {
    localStorage.clear()
    html.removeAttribute('data-theme'); html.removeAttribute('lang'); html.removeAttribute('dir')
    freshPinia()
    store = useAuthStore()
})

describe('init', () => {
    test('does nothing without a user', () => {
        store.init(null)
        expect(store.user).toBeNull()
        expect(html.getAttribute('data-theme')).toBeNull()
    })

    test('takes theme and language from the server on a new device', () => {
        store.init({ id: 1, role: 'company_admin', theme: 'dark', locale: 'ar' })
        expect(store.theme).toBe('dark')
        expect(store.locale).toBe('ar')
        expect(html.getAttribute('data-theme')).toBe('dark')
        expect(html.getAttribute('lang')).toBe('ar')
        expect(html.getAttribute('dir')).toBe('rtl')
    })

    test('the browser\'s saved choice wins over the server', () => {
        localStorage.setItem('ip_theme', 'light')
        localStorage.setItem('ip_locale', 'en')
        store.init({ id: 1, role: 'company_admin', theme: 'dark', locale: 'ar' })
        expect(store.theme).toBe('light')
        expect(store.locale).toBe('en')
        expect(html.getAttribute('dir')).toBe('ltr')
    })

    test('defaults to light and English when nobody says anything', () => {
        store.init({ id: 1, role: 'employee' })
        expect(store.theme).toBe('light')
        expect(store.locale).toBe('en')
    })

    test('saves what it applied so the next page agrees', () => {
        store.init({ id: 1, role: 'employee', theme: 'dark', locale: 'ar' })
        expect(localStorage.getItem('ip_theme')).toBe('dark')
        expect(localStorage.getItem('ip_locale')).toBe('ar')
    })
})

describe('keeping the server language in step with the screen', () => {
    beforeEach(() => router.patch.mockClear?.())

    test('tells the server when the screen language differs from the one saved on the account', () => {
        localStorage.setItem('ip_locale', 'en')
        store.init({ id: 1, role: 'company_admin', locale: 'ar', language: 'ar' })

        expect(router.patch).toHaveBeenCalledTimes(1)
        expect(router.patch).toHaveBeenCalledWith('/app.preferences.locale', { locale: 'en' }, expect.any(Object))
    })

    test('says nothing when they already agree', () => {
        localStorage.setItem('ip_locale', 'ar')
        store.init({ id: 1, role: 'company_admin', locale: 'ar', language: 'ar' })

        expect(router.patch).not.toHaveBeenCalled()
    })

    test('says nothing for a first visit on a new device (the screen takes the account language)', () => {
        store.init({ id: 1, role: 'company_admin', locale: 'ar', language: 'ar' })

        expect(router.patch).not.toHaveBeenCalled()
    })

    test('does not ask twice while the first request is still running', () => {
        localStorage.setItem('ip_locale', 'en')
        store.init({ id: 1, role: 'company_admin', language: 'ar' })
        store.init({ id: 1, role: 'company_admin', language: 'ar' })

        expect(router.patch).toHaveBeenCalledTimes(1)
    })

    test('asks again later if the first attempt finished without fixing it', () => {
        localStorage.setItem('ip_locale', 'en')
        store.init({ id: 1, role: 'company_admin', language: 'ar' })
        router.patch.mock.calls[0][2].onFinish()
        store.init({ id: 1, role: 'company_admin', language: 'ar' })

        expect(router.patch).toHaveBeenCalledTimes(2)
    })

    test('never for a visitor who is not signed in', () => {
        localStorage.setItem('ip_locale', 'en')
        store.init({ role: 'company_admin', language: 'ar' })

        expect(router.patch).not.toHaveBeenCalled()
    })
})

describe('who the user is', () => {
    test('a super admin is not a company user', () => {
        store.init({ id: 1, role: 'super_admin' })
        expect(store.isSuperAdmin).toBe(true)
        expect(store.isCompanyUser).toBe(false)
    })

    test('company admins and employees are company users', () => {
        store.init({ id: 1, role: 'company_admin' })
        expect(store.isCompanyUser).toBe(true)
        expect(store.isSuperAdmin).toBe(false)
        store.init({ id: 2, role: 'employee' })
        expect(store.isCompanyUser).toBe(true)
    })

    test('nobody signed in is neither', () => {
        expect(store.isSuperAdmin).toBe(false)
        expect(store.isCompanyUser).toBe(false)
    })

    test('exposes the avatar or null', () => {
        expect(store.userAvatar).toBeNull()
        store.init({ id: 1, role: 'employee', avatar: '/a.png' })
        expect(store.userAvatar).toBe('/a.png')
    })
})

describe('theme', () => {
    test('setTheme changes the page and tells the server', () => {
        store.init({ id: 1, role: 'employee' })
        store.setTheme('dark')
        expect(html.getAttribute('data-theme')).toBe('dark')
        expect(store.isDark).toBe(true)
        expect(router.patch).toHaveBeenCalledWith('/app.preferences.theme', { theme: 'dark' }, expect.any(Object))
    })

    test('setTheme without a signed-in user only changes the page', () => {
        store.setTheme('dark')
        expect(html.getAttribute('data-theme')).toBe('dark')
        expect(router.patch).not.toHaveBeenCalled()
    })

    test('setThemeLocal never calls the server', () => {
        store.init({ id: 1, role: 'employee' })
        store.setThemeLocal('dark')
        expect(router.patch).not.toHaveBeenCalled()
        expect(localStorage.getItem('ip_theme')).toBe('dark')
    })
})

describe('language', () => {
    test('Arabic turns the page right-to-left', () => {
        store.init({ id: 1, role: 'employee' })
        store.setLocale('ar')
        expect(store.isRtl).toBe(true)
        expect(html.getAttribute('dir')).toBe('rtl')
        expect(html.getAttribute('lang')).toBe('ar')
        expect(router.patch).toHaveBeenCalledWith('/app.preferences.locale', { locale: 'ar' }, expect.any(Object))
    })

    test('English turns it back left-to-right', () => {
        store.setLocaleLocal('ar')
        store.setLocaleLocal('en')
        expect(store.isRtl).toBe(false)
        expect(html.getAttribute('dir')).toBe('ltr')
    })

    test('setLocale without a signed-in user does not call the server', () => {
        store.setLocale('ar')
        expect(router.patch).not.toHaveBeenCalled()
    })

    test('setLocaleLocal stays on this device', () => {
        store.init({ id: 1, role: 'employee' })
        store.setLocaleLocal('ar')
        expect(router.patch).not.toHaveBeenCalled()
        expect(localStorage.getItem('ip_locale')).toBe('ar')
    })
})

describe('clear (sign out)', () => {
    test('forgets the user and the saved choices', () => {
        store.init({ id: 1, role: 'company_admin', theme: 'dark', locale: 'ar' })
        store.clear()
        expect(store.user).toBeNull()
        expect(localStorage.getItem('ip_theme')).toBeNull()
        expect(localStorage.getItem('ip_locale')).toBeNull()
        expect(store.isCompanyUser).toBe(false)
    })
})
