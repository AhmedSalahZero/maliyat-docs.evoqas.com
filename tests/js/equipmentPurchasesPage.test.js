// ══════════════════════════════════════════════════════════════════
//  equipmentPurchasesPage.test.js — buying equipment / fixed assets
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso, addDaysIso } from '@/Utils/date.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/EquipmentPurchases/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' }, EditPaymentsPanel: true }
const channels = [{ id: 1, name: 'Cash', type: 'cash' }, { id: 2, name: 'Bank', type: 'bank' }]
const purchase = (over = {}) => ({
    id: 4, vendor_id: 1, vendor: 'Tools Co', category_id: 2, category: 'Machines', name: 'Drill', date: '2026-11-20',
    qty: 2, unit_price: 500, amount: 1000, paid_amount: 0, is_paid: false, payments_count: 0, payments: [], due_date: null, ...over,
})
const open = (rows = []) => openPage(Page, {
    vendors: [{ id: 1, name: 'Tools Co' }], categories: [{ id: 2, name: 'Machines' }], paymentChannels: channels,
    purchases: { data: rows, links: [] },
}, layout)
const saveButton = (w) => w.findAll('.submit-row button').at(-1)
const mode = (w, i) => w.findAll('.toggle-btns button')[i]
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)
const fill = (w, over = {}) => Object.assign(state(w).form, { vendor_id: 1, category_id: 2, name: 'Drill', qty: 2, unit_price: 500, ...over })

beforeEach(() => {
    window.scrollTo = vi.fn()
    saved.length = 0
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
    router.delete.mockReset(); axios.post.mockReset(); axios.patch.mockReset()
})

describe('recording equipment', () => {
    test('starts paid now in cash, dated today, quantity 1', () => {
        const w = open()
        expect(state(w).form).toMatchObject({ mode: 'now', method: 'cash', qty: 1, date: todayIso() })
        expect(saveButton(w).text()).toBe('Record purchase')
    })

    test('total is quantity times unit price, rounded to 2 decimals', () => {
        const w = open()
        fill(w, { qty: 3, unit_price: 33.335 })
        expect(state(w).total).toBe(100.01)
    })

    test('Record purchase sends everything', async () => {
        const w = open()
        fill(w)
        await saveButton(w).trigger('click')
        expect(saved[0].method).toBe('post')
        expect(saved[0].url).toBe('/app.equipment-purchases.store')
        expect(saved[0].data).toMatchObject({ vendor_id: 1, category_id: 2, name: 'Drill', qty: 2, unit_price: 500, mode: 'now', method: 'cash' })
    })

    test('form empties after success', async () => {
        const w = open()
        fill(w)
        await saveButton(w).trigger('click')
        saved[0].options.onSuccess()
        expect(state(w).form.name).toBe('')
        expect(state(w).form.unit_price).toBeNull()
    })

    test('server problems appear: named fields and the general ones', async () => {
        const w = open()
        state(w).form.setError('name', 'Name is required.')
        state(w).form.setError('unit_price', 'Price must be positive.')
        state(w).form.setError('payment_channel_id', 'Choose a bank.')
        await flushPromises()
        for (const m of ['Name is required.', 'Price must be positive.', 'Choose a bank.']) expect(w.text()).toContain(m)
        expect(state(w).otherErrors).toEqual(['Choose a bank.'])
    })

    test('adding a supplier, category or bank on the spot selects it', async () => {
        axios.post
            .mockResolvedValueOnce({ data: { id: 8, name: 'New Vendor' } })
            .mockResolvedValueOnce({ data: { id: 9, name: 'Vehicles' } })
            .mockResolvedValueOnce({ data: { id: 10, name: 'CIB' } })
        const w = open()
        await state(w).createVendor('New Vendor')
        await state(w).createCategory('Vehicles')
        await state(w).createChannel('CIB')
        expect(axios.post.mock.calls[0][1]).toEqual({ name: 'New Vendor', type: 'vendor' })
        expect(axios.post.mock.calls[1][1]).toEqual({ name: 'Vehicles', kind: 'equipment' })
        expect(state(w).form).toMatchObject({ vendor_id: 8, category_id: 9, payment_channel_id: 10 })
    })

    test('renaming the chosen supplier and category updates the lists', async () => {
        axios.patch
            .mockResolvedValueOnce({ data: { id: 1, name: 'Tools Renamed' } })
            .mockResolvedValueOnce({ data: { id: 2, name: 'Machines Renamed' } })
        const w = open()
        fill(w)
        state(w).renameTarget = 'vendor'
        await state(w).saveRename('Tools Renamed')
        state(w).renameTarget = 'category'
        await state(w).saveRename('Machines Renamed')
        expect(axios.patch.mock.calls[0][0]).toBe('/app.vendors.update/1')
        expect(axios.patch.mock.calls[1][0]).toBe('/app.categories.update/2')
        expect(state(w).vendorList[0].name).toBe('Tools Renamed')
        expect(state(w).categoryList[0].name).toBe('Machines Renamed')
    })
})

describe('how it is paid', () => {
    test('the four payment buttons switch the mode', async () => {
        const w = open()
        for (const [i, m] of [[1, 'later'], [2, 'partial'], [3, 'installment'], [0, 'now']]) {
            await mode(w, i).trigger('click')
            expect(state(w).form.mode).toBe(m)
            expect(mode(w, i).classes()).toContain('active')
        }
    })

    test('partial payment sends the amount paid now', async () => {
        const w = open()
        fill(w, { mode: 'partial', amount_now: 300 })
        await saveButton(w).trigger('click')
        expect(saved[0].data).toMatchObject({ mode: 'partial', amount_now: 300 })
    })

    test('instalments: equal parts, last one absorbs the rounding, dates from the purchase date', () => {
        const w = open()
        fill(w, { qty: 1, unit_price: 100, mode: 'installment', installment_count: 3, installment_interval_days: 30, date: '2026-12-01' })
        const s = state(w).installmentSchedule
        expect(s.map((r) => r.amount)).toEqual([33.33, 33.33, 33.34])
        expect(s[0].due_date).toBe(addDaysIso('2026-12-01', 30))
        expect(s[2].due_date).toBe(addDaysIso('2026-12-01', 90))
        expect(s.reduce((a, r) => a + r.amount, 0)).toBeCloseTo(100, 2)
    })

    test('no schedule unless the mode is instalments and there is a total', () => {
        const w = open()
        fill(w, { mode: 'later' })
        expect(state(w).installmentSchedule).toEqual([])
        fill(w, { mode: 'installment', unit_price: 0 })
        expect(state(w).installmentSchedule).toEqual([])
    })

    test('fewer than 2 instalments is treated as 2', () => {
        const w = open()
        fill(w, { mode: 'installment', installment_count: 1 })
        expect(state(w).installmentSchedule).toHaveLength(2)
    })
})

describe('correcting and deleting', () => {
    test('Edit fills the form; saving sends only the editable fields with PUT', async () => {
        const w = open([purchase()])
        await btn(w, 'Edit').trigger('click')
        expect(state(w).form).toMatchObject({ name: 'Drill', qty: 2, unit_price: 500 })
        expect(saveButton(w).text()).toBe('Save changes')
        state(w).form.unit_price = 550
        await saveButton(w).trigger('click')
        expect(saved[0].method).toBe('put')
        expect(saved[0].url).toBe('/app.equipment-purchases.update/4')
        expect(Object.keys(saved[0].data).sort()).toEqual(['category_id', 'date', 'name', 'qty', 'unit_price', 'useful_life_years', 'vendor_id'])
        expect(saved[0].data.unit_price).toBe(550)
    })

    test('when something was already paid it asks first, and says how much is still owed', async () => {
        const w = open([purchase({ paid_amount: 400 })])
        await btn(w, 'Edit').trigger('click')
        state(w).form.unit_price = 600 // total 1200, paid 400
        await saveButton(w).trigger('click')
        expect(saved).toHaveLength(0)
        expect(w.find('.confirm-dialog__message').text()).toContain('EGP 800.00')
        await w.find('.confirm-dialog .btn-primary').trigger('click')
        expect(saved).toHaveLength(1)
    })

    test('lowering the total below what was paid warns about overpaying', async () => {
        const w = open([purchase({ paid_amount: 900 })])
        await btn(w, 'Edit').trigger('click')
        state(w).form.unit_price = 250 // total 500, paid 900
        await saveButton(w).trigger('click')
        expect(w.find('.confirm-dialog__message').text()).toContain('overpaid')
        expect(w.find('.confirm-dialog__message').text()).toContain('EGP 400.00')
    })

    test('cancel edit empties the form', async () => {
        const w = open([purchase()])
        await btn(w, 'Edit').trigger('click')
        await w.findAll('.submit-row button')[0].trigger('click')
        expect(state(w).editingPurchase).toBeNull()
        expect(state(w).form.name).toBe('')
    })

    test('delete asks, then deletes; with payments the question mentions them', async () => {
        const w = open([purchase({ payments_count: 2, paid_amount: 300 })])
        await btn(w, 'Delete').trigger('click')
        expect(w.find('.confirm-dialog__message').text()).toContain('EGP 300.00')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledWith('/app.equipment-purchases.destroy/4', { preserveScroll: true })
    })

    test('only the company admin sees Delete', () => {
        signedIn({ role: 'accountant', currency: 'EGP', businessTypes: ['trading'] })
        expect(btn(open([purchase()]), 'Delete')).toBeUndefined()
    })
})
