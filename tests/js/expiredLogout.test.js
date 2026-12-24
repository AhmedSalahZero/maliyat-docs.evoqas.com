// Logging out after the session ran out must still end on the login
// page, not on the raw "page expired" popup. Other expired requests
// must be left alone.
import { describe, it, expect, vi, afterEach } from 'vitest'
import { expiredLogoutHooks, handleExpiredLogout, isExpiredLogout, RETRY_HEADER } from '@/Utils/expiredLogout'

const event = (status, method, url, headers = {}) => ({
    detail: { response: { status, config: { method, url, headers } } },
    preventDefault: vi.fn(),
})
const hooks = (over = {}) => ({ refreshToken: vi.fn(async () => {}), retry: vi.fn(), goHome: vi.fn(), ...over })
const expired = (headers) => event(419, 'post', 'https://app.test/logout', headers)

afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

describe('logout after the session ran out', () => {
    it('recognises only a 419 on the logout request', () => {
        expect(isExpiredLogout(expired().detail)).toBe(true)
        expect(isExpiredLogout(event(419, 'POST', '/logout').detail)).toBe(true)
        expect(isExpiredLogout(event(419, 'post', '/app/sales').detail)).toBe(false)
        expect(isExpiredLogout(event(500, 'post', '/logout').detail)).toBe(false)
        expect(isExpiredLogout(event(419, 'get', '/logout').detail)).toBe(false)
        expect(isExpiredLogout(undefined)).toBe(false)
    })

    it('gets a fresh token first, then sends the logout again, with no popup', async () => {
        const order = []
        const e = expired()
        const h = hooks({ refreshToken: async () => { order.push('token') }, retry: (headers) => { order.push(headers) } })
        expect(await handleExpiredLogout(e, h)).toBe(true)
        expect(e.preventDefault).toHaveBeenCalled()
        expect(order).toEqual(['token', { [RETRY_HEADER]: '1' }])
        expect(h.goHome).not.toHaveBeenCalled()
    })

    it('hides the popup before waiting for anything', () => {
        const e = expired()
        handleExpiredLogout(e, hooks({ refreshToken: () => new Promise(() => {}) }))
        expect(e.preventDefault).toHaveBeenCalled()
    })

    it('tries once only: a second refusal opens the home page', async () => {
        const e = expired({ [RETRY_HEADER]: '1' }); const h = hooks()
        await handleExpiredLogout(e, h)
        expect(e.preventDefault).toHaveBeenCalled()
        expect(h.retry).not.toHaveBeenCalled()
        expect(h.goHome).toHaveBeenCalledTimes(1)
    })

    it('opens the home page when the connection is down', async () => {
        const h = hooks({ refreshToken: async () => { throw new TypeError('Failed to fetch') } })
        await handleExpiredLogout(expired(), h)
        expect(h.retry).not.toHaveBeenCalled()
        expect(h.goHome).toHaveBeenCalledTimes(1)
    })

    it('leaves an expired form to the normal popup', async () => {
        const e = event(419, 'post', '/app/sales'); const h = hooks()
        expect(await handleExpiredLogout(e, h)).toBe(false)
        expect(e.preventDefault).not.toHaveBeenCalled()
        expect(h.refreshToken).not.toHaveBeenCalled()
    })

    it('stops waiting for the token after five seconds and opens the home page', async () => {
        vi.useFakeTimers()
        const h = hooks({ refreshToken: () => new Promise(() => {}) })
        handleExpiredLogout(expired(), h)
        await vi.advanceTimersByTimeAsync(4900)
        expect(h.goHome).not.toHaveBeenCalled()
        await vi.advanceTimersByTimeAsync(100)
        expect(h.goHome).toHaveBeenCalledTimes(1)
        expect(h.retry).not.toHaveBeenCalled()
    })

    it('a token that arrives too late does not send the logout as well', async () => {
        vi.useFakeTimers()
        const h = hooks({ refreshToken: () => new Promise((r) => setTimeout(r, 6000)) })
        handleExpiredLogout(expired(), h)
        await vi.advanceTimersByTimeAsync(7000)
        expect(h.goHome).toHaveBeenCalledTimes(1)
        expect(h.retry).not.toHaveBeenCalled()
    })

    it('in the app: asks for the login page, then posts the marked logout', async () => {
        const fetch = vi.fn(async () => ({ ok: true })); vi.stubGlobal('fetch', fetch)
        const router = { post: vi.fn() }
        await handleExpiredLogout(expired(), expiredLogoutHooks(router))
        expect(fetch).toHaveBeenCalledWith('/login', { credentials: 'same-origin', cache: 'no-store' })
        expect(router.post).toHaveBeenCalledWith('/logout', {}, { headers: { [RETRY_HEADER]: '1' } })
    })
})
