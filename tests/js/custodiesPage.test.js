// ══════════════════════════════════════════════════════════════════
//  custodiesPage.test.js — the Custodies screen
//
//  Giving a custody, correcting it, deleting it (admin only), and
//  settling it with expense lines (totals, leftover, extra owed,
//  empty-lines block, server errors).
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso } from '@/Utils/date.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/Custodies/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' } }
const channels = [{ id: 1, name: 'Cash', type: 'cash' }, { id: 2, name: 'Bank', type: 'bank' }]
const custody = (over = {}) => ({
    id: 5, holder_id: 3, holder: 'Ahmed', amount: 1000, method: 'cash', payment_channel_id: null,
    given_at: '2026-12-01', settled: false, settlement_lines: [], settlement_total: 0, ...over,
})
const props = (rows = []) => ({
    vendors: [{ id: 3, name: 'Ahmed' }], categories: [{ id: 4, name: 'Fuel' }], paymentChannels: channels,
    custodies: { data: rows, links: [] },
})
const open = (rows = []) => openPage(Page, props(rows), layout)
const giveButton = (w) => w.findAll('.submit-row button').at(-1)
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => {
    window.scrollTo = vi.fn()
    saved.length = 0
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
    router.patch.mockReset(); router.delete.mockReset()
    axios.post.mockReset(); axios.patch.mockReset()
})

describe('giving a custody', () => {
    test('starts empty, paid in cash, dated today', () => {
        const w = open()
        expect(state(w).form.method).toBe('cash')
        expect(state(w).form.given_at).toBe(todayIso())
        expect(giveButton(w).text()).toBe('Give custody')
        expect(w.find('.empty').exists()).toBe(true)
    })

    test('Give custody sends holder, amount, method and date', async () => {
        const w = open()
        Object.assign(state(w).form, { holder_id: 3, amount: 1000, given_at: '2026-12-02' })
        await giveButton(w).trigger('click')
        expect(saved).toHaveLength(1)
        expect(saved[0].method).toBe('post')
        expect(saved[0].url).toBe('/app.custodies.store')
        expect(saved[0].data).toMatchObject({ holder_id: 3, amount: 1000, method: 'cash', given_at: '2026-12-02' })
    })

    test('after saving the form goes back to empty', async () => {
        const w = open()
        Object.assign(state(w).form, { holder_id: 3, amount: 1000 })
        await giveButton(w).trigger('click')
        saved[0].options.onSuccess()
        expect(state(w).form.holder_id).toBeNull()
        expect(state(w).form.amount).toBeNull()
    })

    test('server problems are shown under the field', async () => {
        const w = open()
        state(w).form.setError('amount', 'The amount must be positive.')
        state(w).form.setError('holder_id', 'Choose who receives it.')
        await flushPromises()
        expect(w.text()).toContain('The amount must be positive.')
        expect(w.text()).toContain('Choose who receives it.')
    })

    test('a new holder can be added on the spot and is selected', async () => {
        axios.post.mockResolvedValue({ data: { id: 9, name: 'Mona' } })
        const w = open()
        await state(w).createVendor('Mona')
        expect(axios.post.mock.calls[0][0]).toBe('/app.vendors.store')
        expect(axios.post.mock.calls[0][1]).toEqual({ name: 'Mona', type: 'employee' })
        expect(state(w).form.holder_id).toBe(9)
    })

    test('a new bank can be added on the spot and is selected', async () => {
        axios.post.mockResolvedValue({ data: { id: 8, name: 'CIB' } })
        const w = open()
        await state(w).createChannel('CIB')
        expect(axios.post.mock.calls[0][0]).toBe('/app.payment-channels.store')
        expect(state(w).form.payment_channel_id).toBe(8)
    })
})

describe('correcting a custody', () => {
    test('Edit fills the form and the button says Save changes', async () => {
        const w = open([custody()])
        await btn(w, 'Edit').trigger('click')
        expect(state(w).form.holder_id).toBe(3)
        expect(state(w).form.amount).toBe(1000)
        expect(giveButton(w).text()).toBe('Save changes')
    })

    test('saving an edit sends PUT to the right custody', async () => {
        const w = open([custody()])
        await btn(w, 'Edit').trigger('click')
        state(w).form.amount = 1200
        await giveButton(w).trigger('click')
        expect(saved[0].method).toBe('put')
        expect(saved[0].url).toBe('/app.custodies.update/5')
        expect(saved[0].data.amount).toBe(1200)
    })

    test('cancel leaves edit mode and empties the form', async () => {
        const w = open([custody()])
        await btn(w, 'Edit').trigger('click')
        await w.findAll('.submit-row button')[0].trigger('click')
        expect(state(w).editingCustody).toBeNull()
        expect(state(w).form.amount).toBeNull()
    })

    test('a settled custody cannot be edited or settled again', () => {
        const w = open([custody({ settled: true, settlement_lines: [{ description: 'Fuel', category: 'Fuel' }], settlement_total: 1000 })])
        expect(btn(w, 'Edit')).toBeUndefined()
        expect(btn(w, 'Settle')).toBeUndefined()
        expect(w.text()).toContain('Fuel')
    })
})

describe('deleting', () => {
    test('asks first, then deletes', async () => {
        const w = open([custody()])
        await btn(w, 'Delete').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledWith('/app.custodies.destroy/5', { preserveScroll: true })
    })

    test('cancelling the question deletes nothing', async () => {
        const w = open([custody()])
        await btn(w, 'Delete').trigger('click')
        await w.find('.confirm-dialog .btn-ghost').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
    })

    test('only the company admin sees Delete', () => {
        signedIn({ role: 'accountant', currency: 'EGP', businessTypes: ['trading'] })
        expect(btn(open([custody()]), 'Delete')).toBeUndefined()
    })
})

describe('settling a custody', () => {
    const openSettle = async (rows = [custody()]) => {
        const w = open(rows)
        await btn(w, 'Settle').trigger('click')
        return w
    }

    test('Settle opens the form with one empty line; pressing again closes it', async () => {
        const w = await openSettle()
        expect(w.find('.settle-form').exists()).toBe(true)
        expect(state(w).settleLines).toHaveLength(1)
        await btn(w, 'Settle').trigger('click')
        expect(w.find('.settle-form').exists()).toBe(false)
    })

    test('lines can be added and removed but never below one', async () => {
        const w = await openSettle()
        state(w).addSettleLine()
        expect(state(w).settleLines).toHaveLength(2)
        state(w).removeSettleLine(0)
        state(w).removeSettleLine(0)
        expect(state(w).settleLines).toHaveLength(1)
    })

    test('shows what is left when less than the custody was spent', async () => {
        const w = await openSettle()
        state(w).settleLines[0].amount = 700
        await flushPromises()
        expect(w.find('.settle-form').text()).toContain('EGP 300.00')
        expect(state(w).settleDiff(custody())).toBe(300)
    })

    test('shows what the holder is owed when more was spent', async () => {
        const w = await openSettle()
        state(w).settleLines[0].amount = 1250
        await flushPromises()
        expect(state(w).settleDiff(custody())).toBe(-250)
        expect(w.find('.settle-form').text()).toContain('EGP 250.00')
    })

    test('fully settled message when spent equals the custody', async () => {
        const w = await openSettle()
        state(w).settleLines[0].amount = 1000
        await flushPromises()
        expect(w.find('.settle-form').text()).toContain('Fully settled')
    })

    test('with no amounts it refuses to send and explains', async () => {
        const w = await openSettle()
        await btn(w, 'Confirm settlement').trigger('click')
        expect(router.patch).not.toHaveBeenCalled()
        expect(w.find('.settle-form').text()).toContain('Add at least one expense line')
    })

    test('sends only lines that have an amount, with the date', async () => {
        const w = await openSettle()
        Object.assign(state(w).settleLines[0], { description: 'Fuel', category_id: 4, amount: 400 })
        state(w).addSettleLine()
        state(w).settleDate = '2026-12-05'
        await btn(w, 'Confirm settlement').trigger('click')
        expect(router.patch).toHaveBeenCalledTimes(1)
        const [url, data, options] = router.patch.mock.calls[0]
        expect(url).toBe('/app.custodies.settle/5')
        expect(data.settlement_date).toBe('2026-12-05')
        expect(data.lines).toEqual([{ description: 'Fuel', category_id: 4, amount: 400 }])
        options.onSuccess()
        expect(state(w).settlingId).toBeNull()
    })

    test('server problems appear inside the settle form', async () => {
        const w = await openSettle()
        state(w).settleLines[0].amount = 50
        await btn(w, 'Confirm settlement').trigger('click')
        router.patch.mock.calls[0][2].onError({ settlement_date: 'Date is too early.', lines: 'Amount is too big.' })
        await flushPromises()
        expect(w.find('.settle-form').text()).toContain('Date is too early.')
        expect(w.find('.settle-form').text()).toContain('Amount is too big.')
    })

    test('a new expense category can be added from a line', async () => {
        axios.post.mockResolvedValue({ data: { id: 11, name: 'Parking' } })
        const w = await openSettle()
        await state(w).createSettleCategory('Parking', 0)
        expect(axios.post.mock.calls[0][1]).toEqual({ name: 'Parking', kind: 'expense' })
        expect(state(w).settleLines[0].category_id).toBe(11)
    })
})
