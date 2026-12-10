// ══════════════════════════════════════════════════════════════════
//  i18n.test.js — the two language files
//
//  English and Arabic must always match. A label that exists in one
//  language only shows up on screen as a raw key (like "tab_transfer")
//  the day somebody switches language.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect } from 'vitest'
import { appTranslations } from '@/lang/appTranslations.js'
import { authTranslations } from '@/lang/authTranslations.js'
import { JS_DIR, read, rel, walk } from './_helpers.js'

const bundles = { app: appTranslations, auth: authTranslations }
const ARABIC_LETTER = /[؀-ۿ]/
const placeholders = (text) => [...String(text).matchAll(/:([a-zA-Z_]+)/g)].map((m) => m[1]).sort()

describe.each(Object.entries(bundles))('the %s bundle', (name, bundle) => {
    const en = bundle.en
    const ar = bundle.ar

    test('has both languages and is not empty', () => {
        expect(Object.keys(en).length).toBeGreaterThan(20)
        expect(Object.keys(ar).length).toBeGreaterThan(20)
    })

    test('every English key exists in Arabic', () => {
        const missing = Object.keys(en).filter((k) => !(k in ar))
        expect(missing, `Missing in Arabic: ${missing.join(', ')}`).toEqual([])
    })

    test('every Arabic key exists in English', () => {
        const missing = Object.keys(ar).filter((k) => !(k in en))
        expect(missing, `Missing in English: ${missing.join(', ')}`).toEqual([])
    })

    test('no text is empty', () => {
        const empty = [
            ...Object.entries(en).filter(([, v]) => typeof v !== 'string' || v.trim() === '').map(([k]) => `en.${k}`),
            ...Object.entries(ar).filter(([, v]) => typeof v !== 'string' || v.trim() === '').map(([k]) => `ar.${k}`),
        ]
        expect(empty).toEqual([])
    })

    test('both languages use the same placeholders (:name, :amount …)', () => {
        const different = Object.keys(en)
            .filter((k) => k in ar && placeholders(en[k]).join() !== placeholders(ar[k]).join())
            .map((k) => `${k}: en[${placeholders(en[k])}] ar[${placeholders(ar[k])}]`)
        expect(different).toEqual([])
    })

    test('the Arabic text is really Arabic (not a pasted English copy)', () => {
        // Brand names, units and codes may legitimately stay in Latin letters.
        const copied = Object.keys(ar).filter((k) =>
            typeof ar[k] === 'string' && ar[k] === en[k] && /[A-Za-z]{4,}/.test(ar[k]) && !ARABIC_LETTER.test(ar[k]))
        expect(copied, `Arabic text identical to English: ${copied.join(', ')}`).toEqual([])
    })

    test('English text contains no Arabic letters by mistake', () => {
        const wrong = Object.keys(en).filter((k) => ARABIC_LETTER.test(en[k]))
        expect(wrong).toEqual([])
    })
})

describe('labels the screens ask for', () => {
    const files = [...walk(JS_DIR, '.vue'), ...walk(JS_DIR, '.js')].filter((f) => !f.includes('/lang/'))

    test('every t(\'key\') used by a screen exists in the app bundle', () => {
        const known = new Set([...Object.keys(appTranslations.en), ...Object.keys(authTranslations.en)])
        const unknown = []
        let checked = 0

        for (const file of files) {
            const source = read(file)
            for (const m of source.matchAll(/(?<![\w.$])t\(\s*'([A-Za-z0-9_]+)'\s*[,)]/g)) {
                checked++
                if (!known.has(m[1])) unknown.push(`${rel(file)} → ${m[1]}`)
            }
        }

        expect(checked, 'the scan found almost no labels — the scanner is broken').toBeGreaterThan(100)
        expect(unknown, `Labels used on screen but not defined:\n${unknown.join('\n')}`).toEqual([])
    })

    test('every label named by a constant (titleKey, subKey, tabKey) exists', () => {
        const known = new Set(Object.keys(appTranslations.en))
        const missing = []

        for (const file of walk(`${JS_DIR}/constants`, '.js')) {
            for (const m of read(file).matchAll(/(?:titleKey|subKey|tabKey)\s*:\s*'([A-Za-z0-9_]+)'/g)) {
                if (!known.has(m[1])) missing.push(`${rel(file)} → ${m[1]}`)
            }
        }

        expect(missing).toEqual([])
    })

    test('both new features have their labels in both languages', () => {
        for (const key of ['feedback_title', 'feedback_send', 'tab_transfer', 'action_transfer_title']) {
            expect(appTranslations.en[key], `en.${key}`).toBeTruthy()
            expect(appTranslations.ar[key], `ar.${key}`).toBeTruthy()
        }
        expect(appTranslations.ar.feedback_title).toBe('أسئلة وتوصيات')
    })
})
