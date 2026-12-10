// ══════════════════════════════════════════════════════════════════
//  expensesPage.test.js — the Expenses screen
//
//  One-time, Recurring and Cash expense; payment modes (now, later,
//  part now, instalments); the instalment preview; correcting a
//  saved expense (with the "you already paid" question); deleting;
//  cancelling a recurring plan; adding a supplier or category on the
//  spot; renaming.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { nextTick } from 'vue'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso } from '@/Utils/date.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn(), patch: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/Expenses/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' }, EditPaymentsPanel: true }
const vendors = [{ id: 1, name: 'Nile Supplies' }]
const categories = [{ id: 4, name: 'Rent' }]
const channels = [{ id: 1, name: 'Cash', type: 'cash' }, { id: 2, name: 'Bank', type: 'bank' }]
const expense = (over = {}) => ({
    id: 9, vendor_id: 1, vendor: 'Nile Supplies', category_id: 4, category: 'Rent', date: '2026-11-30',
    amount: 1000, paid_amount: 0, is_paid: false, payments_count: 0, payments: [], due_date: null, ...over,
})
const props = (over = {}) => ({
    vendors, categories, paymentChannels: channels,
    expenses: { data: [], links: [] }, recurringSeries: [], laborAccruedOutstanding: 0, ...over,
})
const open = (over = {}) => openPage(Page, props(over), layout)
const saveButton = (w) => w.findAll('.submit-row button').at(-1)
const kind = (w, i) => w.findAll('.toggle-btns')[0].findAll('button')[i]
const modeButton = (w, i) => w.findAll('.paymode-block .toggle-btns button')[i]

beforeEach(() => { saved.length = 0; signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] }); axios.post.mockReset(); axios.patch.mockReset() })

describe('recording a one-time expense', () => {
    test('starts as a one-time expense, paid now, dated today', () => {
        const w = open()
        expect(kind(w, 0).classes()).toContain('active')
        expect(modeButton(w, 0).classes()).toContain('active')
        expect(state(w).form.date).toBe(todayIso())
        expect(saveButton(w).text()).toBe('Record expense')
    })

    test('Record expense sends the supplier, category, date, amount and how it is paid', async () => {
        const w = open()
        Object.assign(state(w).form, { vendor_id: 1, category_id: 4, amount: 750.5, date: '2026-12-02', payment_channel_id: 1 })
        await saveButton(w).trigger('click')

        expect(saved).toHaveLength(1)
        expect(saved[0].method).toBe('post')
        expect(saved[0].url).toBe('/app.expenses.store')
        expect(saved[0].data).toMatchObject({ vendor_id: 1, category_id: 4, amount: 750.5, date: '2026-12-02', mode: 'now', method: 'cash', payment_channel_id: 1 })
        expect(saved[0].options.preserveScroll).toBe(true)
    })

    test('after saving, the form is emptied for the next one', async () => {
        const w = open()
        Object.assign(state(w).form, { vendor_id: 1, category_id: 4, amount: 100 })
        await saveButton(w).trigger('click')
        saved[0].options.onSuccess()
        await nextTick()
        expect(state(w).form.amount).toBeNull()
        expect(state(w).form.vendor_id).toBeNull()
    })

    test('the "recorded" line names the supplier and the amount', async () => {
        const w = open()
        Object.assign(state(w).form, { vendor_id: 1, category_id: 4, amount: 1234.5 })
        await saveButton(w).trigger('click')
        state(w).form.recentlySuccessful = true
        await nextTick()
        expect(w.find('.status-line').text()).toContain('Nile Supplies — EGP 1,234.50')
    })

    test('the button locks while saving', async () => {
        const w = open()
        state(w).form.processing = true
        await nextTick()
        expect(saveButton(w).attributes('disabled')).toBeDefined()
    })

    test('the date cannot be in the future', () => {
        expect(open().find('input[type="date"]').attributes('max')).toBe(todayIso())
    })
})

describe('the three kinds', () => {
    test('a cash expense has no supplier box, is always paid now, and sends no supplier', async () => {
        const w = open()
        await kind(w, 2).trigger('click')
        expect(w.text()).not.toContain('Supplier')
        expect(w.findAll('.paymode-block .toggle-btns')).toHaveLength(0)
        expect(saveButton(w).text()).toBe('Record cash expense')

        Object.assign(state(w).form, { vendor_id: 1, category_id: 4, amount: 40 }) // picked before switching
        await saveButton(w).trigger('click')
        expect(saved[0].data.vendor_id).toBeNull()
        expect(saved[0].data.mode).toBe('now')
    })

    test('switching to cash puts the payment back to "pay now"', async () => {
        const w = open()
        await modeButton(w, 1).trigger('click') // pay later
        await kind(w, 2).trigger('click')
        expect(state(w).form.mode).toBe('now')
    })

    test('recurring asks how often and how many times, and posts to the recurring address', async () => {
        const w = open()
        await kind(w, 1).trigger('click')
        expect(w.text()).toContain('To Be Repeated For')
        expect(w.findAll('select option').map((o) => o.attributes('value'))).toEqual(expect.arrayContaining(['weekly', 'monthly', 'q3', 'h6']))

        Object.assign(state(w).form, { vendor_id: 1, category_id: 4, amount: 500, frequency: 'weekly', count: 8 })
        await saveButton(w).trigger('click')
        expect(saved[0].url).toBe('/app.expenses.recurring.store')
        expect(saved[0].data).toMatchObject({ vendor_id: 1, category_id: 4, amount: 500, frequency: 'weekly', count: 8, due_date: null })
        expect(saveButton(w).text()).toBe('Set up recurring expense')
    })

    test('recurring has no instalment option, and explains that the choice covers the first payment only', async () => {
        const w = open()
        await kind(w, 1).trigger('click')
        expect(w.findAll('.paymode-block .toggle-btns button')).toHaveLength(3)
        expect(w.find('.paymode-block .alert.info').exists()).toBe(true)
    })

    test('an instalment chosen before switching to recurring is sent as "pay later"', async () => {
        const w = open()
        await modeButton(w, 3).trigger('click')
        await kind(w, 1).trigger('click')
        await saveButton(w).trigger('click')
        expect(saved[0].data.mode).toBe('later')
    })
})

describe('how it is paid', () => {
    test.each([[0, 'now'], [1, 'later'], [2, 'partial'], [3, 'installment']])('button %i chooses "%s"', async (i, mode) => {
        const w = open()
        await modeButton(w, i).trigger('click')
        expect(state(w).form.mode).toBe(mode)
        expect(modeButton(w, i).classes()).toContain('active')
    })

    test('"pay later" asks in how many days and sends it', async () => {
        const w = open()
        await modeButton(w, 1).trigger('click')
        await w.find('.inp-days').setValue('45')
        Object.assign(state(w).form, { category_id: 4, amount: 10 })
        await saveButton(w).trigger('click')
        expect(saved[0].data).toMatchObject({ mode: 'later', due_in_days: 45 })
    })

    test('"part now" asks the amount now and the days for the rest', async () => {
        const w = open()
        await modeButton(w, 2).trigger('click')
        await w.find('.inp-money').setValue('300')
        Object.assign(state(w).form, { category_id: 4, amount: 1000 })
        await saveButton(w).trigger('click')
        expect(saved[0].data).toMatchObject({ mode: 'partial', amount_now: 300 })
    })

    test('a refusal of the amount now is shown next to it', async () => {
        const w = open()
        await modeButton(w, 2).trigger('click')
        state(w).form.errors.amount_now = 'More than the total.'
        await nextTick()
        expect(w.text()).toContain('More than the total.')
    })
})

describe('instalment preview', () => {
    const planned = async (amount, count, interval, date = '2026-01-01') => {
        const w = open()
        await modeButton(w, 3).trigger('click')
        Object.assign(state(w).form, { amount, installment_count: count, installment_interval_days: interval, date })
        await nextTick()
        return w.findAll('.installment-preview li').map((l) => l.text())
    }

    test('splits evenly and counts from the document date, not today', async () => {
        const lines = await planned(900, 3, 30)
        expect(lines).toHaveLength(3)
        expect(lines[0]).toContain('EGP 300.00')
        expect(lines[0]).toContain('2026-01-31')
        expect(lines[1]).toContain('2026-03-02')
        expect(lines[2]).toContain('2026-04-01')
    })

    test('the last instalment absorbs the rounding, so the total is exact', async () => {
        const lines = await planned(100, 3, 30)
        expect(lines[0]).toContain('33.33')
        expect(lines[1]).toContain('33.33')
        expect(lines[2]).toContain('33.34')
    })

    test('shows nothing without an amount', async () => {
        expect(await planned(null, 3, 30)).toEqual([])
    })

    test('at least two instalments, even if one is typed', async () => {
        expect(await planned(100, 1, 30)).toHaveLength(2)
    })

    test('instalments are sent to the server with the count and the gap in days', async () => {
        const w = open()
        await modeButton(w, 3).trigger('click')
        Object.assign(state(w).form, { category_id: 4, amount: 600, installment_count: 4, installment_interval_days: 15 })
        await saveButton(w).trigger('click')
        expect(saved[0].data).toMatchObject({ mode: 'installment', installment_count: 4, installment_interval_days: 15 })
    })
})

describe('refusals from the server', () => {
    test('each field\'s message appears under it', async () => {
        const w = open()
        Object.assign(state(w).form.errors, { date: 'Bad date', vendor_id: 'Pick a supplier', category_id: 'Pick a category', amount: 'Too big' })
        await nextTick()
        const text = w.findAll('.form-error').map((e) => e.text())
        expect(text).toEqual(expect.arrayContaining(['Bad date', 'Pick a supplier', 'Pick a category', 'Too big']))
    })

    test('a problem with no box of its own is still shown above Save', async () => {
        const w = open()
        state(w).form.errors.installment_count = 'Use between 2 and 24 instalments.'
        await nextTick()
        expect(w.find('.alert.warning').text()).toContain('between 2 and 24')
    })

    test('the same message twice is shown once', async () => {
        const w = open()
        state(w).form.errors.a_field = 'Same words.'
        state(w).form.errors.b_field = 'Same words.'
        await nextTick()
        expect(w.findAll('.alert.warning div')).toHaveLength(1)
    })
})

describe('production labour', () => {
    test('the labour tick-box shows only for a production company', () => {
        expect(open().find('.checkbox-row').exists()).toBe(false)
        signedIn({ businessTypes: ['production'] })
        expect(open().find('.checkbox-row').exists()).toBe(true)
    })

    test('the waiting-labour reminder shows only when there is some', () => {
        signedIn({ businessTypes: ['production'] })
        expect(open({ laborAccruedOutstanding: 0 }).text()).not.toContain('1,500.00')
        expect(open({ laborAccruedOutstanding: 1500 }).text()).toContain('EGP 1,500.00')
    })

    // A payroll settles at most its own amount; the rest of the estimate keeps
    // waiting; anything above the estimate becomes cost. The server applies the
    // same rule — this is the preview of it.
    const preview = async (waiting, amount) => {
        signedIn({ businessTypes: ['production'] })
        const w = open({ laborAccruedOutstanding: waiting })
        Object.assign(state(w).form, { is_production_labor: true, amount })
        await nextTick()
        return w.find('[data-test="labor-preview"]')
    }

    test('a small payroll is shown to settle only its own amount, the rest keeps waiting', async () => {
        const text = (await preview(28000, 1000)).text()
        expect(text).toContain('settles EGP 1,000.00 of the EGP 28,000.00')
        expect(text).toContain('EGP 0.00 is added to cost of goods sold')
        expect(text).toContain('EGP 27,000.00 keeps waiting')
    })

    test('a payroll above the estimate is shown to add the extra to cost', async () => {
        const text = (await preview(1500, 1800)).text()
        expect(text).toContain('settles EGP 1,500.00')
        expect(text).toContain('EGP 300.00 is added to cost of goods sold')
        expect(text).toContain('EGP 0.00 keeps waiting')
    })

    test('no preview without the tick or without an amount', async () => {
        signedIn({ businessTypes: ['production'] })
        const w = open({ laborAccruedOutstanding: 500 })
        expect(w.find('[data-test="labor-preview"]').exists()).toBe(false)
        Object.assign(state(w).form, { is_production_labor: true, amount: null })
        await nextTick()
        expect(w.find('[data-test="labor-preview"]').exists()).toBe(false)
    })
})

describe('adding and renaming on the spot', () => {
    test('a new supplier is created, added to the list and picked', async () => {
        axios.post.mockResolvedValue({ data: { id: 77, name: 'Fresh Co' } })
        const w = open()
        await w.findAll('select')[0].setValue('__new__')
        await w.find('input.blank-input:not([type="number"])').setValue('Fresh Co')
        await w.find('input.blank-input:not([type="number"])').trigger('keydown.enter')
        await flushPromises()
        expect(axios.post.mock.calls[0][0]).toBe('/app.vendors.store')
        expect(axios.post.mock.calls[0][1]).toEqual({ name: 'Fresh Co', type: 'vendor' })
        expect(state(w).form.vendor_id).toBe(77)
        expect(state(w).vendorList.map((v) => v.id)).toContain(77)
    })

    test('a new category is created as an expense category', async () => {
        axios.post.mockResolvedValue({ data: { id: 88, name: 'Fuel' } })
        const w = open()
        await w.findAll('select')[1].setValue('__new__')
        await w.find('input.blank-input:not([type="number"])').setValue('Fuel')
        await w.find('input.blank-input:not([type="number"])').trigger('keydown.enter')
        await flushPromises()
        expect(axios.post.mock.calls[0][1]).toEqual({ name: 'Fuel', kind: 'expense' })
        expect(state(w).form.category_id).toBe(88)
    })

    test('the pencil appears only once a supplier is picked, and renames them', async () => {
        axios.patch.mockResolvedValue({ data: { id: 1, name: 'Nile Supplies Ltd' } })
        const w = open()
        expect(w.find('.inline-icon-btn').exists()).toBe(false)
        state(w).form.vendor_id = 1
        await nextTick()
        await w.find('.inline-icon-btn').trigger('click')
        const box = w.find('.rename-modal input')
        expect(box.element.value).toBe('Nile Supplies')
        await box.setValue('Nile Supplies Ltd')
        await w.find('.rename-modal .btn-primary').trigger('click')
        await flushPromises()
        expect(axios.patch.mock.calls[0][0]).toBe('/app.vendors.update/1')
        expect(state(w).vendorList[0].name).toBe('Nile Supplies Ltd')
        expect(w.find('.rename-modal').exists()).toBe(false)
    })
})

describe('the list of expenses', () => {
    test('says so when there are none', () => {
        expect(open().text()).toContain('No expenses')
    })

    test('shows supplier, category, date and what is paid of the total', () => {
        const w = open({ expenses: { data: [expense({ paid_amount: 400 })], links: [] } })
        const item = w.find('.settle-item').text()
        expect(item).toContain('Nile Supplies — Rent')
        expect(item).toContain('2026-11-30')
        expect(item).toContain('EGP 400.00 / EGP 1,000.00')
    })

    test('marks the instalments of a recurring series, e.g. 3/12', () => {
        const w = open({ expenses: { data: [expense({ is_recurring: true, recurring_index: 3, recurring_count: 12 })], links: [] } })
        expect(w.find('.settle-item .badge').text()).toBe('3/12')
    })

    test('recurring plans show progress, and "all paid" when finished', () => {
        const w = open({ recurringSeries: [
            { recurring_id: 'r1', vendor: 'Landlord', category: 'Rent', amount: 500, frequency: 'monthly', has_unpaid: true, paid_count: 2, total_count: 12, next_due: '2026-12-31' },
            { recurring_id: 'r2', vendor: 'Gym', category: 'Fees', amount: 90, frequency: 'weekly', has_unpaid: false, paid_count: 4, total_count: 4, next_due: null },
        ] })
        const items = w.findAll('.settle-item').map((i) => i.text())
        expect(items[0]).toContain('2/12')
        expect(items[0]).toContain('2026-12-31')
        expect(items[1]).toContain('All paid')
    })
})

describe('correcting a saved expense', () => {
    const editing = async (over = {}) => {
        const w = open({ expenses: { data: [expense(over)], links: [] } })
        const edit = w.findAll('.settle-item .btn-ghost').find((b) => b.text() === 'Edit')
        await edit.trigger('click')
        return w
    }

    test('Edit loads the expense into the form and hides the kind and payment pickers', async () => {
        const w = await editing()
        expect(state(w).form.amount).toBe(1000)
        expect(state(w).form.category_id).toBe(4)
        expect(w.find('.alert.info').exists()).toBe(true)
        expect(w.findAll('.toggle-btns')).toHaveLength(0)
        expect(saveButton(w).text()).toBe('Save changes')
    })

    test('an expense with nothing paid saves straight away to its own address', async () => {
        const w = await editing()
        state(w).form.amount = 1200
        await saveButton(w).trigger('click')
        expect(w.find('.confirm-dialog').exists()).toBe(false)
        expect(saved[0].method).toBe('put')
        expect(saved[0].url).toBe('/app.expenses.update/9')
        expect(Object.keys(saved[0].data).sort()).toEqual(['amount', 'category_id', 'date', 'due_date', 'is_production_labor', 'vendor_id'])
        expect(saved[0].data.amount).toBe(1200)
    })

    test('when something was already paid, it asks first and says what changes', async () => {
        const w = await editing({ paid_amount: 600 })
        state(w).form.amount = 1500
        await saveButton(w).trigger('click')
        expect(saved).toHaveLength(0)
        const dialog = w.find('.confirm-dialog')
        expect(dialog.exists()).toBe(true)
        expect(dialog.text()).toContain('EGP 600.00')
        expect(dialog.text()).toContain('EGP 1,500.00')
        expect(dialog.text()).toContain('EGP 900.00')
    })

    test('confirming then saves; Cancel in the question saves nothing', async () => {
        const w = await editing({ paid_amount: 600 })
        state(w).form.amount = 500 // less than paid → a surplus
        await saveButton(w).trigger('click')
        await w.find('.confirm-dialog .btn-ghost').trigger('click')
        expect(saved).toHaveLength(0)

        await saveButton(w).trigger('click')
        await w.find('.confirm-dialog .btn-primary').trigger('click')
        expect(saved).toHaveLength(1)
        expect(saved[0].data.amount).toBe(500)
    })

    test('a date can be cleared: an empty due date is sent as null', async () => {
        const w = await editing({ due_date: '2026-12-31' })
        state(w).form.due_date = ''
        await saveButton(w).trigger('click')
        expect(saved[0].data.due_date).toBeNull()
    })

    test('Cancel edit empties the form and brings the pickers back', async () => {
        const w = await editing()
        await w.find('.submit-row .btn-ghost').trigger('click')
        expect(state(w).form.amount).toBeNull()
        expect(w.findAll('.toggle-btns').length).toBeGreaterThan(0)
    })

    test('after the save succeeds the edit closes', async () => {
        const w = await editing()
        await saveButton(w).trigger('click')
        saved[0].options.onSuccess()
        await nextTick()
        expect(w.find('.alert.info').exists()).toBe(false)
        expect(state(w).editingExpense).toBeNull()
    })
})

describe('deleting', () => {
    const withExpense = (over = {}) => open({ expenses: { data: [expense(over)], links: [] } })
    const deleteButton = (w) => w.findAll('.settle-item .btn-ghost').find((b) => b.text() === 'Delete')

    test('only a company admin sees Delete', () => {
        expect(deleteButton(withExpense())).toBeDefined()
        signedIn({ role: 'employee' })
        expect(deleteButton(withExpense())).toBeUndefined()
    })

    test('asks first, then deletes that expense', async () => {
        const w = withExpense()
        await deleteButton(w).trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete.mock.calls[0][0]).toBe('/app.expenses.destroy/9')
    })

    test('warns that its payments go too, with their number and total', async () => {
        const w = withExpense({ payments_count: 2, paid_amount: 450 })
        await deleteButton(w).trigger('click')
        const message = w.find('.confirm-dialog__message').text()
        expect(message).toContain('2')
        expect(message).toContain('EGP 450.00')
    })

    test('Cancel remaining on a recurring plan asks, then cancels that plan', async () => {
        const w = open({ recurringSeries: [{ recurring_id: 'r1', vendor: 'L', category: 'R', amount: 5, frequency: 'monthly', has_unpaid: true, paid_count: 1, total_count: 3 }] })
        await w.find('.settle-item .btn-ghost').trigger('click')
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete.mock.calls[0][0]).toBe('/app.expenses.recurring.cancel/r1')
    })

    test('an employee cannot cancel a recurring plan', () => {
        signedIn({ role: 'employee' })
        const w = open({ recurringSeries: [{ recurring_id: 'r1', vendor: 'L', category: 'R', amount: 5, frequency: 'monthly', has_unpaid: true, paid_count: 1, total_count: 3 }] })
        expect(w.find('.settle-item .btn-ghost').exists()).toBe(false)
    })
})
