// ══════════════════════════════════════════════════════════════════
//  productionOrdersPage.test.js — making products from raw materials
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso } from '@/Utils/date.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/ProductionOrders/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' } }
const order = (over = {}) => ({
    id: 3, item_id: 10, item: 'Chair', qty_produced: 20, base_unit_name: 'pcs', date: '2026-12-01',
    unit_cost: 52.5, material_cost: 800, labor_cost: 250, other_cost_total: 0, total_cost: 1050,
    materials: [{ item_id: 20, qty: 40 }, { item_id: 21, qty: 5 }], ...over,
})
const open = (rows = []) => openPage(Page, {
    products: [{ id: 10, name: 'Chair' }], rawMaterials: [{ id: 20, name: 'Wood' }, { id: 21, name: 'Nails' }],
    orders: { data: rows, links: [] },
}, layout)
const saveButton = (w) => w.findAll('.submit-row button').at(-1)
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => {
    window.scrollTo = vi.fn()
    saved.length = 0
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['production'] })
    router.delete.mockReset(); axios.post.mockReset()
})

describe('recording production', () => {
    test('starts with one empty material line, dated today', () => {
        const w = open()
        expect(state(w).form.materials).toHaveLength(1)
        expect(state(w).form.date).toBe(todayIso())
        expect(saveButton(w).text()).toBe('Record production')
    })

    test('Record production sends product, quantity, materials and labour', async () => {
        const w = open()
        Object.assign(state(w).form, { item_id: 10, qty_produced: 20, labor_cost: 250 })
        state(w).form.materials = [{ item_id: 20, qty: 40 }]
        await saveButton(w).trigger('click')
        expect(saved[0].method).toBe('post')
        expect(saved[0].url).toBe('/app.production-orders.store')
        expect(saved[0].data).toMatchObject({ item_id: 10, qty_produced: 20, labor_cost: 250, materials: [{ item_id: 20, qty: 40 }] })
    })

    test('empty and zero-quantity material lines are dropped before sending', async () => {
        const w = open()
        Object.assign(state(w).form, { item_id: 10, qty_produced: 5 })
        state(w).form.materials = [{ item_id: 20, qty: 3 }, { item_id: null, qty: 7 }, { item_id: 21, qty: 0 }, { item_id: null, qty: null }]
        await saveButton(w).trigger('click')
        expect(saved[0].data.materials).toEqual([{ item_id: 20, qty: 3 }])
    })

    test('material lines can be added and removed but never below one', () => {
        const w = open()
        state(w).addMaterialLine()
        expect(state(w).form.materials).toHaveLength(2)
        state(w).removeMaterialLine(1)
        state(w).removeMaterialLine(0)
        expect(state(w).form.materials).toHaveLength(1)
    })

    test('the add-material button adds a row', async () => {
        const w = open()
        await w.find('.addline-btn').trigger('click')
        expect(state(w).form.materials).toHaveLength(2)
    })

    test('form empties after success', async () => {
        const w = open()
        Object.assign(state(w).form, { item_id: 10, qty_produced: 5 })
        await saveButton(w).trigger('click')
        saved[0].options.onSuccess()
        expect(state(w).form.item_id).toBeNull()
        expect(state(w).form.qty_produced).toBeNull()
    })

    test('a new product can be created on the spot and selected', async () => {
        axios.post.mockResolvedValue({ data: { id: 30, name: 'Table' } })
        const w = open()
        await state(w).createProduct('Table')
        expect(axios.post.mock.calls[0][0]).toBe('/app.items.store')
        expect(axios.post.mock.calls[0][1]).toEqual({ name: 'Table', type: 'product' })
        expect(state(w).form.item_id).toBe(30)
    })

    test('material problems from the server are collected without repeats', () => {
        const w = open()
        state(w).form.setError('materials.0.qty', 'Not enough stock of Wood.')
        state(w).form.setError('materials.1.qty', 'Not enough stock of Wood.')
        state(w).form.setError('qty_produced', 'Other')
        expect(state(w).materialErrors).toEqual(['Not enough stock of Wood.'])
    })
})

describe('the list', () => {
    test('shows product, quantity, costs and total', () => {
        const text = open([order()]).find('.settle-item').text()
        for (const part of ['Chair', '20 pcs', 'EGP 52.50', 'EGP 800.00', 'EGP 250.00', 'EGP 1,050.00']) expect(text).toContain(part)
    })

    test('"other costs" only appears for an old run that had some', () => {
        expect(open([order()]).find('.settle-item').text()).not.toContain('Other costs')
        expect(open([order({ other_cost_total: 40 })]).find('.settle-item').text()).toContain('EGP 40.00')
    })

    test('Edit loads the run, and Save changes sends PUT', async () => {
        const w = open([order()])
        await btn(w, 'Edit').trigger('click')
        expect(state(w).form).toMatchObject({ item_id: 10, qty_produced: 20, labor_cost: 250, date: '2026-12-01' })
        expect(state(w).form.materials).toEqual([{ item_id: 20, qty: 40 }, { item_id: 21, qty: 5 }])
        expect(saveButton(w).text()).toBe('Save changes')
        await saveButton(w).trigger('click')
        expect(saved[0].method).toBe('put')
        expect(saved[0].url).toBe('/app.production-orders.update/3')
        saved[0].options.onSuccess()
        expect(state(w).editingOrder).toBeNull()
    })

    test('Cancel leaves edit mode', async () => {
        const w = open([order()])
        await btn(w, 'Edit').trigger('click')
        await btn(w, 'Cancel edit')?.trigger('click') ?? state(w).cancelEdit()
        expect(state(w).editingOrder).toBeNull()
        expect(state(w).form.item_id).toBeNull()
    })

    test('delete asks, then deletes', async () => {
        const w = open([order()])
        await btn(w, 'Delete').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledWith('/app.production-orders.destroy/3', { preserveScroll: true })
    })

    test('only the company admin sees Delete', () => {
        signedIn({ role: 'accountant', currency: 'EGP', businessTypes: ['production'] })
        expect(btn(open([order()]), 'Delete')).toBeUndefined()
    })
})
