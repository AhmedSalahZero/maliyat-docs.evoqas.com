// ══════════════════════════════════════════════════════════════════
//  lookupsPage.test.js — Customers / Suppliers / Owners / Items lists
//  and Categories: adding, correcting, the unit-change question,
//  Excel import and template download.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(async () => ({ status: 204, data: null })), post: vi.fn(), patch: vi.fn() } }))

import Page from '@/Pages/App/Lookups/Index.vue'
import { useAuthStore } from '@/stores/useAuthStore.js'

const layout = { AppLayout: { template: '<div><slot /></div>' }, ImportExcelDialog: true }
const paged = (data = []) => ({ data, links: [] })
const open = (tab, rows = [], categories = []) => openPage(Page, { tab, rows: paged(rows), categories: paged(categories) }, layout)
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => { saved.length = 0; signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] }) })

describe('tabs', () => {
    test('four tabs, the current one highlighted', () => {
        const w = open('vendors')
        const tabs = w.findAll('.lookup-tab, a[class*="lookup-tab"]')
        expect(tabs.length).toBe(4)
        expect(w.findAll('.lookup-tab--active')).toHaveLength(1)
    })

    test('the right columns for each tab', () => {
        expect(open('customers').text()).toContain('Phone')
        expect(open('owners').text()).not.toContain('Phone')
        expect(state(open('customers')).columnCount).toBe(3)
        expect(state(open('owners')).columnCount).toBe(2)
        expect(state(open('items')).columnCount).toBe(3)
    })

    test('items show one more column for a production business', () => {
        signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['production'] })
        expect(state(open('items')).columnCount).toBe(4)
    })

    test('the template download link carries the tab and the screen language', () => {
        const w = open('customers')
        const link = w.find('a[download]')
        expect(link.attributes('href')).toBe('/app.imports.template?entity=customers&lang=en')
        useAuthStore().locale = 'ar'
        return w.vm.$nextTick().then(() => {
            expect(w.find('a[download]').attributes('href')).toBe('/app.imports.template?entity=customers&lang=ar')
        })
    })

    test('the Import from Excel button opens the import window for this tab', async () => {
        const w = open('vendors')
        const importBtn = w.findAll('button').find((b) => /import/i.test(b.text()))
        await importBtn.trigger('click')
        expect(state(w).importOpen).toBe(true)
    })
})

describe('adding', () => {
    test('a customer is sent with name and phone (blank phone becomes null)', () => {
        const w = open('customers')
        state(w).startAddNew()
        Object.assign(state(w).createForm, { name: 'Salma' })
        state(w).createRow()
        expect(saved[0]).toMatchObject({ method: 'post', url: '/app.customers.store', data: { name: 'Salma', phone: null } })
        saved[0].options.onSuccess()
        expect(state(w).addingNew).toBe(false)
    })

    test('a supplier is sent with name and type', () => {
        const w = open('vendors')
        state(w).startAddNew()
        Object.assign(state(w).createForm, { name: 'Drinks Co' })
        state(w).createRow()
        expect(saved[0]).toMatchObject({ url: '/app.vendors.store', data: { name: 'Drinks Co', type: 'vendor' } })
    })

    test('an owner is sent with the name only', () => {
        const w = open('owners')
        state(w).startAddNew()
        Object.assign(state(w).createForm, { name: 'Karim', phone: 'ignored' })
        state(w).createRow()
        expect(saved[0]).toMatchObject({ url: '/app.owners.store', data: { name: 'Karim' } })
    })

    test('an item is sent with its units and starts as a trading item', () => {
        const w = open('items')
        state(w).startAddNew()
        expect(state(w).createForm.type).toBe('trading')
        Object.assign(state(w).createForm, { name: 'Cola', uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can' })
        state(w).createRow()
        expect(saved[0]).toMatchObject({ url: '/app.items.store', data: { name: 'Cola', type: 'trading', uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can' } })
    })

    test('Cancel closes and clears', () => {
        const w = open('customers')
        state(w).startAddNew()
        state(w).createForm.name = 'x'
        state(w).cancelAddNew()
        expect(state(w).addingNew).toBe(false)
        expect(state(w).createForm.name).toBe('')
    })
})

describe('correcting', () => {
    test('Edit on a customer sends name and phone by PATCH', async () => {
        const w = open('customers', [{ id: 4, name: 'Salma', phone: '0100' }])
        await btn(w, 'Edit').trigger('click')
        expect(state(w).editingId).toBe(4)
        expect(state(w).form).toMatchObject({ name: 'Salma', phone: '0100' })
        state(w).form.name = 'Salma A'
        state(w).save()
        expect(saved[0]).toMatchObject({ method: 'patch', url: '/app.customers.update/4', data: { name: 'Salma A', phone: '0100' } })
        saved[0].options.onSuccess()
        expect(state(w).editingId).toBeNull()
    })

    test('a supplier or owner is corrected by name only', () => {
        for (const [tab, url] of [['vendors', '/app.vendors.update/5'], ['owners', '/app.owners.update/5']]) {
            saved.length = 0
            const w = open(tab, [{ id: 5, name: 'A', type: 'vendor' }])
            state(w).startEdit({ id: 5, name: 'A' })
            state(w).save()
            expect(saved[0].url).toBe(url)
            expect(saved[0].data).toEqual({ name: 'A' })
        }
    })

    test('changing only the item name saves straight away', () => {
        const w = open('items', [{ id: 6, name: 'Cola', type: 'trading', uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can' }])
        state(w).startEdit({ id: 6, name: 'Cola', type: 'trading', uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can' })
        state(w).form.name = 'Cola Zero'
        state(w).save()
        expect(state(w).unitChangeConfirmOpen).toBe(false)
        expect(saved[0].data).toMatchObject({ name: 'Cola Zero', qty_per_uom: 24, confirm_unit_change: false })
    })

    test('changing pieces-per-unit asks first and only then sends, with the confirmation flag', () => {
        const w = open('items')
        state(w).startEdit({ id: 6, name: 'Cola', type: 'trading', uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can' })
        state(w).form.qty_per_uom = 12
        state(w).save()
        expect(saved).toHaveLength(0)
        expect(state(w).unitChangeConfirmOpen).toBe(true)
        state(w).sendSave(true)
        expect(saved[0].data).toMatchObject({ qty_per_uom: 12, confirm_unit_change: true })
    })

    test('cancel edit clears the form', () => {
        const w = open('customers')
        state(w).startEdit({ id: 4, name: 'Salma', phone: '1' })
        state(w).cancelEdit()
        expect(state(w).editingId).toBeNull()
        expect(state(w).form.name).toBe('')
    })

    test('switching tab closes any open editing', async () => {
        const w = open('customers')
        state(w).startEdit({ id: 4, name: 'Salma' })
        state(w).startAddNew()
        await w.setProps({ tab: 'vendors' })
        expect(state(w).editingId).toBeNull()
        expect(state(w).addingNew).toBe(false)
    })

    test('unit summary reads naturally', () => {
        const w = open('items')
        expect(state(w).unitSummary({ uom: 'Carton', qty_per_uom: 24, base_unit_name: 'can' })).toBe('1 Carton = 24 can')
        expect(state(w).unitSummary({ uom: 'Kg', qty_per_uom: 1, base_unit_name: 'kg' })).toBe('kg')
        expect(state(w).unitSummary({})).toBe('—')
    })
})

describe('categories', () => {
    test('add sends name and kind expense', () => {
        const w = open('customers', [], [{ id: 1, name: 'Rent' }])
        state(w).startAddCategory()
        state(w).createCategoryForm.name = 'Fuel'
        state(w).createCategory()
        expect(saved[0]).toMatchObject({ method: 'post', url: '/app.categories.store', data: { name: 'Fuel', kind: 'expense' } })
        saved[0].options.onSuccess()
        expect(state(w).addingCategory).toBe(false)
    })

    test('rename sends PATCH to that category', () => {
        const w = open('customers', [], [{ id: 1, name: 'Rent' }])
        state(w).startCategoryEdit({ id: 1, name: 'Rent' })
        state(w).categoryForm.name = 'Office rent'
        state(w).saveCategory()
        expect(saved[0]).toMatchObject({ method: 'patch', url: '/app.categories.update/1', data: { name: 'Office rent' } })
        saved[0].options.onSuccess()
        expect(state(w).editingCategoryId).toBeNull()
    })

    test('cancel rename and cancel add clear their forms', () => {
        const w = open('customers', [], [{ id: 1, name: 'Rent' }])
        state(w).startCategoryEdit({ id: 1, name: 'Rent' })
        state(w).cancelCategoryEdit()
        expect(state(w).categoryForm.name).toBe('')
        state(w).startAddCategory()
        state(w).createCategoryForm.name = 'x'
        state(w).cancelAddCategory()
        expect(state(w).createCategoryForm.name).toBe('')
    })
})
