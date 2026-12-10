// ══════════════════════════════════════════════════════════════════
//  adminFeedbackPage.test.js — the super admin's inbox
//
//  Status chips filter, search waits for the typing to stop, a reply
//  is saved with its status, and whatever a user wrote is shown as
//  plain text (never as live page code).
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'
import { nextTick } from 'vue'
import { openPage, signedIn, state } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)

import { router } from '@inertiajs/vue3'
import Page from '@/Pages/Admin/Feedback/Index.vue'

const layout = { AdminLayout: { template: '<div><slot /></div>' } }
const msg = (over = {}) => ({
    id: 5, company: 'Nile Star', user: 'Mona', email: 'mona@nile.com', mobile: '0100', created_at: '2026-12-09 10:00',
    message: 'Can you add a barcode scanner?', status: 'new', reply: null, replied_at: null, seen: false, ...over,
})
const rows = (data = [], links = []) => ({ data, links })
const counts = { all: 4, new: 2, in_progress: 1, done: 1 }

const open = (props = {}) => openPage(Page, { rows: rows([msg()]), counts, filters: { status: '', q: '' }, ...props }, layout)

beforeEach(() => { vi.useFakeTimers(); signedIn({ role: 'super_admin' }) })
afterEach(() => vi.useRealTimers())

describe('what the inbox shows', () => {
    test('counts for each status', () => {
        const stats = open().findAll('.adm-fb__stat').map((s) => s.text())
        expect(stats.map((s) => s.replace(/\s+/g, ''))).toEqual(['2New', '1Inprogress', '1Done'])
    })

    test('each message shows company, person, email, mobile, text and status', () => {
        const text = open().find('.adm-fb__item').text()
        for (const part of ['Nile Star', 'Mona', 'mona@nile.com', '0100', 'Can you add a barcode scanner?', 'New']) {
            expect(text).toContain(part)
        }
    })

    test('a message from a user whose company is gone still shows', () => {
        const w = open({ rows: rows([msg({ company: null, user: null })]) })
        expect(w.find('.adm-fb__who').text()).toContain('No company')
    })

    test('says so when there is nothing', () => {
        expect(open({ rows: rows([]) }).text()).toContain('No messages here.')
    })

    test('shows whether a sent reply was read', () => {
        const unread = open({ rows: rows([msg({ reply: 'Done', replied_at: '2026-12-10', seen: false })]) })
        expect(unread.find('.adm-fb__edit label').text()).toContain('not read yet')
        const read = open({ rows: rows([msg({ reply: 'Done', replied_at: '2026-12-10', seen: true })]) })
        expect(read.find('.adm-fb__edit label').text()).toContain('read by the user')
    })

    test('an existing reply is already in the box', () => {
        const w = open({ rows: rows([msg({ reply: 'We will add it.' })]) })
        expect(w.find('textarea').element.value).toBe('We will add it.')
    })
})

describe('what a user wrote is never run as page code', () => {
    test('markup in a message is shown as text', () => {
        const hostile = '<img src=x onerror="window.__hacked=1"><script>window.__hacked=1</script><b>bold</b>'
        const w = open({ rows: rows([msg({ message: hostile })]) })
        expect(w.find('.adm-fb__message').text()).toBe(hostile)
        expect(w.find('.adm-fb__message').find('img').exists()).toBe(false)
        expect(w.find('.adm-fb__message').find('script').exists()).toBe(false)
        expect(w.find('.adm-fb__message').find('b').exists()).toBe(false)
        expect(window.__hacked).toBeUndefined()
    })

    test('the same for the company, person, email and mobile', () => {
        const w = open({ rows: rows([msg({ company: '<i>Co</i>', user: '<u>U</u>', email: '<s>e</s>', mobile: '<em>m</em>' })]) })
        expect(w.find('.adm-fb__item-head').find('i,u,s,em').exists()).toBe(false)
    })
})

describe('filters', () => {
    test('clicking a status asks the server for that status only', async () => {
        const w = open()
        await w.findAll('.adm-fb__stat')[1].trigger('click')
        expect(router.get).toHaveBeenCalledWith('/admin.feedback.index', { status: 'in_progress', q: undefined }, expect.objectContaining({ preserveScroll: true, replace: true }))
    })

    test('clicking the same status again shows everything', async () => {
        const w = open({ filters: { status: 'done', q: '' } })
        expect(w.findAll('.adm-fb__stat')[2].classes()).toContain('adm-fb__stat--active')
        await w.findAll('.adm-fb__stat')[2].trigger('click')
        expect(router.get.mock.calls.at(-1)[1].status).toBeUndefined()
    })

    test('typing in search waits until the typing stops, then asks once', async () => {
        const w = open()
        const box = w.find('#fb-q')
        await box.setValue('n'); await box.setValue('ni'); await box.setValue('nile')
        expect(router.get).not.toHaveBeenCalled()
        vi.advanceTimersByTime(400)
        expect(router.get).toHaveBeenCalledTimes(1)
        expect(router.get.mock.calls[0][1].q).toBe('nile')
    })

    test('the filters of the last visit are shown again', () => {
        const w = open({ filters: { status: 'new', q: 'nile' } })
        expect(w.find('#fb-q').element.value).toBe('nile')
        expect(w.findAll('.adm-fb__stat')[0].classes()).toContain('adm-fb__stat--active')
    })
})

describe('replying', () => {
    test('Save sends the reply and the chosen status for that message', async () => {
        const w = open()
        await w.find('textarea').setValue('Thanks, planned for January.')
        await w.find('select').setValue('in_progress')
        await w.find('.adm-fb__actions button').trigger('click')

        expect(router.patch).toHaveBeenCalledTimes(1)
        const [url, body, options] = router.patch.mock.calls[0]
        expect(url).toBe('/admin.feedback.update/5')
        expect(body).toEqual({ status: 'in_progress', admin_reply: 'Thanks, planned for January.' })
        expect(options.preserveScroll).toBe(true)
    })

    test('the status can be changed without a reply', async () => {
        const w = open()
        await w.find('select').setValue('done')
        await w.find('.adm-fb__actions button').trigger('click')
        expect(router.patch.mock.calls[0][1]).toEqual({ status: 'done', admin_reply: '' })
    })

    test('Save is locked while it saves and unlocks afterwards', async () => {
        const w = open()
        await w.find('.adm-fb__actions button').trigger('click')
        await nextTick()
        expect(w.find('.adm-fb__actions button').attributes('disabled')).toBeDefined()
        router.patch.mock.calls[0][2].onFinish()
        await nextTick()
        expect(w.find('.adm-fb__actions button').attributes('disabled')).toBeUndefined()
    })

    test('two messages keep their own drafts', async () => {
        const w = open({ rows: rows([msg({ id: 1 }), msg({ id: 2, message: 'Second' })]) })
        const boxes = w.findAll('textarea')
        await boxes[0].setValue('Reply one')
        await boxes[1].setValue('Reply two')
        await w.findAll('.adm-fb__actions button')[1].trigger('click')
        expect(router.patch.mock.calls[0][0]).toBe('/admin.feedback.update/2')
        expect(router.patch.mock.calls[0][1].admin_reply).toBe('Reply two')
        expect(boxes[0].element.value).toBe('Reply one')
    })

    test('a failed save keeps the typed reply; a saved one is cleared', async () => {
        const w = open()
        await w.find('textarea').setValue('Thanks, planned for January.')
        await w.find('.adm-fb__actions button').trigger('click')
        const options = router.patch.mock.calls[0][2]
        expect(options.preserveState).toBe(true)

        options.onFinish()
        await nextTick()
        expect(w.find('textarea').element.value).toBe('Thanks, planned for January.')

        options.onSuccess()
        options.onFinish()
        await nextTick()
        expect(w.find('textarea').element.value).toBe('')
    })

    test('a reply is limited to 2000 characters', () => {
        expect(open().find('textarea').attributes('maxlength')).toBe('2000')
    })
})

describe('paging', () => {
    test('page links appear only with more than one page', () => {
        const links = [{ url: null, label: '&laquo; Previous' }, { url: '/p1', label: '1', active: true }, { url: '/p2', label: 'Next &raquo;' }, { url: '/p3', label: '3' }]
        expect(open({ rows: rows([msg()], links) }).find('.adm-fb__pages').exists()).toBe(true)
        expect(open().find('.adm-fb__pages').exists()).toBe(false)
    })
})
