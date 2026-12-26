// ══════════════════════════════════════════════════════════════════
//  reviewReport.test.js — the screen points of the client's review of
//  24 December 2026: pieces per carton, the reason of a refused save
//  beside the button, VAT and below-cost warnings, useful life, the
//  cash accounts table, All Entries and Arabic names of categories.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'
import { saved, openPage, state, signedIn, setPage } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { useAuthStore } from '@/stores/useAuthStore.js'
import Sales from '@/Pages/App/Sales/Index.vue'
import Purchases from '@/Pages/App/InventoryPurchases/Index.vue'
import Equipment from '@/Pages/App/EquipmentPurchases/Index.vue'
import Expenses from '@/Pages/App/Expenses/Index.vue'
import CashFlow from '@/Pages/App/Reports/CashFlow.vue'
import Ledger from '@/Pages/App/Reports/Ledger.vue'
import ProfitAndLoss from '@/Pages/App/Reports/ProfitAndLoss.vue'
import Dashboard from '@/Pages/App/Dashboard.vue'
import ReturnModal from '@/Components/App/ReturnModal.vue'
import PwaInstallBanner from '@/Components/PwaInstallBanner.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' }, EditPaymentsPanel: true, ReturnModal: true }
const page = (rows = []) => ({ data: rows, links: [] })
const items = [
    { id: 1, name: 'Shirt', uom: 'Carton', qty_per_uom: 10, base_unit_name: 'piece', average_cost: 50 },
    { id: 2, name: 'New item', uom: null, qty_per_uom: 1, base_unit_name: null, average_cost: null },
]
const channels = [{ id: 1, name: 'Bank Misr' }]
const sales = (over = {}) => openPage(Sales, {
    customers: [{ id: 1, name: 'Cash customer' }], items, paymentChannels: channels, salesChannels: [{ id: 5, name: 'Shop' }],
    defaultSalesChannelId: 5, cashCustomerId: 1, sales: page(), drafts: [], ...over,
}, layout)
const purchases = () => openPage(Purchases, { vendors: [], items, paymentChannels: channels, purchases: page() }, layout)
const furniture = { id: 2, name: 'Furniture', name_ar: 'أثاث', default_useful_life_years: 5 }
const machine = { id: 3, name: 'Machine', name_ar: 'ماكينة', default_useful_life_years: 10 }
const equipment = (rows = []) => openPage(Equipment, { vendors: [{ id: 1, name: 'IKEA' }], categories: [furniture, machine], paymentChannels: channels, purchases: page(rows) }, layout)
const setLine = (w, over) => Object.assign(state(w).form.lines[0], over)
const warnings = (w) => w.findAll('.line-warning').map((e) => e.text())
const arabic = async (w) => { useAuthStore().locale = 'ar'; await w.vm.$nextTick() }

beforeEach(() => {
    window.scrollTo = vi.fn()
    saved.length = 0
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
    axios.post.mockReset(); axios.patch.mockReset()
})

describe('1. adding an item from a purchase line', () => {
    test('keeps the unit, the pieces per carton and the price already typed', async () => {
        axios.post.mockResolvedValue({ data: { id: 9, name: 'Cap', uom: null, qty_per_uom: 1, base_unit_name: null } })
        const w = purchases()
        setLine(w, { qty: 10, uom: 'Box', qty_per_uom: 10, base_unit_name: 'piece', unit_price: 500 })
        await state(w).createItem('Cap', 0)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 9, qty: 10, uom: 'Box', qty_per_uom: 10, base_unit_name: 'piece', unit_price: 500 })
    })

    test('picking an existing item still brings its own unit', async () => {
        const w = purchases()
        state(w).onItemChange(0, 1)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 1, uom: 'Carton', qty_per_uom: 10 })
    })
})

describe('9. why a save was refused, beside the button', () => {
    test.each([['Sales', sales], ['Purchases', purchases]])('%s repeats the line problem above Save', async (_, open) => {
        const w = open()
        expect(w.find('.save-problems').exists()).toBe(false)
        state(w).form.errors['lines.0.qty'] = 'Only 2 pieces of Shirt were in stock.'
        await nextTick()
        const box = w.find('.save-problems')
        expect(box.text()).toBe('Only 2 pieces of Shirt were in stock.')
        expect(box.element.nextElementSibling.classList.contains('submit-row')).toBe(true)
    })
})

describe('9. on a phone, where the bottom bar can cover the message', () => {
    test.each([['Sales', sales, 'submitCreate'], ['Sales edit', sales, 'doSubmitEdit'], ['Purchases', purchases, 'submitCreate'], ['Purchases edit', purchases, 'doSubmitEdit']])('%s brings it to the middle of the screen', async (_, open, press) => {
        const scroll = vi.fn()
        Element.prototype.scrollIntoView = scroll
        const w = open()
        state(w)[press](1)
        expect(scroll).not.toHaveBeenCalled()
        state(w).form.errors['lines.0.qty'] = 'Only 2 pieces of Shirt were in stock.'
        saved[0].options.onError(state(w).form.errors)
        await nextTick(); await nextTick()
        expect(scroll).toHaveBeenCalledWith({ block: 'center', behavior: 'smooth' })
        expect(scroll.mock.contexts[0]).toBe(w.find('.save-problems').element)
    })
})

describe('12. VAT that is not 0 or 14', () => {
    test.each([['Sales', sales], ['Purchases', purchases]])('%s warns and does not stop the save', async (_, open) => {
        const w = open()
        for (const rate of [0, 14, '', null]) {
            setLine(w, { vat_rate: rate }); await nextTick()
            expect(warnings(w)).toEqual([])
        }
        setLine(w, { vat_rate: 41 }); await nextTick()
        expect(warnings(w)[0]).toContain('41%')
        expect(w.findAll('.submit-row button')[0].attributes('disabled')).toBeUndefined()
    })
})

describe('13. selling below cost', () => {
    test('warns under the line, per piece and before VAT', async () => {
        const w = sales()
        setLine(w, { item_id: 1, qty: 1, unit_price: 10, vat_rate: 14 }); await nextTick()
        expect(warnings(w)[0]).toContain('EGP 50.00')

        setLine(w, { unit_price: 50 }); await nextTick()
        expect(warnings(w)).toEqual([])
    })

    test('a carton price is compared per piece', async () => {
        const w = sales()
        setLine(w, { item_id: 1, qty: 1, qty_per_uom: 10, unit_price: 500 }); await nextTick()
        expect(warnings(w)).toEqual([])
        setLine(w, { unit_price: 499 }); await nextTick()
        expect(warnings(w)).toHaveLength(1)
    })

    test('says nothing without a price, a known cost or an item', async () => {
        const w = sales()
        for (const line of [{ item_id: 1, unit_price: null }, { item_id: 1, unit_price: '' }, { item_id: 2, unit_price: 1 }, { item_id: null, unit_price: 1 }]) {
            setLine(w, line); await nextTick()
            expect(warnings(w)).toEqual([])
        }
    })
})

describe('4. useful life', () => {
    test('starts from the category and shows the monthly depreciation', async () => {
        const w = equipment()
        expect(w.find('.useful-life').exists()).toBe(true)
        state(w).onCategoryChange(2)
        Object.assign(state(w).form, { qty: 1, unit_price: 12000 }); await nextTick()
        expect(state(w).form.useful_life_years).toBe(5)
        expect(w.find('.useful-life').text()).toContain('EGP 200.00')

        state(w).form.useful_life_years = 10; await nextTick()
        expect(w.find('.useful-life').text()).toContain('EGP 100.00')
        state(w).form.useful_life_years = null; await nextTick()
        expect(w.find('.useful-life').text()).not.toMatch(/Infinity|NaN|EGP/)
    })

    test('an edit starts from the life saved on the asset and sends it back', async () => {
        const row = { id: 4, vendor_id: 1, vendor: 'IKEA', category_id: 2, category: 'Furniture', category_ar: 'أثاث', name: 'Desk', date: '2026-01-10', qty: 1, unit_price: 12000, amount: 12000, useful_life_years: 8, paid_amount: 0, payments_count: 0, payments: [], due_date: null }
        const w = equipment([row])
        state(w).startEdit(row); await nextTick()
        expect(state(w).form.useful_life_years).toBe(8)
        state(w).submit()
        expect(saved[0].data.useful_life_years).toBe(8)

        state(w).onCategoryChange(3)
        expect(state(w).form.useful_life_years).toBe(10)
    })
})

describe('3. cash flow per account', () => {
    const by_account = [
        { account: 'cash', opening: 92074.1, in: 0, out: 0, transfers: 100000, closing: 192074.1 },
        { account: 'bank', opening: 389950, in: 0, out: 0, transfers: -100000, closing: 289950 },
        { account: 'wallet', opening: 0, in: 0, out: 0, transfers: 0, closing: 0 },
    ]
    const props = { from: '2026-12-01', to: '2026-12-31', by_method: [], movements: [], by_account, account_difference: 0 }

    test('shows the safe, the bank and the wallet with their transfers', () => {
        const rows = openPage(CashFlow, props, layout).findAll('.cash-accounts tbody tr')
        expect(rows).toHaveLength(3)
        expect(rows[0].text()).toContain('Safe')
        expect(rows[0].text()).toContain('192,074.10')
        expect(rows[1].text()).toContain('289,950.00')
    })

    test('a difference from the total is shown only when there is one', () => {
        expect(openPage(CashFlow, props, layout).find('.cash-accounts__difference').exists()).toBe(false)
        const w = openPage(CashFlow, { ...props, account_difference: 5000 }, layout)
        expect(w.find('.cash-accounts__difference').text()).toContain('5,000.00')
    })
})

describe('6. All Entries', () => {
    const TYPES = ['sale', 'expense', 'inventory_purchase', 'equipment_purchase', 'sale_return', 'purchase_return',
        'opening_balance_receivable', 'opening_balance_payable', 'opening_balance_inventory', 'opening_balance_equipment',
        'opening_balance_cash', 'opening_balance_bank', 'payment_in', 'payment_out', 'credit_applied',
        'transfer_bank_to_cash', 'transfer_cash_to_bank', 'transfer_bank_to_wallet', 'transfer_wallet_to_bank', 'transfer_cash_to_wallet', 'transfer_wallet_to_cash',
        'custody_given', 'custody_settled', 'owner_in', 'owner_out', 'production_order', 'production_labor_closeout']

    test.each(['en', 'ar'])('every kind of entry has a name (%s)', async (locale) => {
        const entries = TYPES.map((type, id) => ({ type, id, date: '2026-12-05', party: null, amount: 1, balance: 0, status: null }))
        const w = openPage(Ledger, { entries, from: '2026-12-01', to: '2026-12-31' }, layout)
        useAuthStore().locale = locale; await nextTick()
        const names = w.findAll('tbody tr').map((r) => r.findAll('td')[1].text())
        expect(names.filter((n) => !n || /Lbl|_/.test(n))).toEqual([])
        expect(new Set(names).size).toBe(TYPES.length)
        expect(w.find('.badge').exists()).toBe(false)
    })
})

describe('10. Arabic names of categories', () => {
    test('profit and loss', async () => {
        const w = openPage(ProfitAndLoss, { from: '2026-12-01', to: '2026-12-31', expenses_by_category: [{ category: 'Rent', category_ar: 'إيجار', total: 500, percent_of_revenue: 0 }, { category: 'Parking', category_ar: null, total: 5, percent_of_revenue: 0 }] }, layout)
        expect(w.text()).toContain('Rent')
        await arabic(w)
        expect(w.text()).toContain('إيجار')
        expect(w.text()).not.toContain('Rent')
        expect(w.text()).toContain('Parking')
    })

    test('the list of assets', async () => {
        const w = equipment([{ id: 4, vendor: 'IKEA', category: 'Furniture', category_ar: 'أثاث', name: 'Desk', date: '2026-01-10', qty: 1, amount: 1, paid_amount: 0, payments_count: 0, payments: [] }])
        await arabic(w)
        expect(w.find('.settle-item').text()).toContain('أثاث')
    })

    test('renaming to the name already shown changes nothing', async () => {
        const w = equipment()
        await arabic(w)
        state(w).form.category_id = 2
        state(w).renameTarget = 'category'
        await state(w).saveRename('أثاث')
        expect(axios.patch).not.toHaveBeenCalled()
        expect(state(w).renameTarget).toBe(null)
    })
})

describe('14. a bank refund without a bank name', () => {
    test('is sent', async () => {
        const doc = { id: 3, balance: 0, lines: [{ id: 7, item: 'Tea', qty: 10, returned_qty: 0, unit_price: 100, vat_rate: 0, withholding_rate: 0 }] }
        const w = openPage(ReturnModal, { open: false, kind: 'sale', doc, channels })
        await w.setProps({ open: true })
        state(w).form.lines[0].qty = 1
        state(w).form.refund_method = 'bank'
        await nextTick()
        state(w).submit()
        expect(saved).toHaveLength(1)
        expect(saved[0].data).toMatchObject({ refund_method: 'bank', payment_channel_id: null })
    })
})

describe('8. the install banner', () => {
    const samsung = () => Object.defineProperty(navigator, 'userAgent', { configurable: true, value: 'Mozilla/5.0 (Linux; Android 14) SamsungBrowser/23.0' })

    beforeEach(() => { localStorage.clear(); vi.stubGlobal('matchMedia', () => ({ matches: false })) })

    test('shows on the dashboard only', () => {
        samsung()
        setPage({ __component: 'App/Sales/Index' })
        expect(openPage(PwaInstallBanner).find('.pwa-banner').exists()).toBe(false)
        setPage({ __component: 'App/Dashboard' })
        expect(openPage(PwaInstallBanner).find('.pwa-banner').exists()).toBe(true)
    })

    test('"Later" lasts 30 days, also after the page is opened again', async () => {
        samsung()
        vi.useFakeTimers(); vi.setSystemTime('2026-12-01T10:00:00Z')
        setPage({ __component: 'App/Dashboard' })
        const w = openPage(PwaInstallBanner)
        await w.find('.pwa-banner__btn--dismiss').trigger('click')
        expect(w.find('.pwa-banner').exists()).toBe(false)

        vi.setSystemTime('2026-12-30T10:00:00Z')
        expect(openPage(PwaInstallBanner).find('.pwa-banner').exists()).toBe(false)
        vi.setSystemTime('2026-12-31T10:00:01Z')
        const later = openPage(PwaInstallBanner)
        await nextTick()
        expect(later.find('.pwa-banner').exists()).toBe(true)
        vi.useRealTimers()
    })
})

// ── Found by the review of 26 December 2026 ──────────────────────
const doc = (over = {}) => ({ id: 4, customer_id: 1, vendor_id: 1, category_id: 2, lines: [], payments: [], returns: [], payments_count: 0, paid_amount: 0, amount: 3000, qty: 1, unit_price: 3000, name: 'x', date: '2026-12-01', due_date: '2026-12-31', has_installments: true, useful_life_years: 5, ...over })
const PAGES = [
    ['Sales', Sales, 'sales'], ['Purchases', Purchases, 'purchases'], ['Equipment', Equipment, 'purchases'], ['Expenses', Expenses, 'expenses'],
]
const openDoc = (C, key, rows = [doc()]) => openPage(C, {
    customers: [], vendors: [], items: [], categories: [], paymentChannels: [], salesChannels: [], drafts: [], recurringSeries: [], [key]: page(rows),
}, layout)

describe('1. picking an item from the list', () => {
    // What the server stores for an item nobody has bought yet (StoreItemRequest).
    const plain = { id: 9, name: 'Hat', uom: 'Carton', qty_per_uom: '1.00', base_unit_name: 'unit' }
    const open = (list) => openPage(Purchases, { vendors: [], items: list, paymentChannels: [], purchases: page() }, layout)

    test('an item never bought before leaves what was typed', () => {
        const w = open([plain])
        setLine(w, { qty: 3, uom: 'Box', qty_per_uom: 10, base_unit_name: 'hat', unit_price: 500 })
        state(w).onItemChange(0, 9)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 9, uom: 'Box', qty_per_uom: 10, base_unit_name: 'hat' })
    })

    test('it does not inherit the carton of the item picked before it', () => {
        const w = open([items[0], plain])
        state(w).onItemChange(0, 1)
        expect(state(w).form.lines[0].qty_per_uom).toBe(10)
        state(w).onItemChange(0, 9)
        expect(state(w).form.lines[0]).toMatchObject({ uom: 'Carton', qty_per_uom: 1, base_unit_name: 'unit' })
    })

    test('an item added from the line does not inherit it either, but keeps what was typed', async () => {
        const w = open([items[0]])
        axios.post.mockResolvedValue({ data: { ...plain } })
        state(w).onItemChange(0, 1)
        await state(w).createItem('Hat', 0)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 9, uom: 'Carton', qty_per_uom: 1, base_unit_name: 'unit' })

        state(w).onItemChange(0, 1)
        setLine(w, { qty_per_uom: 12 })
        await state(w).createItem('Hat', 0)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 9, uom: 'Carton', qty_per_uom: 12, base_unit_name: 'piece' })
    })

    test('nor after the item was cleared first', () => {
        const w = open([items[0], plain])
        state(w).onItemChange(0, 1)
        state(w).onItemChange(0, null)
        state(w).onItemChange(0, 9)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 9, qty_per_uom: 1, base_unit_name: 'unit' })
    })

    test('the list follows the server after a save, without a reload', async () => {
        const w = open([plain])
        await w.setProps({ items: [{ ...plain, uom: 'Carton', qty_per_uom: 10, base_unit_name: 'piece' }] })
        state(w).onItemChange(0, 9)
        expect(state(w).form.lines[0].qty_per_uom).toBe(10)
    })

    test('the cost a sale is compared with follows it too', async () => {
        const w = sales()
        await w.setProps({ items: [{ ...items[0], average_cost: 70 }] })
        setLine(w, { item_id: 1, qty: 1, unit_price: 60 }); await nextTick()
        expect(warnings(w)[0]).toContain('EGP 70.00')
    })
})

describe('5. a payment made inside the edit form', () => {
    test.each(PAGES)('%s: the due date moves with it, and an untouched one is not sent', async (_, C, key) => {
        const w = openDoc(C, key)
        state(w).startEdit(doc())
        await w.setProps({ [key]: page([doc({ paid_amount: 1000, due_date: '2027-01-30' })]) })
        expect(state(w).form.due_date).toBe('2027-01-30')
        state(w).doSubmitEdit(4)
        expect(saved[0].data).not.toHaveProperty('due_date')
    })

    test.each(PAGES)('%s: a later date the user typed is kept and sent, an emptied one too', async (_, C, key) => {
        const w = openDoc(C, key)
        state(w).startEdit(doc())
        state(w).form.due_date = '2027-02-10'
        await w.setProps({ [key]: page([doc({ paid_amount: 1000, due_date: '2027-01-30' })]) })
        expect(state(w).form.due_date).toBe('2027-02-10')
        state(w).doSubmitEdit(4)
        expect(saved[0].data.due_date).toBe('2027-02-10')
        state(w).form.due_date = ''
        state(w).doSubmitEdit(4)
        expect(saved[1].data.due_date).toBeNull()
    })

    // The server refuses a due date before the document's own date, so it has to see it.
    test.each(PAGES)('%s: an untouched due date is sent when the record moves past it', async (_, C, key) => {
        const w = openDoc(C, key)
        state(w).startEdit(doc())
        state(w).form.date = '2026-12-31'
        state(w).doSubmitEdit(4)
        expect(saved[0].data).not.toHaveProperty('due_date')
        state(w).form.date = '2027-01-01'
        state(w).doSubmitEdit(4)
        expect(saved[1].data.due_date).toBe('2026-12-31')
    })

    test.each(PAGES)('%s: a date typed for the installment just paid does not land on the next one', async (_, C, key) => {
        const w = openDoc(C, key)
        state(w).startEdit(doc())
        state(w).form.due_date = '2026-12-22'
        // Nothing was paid yet, so a refresh of the list keeps it.
        await w.setProps({ [key]: page([doc()]) })
        expect(state(w).form.due_date).toBe('2026-12-22')
        await w.setProps({ [key]: page([doc({ paid_amount: 1000, due_date: '2027-01-30' })]) })
        expect(state(w).form.due_date).toBe('2027-01-30')
    })

    test.each(PAGES)('%s: "leave empty" is offered only without instalments', async (_, C, key) => {
        const w = openDoc(C, key)
        state(w).startEdit(doc()); await nextTick()
        expect(w.find('#edit-due-date').exists()).toBe(true)
        expect(w.text()).not.toContain('Leave empty for no due date.')
        state(w).startEdit(doc({ has_installments: false })); await nextTick()
        expect(w.text()).toContain('Leave empty for no due date.')
    })
})

describe('9. a refusal shown by its own field', () => {
    test.each(PAGES)('%s goes to the first message', async (_, C, key) => {
        const scroll = vi.fn()
        Element.prototype.scrollIntoView = scroll
        const w = openDoc(C, key, [])
        state(w).submitCreate()
        state(w).form.errors.date = 'The date is needed.'
        saved[0].options.onError(state(w).form.errors)
        await nextTick(); await nextTick()
        expect(scroll.mock.contexts[0]?.textContent).toBe('The date is needed.')
    })
})

test('2. the channel chart shows the total the server sends', () => {
    const w = openPage(Dashboard, { sales_by_channel: [{ name: 'Shop', value: 2500 }], sales_by_channel_total: 1500 }, layout)
    expect(state(w).channelTotalCompact).toContain('1.5K')
})

test('3. the bank line says what it holds', () => {
    const w = openPage(CashFlow, { from: '', to: '', by_account: [{ account: 'bank', opening: 0, in: 0, out: 0, transfers: 0, closing: 0 }] }, layout)
    expect(w.find('.cash-accounts tbody td').text()).toBe('Bank (with Visa and InstaPay)')
})

test('13. the cost is per the unit the item is counted in', async () => {
    const w = sales({ items: [{ id: 1, name: 'Rice', uom: null, qty_per_uom: 1, base_unit_name: 'kg', average_cost: 30 }] })
    setLine(w, { item_id: 1, qty: 1, unit_price: 10 }); await nextTick()
    expect(warnings(w)[0]).toContain('EGP 30.00 per kg')
})
