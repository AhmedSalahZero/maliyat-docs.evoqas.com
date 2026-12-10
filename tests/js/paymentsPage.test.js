// ══════════════════════════════════════════════════════════════════
//  paymentsPage.test.js — Receive money (from customers) / Pay money
//  (to suppliers): open lists, search, settle forms, customer credit,
//  overpayment, errors.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso } from '@/Utils/date.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/Payments/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' } }
const invoice = (over = {}) => ({ id: 11, customer: 'Salma', date: '2026-11-20', due_date: '2026-12-20', balance: 500, customer_credit: 0, ...over })
const bill = (over = {}) => ({ id: 21, payable_type: 'inventory_purchase', party: 'Drinks Co', date: '2026-11-22', due_date: null, balance: 800, ...over })

let invoices, bills
const feed = () => axios.get.mockImplementation(async (url, cfg) => {
    if (url.includes('open-invoices')) return { data: { data: invoices, has_more: false, _q: cfg?.params?.q } }
    return { data: { data: bills, has_more: true } }
})
const open = async () => { const w = openPage(Page, { paymentChannels: [{ id: 1, name: 'Cash' }, { id: 2, name: 'Bank' }] }, layout); await flushPromises(); return w }
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => {
    window.scrollTo = vi.fn()
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
    invoices = [invoice()]; bills = [bill()]
    axios.get.mockReset(); axios.post.mockReset(); router.post.mockReset()
    feed()
})
afterEach(() => { vi.useRealTimers() })

describe('open lists', () => {
    test('both lists load when the page opens', async () => {
        const w = await open()
        expect(axios.get).toHaveBeenCalledTimes(2)
        expect(w.text()).toContain('Salma')
        expect(w.text()).toContain('EGP 500.00')
    })

    test('starts on Receive; the Pay tab shows suppliers and has its note when more exist', async () => {
        const w = await open()
        expect(state(w).activeTab).toBe('receive')
        await btn(w, 'Pay').trigger('click')
        expect(state(w).activeTab).toBe('pay')
        await flushPromises()
        expect(w.text()).toContain('Drinks Co')
        expect(state(w).billsHasMore).toBe(true)
    })

    test('an empty list says so', async () => {
        invoices = []
        const w = await open()
        expect(w.text()).toContain('No open invoices')
    })

    test('searching waits a moment, then asks the server with the words typed', async () => {
        const w = await open()
        vi.useFakeTimers()
        axios.get.mockClear()
        state(w).invoiceSearch = 'Sal'
        state(w).onInvoiceSearch()
        state(w).onInvoiceSearch()
        expect(axios.get).not.toHaveBeenCalled()
        await vi.advanceTimersByTimeAsync(350)
        expect(axios.get).toHaveBeenCalledTimes(1)
        expect(axios.get.mock.calls[0][1].params).toEqual({ q: 'Sal' })
    })

    test('an old slow answer never replaces a newer one', async () => {
        const w = await open()
        let release
        axios.get.mockImplementationOnce(() => new Promise((res) => { release = () => res({ data: { data: [invoice({ id: 1, customer: 'OLD' })], has_more: false } }) }))
        axios.get.mockImplementationOnce(async () => ({ data: { data: [invoice({ id: 2, customer: 'NEW' })], has_more: false } }))
        const first = state(w).loadOpenInvoices()
        await state(w).loadOpenInvoices()
        release(); await first
        await flushPromises()
        expect(w.text()).toContain('NEW')
        expect(w.text()).not.toContain('OLD')
    })
})

describe('receiving money', () => {
    const openForm = async (inv = invoice()) => {
        invoices = [inv]
        const w = await open()
        await btn(w, 'Settle').trigger('click')
        return w
    }

    test('Settle opens the form pre-filled with the whole balance, in cash, dated today', async () => {
        const w = await openForm()
        expect(w.find('.settle-form').exists()).toBe(true)
        expect(state(w).settleForm).toMatchObject({ amount: 500, method: 'cash', date: todayIso(), use_credit: false })
    })

    test('pressing Settle again closes it', async () => {
        const w = await openForm()
        await btn(w, 'Settle').trigger('click')
        expect(w.find('.settle-form').exists()).toBe(false)
    })

    test('Confirm sends the invoice, amount and how it was paid', async () => {
        const w = await openForm()
        state(w).settleForm.amount = 300
        await btn(w, 'Confirm').trigger('click')
        expect(router.post).toHaveBeenCalledTimes(1)
        const [url, data] = router.post.mock.calls[0]
        expect(url).toBe('/app.payments.receive')
        expect(data).toMatchObject({ sale_id: 11, amount: 300, method: 'cash', use_credit: false, keep_extra_as_credit: false })
    })

    test('a zero or empty amount is refused with a message', async () => {
        const w = await openForm()
        state(w).settleForm.amount = 0
        await btn(w, 'Confirm').trigger('click')
        expect(router.post).not.toHaveBeenCalled()
        expect(w.text()).toContain('Enter an amount greater than zero.')
    })

    test('paying more than the balance is detected and can be kept as credit', async () => {
        const w = await openForm()
        state(w).settleForm.amount = 650
        expect(state(w).overpaidBy(invoice())).toBe(150)
        state(w).settleForm.keep_extra_as_credit = true
        await btn(w, 'Confirm').trigger('click')
        expect(router.post.mock.calls[0][1].keep_extra_as_credit).toBe(true)
    })

    test('keep-as-credit is never sent when nothing is overpaid', async () => {
        const w = await openForm()
        state(w).settleForm.keep_extra_as_credit = true
        await btn(w, 'Confirm').trigger('click')
        expect(router.post.mock.calls[0][1].keep_extra_as_credit).toBe(false)
    })

    test('customer credit: tick it and the amount drops to what the credit covers; no bank is sent', async () => {
        const w = await openForm(invoice({ customer_credit: 200 }))
        state(w).settleForm.use_credit = true
        state(w).onUseCreditChange(invoice({ customer_credit: 200 }))
        expect(state(w).settleForm.amount).toBe(200)
        await btn(w, 'Confirm').trigger('click')
        expect(router.post.mock.calls[0][1]).toMatchObject({ use_credit: true, method: null, payment_channel_id: null, amount: 200 })
    })

    test('untick credit and the full balance returns', async () => {
        const w = await openForm(invoice({ customer_credit: 900 }))
        state(w).settleForm.use_credit = true
        state(w).onUseCreditChange(invoice({ customer_credit: 900 }))
        expect(state(w).settleForm.amount).toBe(500)
        state(w).settleForm.use_credit = false
        state(w).onUseCreditChange(invoice({ customer_credit: 900 }))
        expect(state(w).settleForm.amount).toBe(500)
    })

    test('the credit tick box only appears when the customer has credit', async () => {
        expect((await openForm()).find('.credit-row').exists()).toBe(false)
        expect((await openForm(invoice({ customer_credit: 50 }))).find('.credit-row').exists()).toBe(true)
    })

    test('success closes the form and reloads the list; errors are listed without repeats', async () => {
        const w = await openForm()
        await btn(w, 'Confirm').trigger('click')
        const opts = router.post.mock.calls[0][2]
        opts.onError({ amount: 'Too much.', sale_id: 'Too much.', date: 'Bad date.' })
        await flushPromises()
        expect(state(w).settleErrors).toEqual(['Too much.', 'Bad date.'])
        axios.get.mockClear()
        opts.onSuccess(); opts.onFinish()
        expect(state(w).settlingInvoiceId).toBeNull()
        expect(axios.get).toHaveBeenCalledTimes(1)
        expect(state(w).submitting).toBe(false)
    })

    test('a double click sends only one request', async () => {
        const w = await openForm()
        await btn(w, 'Confirm').trigger('click')
        state(w).confirmSettleInvoice(invoice())
        expect(router.post).toHaveBeenCalledTimes(1)
    })
})

describe('paying a supplier', () => {
    const openForm = async () => {
        const w = await open()
        state(w).switchTab('pay')
        await flushPromises()
        await btn(w, 'Settle').trigger('click')
        return w
    }

    test('Confirm sends the bill type, id, amount and method', async () => {
        const w = await openForm()
        Object.assign(state(w).settleForm, { amount: 300, method: 'bank', payment_channel_id: 2 })
        await btn(w, 'Confirm').trigger('click')
        const [url, data] = router.post.mock.calls[0]
        expect(url).toBe('/app.payments.pay')
        expect(data).toMatchObject({ payable_type: 'inventory_purchase', payable_id: 21, amount: 300, method: 'bank', payment_channel_id: 2 })
    })

    test('empty amount is refused', async () => {
        const w = await openForm()
        state(w).settleForm.amount = null
        await btn(w, 'Confirm').trigger('click')
        expect(router.post).not.toHaveBeenCalled()
        expect(state(w).settleErrors).toEqual(['Enter an amount greater than zero.'])
    })

    test('switching tab closes any open form and clears errors', async () => {
        const w = await openForm()
        state(w).settleErrors = ['x']
        state(w).switchTab('receive')
        expect(state(w).settlingBillKey).toBeNull()
        expect(state(w).settleErrors).toEqual([])
    })

    test('a bank can be added on the spot into the settle form', async () => {
        axios.post.mockResolvedValue({ data: { id: 7, name: 'CIB' } })
        const w = await openForm()
        await state(w).createChannel('CIB', state(w).settleForm)
        expect(state(w).settleForm.payment_channel_id).toBe(7)
    })
})
