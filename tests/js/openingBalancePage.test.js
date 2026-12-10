// ══════════════════════════════════════════════════════════════════
//  openingBalancePage.test.js — Settings › Opening balance
//
//  The one-time entry of what the business had on day one: cash,
//  bank, customers owing, suppliers owed, stock, equipment. Posted
//  view is read-only; reset (admin) asks first.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/Settings/OpeningBalance.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' } }
const header = (over = {}) => ({ status: 'draft', opening_date: '2026-01-01', cash_amount: 0, bank_amount: 0, ...over })
const lists = {
    customers: [{ id: 1, name: 'Salma' }], vendors: [{ id: 2, name: 'Drinks Co' }],
    items: [{ id: 3, name: 'Cola', qty_per_uom: 24, base_unit_name: 'can', uom: 'Carton' }, { id: 4, name: 'Pen', qty_per_uom: 1, base_unit_name: 'pc' }],
    equipmentCategories: [{ id: 5, name: 'Machines' }],
}
const open = (over = {}) => openPage(Page, { header: header(), lines: null, canManage: true, ...lists, ...over }, layout)
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => {
    window.scrollTo = vi.fn()
    saved.length = 0; router.delete.mockReset(); axios.post.mockReset()
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
})

describe('entering', () => {
    test('starts with one empty row in each section, on the date from the server', () => {
        const f = state(open()).form
        expect(f.opening_date).toBe('2026-01-01')
        for (const k of ['customers', 'suppliers', 'inventory', 'equipment']) expect(f[k]).toHaveLength(1)
        expect(f.cash_amount).toBeNull()
    })

    test('someone who cannot manage sees only a notice and no form fields', () => {
        const w = open({ canManage: false })
        expect(w.find('.empty').exists()).toBe(true)
        expect(w.find('input[type=date]').exists()).toBe(false)
    })

    test('rows can be added, and removed but never below one', () => {
        const w = open()
        const f = state(w).form
        state(w).addRow(f.customers, { customer_id: null, amount: null })
        expect(f.customers).toHaveLength(2)
        state(w).removeRow(f.customers, 1)
        state(w).removeRow(f.customers, 0)
        expect(f.customers).toHaveLength(1)
    })

    test('the add and remove buttons work on the screen', async () => {
        const w = open()
        await btn(w, '+ Add customer').trigger('click')
        expect(state(w).form.customers).toHaveLength(2)
        await w.findAll('.ob-row-remove')[0].trigger('click')
        expect(state(w).form.customers).toHaveLength(1)
        await w.findAll('.ob-row-remove')[0].trigger('click')
        expect(state(w).form.customers).toHaveLength(1)
    })

    test('stock value is quantity times price, per line and in total', () => {
        const w = open()
        state(w).form.inventory = [{ item_id: 3, qty: 10, unit_price: 12.5 }, { item_id: 4, qty: 3, unit_price: 2.333 }]
        expect(state(w).inventoryLineTotal(state(w).form.inventory[0])).toBe(125)
        expect(state(w).inventoryTotal).toBe(132)
    })

    test('a packaged item shows its "pieces per unit" hint; a single-piece item does not', () => {
        const w = open()
        expect(state(w).packagedItem({ item_id: 3 })).toMatchObject({ id: 3 })
        expect(state(w).packagedItem({ item_id: 4 })).toBeNull()
        expect(state(w).packagedItem({ item_id: null })).toBeNull()
    })

    test('moving the opening date earlier pulls later equipment dates back to it', async () => {
        const w = open()
        state(w).form.equipment = [{ name: 'Drill', category_id: 5, amount: 100, date: '2026-01-01', accumulated_depreciation: null }, { name: 'Saw', category_id: 5, amount: 50, date: '2025-06-01', accumulated_depreciation: null }]
        state(w).form.opening_date = '2025-12-31'
        await flushPromises()
        expect(state(w).form.equipment[0].date).toBe('2025-12-31')
        expect(state(w).form.equipment[1].date).toBe('2025-06-01')
    })

    test('Save sends everything to the server', async () => {
        const w = open()
        Object.assign(state(w).form, { cash_amount: 5000, bank_amount: 20000 })
        state(w).form.customers = [{ customer_id: 1, amount: 700 }]
        await w.find('form').trigger('submit')
        expect(saved[0]).toMatchObject({ method: 'post', url: '/app.opening-balance.store' })
        expect(saved[0].data).toMatchObject({ opening_date: '2026-01-01', cash_amount: 5000, bank_amount: 20000, customers: [{ customer_id: 1, amount: 700 }] })
    })

    test('every server problem is listed once', async () => {
        const w = open()
        state(w).form.setError('cash_amount', 'Cash is negative.')
        state(w).form.setError('bank_amount', 'Cash is negative.')
        state(w).form.setError('opening_date', 'Date missing.')
        await flushPromises()
        expect(state(w).formErrors).toEqual(['Cash is negative.', 'Date missing.'])
        expect(w.find('.ob-errors').text()).toContain('Date missing.')
    })

    test('a new customer, supplier or item can be added on the spot', async () => {
        axios.post
            .mockResolvedValueOnce({ data: { id: 11, name: 'New C' } })
            .mockResolvedValueOnce({ data: { id: 12, name: 'New V' } })
            .mockResolvedValueOnce({ data: { id: 13, name: 'New I' } })
        const w = open()
        const row = { customer_id: null }
        await state(w).quickAdd('customer', 'New C', { value: state(w).customerList }, 'app.customers.store', (id) => { row.customer_id = id })
        await state(w).quickAdd('vendor', 'New V', { value: state(w).vendorList }, 'app.vendors.store', () => {})
        await state(w).quickAdd('item', 'New I', { value: state(w).itemList }, 'app.items.store', () => {}, { type: 'raw_material' })
        expect(row.customer_id).toBe(11)
        expect(axios.post.mock.calls[2][1]).toEqual({ name: 'New I', type: 'raw_material' })
        expect(state(w).itemList.map((i) => i.id)).toContain(13)
    })
})

describe('after posting', () => {
    const posted = (over = {}) => open({
        header: header({ status: 'posted', cash_amount: 5000, bank_amount: 20000 }),
        lines: { customers: [{ name: 'Salma', amount: 700 }], suppliers: [], inventory: [], equipment: [] }, ...over,
    })

    test('shows the saved cash and bank, a notice, and no form', () => {
        const w = posted()
        const text = w.text()
        expect(text).toContain('EGP 5,000.00')
        expect(text).toContain('EGP 20,000.00')
        expect(w.find('form').exists()).toBe(false)
    })

    test('only sections that have lines are shown', () => {
        expect(posted().findAll('.ob-section')).toHaveLength(2) // cash/bank + customers
    })

    test('Reset asks first, then deletes', async () => {
        const w = posted()
        await btn(w, 'Clear and redo').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledWith('/app.opening-balance.reset', { preserveScroll: true })
    })

    test('cancelling the question deletes nothing', async () => {
        const w = posted()
        await btn(w, 'Clear and redo').trigger('click')
        await w.find('.confirm-dialog .btn-ghost').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
    })

    test('someone who cannot manage has no Reset button', () => {
        expect(btn(posted({ canManage: false }), 'Clear and redo')).toBeUndefined()
    })
})
