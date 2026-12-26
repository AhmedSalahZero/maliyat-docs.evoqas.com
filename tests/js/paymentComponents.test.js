// ══════════════════════════════════════════════════════════════════
//  paymentComponents.test.js — PaymentMethodField, EditPaymentsPanel
//  (payments on an existing record) and ReturnModal (goods sent back)
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { nextTick } from 'vue'
import { openPage, signedIn, state, saved } from './_pageHelpers.js'
import { todayIso } from '@/Utils/date.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import { router } from '@inertiajs/vue3'
import PaymentMethodField from '@/Components/App/PaymentMethodField.vue'
import EditPaymentsPanel from '@/Components/App/EditPaymentsPanel.vue'
import ReturnModal from '@/Components/App/ReturnModal.vue'

const channels = [{ id: 1, name: 'Cash', type: 'cash' }, { id: 2, name: 'CIB', type: 'bank' }]
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => {
    Element.prototype.scrollTo = vi.fn()
    saved.length = 0
    router.post.mockReset(); router.patch.mockReset(); router.delete.mockReset()
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
})

describe('PaymentMethodField', () => {
    const open = (props = {}) => openPage(PaymentMethodField, { modelValue: 'cash', channels, ...props })

    test('offers the five ways to pay', () => {
        expect(open().findAll('option').map((o) => o.element.value)).toEqual(['cash', 'bank', 'visa', 'instapay', 'wallet'])
    })

    test('cash needs no bank; anything else shows the bank/operator choice', () => {
        expect(open().findAll('.combo, input, select')).toHaveLength(1)
        expect(open({ modelValue: 'bank' }).findAll('select, input').length).toBeGreaterThan(1)
    })

    test('choosing a method tells the parent', async () => {
        const w = open()
        await w.find('select').setValue('visa')
        expect(w.emitted('update:modelValue')[0]).toEqual(['visa'])
    })

    test('adding a new bank is passed up to the parent', async () => {
        const w = open({ modelValue: 'bank' })
        w.findComponent({ name: 'ComboSelect' }).vm.$emit('create', 'Misr')
        expect(w.emitted('create-channel')[0]).toEqual(['Misr'])
    })

    test('choosing a bank tells the parent which one', async () => {
        const w = open({ modelValue: 'bank' })
        w.findComponent({ name: 'ComboSelect' }).vm.$emit('update:modelValue', 2)
        expect(w.emitted('update:channelId')[0]).toEqual([2])
    })
})

describe('EditPaymentsPanel', () => {
    const pay = (over = {}) => ({ id: 1, date: '2026-12-01', amount: 300, method: 'cash', payment_channel_id: null, ...over })
    const open = (props = {}) => openPage(EditPaymentsPanel, { payments: [], total: 1000, currency: 'EGP', direction: 'in', payableId: 5, channels, ...props }, { ConfirmDialog: false })

    test('shows paid so far and what is left', () => {
        const text = open({ payments: [pay(), pay({ id: 2, amount: 200 })] }).find('.edit-payments__summary').text()
        expect(text).toContain('EGP 500.00')
        expect(text).toContain('EGP 500.00')
    })

    test('paying more than the total shows "overpaid" instead of a balance', () => {
        const w = open({ payments: [pay({ amount: 1200 })] })
        expect(state(w).remaining).toBe(-200)
        expect(w.find('.edit-payments__over').exists()).toBe(true)
    })

    test('no payments yet says so', () => {
        expect(open().find('.edit-payments__empty').exists()).toBe(true)
    })

    test('a single payment opens ready to correct', () => {
        const w = open({ payments: [pay()] })
        expect(state(w).editingId).toBe(1)
        expect(state(w).draft).toMatchObject({ amount: 300, date: '2026-12-01', method: 'cash' })
    })

    test('several payments start closed; moving to another record closes the form again', async () => {
        const w = open({ payments: [pay(), pay({ id: 2 })] })
        expect(state(w).formOpen).toBe(false)
        await btn(w, '+ Add payment').trigger('click')
        await w.setProps({ payableId: 6 })
        expect(state(w).formOpen).toBe(false)
    })

    test('Add payment pre-fills what is still owed and today', async () => {
        const w = open({ payments: [pay(), pay({ id: 2, amount: 200 })] })
        await btn(w, '+ Add payment').trigger('click')
        expect(state(w).draft).toMatchObject({ amount: 500, date: todayIso(), method: 'cash' })
    })

    test('when nothing is owed the amount is left empty', async () => {
        const w = open({ payments: [pay({ amount: 1000 }), pay({ id: 2, amount: 0.01 })] })
        await btn(w, '+ Add payment').trigger('click')
        expect(state(w).draft.amount).toBeNull()
    })

    test('a receipt (money in) is posted against the sale', async () => {
        const w = open({ payments: [pay(), pay({ id: 2 })] })
        await btn(w, '+ Add payment').trigger('click')
        state(w).draft.amount = 100
        state(w).submitPayment()
        expect(router.post.mock.calls[0][0]).toBe('/app.payments.receive')
        expect(router.post.mock.calls[0][1]).toMatchObject({ sale_id: 5, amount: 100, method: 'cash' })
    })

    test('a payment to a supplier (money out) names the bill type and id', async () => {
        const w = open({ direction: 'out', payableType: 'inventory_purchase', payments: [pay(), pay({ id: 2 })] })
        await btn(w, '+ Add payment').trigger('click')
        state(w).draft.amount = 100
        state(w).submitPayment()
        expect(router.post.mock.calls[0][0]).toBe('/app.payments.pay')
        expect(router.post.mock.calls[0][1]).toMatchObject({ payable_type: 'inventory_purchase', payable_id: 5 })
    })

    test('correcting a payment sends PATCH to that payment', () => {
        const w = open({ payments: [pay()] })
        state(w).draft.amount = 250
        state(w).submitPayment()
        expect(router.patch.mock.calls[0][0]).toBe('/app.payments.update/1')
        expect(router.patch.mock.calls[0][1]).toEqual({ date: '2026-12-01', amount: 250, method: 'cash', payment_channel_id: null })
    })

    test('an empty or zero amount is refused', () => {
        const w = open({ payments: [pay()] })
        state(w).draft.amount = 0
        state(w).submitPayment()
        expect(router.patch).not.toHaveBeenCalled()
        expect(state(w).errorMsg).toBe('Enter an amount greater than zero.')
    })

    test('the server answer: success closes, the first error is shown, finish frees the button', () => {
        const w = open({ payments: [pay()] })
        state(w).submitPayment()
        const o = router.patch.mock.calls[0][2]
        o.onError({ amount: 'Too big.', date: 'Bad date.' })
        expect(state(w).errorMsg).toBe('Too big.')
        o.onError({})
        expect(state(w).errorMsg).toContain('could not be saved')
        o.onSuccess(); o.onFinish()
        expect(state(w).formOpen).toBe(false)
        expect(state(w).submitting).toBe(false)
    })

    test('a double click sends once', () => {
        const w = open({ payments: [pay()] })
        state(w).submitPayment(); state(w).submitPayment()
        expect(router.patch).toHaveBeenCalledTimes(1)
    })

    test('a payment made from customer credit cannot be edited', () => {
        const w = open({ payments: [pay({ id: 1, method: 'credit' }), pay({ id: 2 })] })
        const rows = w.findAll('.edit-payments__row')
        expect(rows[0].text()).not.toContain('Edit')
        expect(rows[1].text()).toContain('Edit')
        expect(state(w).methodLabel('credit')).not.toBe('credit')
        expect(state(w).methodLabel('weird')).toBe('weird')
    })

    test('removing asks first and names the amount and date', async () => {
        const w = open({ payments: [pay(), pay({ id: 2, amount: 50 })] })
        await w.findAll('.edit-payments__remove')[1].trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        expect(state(w).confirmMessage).toContain('EGP 50.00')
        expect(state(w).confirmMessage).toContain('2026-12-01')
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete.mock.calls[0][0]).toBe('/app.payments.destroy/2')
    })

    test('only the company admin sees Remove', () => {
        signedIn({ role: 'employee', currency: 'EGP', businessTypes: ['trading'] })
        expect(open({ payments: [pay()] }).find('.edit-payments__remove').exists()).toBe(false)
    })

    test('adding a bank is passed up', () => {
        const w = open({ payments: [pay()] })
        state(w).draft.method = 'bank'
        return nextTick().then(() => {
            w.findComponent({ name: 'PaymentMethodField' }).vm.$emit('create-channel', 'Misr')
            expect(w.emitted('create-channel')[0]).toEqual(['Misr'])
        })
    })
})

describe('ReturnModal', () => {
    const line = (over = {}) => ({ id: 11, name: 'Cola', qty: 10, returned_qty: 0, unit_price: 100, vat_rate: 14, withholding_rate: 0, ...over })
    const doc = (over = {}) => ({ id: 7, date: '2026-11-01', balance: 0, lines: [line()], ...over })
    const open = async (props = {}) => {
        const w = openPage(ReturnModal, { open: false, kind: 'sale', doc: doc(), channels, ...props })
        await w.setProps({ open: true }); await flushPromises()
        return w
    }

    test('lists only lines that still have something to return', async () => {
        const w = await open({ doc: doc({ lines: [line(), line({ id: 12, qty: 5, returned_qty: 5 }), line({ id: 13, qty: 5, returned_qty: 2 })] }) })
        expect(state(w).returnable.map((l) => [l.id, l.remaining])).toEqual([[11, 10], [13, 3]])
    })

    test('nothing left to return says so and the save button is off', async () => {
        const w = await open({ doc: doc({ lines: [line({ returned_qty: 10 })] }) })
        expect(w.find('.empty').exists()).toBe(true)
        expect(w.find('.btn-primary').attributes('disabled')).toBeDefined()
    })

    test('the form starts empty each time it opens', async () => {
        const w = await open()
        expect(state(w).form.lines).toEqual([{ sale_line_id: 11, qty: '' }])
        expect(state(w).form.date).toBe(todayIso())
        expect(state(w).form.refund_method).toBe('cash')
    })

    test('purchase returns use purchase line ids', async () => {
        const w = await open({ kind: 'purchase' })
        expect(state(w).form.lines).toEqual([{ purchase_line_id: 11, qty: '' }])
    })

    test('Save stays off until some quantity is entered', async () => {
        const w = await open()
        expect(w.find('.btn-primary').attributes('disabled')).toBeDefined()
        state(w).form.lines[0].qty = 2
        await nextTick()
        expect(w.find('.btn-primary').attributes('disabled')).toBeUndefined()
    })

    test('the preview adds VAT and takes off withholding, and cannot exceed what is left', async () => {
        const w = await open({ doc: doc({ lines: [line({ withholding_rate: 1 })] }) })
        state(w).form.lines[0].qty = 2
        expect(state(w).preview.amount).toBe(226) // 200 + 28 VAT − 2 WHT
        state(w).form.lines[0].qty = 99
        expect(state(w).preview.amount).toBe(1130) // capped at 10 units
    })

    test('money is refunded only for the part that is not still owed', async () => {
        const w = await open({ doc: doc({ balance: 100 }) })
        state(w).form.lines[0].qty = 2   // 228 value, 100 still owed → 128 comes back
        expect(state(w).preview.refund).toBe(128)
        expect(state(w).needsRefundChoice).toBe(true)
    })

    test('when the whole value is still owed, no refund choice is asked', async () => {
        const w = await open({ doc: doc({ balance: 1000 }) })
        state(w).form.lines[0].qty = 2
        expect(state(w).needsRefundChoice).toBe(false)
    })

    test('a negative quantity is refused with a message', async () => {
        const w = await open()
        state(w).form.lines[0].qty = -1
        state(w).submit()
        expect(saved).toHaveLength(0)
        expect(state(w).errors[0]).toContain('cannot be negative')
    })

    test('a bank refund can be saved without choosing the bank', async () => {
        const w = await open()
        state(w).form.lines[0].qty = 1
        state(w).form.refund_method = 'bank'
        state(w).submit()
        expect(saved).toHaveLength(1)
        expect(saved[0].data).toMatchObject({ refund_method: 'bank', payment_channel_id: null })
    })

    test('a cash refund is posted to the sale with no bank', async () => {
        const w = await open()
        state(w).form.lines[0].qty = 1
        state(w).form.payment_channel_id = 2
        state(w).submit()
        expect(saved[0].url).toBe('/app.sales.returns.store/7')
        expect(saved[0].data).toMatchObject({ refund_method: 'cash', payment_channel_id: null, note: null })
        saved[0].options.onSuccess()
        expect(w.emitted('update:open').at(-1)).toEqual([false])
    })

    test('a purchase return goes to the purchase, with the bank for a bank refund', async () => {
        const w = await open({ kind: 'purchase' })
        state(w).form.lines[0].qty = 1
        Object.assign(state(w).form, { refund_method: 'bank', payment_channel_id: 2, note: 'Damaged' })
        state(w).submit()
        expect(saved[0].url).toBe('/app.inventory-purchases.returns.store/7')
        expect(saved[0].data).toMatchObject({ refund_method: 'bank', payment_channel_id: 2, note: 'Damaged' })
    })

    test('keeping it as credit needs no bank either', async () => {
        const w = await open()
        state(w).form.lines[0].qty = 1
        state(w).form.refund_method = 'credit'
        state(w).submit()
        expect(saved[0].data.payment_channel_id).toBeNull()
    })

    test('server problems are listed without repeats', async () => {
        const w = await open()
        state(w).form.setError('lines', 'Too many.')
        state(w).form.setError('lines.0.qty', 'Too many.')
        await nextTick()
        expect(state(w).errors).toEqual(['Too many.'])
        expect(w.find('.return-modal__errors').exists()).toBe(true)
    })

    test('Cancel closes', async () => {
        const w = await open()
        await btn(w, 'Cancel').trigger('click')
        expect(w.emitted('update:open').at(-1)).toEqual([false])
    })

    test('nothing is drawn while closed or with no document', async () => {
        expect(openPage(ReturnModal, { open: false, kind: 'sale', doc: doc(), channels }).find('.modal-sheet').exists()).toBe(false)
        expect(openPage(ReturnModal, { open: true, kind: 'sale', doc: null, channels }).find('.modal-sheet').exists()).toBe(false)
    })
})
