// ══════════════════════════════════════════════════════════════════
//  inventoryPurchasesPage.test.js — buying stock from suppliers
//
//  Line totals, VAT, withholding tax, "what goes into stock"
//  explanations, payment modes, correcting, returns and deleting.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso, addDaysIso } from '@/Utils/date.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/InventoryPurchases/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' }, ReturnModal: true, EditPaymentsPanel: true }
const channels = [{ id: 1, name: 'Cash', type: 'cash' }, { id: 2, name: 'Bank', type: 'bank' }]
const items = [
    { id: 1, name: 'Cola', uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can' },
    { id: 2, name: 'Water', uom: 'Pack', qty_per_uom: 6, base_unit_name: 'bottle' },
]
const purchase = (over = {}) => ({
    id: 6, vendor_id: 1, vendor: 'Drinks Co', date: '2026-11-25', amount: 1000, paid_amount: 0, is_paid: false,
    withholding_amount: 0, payments_count: 0, payments: [], due_date: null, returns: [], is_opening_balance: false,
    lines: [{ item_id: 1, qty: 10, uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can', unit_price: 100, vat_rate: '0.00', withholding_rate: '0.00', returned_qty: 0 }],
    ...over,
})
const open = (rows = []) => openPage(Page, {
    vendors: [{ id: 1, name: 'Drinks Co' }], items, paymentChannels: channels, purchases: { data: rows, links: [] },
}, layout)
const saveButton = (w) => w.findAll('.submit-row button').at(-1)
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)
const line = (over = {}) => ({ item_id: 1, qty: 10, uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can', unit_price: 100, vat_rate: 0, withholding_rate: 0, ...over })
const setLines = (w, lines) => { state(w).form.lines = lines }

beforeEach(() => {
    window.scrollTo = vi.fn()
    saved.length = 0
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
    router.delete.mockReset(); axios.post.mockReset(); axios.patch.mockReset()
})

describe('totals', () => {
    test('subtotal, VAT and total for one line', () => {
        const w = open()
        setLines(w, [line({ qty: 10, unit_price: 100, vat_rate: 14 })])
        expect(state(w).subtotal).toBe(1000)
        expect(state(w).vatAmount).toBe(140)
        expect(state(w).total).toBe(1140)
    })

    test('withholding tax is taken off the total, not added', () => {
        const w = open()
        setLines(w, [line({ qty: 10, unit_price: 100, vat_rate: 14, withholding_rate: 1 })])
        expect(state(w).withholdingAmount).toBe(10)
        expect(state(w).total).toBe(1130)
    })

    test('several lines add up, each rounded to 2 decimals', () => {
        const w = open()
        setLines(w, [line({ qty: 3, unit_price: 3.333 }), line({ item_id: 2, qty: 2, unit_price: 1.005 })])
        expect(state(w).subtotal).toBe(r(r(3 * 3.333) + r(2 * 1.005)))
        function r(n) { return Math.round((n + 1e-9) * 100) / 100 }
    })

    test('empty lines count as zero', () => {
        const w = open()
        expect(state(w).total).toBe(0)
    })

    test('the tax text on a line names VAT and withholding when there are some', () => {
        const w = open()
        const text = state(w).lineTaxText(line({ vat_rate: 14, withholding_rate: 1 }))
        expect(text).toContain('EGP 140.00')
        expect(text).toContain('EGP 10.00')
        expect(state(w).lineTaxText(line())).toBe('')
    })
})

describe('lines', () => {
    test('a new line copies the VAT rate of the previous one', () => {
        const w = open()
        setLines(w, [line({ vat_rate: 14 })])
        state(w).addLine()
        expect(state(w).form.lines[1].vat_rate).toBe(14)
        expect(state(w).form.lines[1].item_id).toBeNull()
    })

    test('lines can be removed but never below one', () => {
        const w = open()
        state(w).addLine()
        state(w).removeLine(1)
        state(w).removeLine(0)
        expect(state(w).form.lines).toHaveLength(1)
    })

    test('choosing an item fills its buying unit, pieces per unit and piece name', () => {
        const w = open()
        state(w).onItemChange(0, 2)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 2, uom: 'Pack', qty_per_uom: 6, base_unit_name: 'bottle' })
    })

    test('explains how much goes into stock and the cost per piece', () => {
        const w = open()
        setLines(w, [line({ qty: 5, unit_price: 120 })])
        const e = state(w).lineExplain(state(w).form.lines[0])
        expect(e.stockText).toContain('120 can')
        expect(e.costText).toContain('EGP 5.00')
    })

    test('no explanation until an item, a quantity and pieces-per-unit are set', () => {
        const w = open()
        expect(state(w).lineExplain(line({ item_id: null }))).toBeNull()
        expect(state(w).lineExplain(line({ qty: 0 }))).toBeNull()
        expect(state(w).lineExplain(line({ qty_per_uom: 0 }))).toBeNull()
    })

    test('half-step check allows 1, 1.5, blank; refuses 1.3', () => {
        const w = open()
        for (const v of [1, 1.5, '', null, 0]) expect(state(w).isHalfStep(v)).toBe(true)
        expect(state(w).isHalfStep(1.3)).toBe(false)
    })

    test('a new item can be created from a line, as raw material when ticked', async () => {
        axios.post.mockResolvedValue({ data: { id: 50, name: 'Sugar', uom: 'Bag', qty_per_uom: 1, base_unit_name: 'kg' } })
        const w = open()
        state(w).newItemIsRawMaterial[0] = true
        await state(w).createItem('Sugar', 0)
        expect(axios.post.mock.calls[0][0]).toBe('/app.items.store')
        expect(axios.post.mock.calls[0][1]).toEqual({ name: 'Sugar', type: 'raw_material' })
        expect(state(w).form.lines[0].item_id).toBe(50)
    })

    test('otherwise it is created as a trading item', async () => {
        axios.post.mockResolvedValue({ data: { id: 51, name: 'Juice' } })
        const w = open()
        await state(w).createItem('Juice', 0)
        expect(axios.post.mock.calls[0][1]).toEqual({ name: 'Juice', type: 'trading' })
    })
})

describe('saving', () => {
    test('Record purchase sends supplier, date and the filled lines only', async () => {
        const w = open()
        Object.assign(state(w).form, { vendor_id: 1, date: '2026-12-02' })
        setLines(w, [line({ qty: 4 }), line({ item_id: null }), line({ item_id: 2, qty: 0 })])
        await saveButton(w).trigger('click')
        expect(saved[0].method).toBe('post')
        expect(saved[0].url).toBe('/app.inventory-purchases.store')
        expect(saved[0].data).toMatchObject({ vendor_id: 1, date: '2026-12-02', mode: 'now', method: 'cash' })
        expect(saved[0].data.lines).toHaveLength(1)
        expect(saved[0].data.lines[0]).toMatchObject({ item_id: 1, qty: 4 })
    })

    test('a negative quantity (a correction) is kept', async () => {
        const w = open()
        Object.assign(state(w).form, { vendor_id: 1 })
        setLines(w, [line({ qty: -2 })])
        await saveButton(w).trigger('click')
        expect(saved[0].data.lines).toHaveLength(1)
    })

    test('starts paid now, dated today', () => {
        const w = open()
        expect(state(w).form).toMatchObject({ mode: 'now', method: 'cash', date: todayIso() })
    })

    test('form empties after success', async () => {
        const w = open()
        Object.assign(state(w).form, { vendor_id: 1 })
        await saveButton(w).trigger('click')
        saved[0].options.onSuccess()
        expect(state(w).form.vendor_id).toBeNull()
        expect(state(w).form.lines).toHaveLength(1)
    })

    test('instalments: last one absorbs rounding; dates counted from the purchase date', () => {
        const w = open()
        setLines(w, [line({ qty: 1, unit_price: 100 })])
        Object.assign(state(w).form, { mode: 'installment', installment_count: 3, installment_interval_days: 15, date: '2026-12-01' })
        const s = state(w).installmentSchedule
        expect(s.map((r) => r.amount)).toEqual([33.33, 33.33, 33.34])
        expect(s[1].due_date).toBe(addDaysIso('2026-12-01', 30))
    })

    test('errors: line problems and general problems are shown separately', async () => {
        const w = open()
        state(w).form.setError('lines.0.qty', 'Quantity is wrong.')
        state(w).form.setError('lines.1.qty', 'Quantity is wrong.')
        state(w).form.setError('vendor_id', 'Choose a supplier.')
        state(w).form.setError('payment_channel_id', 'Choose a bank.')
        await flushPromises()
        expect(state(w).lineErrors).toEqual(['Quantity is wrong.'])
        expect(state(w).otherErrors).toEqual(['Choose a bank.'])
        expect(w.text()).toContain('Choose a supplier.')
    })

    test('adding a supplier or bank on the spot selects it; renaming updates the list', async () => {
        axios.post.mockResolvedValueOnce({ data: { id: 8, name: 'New' } }).mockResolvedValueOnce({ data: { id: 9, name: 'CIB' } })
        axios.patch.mockResolvedValue({ data: { id: 1, name: 'Drinks Renamed' } })
        const w = open()
        await state(w).createVendor('New')
        await state(w).createChannel('CIB')
        expect(state(w).form.vendor_id).toBe(8)
        expect(state(w).form.payment_channel_id).toBe(9)
        state(w).form.vendor_id = 1
        await flushPromises()
        await state(w).saveRenameVendor('Drinks Renamed')
        expect(axios.patch.mock.calls[0][0]).toBe('/app.vendors.update/1')
        expect(state(w).vendorList.find((v) => v.id === 1).name).toBe('Drinks Renamed')
    })
})

describe('correcting, returning and deleting', () => {
    test('Edit loads the lines; saving sends only supplier, date, lines and due date', async () => {
        const w = open([purchase()])
        await btn(w, 'Edit').trigger('click')
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 1, qty: 10, vat_rate: 0 })
        await saveButton(w).trigger('click')
        expect(saved[0].method).toBe('put')
        expect(saved[0].url).toBe('/app.inventory-purchases.update/6')
        expect(Object.keys(saved[0].data).sort()).toEqual(['date', 'due_date', 'lines', 'vendor_id'])
    })

    test('when something was paid it asks first, then saves', async () => {
        const w = open([purchase({ paid_amount: 400 })])
        await btn(w, 'Edit').trigger('click')
        await saveButton(w).trigger('click')
        expect(saved).toHaveLength(0)
        expect(w.find('.confirm-dialog__message').text()).toContain('EGP 600.00')
        await w.find('.confirm-dialog .btn-primary').trigger('click')
        expect(saved).toHaveLength(1)
    })

    test('delete asks, then deletes', async () => {
        const w = open([purchase()])
        await btn(w, 'Delete').trigger('click')
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledWith('/app.inventory-purchases.destroy/6', { preserveScroll: true })
    })

    test('only the company admin sees Delete', () => {
        signedIn({ role: 'accountant', currency: 'EGP', businessTypes: ['trading'] })
        expect(btn(open([purchase()]), 'Delete')).toBeUndefined()
    })

    test('the return button shows only while something is left to return', () => {
        expect(btn(open([purchase()]), 'Apply quantity return')).toBeDefined()
        const fullyReturned = purchase({ lines: [{ ...purchase().lines[0], returned_qty: 10 }] })
        expect(btn(open([fullyReturned]), 'Apply quantity return')).toBeUndefined()
        expect(btn(open([purchase({ is_opening_balance: true })]), 'Apply quantity return')).toBeUndefined()
    })

    test('Apply quantity return opens the return window for that purchase', async () => {
        const w = open([purchase()])
        await btn(w, 'Apply quantity return').trigger('click')
        expect(state(w).showReturn).toBe(true)
        expect(state(w).returnPurchase.id).toBe(6)
    })

    test('a purchase with returns cannot be edited or deleted', () => {
        const w = open([purchase({ returns: [{ id: 1, date: '2026-12-01', amount: 100, refund_amount: 0, refund_method: null }] })])
        expect(btn(w, 'Edit').attributes('disabled')).toBeDefined()
        expect(btn(w, 'Delete').attributes('disabled')).toBeDefined()
    })

    test('a return row says whether the money came back or stayed as credit', () => {
        const refunded = purchase({ returns: [{ id: 1, date: '2026-12-01', amount: 100, refund_amount: 100, refund_method: 'cash' }] })
        const credit = purchase({ returns: [{ id: 2, date: '2026-12-01', amount: 100, refund_amount: 100, refund_method: 'credit' }] })
        expect(open([refunded]).find('.return-row').text()).toContain('refunded')
        expect(open([credit]).find('.return-row').text()).toContain('kept as credit')
    })

    test('a return can be deleted after confirming', async () => {
        const w = open([purchase({ returns: [{ id: 2, date: '2026-12-01', amount: 100, refund_amount: 0, refund_method: null }] })])
        await w.find('.return-row button').trigger('click')
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledWith('/app.purchase-returns.destroy/2', { preserveScroll: true })
    })
})
