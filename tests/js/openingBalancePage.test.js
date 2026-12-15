// ══════════════════════════════════════════════════════════════════
//  openingBalancePage.test.js — Settings › Opening balance
//
//  The entry of what the business had on day one: cash, bank,
//  customers owing, suppliers owed, stock, equipment. Once posted, an
//  admin corrects, adds or deletes one line at a time while the six
//  months after the company was created last.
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
    equipmentCategories: [{ id: 5, name: 'Machines', useful_life_years: 10 }, { id: 6, name: 'Vans', useful_life_years: 5 }, { id: 7, name: 'Tools', useful_life_years: 10 }],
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
        lines: { customers: [{ id: 7, customer_id: 1, customer_name: 'Salma', amount: 700, paid: 0 }], suppliers: [], inventory: [], equipment: [] },
        lastDay: '2027-06-14', windowOpen: true,
        ...over,
    })

    test('shows the saved cash and bank, the last day, and no form until a line is opened', () => {
        const w = posted()
        const text = w.text()
        expect(text).toContain('EGP 5,000.00')
        expect(text).toContain('EGP 20,000.00')
        expect(w.find('.ob-window').text()).toContain('until 14 Jun 2027')
        expect(w.find('form').exists()).toBe(false)
    })

    test('an admin sees every section, to add lines; others only those with lines', () => {
        expect(posted().findAll('.ob-section').filter((c) => c.isVisible())).toHaveLength(5)
        expect(posted({ canManage: false }).findAll('.ob-section').filter((c) => c.isVisible())).toHaveLength(2)
    })

    test('Edit opens the line with its values and Save sends only that line', async () => {
        const w = posted()
        await w.find('.ob-line .btn-ghost').trigger('click')
        expect(state(w).lineForm.amount).toBe(700)
        state(w).lineForm.amount = 650
        await w.find('.ob-modal form').trigger('submit')
        expect(saved.at(-1)).toMatchObject({ method: 'put', url: '/app.opening-balance.lines.update?kind=customers&id=7', data: { customer_id: 1, amount: 650 } })
    })

    test('Add opens an empty line and posts it', async () => {
        const w = posted()
        await btn(w, '+ Add supplier').trigger('click')
        Object.assign(state(w).lineForm, { vendor_id: 2, amount: 300 })
        await w.find('.ob-modal form').trigger('submit')
        expect(saved.at(-1)).toMatchObject({ method: 'post', url: '/app.opening-balance.lines.store?kind=suppliers', data: { vendor_id: 2, amount: 300 } })
    })

    test('cash and bank are corrected together', async () => {
        const w = posted()
        await w.find('.ob-section-head .btn-ghost').trigger('click')
        expect(state(w).lineForm).toMatchObject({ cash_amount: 5000, bank_amount: 20000 })
        await w.find('.ob-modal form').trigger('submit')
        expect(saved.at(-1)).toMatchObject({ method: 'put', url: '/app.opening-balance.cash-bank' })
    })

    test('a customer who already paid keeps the name; only the amount can change', async () => {
        const w = posted({ lines: { customers: [{ id: 7, customer_id: 1, customer_name: 'Salma', amount: 700, paid: 200 }], suppliers: [], inventory: [], equipment: [] } })
        await w.find('.ob-line .btn-ghost').trigger('click')
        expect(w.find('.ob-modal').text()).toContain('Already paid: EGP 200.00')
        expect(w.find('.ob-modal .combo').exists()).toBe(false)
    })

    test('a paid customer: the payments are listed in the Edit window, outside the line form', async () => {
        const payments = [{ id: 31, date: '2026-02-01', amount: 200, method: 'cash', payment_channel_id: null }]
        const w = posted({ lines: { customers: [{ id: 7, customer_id: 1, customer_name: 'Salma', amount: 700, paid: 200, payments }], suppliers: [], inventory: [], equipment: [] } })
        await w.find('.ob-line .btn-ghost').trigger('click')
        const panel = w.find('.ob-modal .edit-payments')
        expect(panel.exists()).toBe(true)
        expect(panel.text()).toContain('EGP 200.00')
        expect(w.find('.ob-modal form .edit-payments').exists()).toBe(false)
    })

    test('once the payment is removed and the page reloads, the name can be changed again', async () => {
        const paidRow = { id: 7, customer_id: 1, customer_name: 'Salma', amount: 700, paid: 200, payments: [{ id: 31, date: '2026-02-01', amount: 200, method: 'cash' }] }
        const w = posted({ lines: { customers: [paidRow], suppliers: [], inventory: [], equipment: [] } })
        await w.find('.ob-line .btn-ghost').trigger('click')
        expect(w.find('.ob-modal form select').exists()).toBe(false)
        await w.setProps({ lines: { customers: [{ ...paidRow, paid: 0, payments: [] }], suppliers: [], inventory: [], equipment: [] } })
        expect(w.find('.ob-modal form select').exists()).toBe(true)
        expect(w.find('.ob-modal .edit-payments').exists()).toBe(false)
    })

    test('a refused quick add does not leave the picker locked for the next line', async () => {
        axios.post.mockRejectedValueOnce({ response: { status: 422, data: { errors: { name: ['taken'] } } } })
        const w = posted()
        await btn(w, '+ Add customer').trigger('click')
        await w.findComponent({ name: 'ComboSelect' }).vm.$emit('create', 'Salma')
        await flushPromises()
        expect(state(w).creatingCustomer).toBe(null)
    })

    test('a second Delete while the first is still running sends nothing', async () => {
        const w = posted()
        await w.find('.ob-delete').trigger('click')
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        await w.find('.ob-delete').trigger('click')
        expect(w.find('.ob-delete').attributes('disabled')).toBeDefined()
        expect(router.delete).toHaveBeenCalledTimes(1)
        router.delete.mock.calls[0][1].onFinish()
        await w.vm.$nextTick()
        expect(w.find('.ob-delete').attributes('disabled')).toBeUndefined()
    })

    test('Delete asks first, then deletes that line', async () => {
        const w = posted()
        await w.find('.ob-delete').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledWith('/app.opening-balance.lines.destroy?kind=customers&id=7', expect.objectContaining({ preserveScroll: true }))
    })

    test('cancelling the question deletes nothing', async () => {
        const w = posted()
        await w.find('.ob-delete').trigger('click')
        await w.find('.confirm-dialog .btn-ghost').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
    })

    test('someone who cannot manage has no Edit or Delete', () => {
        const w = posted({ canManage: false })
        expect(w.find('.ob-line-actions').exists()).toBe(false)
        expect(btn(w, 'Edit')).toBeUndefined()
    })

    const paidLines = () => ({ customers: [{ id: 7, customer_id: 1, customer_name: 'Salma', amount: 700, paid: 200, payments: [{ id: 31, date: '2026-02-01', amount: 200, method: 'cash', payment_channel_id: null }] }], suppliers: [], inventory: [], equipment: [] })

    test.each([
        ['an employee', { canManage: false }],
        ['the admin after the six months', { windowOpen: false }],
    ])('%s can still open the payments of a paid line, without its figures', async (_, over) => {
        const w = posted({ lines: paidLines(), ...over })
        await w.find('.ob-line .ob-payments-btn').trigger('click')
        expect(w.find('.ob-modal .edit-payments').text()).toContain('EGP 200.00')
        expect(w.find('.ob-modal form').exists()).toBe(false)
        expect(w.find('.ob-modal button[type=submit]').exists()).toBe(false)
    })

    test('no separate Payments button while the line itself can be edited, nor for an unpaid line', () => {
        expect(posted({ lines: paidLines() }).find('.ob-payments-btn').exists()).toBe(false)
        expect(posted({ canManage: false }).find('.ob-payments-btn').exists()).toBe(false)
    })

    test('a new purchase date or type empties the depreciation field, to be worked out again', async () => {
        const van = { id: 9, name: 'Van', category_id: 5, category_name: 'Machines', amount: 30000, date: '2024-01-01', accumulated_depreciation: 12000 }
        for (const change of [(f) => { f.date = '2024-06-01' }, (f) => { f.category_id = 6 }]) {
            const w = posted({ lines: { customers: [], suppliers: [], inventory: [], equipment: [van] } })
            await w.findAll('.ob-section').at(4).find('.ob-line .btn-ghost').trigger('click')
            expect(state(w).lineForm.accumulated_depreciation).toBe(12000)
            change(state(w).lineForm)
            await w.vm.$nextTick()
            expect(state(w).lineForm.accumulated_depreciation).toBe(null)
        }
    })

    test('a new type with the same useful life keeps the depreciation field', async () => {
        const van = { id: 9, name: 'Van', category_id: 5, category_name: 'Machines', amount: 30000, date: '2024-01-01', accumulated_depreciation: 12000 }
        const w = posted({ lines: { customers: [], suppliers: [], inventory: [], equipment: [van] } })
        await w.findAll('.ob-section').at(4).find('.ob-line .btn-ghost').trigger('click')
        state(w).lineForm.category_id = 7
        await w.vm.$nextTick()
        expect(state(w).lineForm.accumulated_depreciation).toBe(12000)
    })

    test('the Payments window closes once its last payment is removed', async () => {
        const w = posted({ lines: paidLines(), windowOpen: false })
        await w.find('.ob-line .ob-payments-btn').trigger('click')
        expect(w.find('.ob-modal').exists()).toBe(true)
        await w.setProps({ lines: { ...paidLines(), customers: [{ ...paidLines().customers[0], paid: 0, payments: [] }] } })
        expect(w.find('.ob-modal').exists()).toBe(false)
    })

    test('the cost alone keeps the depreciation field as it is', async () => {
        const van = { id: 9, name: 'Van', category_id: 5, category_name: 'Machines', amount: 30000, date: '2024-01-01', accumulated_depreciation: 12000 }
        const w = posted({ lines: { customers: [], suppliers: [], inventory: [], equipment: [van] } })
        await w.findAll('.ob-section').at(4).find('.ob-line .btn-ghost').trigger('click')
        state(w).lineForm.amount = 10000
        await w.vm.$nextTick()
        expect(state(w).lineForm.accumulated_depreciation).toBe(12000)
    })

    test('after the six months nothing can be changed', () => {
        const w = posted({ windowOpen: false })
        expect(w.find('.ob-line-actions').exists()).toBe(false)
        expect(btn(w, 'Edit')).toBeUndefined()
        expect(w.find('.ob-window--closed').text()).toContain('14 Jun 2027')
    })
})

describe('the first entry', () => {
    test('the date cannot be after the first thing recorded, and says so', () => {
        const w = open({ firstActivityDate: '2025-12-20', lastDay: '2027-06-14' })
        expect(w.find('input[type=date]').attributes('max')).toBe('2025-12-20')
        expect(w.text()).toContain('Must be 20 Dec 2025 or earlier')
    })

    test('after the six months the form is gone', () => {
        const w = open({ windowOpen: false, lastDay: '2026-06-14' })
        expect(w.find('input[type=date]').exists()).toBe(false)
    })
})
