// ══════════════════════════════════════════════════════════════════
//  ownerTransactionsPage.test.js — the Owner money screen
//
//  Money in from the owner (capital, repaying a withdrawal), money
//  out to the owner (withdrawal, profit share); categories follow
//  the direction; correcting, deleting (admin only), renaming and
//  adding an owner on the spot.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso } from '@/Utils/date.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/OwnerTransactions/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' } }
const channels = [{ id: 1, name: 'Cash', type: 'cash' }, { id: 2, name: 'Bank', type: 'bank' }]
const tx = (over = {}) => ({
    id: 7, owner_id: 1, owner: 'Owner One', direction: 'in', category: 'capital_injection', amount: 5000,
    method: 'cash', payment_channel_id: null, date: '2026-12-01', note: 'Top-up', ...over,
})
const open = (rows = []) => openPage(Page, {
    owners: [{ id: 1, name: 'Owner One' }], paymentChannels: channels, transactions: { data: rows, links: [] },
}, layout)
const saveButton = (w) => w.findAll('.submit-row button').at(-1)
const toggle = (w, i) => w.findAll('.direction-toggle .toggle-btn')[i]
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => {
    window.scrollTo = vi.fn()
    saved.length = 0
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
    router.delete.mockReset(); axios.post.mockReset(); axios.patch.mockReset()
})

describe('direction and category', () => {
    test('starts as money received from the owner, as capital', () => {
        const w = open()
        expect(toggle(w, 0).classes()).toContain('toggle-btn--active')
        expect(state(w).form.direction).toBe('in')
        expect(state(w).form.category).toBe('capital_injection')
        expect(state(w).form.date).toBe(todayIso())
    })

    test('money in offers capital and repay-withdrawal only', () => {
        expect(state(open()).categoryOptions.map((o) => o.value)).toEqual(['capital_injection', 'repay_withdrawal'])
    })

    test('switching to money out changes the categories and picks the first one', async () => {
        const w = open()
        await toggle(w, 1).trigger('click')
        expect(state(w).form.direction).toBe('out')
        expect(state(w).form.category).toBe('withdrawal')
        expect(state(w).categoryOptions.map((o) => o.value)).toEqual(['withdrawal', 'profit_distribution'])
    })

    test('switching back resets the category to capital', async () => {
        const w = open()
        await toggle(w, 1).trigger('click')
        state(w).form.category = 'profit_distribution'
        await toggle(w, 0).trigger('click')
        expect(state(w).form.category).toBe('capital_injection')
    })

    test('pressing the active direction again keeps the chosen category', async () => {
        const w = open()
        state(w).form.category = 'repay_withdrawal'
        await toggle(w, 0).trigger('click')
        expect(state(w).form.category).toBe('repay_withdrawal')
    })
})

describe('recording', () => {
    test('Record sends owner, amount, category, method, date and note', async () => {
        const w = open()
        Object.assign(state(w).form, { owner_id: 1, amount: 5000, note: 'Top-up', date: '2026-12-03' })
        await saveButton(w).trigger('click')
        expect(saved[0].method).toBe('post')
        expect(saved[0].url).toBe('/app.owner-transactions.store')
        expect(saved[0].data).toMatchObject({
            direction: 'in', category: 'capital_injection', owner_id: 1, amount: 5000, method: 'cash', date: '2026-12-03', note: 'Top-up',
        })
    })

    test('a withdrawal is sent as out/withdrawal', async () => {
        const w = open()
        await toggle(w, 1).trigger('click')
        Object.assign(state(w).form, { owner_id: 1, amount: 800 })
        await saveButton(w).trigger('click')
        expect(saved[0].data).toMatchObject({ direction: 'out', category: 'withdrawal', amount: 800 })
    })

    test('paying through a bank sends the bank chosen', async () => {
        const w = open()
        Object.assign(state(w).form, { owner_id: 1, amount: 100, method: 'bank', payment_channel_id: 2 })
        await saveButton(w).trigger('click')
        expect(saved[0].data).toMatchObject({ method: 'bank', payment_channel_id: 2 })
    })

    test('form empties after success', async () => {
        const w = open()
        Object.assign(state(w).form, { owner_id: 1, amount: 100 })
        await saveButton(w).trigger('click')
        saved[0].options.onSuccess()
        expect(state(w).form.amount).toBeNull()
        expect(state(w).form.direction).toBe('in')
    })

    test('server problems show under the fields', async () => {
        const w = open()
        state(w).form.setError('amount', 'Amount is required.')
        state(w).form.setError('owner_id', 'Choose an owner.')
        state(w).form.setError('category', 'Wrong category.')
        await flushPromises()
        for (const m of ['Amount is required.', 'Choose an owner.', 'Wrong category.']) expect(w.text()).toContain(m)
    })

    test('adding an owner or a bank on the spot selects it', async () => {
        axios.post.mockResolvedValueOnce({ data: { id: 5, name: 'Sara' } }).mockResolvedValueOnce({ data: { id: 6, name: 'CIB' } })
        const w = open()
        await state(w).createOwner('Sara')
        await state(w).createChannel('CIB')
        expect(axios.post.mock.calls[0][0]).toBe('/app.owners.store')
        expect(state(w).form.owner_id).toBe(5)
        expect(state(w).form.payment_channel_id).toBe(6)
    })

    test('renaming the chosen owner updates the list', async () => {
        axios.patch.mockResolvedValue({ data: { id: 1, name: 'Owner Renamed' } })
        const w = open()
        state(w).form.owner_id = 1
        await flushPromises()
        await state(w).saveRenameOwner('Owner Renamed')
        expect(axios.patch.mock.calls[0][0]).toBe('/app.owners.update/1')
        expect(state(w).ownerList[0].name).toBe('Owner Renamed')
    })
})

describe('the list', () => {
    test('shows direction, category, amount, date and note', () => {
        const w = open([tx()])
        const text = w.find('.settle-item').text()
        for (const part of ['Owner One', 'Receive money from owner', 'EGP 5,000.00', '2026-12-01', 'Top-up']) expect(text).toContain(part)
    })

    test('Edit fills the form, including direction, and saves with PUT', async () => {
        const w = open([tx({ direction: 'out', category: 'profit_distribution' })])
        await btn(w, 'Edit').trigger('click')
        expect(state(w).form.direction).toBe('out')
        expect(state(w).form.category).toBe('profit_distribution')
        expect(saveButton(w).text()).toBe('Save changes')
        state(w).form.amount = 4000
        await saveButton(w).trigger('click')
        expect(saved[0].method).toBe('put')
        expect(saved[0].url).toBe('/app.owner-transactions.update/7')
        expect(saved[0].data.amount).toBe(4000)
    })

    test('cancel edit empties the form', async () => {
        const w = open([tx()])
        await btn(w, 'Edit').trigger('click')
        await w.findAll('.submit-row button')[0].trigger('click')
        expect(state(w).editingTransaction).toBeNull()
        expect(state(w).form.amount).toBeNull()
    })

    test('delete asks first, then deletes', async () => {
        const w = open([tx()])
        await btn(w, 'Delete').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledWith('/app.owner-transactions.destroy/7', { preserveScroll: true })
    })

    test('only the company admin sees Delete', () => {
        signedIn({ role: 'accountant', currency: 'EGP', businessTypes: ['trading'] })
        expect(btn(open([tx()]), 'Delete')).toBeUndefined()
    })
})
