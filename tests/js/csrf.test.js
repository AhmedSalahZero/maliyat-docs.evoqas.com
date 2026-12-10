// ══════════════════════════════════════════════════════════════════
//  csrf.test.js — Utils/csrf.js
//
//  The page token that protects every form from forged requests.
//  fetch() calls must send the fresh cookie value, not a stale tag.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, beforeEach } from 'vitest'
import { csrfToken, syncCsrfMeta, syncCsrfMetaFromPage, csrfJsonHeaders } from '@/Utils/csrf.js'

const setMeta = (value) => {
    document.head.innerHTML = value === null ? '' : `<meta name="csrf-token" content="${value}">`
}
const clearCookie = () => { document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/' }

beforeEach(() => { setMeta(null); clearCookie() })

describe('csrfToken', () => {
    test('reads the page meta tag', () => {
        setMeta('abc123')
        expect(csrfToken()).toBe('abc123')
    })

    test('is empty when the page has no tag', () => {
        expect(csrfToken()).toBe('')
    })
})

describe('syncCsrfMeta', () => {
    test('updates the tag so later requests use the new token', () => {
        setMeta('old')
        syncCsrfMeta('new')
        expect(csrfToken()).toBe('new')
    })

    test('ignores an empty token', () => {
        setMeta('keep')
        syncCsrfMeta('')
        syncCsrfMeta(undefined)
        expect(csrfToken()).toBe('keep')
    })

    test('does not fail when there is no tag at all', () => {
        expect(() => syncCsrfMeta('x')).not.toThrow()
    })

    test('can take the token from an Inertia page object', () => {
        setMeta('old')
        syncCsrfMetaFromPage({ props: { csrf_token: 'fresh' } })
        expect(csrfToken()).toBe('fresh')
        expect(() => syncCsrfMetaFromPage(undefined)).not.toThrow()
        expect(() => syncCsrfMetaFromPage({})).not.toThrow()
    })
})

describe('csrfJsonHeaders', () => {
    test('always asks for JSON and marks the call as an AJAX request', () => {
        const h = csrfJsonHeaders()
        expect(h['Content-Type']).toBe('application/json')
        expect(h.Accept).toBe('application/json')
        expect(h['X-Requested-With']).toBe('XMLHttpRequest')
    })

    test('prefers the cookie token, which is always current', () => {
        setMeta('meta-token')
        document.cookie = 'XSRF-TOKEN=' + encodeURIComponent('cookie token==') + '; path=/'
        const h = csrfJsonHeaders()
        expect(h['X-XSRF-TOKEN']).toBe('cookie token==')
        expect(h['X-CSRF-TOKEN']).toBeUndefined()
    })

    test('falls back to the meta tag when there is no cookie', () => {
        setMeta('meta-token')
        const h = csrfJsonHeaders()
        expect(h['X-CSRF-TOKEN']).toBe('meta-token')
        expect(h['X-XSRF-TOKEN']).toBeUndefined()
    })

    test('sends no token header when neither exists', () => {
        const h = csrfJsonHeaders()
        expect(h['X-CSRF-TOKEN']).toBeUndefined()
        expect(h['X-XSRF-TOKEN']).toBeUndefined()
    })

    test('extra headers are added and may override the defaults', () => {
        const h = csrfJsonHeaders({ 'X-Custom': '1', Accept: 'text/plain' })
        expect(h['X-Custom']).toBe('1')
        expect(h.Accept).toBe('text/plain')
    })
})
