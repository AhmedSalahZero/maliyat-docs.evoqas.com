// ══════════════════════════════════════════════════════════════════
//  composables.test.js — the small shared helpers
//
//  useAppTranslations, useAuthTranslations, usePermissions,
//  useBusinessType: who sees what, and in which language.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { setPage, signedIn, freshPinia } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)

import { useAuthStore } from '@/stores/useAuthStore.js'
import { useAppTranslations } from '@/composables/useAppTranslations.js'
import { useAuthTranslations } from '@/composables/useAuthTranslations.js'
import { usePermissions } from '@/composables/usePermissions.js'
import { useBusinessType } from '@/composables/useBusinessType.js'
import { QUICK_RECORD_ACTIONS } from '@/constants/quickRecordActions.js'
import { REPORTS } from '@/constants/reports.js'

beforeEach(() => { freshPinia(); setPage({}); useAuthStore().setLocaleLocal('en') })

describe('useAppTranslations', () => {
    test('answers in English', () => {
        expect(useAppTranslations().t('nav_home')).toBe('Home')
    })

    test('answers in Arabic after the language changes', () => {
        useAuthStore().setLocaleLocal('ar')
        expect(useAppTranslations().t('nav_home')).not.toBe('Home')
        expect(useAppTranslations().t('feedback_title')).toBe('أسئلة وتوصيات')
    })

    test('an unknown label shows its own key rather than nothing', () => {
        expect(useAppTranslations().t('there_is_no_such_label')).toBe('there_is_no_such_label')
    })

    test('fills in placeholders', () => {
        const { t } = useAppTranslations()
        expect(t('transfer_available_hint', { place: 'Safe', amount: '500.00' })).toBe('Current balance in Safe: 500.00')
    })

    test('reports the current language', () => {
        const { locale } = useAppTranslations()
        expect(locale.value).toBe('en')
        useAuthStore().setLocaleLocal('ar')
        expect(locale.value).toBe('ar')
    })
})

describe('useAuthTranslations', () => {
    test('answers on the sign-in screens in both languages', () => {
        const { t } = useAuthTranslations()
        expect(t('login')).toBe('Log In')
        useAuthStore().setLocaleLocal('ar')
        expect(t('login')).not.toBe('Log In')
    })

    test('falls back to what the server sent, then to the key', () => {
        setPage({ translations: { auth: { from_server: 'Sent by the server' } } })
        const { t } = useAuthTranslations()
        expect(t('from_server')).toBe('Sent by the server')
        expect(t('nothing_like_this')).toBe('nothing_like_this')
    })

    test('replaces a placeholder', () => {
        const { t } = useAuthTranslations()
        expect(t('code_sent_to', { email: 'a@b.com' })).toContain('We sent the code to')
    })
})

describe('usePermissions', () => {
    test('a company admin may delete', () => {
        signedIn({ role: 'company_admin' })
        const p = usePermissions()
        expect(p.isCompanyAdmin.value).toBe(true)
        expect(p.canDelete.value).toBe(true)
    })

    test('an employee may not delete', () => {
        signedIn({ role: 'employee' })
        const p = usePermissions()
        expect(p.isCompanyAdmin.value).toBe(false)
        expect(p.canDelete.value).toBe(false)
    })

    test('a super admin has no company-delete right in the company screens', () => {
        signedIn({ role: 'super_admin' })
        expect(usePermissions().canDelete.value).toBe(false)
    })

    test('nobody signed in can do nothing', () => {
        const p = usePermissions()
        expect(p.role.value).toBeNull()
        expect(p.canDelete.value).toBe(false)
    })
})

describe('useBusinessType', () => {
    test('a trading company needs stock but has no production', () => {
        signedIn({ businessTypes: ['trading'] })
        const b = useBusinessType()
        expect(b.isTrading.value).toBe(true)
        expect(b.isProduction.value).toBe(false)
        expect(b.needsInventory.value).toBe(true)
    })

    test('a service-only company has no stock screens', () => {
        signedIn({ businessTypes: ['service'] })
        const b = useBusinessType()
        expect(b.isService.value).toBe(true)
        expect(b.needsInventory.value).toBe(false)
    })

    test('a production company needs stock and production', () => {
        signedIn({ businessTypes: ['production'] })
        const b = useBusinessType()
        expect(b.isProduction.value).toBe(true)
        expect(b.needsInventory.value).toBe(true)
    })

    test('before the page has loaded it assumes trading', () => {
        expect(useBusinessType().businessTypes.value).toEqual(['trading'])
    })

    test('hasType checks one type', () => {
        signedIn({ businessTypes: ['service', 'trading'] })
        const b = useBusinessType()
        expect(b.hasType('service')).toBe(true)
        expect(b.hasType('production')).toBe(false)
    })

    test('the action list shrinks for a service-only company', () => {
        signedIn({ businessTypes: ['service'] })
        const keys = useBusinessType().visibleFor(QUICK_RECORD_ACTIONS).map((a) => a.key)
        expect(keys).not.toContain('inventory')
        expect(keys).not.toContain('production')
        expect(keys).toContain('sale')
        expect(keys).toContain('transfer')
    })

    test('production appears only for a production company', () => {
        signedIn({ businessTypes: ['trading'] })
        expect(useBusinessType().visibleFor(QUICK_RECORD_ACTIONS).map((a) => a.key)).not.toContain('production')
        signedIn({ businessTypes: ['trading', 'production'] })
        expect(useBusinessType().visibleFor(QUICK_RECORD_ACTIONS).map((a) => a.key)).toContain('production')
    })

    test('the inventory statement hides for a service-only company', () => {
        signedIn({ businessTypes: ['service'] })
        expect(useBusinessType().visibleFor(REPORTS).map((r) => r.key)).not.toContain('inv')
        signedIn({ businessTypes: ['trading'] })
        expect(useBusinessType().visibleFor(REPORTS).map((r) => r.key)).toContain('inv')
    })
})
