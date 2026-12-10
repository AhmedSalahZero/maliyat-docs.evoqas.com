// Deleting something already deleted must show a friendly line, not
// Inertia's raw 404 popup. Other errors must be left alone.
import { describe, it, expect, vi } from 'vitest'
import { handleInvalid, isStaleDelete, alreadyDeletedMessage } from '@/Utils/staleDelete'

const event = (status, method) => ({
    detail: { response: { status, config: { method } } },
    preventDefault: vi.fn(),
})
const hooks = () => ({ locale: 'en', notify: vi.fn(), refresh: vi.fn() })

describe('stale delete handling', () => {
    it('recognises only a 404 on a delete', () => {
        expect(isStaleDelete(event(404, 'delete').detail)).toBe(true)
        expect(isStaleDelete(event(404, 'DELETE').detail)).toBe(true)
        expect(isStaleDelete(event(404, 'get').detail)).toBe(false)
        expect(isStaleDelete(event(500, 'delete').detail)).toBe(false)
        expect(isStaleDelete(undefined)).toBe(false)
    })

    it('shows the message, refreshes, and suppresses the popup', () => {
        const e = event(404, 'delete'); const h = hooks()
        expect(handleInvalid(e, h)).toBe(true)
        expect(e.preventDefault).toHaveBeenCalled()
        expect(h.notify).toHaveBeenCalledWith(alreadyDeletedMessage('en'), 'danger')
        expect(h.refresh).toHaveBeenCalledTimes(1)
    })

    it('speaks Arabic to an Arabic user and falls back to English', () => {
        expect(alreadyDeletedMessage('ar')).toMatch(/[؀-ۿ]/)
        expect(alreadyDeletedMessage('fr')).toBe(alreadyDeletedMessage('en'))
    })

    it('leaves other failures to the normal popup', () => {
        const e = event(500, 'delete'); const h = hooks()
        expect(handleInvalid(e, h)).toBe(false)
        expect(e.preventDefault).not.toHaveBeenCalled()
        expect(h.notify).not.toHaveBeenCalled()
    })
})
