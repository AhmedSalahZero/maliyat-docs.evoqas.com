// ══════════════════════════════════════════════════════════════════
//  money.test.js — composables/useMoneyFormat.js
//
//  Every amount on every screen goes through this one formatter.
//  Two decimals, the company's own currency, Arabic digits in Arabic.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { setPage, signedIn, freshPinia } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)

import { useMoneyFormat } from '@/composables/useMoneyFormat.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

const ARABIC_DIGITS = /[٠-٩]/

beforeEach(() => { freshPinia(); signedIn({ currency: 'EGP' }); useAuthStore().setLocaleLocal('en') })

describe('money() in English', () => {
    test('always shows two decimals', () => {
        const { money } = useMoneyFormat()
        expect(money(5)).toBe('5.00')
        expect(money(5.5)).toBe('5.50')
        expect(money(1234.5)).toBe('1,234.50')
    })

    test('groups thousands and millions', () => {
        const { money } = useMoneyFormat()
        expect(money(3453321.1)).toBe('3,453,321.10')
    })

    test('rounds to the cent', () => {
        const { money } = useMoneyFormat()
        expect(money(10.005)).toMatch(/^10\.0[01]$/)
        expect(money(2.999)).toBe('3.00')
    })

    test('an empty, null or undefined amount is zero, never "NaN"', () => {
        const { money } = useMoneyFormat()
        expect(money(null)).toBe('0.00')
        expect(money(undefined)).toBe('0.00')
        expect(money('')).toBe('0.00')
        expect(money(0)).toBe('0.00')
    })

    test('a negative amount keeps its sign', () => {
        const { money } = useMoneyFormat()
        expect(money(-1500)).toContain('1,500.00')
        expect(money(-1500)).toMatch(/^[-−]/)
    })

    test('a number typed as text still formats', () => {
        const { money } = useMoneyFormat()
        expect(money('1200.5')).toBe('1,200.50')
    })
})

describe('money() in Arabic', () => {
    test('uses Arabic-Indic digits', () => {
        useAuthStore().setLocaleLocal('ar')
        const { money } = useMoneyFormat()
        expect(money(1234.5)).toMatch(ARABIC_DIGITS)
        expect(money(1234.5)).not.toMatch(/[0-9]/)
    })

    test('follows the language the moment it changes', () => {
        const { money } = useMoneyFormat()
        expect(money(10)).toBe('10.00')
        useAuthStore().setLocaleLocal('ar')
        expect(money(10)).toMatch(ARABIC_DIGITS)
    })
})

describe('currency', () => {
    test('is the company currency', () => {
        signedIn({ currency: 'AED' })
        expect(useMoneyFormat().currency.value).toBe('AED')
    })

    test('falls back to EGP when the page has no company yet', () => {
        setPage({})
        expect(useMoneyFormat().currency.value).toBe('EGP')
    })
})

describe('moneyWithCurrency()', () => {
    test('puts the currency in front, with no decimals by default', () => {
        const { moneyWithCurrency } = useMoneyFormat()
        expect(moneyWithCurrency(3453321.4)).toBe('EGP 3,453,321')
    })

    test('can show decimals when asked', () => {
        const { moneyWithCurrency } = useMoneyFormat()
        expect(moneyWithCurrency(1234.5, 2)).toBe('EGP 1,234.5')
    })

    test('a missing value is zero', () => {
        const { moneyWithCurrency } = useMoneyFormat()
        expect(moneyWithCurrency(null)).toBe('EGP 0')
        expect(moneyWithCurrency(undefined)).toBe('EGP 0')
    })

    test('uses the company currency code', () => {
        signedIn({ currency: 'SAR' })
        expect(useMoneyFormat().moneyWithCurrency(100)).toBe('SAR 100')
    })
})
