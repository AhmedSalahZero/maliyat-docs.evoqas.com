// ══════════════════════════════════════════════════════════════════
//  salesPage.test.js — the Sales screen
//
//  The money arithmetic the customer sees (VAT per line, withholding
//  taken before VAT, net due), the rules before sending (an invoice
//  needs a customer, blank lines are dropped, a cash sale has no
//  customer), units (kg / carton), instalments, saving unfinished
//  sales as drafts, correcting, deleting and returning goods.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso } from '@/Utils/date.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/Sales/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' }, EditPaymentsPanel: true, ReturnModal: true }
const customers = [{ id: 1, name: 'Cash customer' }, { id: 2, name: 'Ahmed Trading' }]
const items = [
    { id: 10, name: 'Tea', uom: 'carton', qty_per_uom: 24, base_unit_name: 'piece' },
    { id: 11, name: 'Rice', uom: 'kg', qty_per_uom: 1, base_unit_name: 'kg' },
]
const channels = [{ id: 1, name: 'Cash', type: 'cash' }, { id: 2, name: 'Bank', type: 'bank' }]
const salesChannels = [{ id: 5, name: 'Shop' }, { id: 6, name: 'Online' }]
const sale = (over = {}) => ({
    id: 3, customer_id: 2, customer: 'Ahmed Trading', sales_channel_id: 5, sales_channel: 'Shop', date: '2026-11-20',
    amount: 1140, paid_amount: 0, is_paid: false, payments_count: 0, payments: [], due_date: null, returns: [], withholding_amount: 0,
    lines: [{ item_id: 11, item: 'Rice', qty: 10, uom: 'kg', qty_per_uom: 1, base_unit_name: 'kg', unit_price: 100, vat_rate: 14, withholding_rate: 0, returned_qty: 0 }],
    ...over,
})
const draft = (over = {}) => ({ id: 21, created_by: 'Mona', updated_by: 'Mona', updated_at: '2026-12-09 09:00', data: { sale_kind: 'invoice', customer_id: 2, date: '2026-12-01', lines: [{ item_id: 11, qty: 4, unit_price: 50, vat_rate: 0, withholding_rate: 0, uom: 'kg', qty_per_uom: 1, base_unit_name: 'kg' }] }, ...over })
const props = (over = {}) => ({
    customers, items, paymentChannels: channels, salesChannels, defaultSalesChannelId: 5, cashCustomerId: 1,
    sales: { data: [], links: [] }, drafts: [], ...over,
})
const open = (over = {}) => openPage(Page, props(over), layout)
const submitRow = (w) => w.findAll('.submit-row button')
const recordButton = (w) => submitRow(w).find((b) => !b.classes().includes('btn-ghost')) ?? submitRow(w)[0]
const draftButton = (w) => w.findAll('.submit-row .btn-ghost').at(-1)
const kind = (w, i) => w.findAll('.toggle-btns')[0].findAll('button')[i]
const modeButton = (w, i) => w.findAll('.paymode-block .toggle-btns button')[i]
const fillLine = (w, line, idx = 0) => Object.assign(state(w).form.lines[idx], line)
const row = (text, w) => w.findAll('.mono, .linetotal').find((el) => el.text().includes(text))

beforeEach(() => { saved.length = 0; signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] }) })

describe('totals the customer sees', () => {
    test('3,000 plus 14% VAT is 3,420', async () => {
        const w = open()
        fillLine(w, { qty: 3, unit_price: 1000, vat_rate: 14 })
        await nextTick()
        const text = w.text()
        expect(text).toContain('EGP 3,000.00')
        expect(text).toContain('EGP 420.00')
        expect(text).toContain('EGP 3,420.00')
    })

    test('each line is rounded on its own, and the invoice adds the rounded lines', async () => {
        const w = open()
        fillLine(w, { qty: 1, unit_price: 0.05, vat_rate: 14 })       // VAT 0.007 → 0.01
        await w.find('.addline-btn').trigger('click')
        fillLine(w, { qty: 1, unit_price: 0.05, vat_rate: 14 }, 1)    // another 0.01
        await nextTick()
        expect(state(w).vatAmount).toBe(0.02)
        expect(state(w).total).toBe(0.12)
    })

    test('withholding is taken from the net before VAT; the customer owes gross minus withholding', async () => {
        const w = open()
        fillLine(w, { qty: 1, unit_price: 1000, vat_rate: 14, withholding_rate: 5 })
        await nextTick()
        expect(state(w).subtotal).toBe(1000)
        expect(state(w).vatAmount).toBe(140)
        expect(state(w).withholdingAmount).toBe(50)
        expect(state(w).grossTotal).toBe(1140)
        expect(state(w).total).toBe(1090)
        expect(w.text()).toContain('− EGP 50.00')
        expect(w.text()).toContain('Net amount customer owes you')
    })

    test('without withholding the withholding rows are not shown', async () => {
        const w = open()
        fillLine(w, { qty: 2, unit_price: 10 })
        await nextTick()
        expect(w.text()).not.toContain('Net amount customer owes you')
    })

    test('different VAT rates on different lines each apply', async () => {
        const w = open()
        fillLine(w, { qty: 1, unit_price: 100, vat_rate: 14 })
        await w.find('.addline-btn').trigger('click')
        fillLine(w, { qty: 1, unit_price: 100, vat_rate: 0 }, 1)
        await nextTick()
        expect(state(w).vatAmount).toBe(14)
        expect(state(w).total).toBe(214)
    })

    test('the small text under a line shows its own VAT', async () => {
        const w = open()
        fillLine(w, { qty: 2, unit_price: 50, vat_rate: 10 })
        await nextTick()
        expect(w.find('.line-tax__amounts').text()).toContain('EGP 10.00')
    })

    test('a new line starts with the VAT rate of the line above', async () => {
        const w = open()
        fillLine(w, { vat_rate: 14 })
        await w.find('.addline-btn').trigger('click')
        expect(state(w).form.lines[1].vat_rate).toBe(14)
        expect(state(w).form.lines[1].withholding_rate).toBe(0)
    })

    test('an empty form totals zero, never NaN', () => {
        const w = open()
        expect(w.text()).not.toContain('NaN')
        expect(state(w).total).toBe(0)
    })
})

describe('lines', () => {
    test('the last remaining line cannot be removed', async () => {
        const w = open()
        await w.find('.rm-line').trigger('click')
        expect(state(w).form.lines).toHaveLength(1)
    })

    test('a line can be added and removed', async () => {
        const w = open()
        await w.find('.addline-btn').trigger('click')
        expect(state(w).form.lines).toHaveLength(2)
        await w.findAll('.rm-line')[0].trigger('click')
        expect(state(w).form.lines).toHaveLength(1)
    })

    test('picking an item sets the unit to its base unit', async () => {
        const w = open()
        await w.find('.lines select').setValue('10')
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 10, uom: 'piece', qty_per_uom: 1, base_unit_name: 'piece' })
    })

    test('an item sold in cartons offers both units, and the carton unit takes whole or half quantities', async () => {
        const w = open()
        await w.find('.lines select').setValue('10')
        const unit = w.findAll('.lines select')[1]
        expect(unit.findAll('option').map((o) => o.text())).toEqual(['piece', 'carton'])
        await unit.setValue('24')
        expect(state(w).form.lines[0]).toMatchObject({ qty_per_uom: 24, uom: 'carton' })
        await nextTick()
        expect(w.find('.lines input[placeholder="0"]').attributes('step')).toBe('0.5')
    })

    test('an item with one unit shows it as plain text, not a drop-down', async () => {
        const w = open()
        await w.find('.lines select').setValue('11')
        expect(w.findAll('.lines select')).toHaveLength(1)
        expect(w.find('.lines .muted-inline').text()).toBe('kg')
    })

    test('a line with no item is a service line: allowed for a service company, refused hint for goods only', async () => {
        const goods = open()
        fillLine(goods, { qty: 1, unit_price: 100 })
        await nextTick()
        expect(goods.find('.line-hint--warn').exists()).toBe(true)

        signedIn({ businessTypes: ['service'] })
        const service = open()
        fillLine(service, { qty: 1, unit_price: 100 })
        await nextTick()
        expect(service.find('.line-hint').exists()).toBe(true)
        expect(service.find('.line-hint--warn').exists()).toBe(false)
    })

    test('stock shortage messages from the server appear under the lines and beside Save, each once', async () => {
        const w = open()
        state(w).form.errors['lines.0.qty'] = 'Only 2 pc of Tea were in stock on 5 Sep.'
        state(w).form.errors['lines.1.qty'] = 'Only 2 pc of Tea were in stock on 5 Sep.'
        await nextTick()
        expect(w.findAll('.form-error').filter((e) => e.text().includes('Only 2 pc'))).toHaveLength(1)
        expect(w.findAll('.save-problems > div')).toHaveLength(1)
    })
})

describe('recording a sale', () => {
    test('starts as an invoice, today, on the default sales channel, paid now', () => {
        const w = open()
        expect(kind(w, 0).classes()).toContain('active')
        expect(state(w).form.date).toBe(todayIso())
        expect(state(w).form.sales_channel_id).toBe(5)
        expect(state(w).form.mode).toBe('now')
        expect(recordButton(w).text()).toBe('Record sale')
    })

    test('an invoice without a customer is stopped on the screen, with a message, and nothing is sent', async () => {
        const w = open()
        fillLine(w, { qty: 1, unit_price: 100 })
        await recordButton(w).trigger('click')
        expect(saved).toHaveLength(0)
        expect(state(w).form.errors.customer_id).toBeTruthy()
        await nextTick()
        expect(w.find('.form-error').exists()).toBe(true)
    })

    test('sends the customer, channel, date, filled lines and how it is paid', async () => {
        const w = open()
        Object.assign(state(w).form, { customer_id: 2, date: '2026-12-03', payment_channel_id: 1 })
        fillLine(w, { item_id: 11, qty: 10, unit_price: 100, vat_rate: 14, uom: 'kg' })
        await recordButton(w).trigger('click')

        expect(saved).toHaveLength(1)
        expect(saved[0].url).toBe('/app.sales.store')
        expect(saved[0].data).toMatchObject({ customer_id: 2, sales_channel_id: 5, date: '2026-12-03', sale_kind: 'invoice', mode: 'now', method: 'cash', payment_channel_id: 1, draft_id: null })
        expect(saved[0].data.lines).toHaveLength(1)
        expect(saved[0].data.lines[0]).toMatchObject({ item_id: 11, qty: 10, unit_price: 100, vat_rate: 14 })
        expect(saved[0].options).toMatchObject({ preserveScroll: true, preserveState: true })
    })

    test('empty rows are not sent, but a row with a negative quantity is (so the server can refuse it)', async () => {
        const w = open()
        state(w).form.customer_id = 2
        await w.find('.addline-btn').trigger('click')
        await w.find('.addline-btn').trigger('click')
        fillLine(w, { item_id: 11, qty: 2, unit_price: 5 }, 0)
        fillLine(w, { item_id: 11, qty: -3, unit_price: 5 }, 2)
        await recordButton(w).trigger('click')
        expect(saved[0].data.lines.map((l) => l.qty)).toEqual([2, -3])
    })

    test('a zero quantity row counts as empty', async () => {
        const w = open()
        state(w).form.customer_id = 2
        fillLine(w, { qty: 0, unit_price: 10 })
        await recordButton(w).trigger('click')
        expect(saved[0].data.lines).toEqual([])
    })

    test('a cash sale needs no customer, sends none, and is always paid now', async () => {
        const w = open()
        await kind(w, 1).trigger('click')
        expect(recordButton(w).text()).toBe('Record cash sale')
        expect(w.findAll('.paymode-block .toggle-btns')).toHaveLength(0)
        expect(w.find('.sentence').exists()).toBe(false)

        state(w).form.customer_id = 2 // chosen before switching
        fillLine(w, { qty: 1, unit_price: 25 })
        await recordButton(w).trigger('click')
        expect(saved[0].data).toMatchObject({ customer_id: null, sale_kind: 'cash', mode: 'now' })
    })

    test('after saving, the form is emptied but the date and the sale kind stay', async () => {
        const w = open()
        await kind(w, 1).trigger('click')
        Object.assign(state(w).form, { date: '2026-10-10' })
        fillLine(w, { qty: 1, unit_price: 25 })
        await recordButton(w).trigger('click')
        saved[0].options.onSuccess()
        await nextTick()
        expect(state(w).form.date).toBe('2026-10-10')
        expect(state(w).form.lines).toHaveLength(1)
        expect(state(w).form.lines[0].unit_price).toBeNull()
        expect(state(w).saleKind).toBe('cash')
    })

    test('the "recorded" line names the customer and the total', async () => {
        const w = open()
        state(w).form.customer_id = 2
        fillLine(w, { qty: 3, unit_price: 1000, vat_rate: 14 })
        await recordButton(w).trigger('click')
        saved[0].options.onSuccess()
        state(w).form.recentlySuccessful = true
        await nextTick()
        expect(w.find('.status-line').text()).toContain('Ahmed Trading — EGP 3,420.00')
    })

    test('the Record button locks while sending', async () => {
        const w = open()
        state(w).form.processing = true
        await nextTick()
        expect(recordButton(w).attributes('disabled')).toBeDefined()
    })

    test('field refusals appear under the right field', async () => {
        const w = open()
        Object.assign(state(w).form.errors, { date: 'Bad date', sales_channel_id: 'Pick a channel', customer_id: 'Pick a customer', lines: 'Add at least one line' })
        await nextTick()
        const errors = w.findAll('.form-error').map((e) => e.text())
        expect(errors).toEqual(expect.arrayContaining(['Bad date', 'Pick a channel', 'Pick a customer', 'Add at least one line']))
    })
})

describe('how it is paid', () => {
    test.each([[0, 'now'], [1, 'later'], [2, 'partial'], [3, 'installment']])('button %i is "%s"', async (i, mode) => {
        const w = open()
        await modeButton(w, i).trigger('click')
        expect(state(w).form.mode).toBe(mode)
    })

    test('partial payment sends the amount now and the days for the rest', async () => {
        const w = open()
        state(w).form.customer_id = 2
        await modeButton(w, 2).trigger('click')
        await w.find('.inp-money').setValue('200')
        fillLine(w, { qty: 1, unit_price: 1000 })
        await recordButton(w).trigger('click')
        expect(saved[0].data).toMatchObject({ mode: 'partial', amount_now: 200, due_in_days: 14 })
    })

    test('instalments are previewed on the net amount due, from the invoice date', async () => {
        const w = open()
        await modeButton(w, 3).trigger('click')
        Object.assign(state(w).form, { date: '2026-01-01', installment_count: 2, installment_interval_days: 30 })
        fillLine(w, { qty: 1, unit_price: 1000, vat_rate: 14, withholding_rate: 5 }) // net due 1,090
        await nextTick()
        const lines = w.findAll('.installment-preview li').map((l) => l.text())
        expect(lines).toHaveLength(2)
        expect(lines[0]).toContain('EGP 545.00')
        expect(lines[0]).toContain('2026-01-31')
        expect(lines[1]).toContain('EGP 545.00')
        expect(lines[1]).toContain('2026-03-02')
    })

    test('no instalment preview before there is an amount', async () => {
        const w = open()
        await modeButton(w, 3).trigger('click')
        expect(w.find('.installment-preview').exists()).toBe(false)
    })
})

describe('the recent sales list', () => {
    test('says so when there are none', () => {
        expect(open().text()).toContain('No sales')
    })

    test('shows customer, items, date, channel and what has been paid', () => {
        const w = open({ sales: { data: [sale({ paid_amount: 500 })], links: [] } })
        const text = w.find('.settle-item').text()
        for (const part of ['Ahmed Trading', 'Rice', '2026-11-20', 'Shop', 'EGP 500.00 / EGP 1,140.00']) expect(text).toContain(part)
    })

    test('shows the withholding of a sale when it has one', () => {
        const w = open({ sales: { data: [sale({ withholding_amount: 50 })], links: [] } })
        expect(w.find('.settle-item').text()).toContain('EGP 50.00')
    })

    test('the channel is shown in Arabic when the app is in Arabic and a translation exists', async () => {
        const w = open({ sales: { data: [sale({ sales_channel_ar: 'المحل' })], links: [] } })
        expect(w.find('.settle-item').text()).toContain('Shop')
        useAuthStore().setLocaleLocal('ar')
        await nextTick()
        expect(w.find('.settle-item').text()).toContain('المحل')
    })
})

describe('correcting a sale', () => {
    const editing = async (over = {}) => {
        const w = open({ sales: { data: [sale(over)], links: [] } })
        await w.findAll('.settle-item .btn-ghost').find((b) => b.text() === 'Edit').trigger('click')
        return w
    }

    test('loads the sale into the form and hides the kind and payment pickers', async () => {
        const w = await editing()
        expect(state(w).form.customer_id).toBe(2)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 11, qty: 10, unit_price: 100, vat_rate: 14 })
        expect(w.find('.alert.info').exists()).toBe(true)
        expect(w.findAll('.paymode-block')).toHaveLength(0)
        expect(recordButton(w).text()).toBe('Save changes')
        expect(w.find('.submit-row .btn-ghost').text()).toBe('Cancel edit')
    })

    test('an unpaid sale saves straight to its own address with the right fields only', async () => {
        const w = await editing()
        await recordButton(w).trigger('click')
        expect(w.find('.confirm-dialog').exists()).toBe(false)
        expect(saved[0].method).toBe('put')
        expect(saved[0].url).toBe('/app.sales.update/3')
        expect(Object.keys(saved[0].data).sort()).toEqual(['customer_id', 'date', 'lines', 'sales_channel_id'])
    })

    test('a part-paid sale asks first, saying what was paid and what changes', async () => {
        const w = await editing({ paid_amount: 400 })
        await recordButton(w).trigger('click')
        expect(saved).toHaveLength(0)
        const text = w.find('.confirm-dialog').text()
        expect(text).toContain('EGP 400.00')
        expect(text).toContain('EGP 1,140.00')
        expect(text).toContain('EGP 740.00')
    })

    test('confirming saves, cancelling does not', async () => {
        const w = await editing({ paid_amount: 400 })
        await recordButton(w).trigger('click')
        await w.find('.confirm-dialog .btn-ghost').trigger('click')
        expect(saved).toHaveLength(0)
        await recordButton(w).trigger('click')
        await w.find('.confirm-dialog .btn-primary').trigger('click')
        expect(saved).toHaveLength(1)
    })

    test('lowering the total below what was paid warns about a customer credit', async () => {
        const w = await editing({ paid_amount: 1140 })
        state(w).form.lines[0].qty = 1
        await recordButton(w).trigger('click')
        expect(w.find('.confirm-dialog').text()).toContain('EGP 1,026.00')
    })

    test('the saved due date can be cleared', async () => {
        const w = await editing({ due_date: '2026-12-31' })
        state(w).form.due_date = ''
        await recordButton(w).trigger('click')
        expect(saved[0].data.due_date).toBeNull()
    })

    test('a sale with returns cannot be edited or deleted', () => {
        const w = open({ sales: { data: [sale({ returns: [{ id: 1, date: '2026-11-25', amount: 100, refund_amount: 0 }] })], links: [] } })
        const buttons = w.findAll('.settle-top .btn-ghost')
        const disabled = (label) => buttons.find((b) => b.text() === label).attributes('disabled')
        expect(disabled('Edit')).toBeDefined()
        expect(disabled('Delete')).toBeDefined()
    })

    test('after a successful edit the form is back to a new sale', async () => {
        const w = await editing()
        await recordButton(w).trigger('click')
        saved[0].options.onSuccess()
        await nextTick()
        expect(state(w).editingSale).toBeNull()
        expect(state(w).form.customer_id).toBeNull()
    })
})

describe('deleting and returns', () => {
    const withSale = (over = {}) => open({ sales: { data: [sale(over)], links: [] } })
    const find = (w, label) => w.findAll('.settle-item .btn-ghost').find((b) => b.text() === label)

    test('only a company admin sees Delete', () => {
        expect(find(withSale(), 'Delete')).toBeDefined()
        signedIn({ role: 'employee' })
        expect(find(withSale(), 'Delete')).toBeUndefined()
    })

    test('Delete asks, then deletes that sale', async () => {
        const w = withSale()
        await find(w, 'Delete').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete.mock.calls[0][0]).toBe('/app.sales.destroy/3')
    })

    test('the warning counts the payments that go with it', async () => {
        const w = withSale({ payments_count: 3, paid_amount: 900 })
        await find(w, 'Delete').trigger('click')
        expect(w.find('.confirm-dialog__message').text()).toContain('EGP 900.00')
    })

    test('Return shows while something can still come back, and not once all has', () => {
        expect(find(withSale(), 'Apply quantity return')).toBeDefined()
        const allBack = withSale({ lines: [{ item_id: 11, item: 'Rice', qty: 10, returned_qty: 10, unit_price: 100, vat_rate: 0 }] })
        expect(find(allBack, 'Apply quantity return')).toBeUndefined()
    })

    test('an opening-balance sale cannot have returns', () => {
        expect(find(withSale({ is_opening_balance: true }), 'Apply quantity return')).toBeUndefined()
    })

    test('an opening-balance sale links to the opening balance page, without promising an edit', () => {
        const w = withSale({ is_opening_balance: true })
        const link = w.findAll('a').find((a) => a.attributes('href') === '/app.opening-balance.index')
        expect(link.text()).toBe('See in Opening Balance')
    })

    test('a recorded return can be deleted by an admin only, after asking', async () => {
        const returns = [{ id: 8, date: '2026-11-25', amount: 100, refund_amount: 100, refund_method: 'cash' }]
        const w = withSale({ returns })
        expect(w.find('.return-row').text()).toContain('EGP 100.00')
        await w.find('.return-row .btn-ghost').trigger('click')
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete.mock.calls[0][0]).toBe('/app.sale-returns.destroy/8')

        signedIn({ role: 'employee' })
        expect(withSale({ returns }).find('.return-row .btn-ghost').exists()).toBe(false)
    })
})

describe('drafts (unfinished sales)', () => {
    test('Save as draft is locked while the form is empty', () => {
        expect(draftButton(open()).attributes('disabled')).toBeDefined()
    })

    test('it unlocks once there is a customer or a line', async () => {
        const w = open()
        state(w).form.customer_id = 2
        await nextTick()
        expect(draftButton(w).attributes('disabled')).toBeUndefined()
    })

    test('saving a draft posts what is on the screen, then empties the form', async () => {
        const w = open()
        Object.assign(state(w).form, { customer_id: 2, date: '2026-12-01' })
        fillLine(w, { item_id: 11, qty: 4, unit_price: 50 })
        await nextTick()
        await draftButton(w).trigger('click')

        expect(router.post).toHaveBeenCalledTimes(1)
        const [url, payload, options] = router.post.mock.calls[0]
        expect(url).toBe('/app.sale-drafts.store')
        expect(payload.data).toMatchObject({ sale_kind: 'invoice', customer_id: 2, date: '2026-12-01', mode: 'now' })
        expect(payload.data.lines[0]).toMatchObject({ item_id: 11, qty: 4, unit_price: 50 })

        options.onStart(); options.onSuccess(); options.onFinish()
        await nextTick()
        expect(state(w).form.customer_id).toBeNull()
        expect(state(w).form.date).toBe('2026-12-01')
    })

    test('a draft appears in the list with its customer, items and total', () => {
        const w = open({ drafts: [draft()] })
        const text = w.find('.draft-item').text()
        expect(text).toContain('Ahmed Trading')
        expect(text).toContain('Rice')
        expect(text).toContain('EGP 200.00')
        expect(w.find('h3.sub').text()).toContain('(1)')
    })

    test('Continue loads the draft into the form and marks it as the one being worked on', async () => {
        const w = open({ drafts: [draft()] })
        await w.find('.draft-item .btn-ghost').trigger('click')
        expect(state(w).form.customer_id).toBe(2)
        expect(state(w).form.lines[0]).toMatchObject({ item_id: 11, qty: 4, unit_price: 50 })
        expect(state(w).activeDraftId).toBe(21)
        expect(w.find('.draft-banner').exists()).toBe(true)
    })

    test('recording a loaded draft tells the server which draft to remove', async () => {
        const w = open({ drafts: [draft()] })
        await w.find('.draft-item .btn-ghost').trigger('click')
        await recordButton(w).trigger('click')
        expect(saved[0].data.draft_id).toBe(21)
    })

    test('saving a loaded draft again updates it instead of creating a second', async () => {
        const w = open({ drafts: [draft()] })
        await w.find('.draft-item .btn-ghost').trigger('click')
        await draftButton(w).trigger('click')
        expect(router.put.mock.calls[0][0]).toBe('/app.sale-drafts.update/21')
        expect(router.post).not.toHaveBeenCalled()
    })

    test('a draft dated in the future is brought back to today', async () => {
        const w = open({ drafts: [draft({ data: { ...draft().data, date: '2099-01-01' } })] })
        await w.find('.draft-item .btn-ghost').trigger('click')
        expect(state(w).form.date).toBe(todayIso())
    })

    test('continuing a draft over a half-typed sale asks first', async () => {
        const w = open({ drafts: [draft()] })
        state(w).form.customer_id = 1
        await nextTick()
        await w.find('.draft-item .btn-ghost').trigger('click')
        expect(w.find('.confirm-dialog').exists()).toBe(true)
        expect(state(w).activeDraftId).toBeNull()
        await w.find('.confirm-dialog .btn-primary').trigger('click')
        expect(state(w).activeDraftId).toBe(21)
    })

    test('"Close draft" gives back an empty form and leaves the draft as saved', async () => {
        const w = open({ drafts: [draft()] })
        await w.find('.draft-item .btn-ghost').trigger('click')
        await w.find('.draft-banner .btn-ghost').trigger('click')
        expect(state(w).activeDraftId).toBeNull()
        expect(state(w).form.customer_id).toBeNull()
        expect(router.delete).not.toHaveBeenCalled()
    })

    test('deleting a draft asks first, then deletes that draft', async () => {
        const w = open({ drafts: [draft()] })
        await w.findAll('.draft-item .btn-ghost')[1].trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete.mock.calls[0][0]).toBe('/app.sale-drafts.destroy/21')
    })

    test('an older draft saved with one VAT rate for the whole sale gives it to every line', async () => {
        const old = draft({ data: { sale_kind: 'invoice', customer_id: 2, vat_rate: 14, lines: [{ item_id: 11, qty: 1, unit_price: 100 }] } })
        const w = open({ drafts: [old] })
        await w.find('.draft-item .btn-ghost').trigger('click')
        expect(state(w).form.lines[0].vat_rate).toBe(14)
    })
})
