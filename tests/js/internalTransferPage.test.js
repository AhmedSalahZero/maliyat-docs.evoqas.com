// ══════════════════════════════════════════════════════════════════
//  internalTransferPage.test.js — Internal Money Transfer screen
//
//  Real clicks on: the type selector, the amount and date, the
//  Transfer button, the history list and the admin-only Delete.
//  The server re-checks the balance; the screen shows the figure and
//  the server's refusal.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'
import { todayIso } from '@/Utils/date.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)

import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/InternalTransfers/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' } }
const balances = { cash: 1000, bank: 5000, wallet: 250.5 }
const row = (over = {}) => ({ id: 7, type: 'bank_to_cash', amount: 300, date: '2026-12-01', note: 'Daily takings', ...over })
const transfers = (data = [], links = []) => ({ data, links })

const open = (props = {}) => openPage(Page, { balances, transfers: transfers(), ...props }, layout)
const hint = (w) => w.findAll('.meta').map((m) => m.text()).find((x) => x.startsWith('Current balance in')) ?? ''
const sendButton = (w) => w.find('button.submit-btn, .submit-row button')

beforeEach(() => { saved.length = 0; signedIn({ role: 'company_admin', currency: 'EGP' }) })

describe('what the screen shows', () => {
    test('shows what is held in the safe, the bank and the wallet', () => {
        const w = open()
        const boxes = w.findAll('.balance-box').map((b) => b.text())
        expect(boxes).toHaveLength(3)
        expect(boxes[0]).toContain('Safe')
        expect(boxes[0]).toContain('EGP 1,000.00')
        expect(boxes[1]).toContain('Bank')
        expect(boxes[1]).toContain('EGP 5,000.00')
        expect(boxes[2]).toContain('Electronic wallet')
        expect(boxes[2]).toContain('EGP 250.50')
    })

    test('offers all six kinds of transfer, bank to safe first', () => {
        const w = open()
        const options = w.findAll('select option').map((o) => o.text())
        expect(options).toHaveLength(6)
        expect(options[0]).toBe('Transfer Money from Bank to Safe')
        expect(options).toContain('Transfer Money from Safe to Bank')
        expect(options).toContain('Transfer Money from Wallet to Safe')
    })

    test('the options read in Arabic when the app is in Arabic', async () => {
        const w = open()
        useAuthStore().setLocaleLocal('ar')
        await nextTick()
        const options = w.findAll('select option').map((o) => o.text())
        expect(options[0]).toBe('تحويل أموال من البنك للخزينة')
        expect(options[1]).toBe('تحويل أموال من الخزينة للبنك')
    })

    test('the date starts on today and cannot be in the future', () => {
        const w = open()
        const date = w.find('input[type="date"]')
        expect(date.element.value).toBe(todayIso())
        expect(date.attributes('max')).toBe(todayIso())
    })

    test('carries the how-to panel', () => {
        expect(open().findComponent({ name: 'FormInstructions' }).exists()).toBe(true)
    })
})

describe('the "available" hint follows where the money comes from', () => {
    test.each([
        ['bank_to_cash',   'Bank',              '5,000.00'],
        ['cash_to_bank',   'Safe',              '1,000.00'],
        ['wallet_to_bank', 'Electronic wallet', '250.50'],
        ['wallet_to_cash', 'Electronic wallet', '250.50'],
        ['bank_to_wallet', 'Bank',              '5,000.00'],
        ['cash_to_wallet', 'Safe',              '1,000.00'],
    ])('%s takes it from %s', async (type, place, figure) => {
        const w = open()
        await w.find('select').setValue(type)
        const text = hint(w)
        expect(text).toContain(`Current balance in ${place}`)
        expect(text).toContain(figure)
    })

    test('a missing balance counts as zero', () => {
        const w = open({ balances: {} })
        expect(hint(w)).toContain('EGP 0.00')
    })
})

describe('the Transfer button', () => {
    test('sends the type, amount, date and note to the right address', async () => {
        const w = open()
        await w.find('select').setValue('cash_to_bank')
        await w.find('input[type="number"]').setValue('450.75')
        await w.find('input[type="date"]').setValue('2026-12-05')
        await w.find('input[maxlength="255"]').setValue('Banking the takings')
        await sendButton(w).trigger('click')

        expect(saved).toHaveLength(1)
        expect(saved[0].method).toBe('post')
        expect(saved[0].url).toBe('/app.internal-transfers.store')
        expect(saved[0].data).toMatchObject({ type: 'cash_to_bank', amount: 450.75, date: '2026-12-05', note: 'Banking the takings' })
    })

    test('keeps the scroll position while saving', async () => {
        const w = open()
        await sendButton(w).trigger('click')
        expect(saved[0].options.preserveScroll).toBe(true)
    })

    test('after a successful save the amount and note are cleared, the type and date stay', async () => {
        const w = open()
        await w.find('select').setValue('wallet_to_bank')
        await w.find('input[type="number"]').setValue('10')
        await w.find('input[maxlength="255"]').setValue('x')
        await sendButton(w).trigger('click')
        saved[0].options.onSuccess()
        await nextTick()
        expect(state(w).form.amount).toBeNull()
        expect(state(w).form.note).toBe('')
        expect(state(w).form.type).toBe('wallet_to_bank')
    })

    test('the button is locked while the server is working', async () => {
        const w = open()
        state(w).form.processing = true
        await nextTick()
        expect(sendButton(w).attributes('disabled')).toBeDefined()
    })

    test('the server\'s refusal for too large an amount is shown under the amount', async () => {
        const w = open()
        state(w).form.errors.amount = 'You cannot move more than the bank holds on that date.'
        await nextTick()
        expect(w.find('.form-error').text()).toContain('cannot move more than the bank holds')
    })

    test('a refused date and a refused type are shown too', async () => {
        const w = open()
        state(w).form.errors.date = 'Bad date'
        state(w).form.errors.type = 'Bad type'
        await nextTick()
        const text = w.findAll('.form-error').map((e) => e.text())
        expect(text).toEqual(expect.arrayContaining(['Bad date', 'Bad type']))
    })
})

describe('the history', () => {
    test('says so when nothing was transferred yet', () => {
        expect(open().text()).toContain('No transfers recorded yet.')
    })

    test('lists each transfer with kind, amount, date and note', () => {
        const w = open({ transfers: transfers([row(), row({ id: 8, type: 'cash_to_wallet', amount: 50, note: null })]) })
        const items = w.findAll('.settle-item')
        expect(items).toHaveLength(2)
        expect(items[0].text()).toContain('Transfer Money from Bank to Safe')
        expect(items[0].text()).toContain('EGP 300.00')
        expect(items[0].text()).toContain('2026-12-01')
        expect(items[0].text()).toContain('Daily takings')
        expect(items[1].text()).toContain('Transfer Money from Safe to Wallet')
    })
})

describe('deleting a transfer', () => {
    const withRow = () => open({ transfers: transfers([row()]) })

    test('a company admin sees Delete', () => {
        expect(withRow().find('.settle-item .btn-ghost').exists()).toBe(true)
    })

    test('an employee does not', () => {
        signedIn({ role: 'employee' })
        expect(withRow().find('.settle-item .btn-ghost').exists()).toBe(false)
    })

    test('Delete asks first and nothing is deleted yet', async () => {
        const w = withRow()
        await w.find('.settle-item .btn-ghost').trigger('click')
        expect(w.find('.confirm-dialog').exists()).toBe(true)
        expect(router.delete).not.toHaveBeenCalled()
    })

    test('Cancel in the question keeps the transfer', async () => {
        const w = withRow()
        await w.find('.settle-item .btn-ghost').trigger('click')
        await w.find('.confirm-dialog .btn-ghost').trigger('click')
        expect(router.delete).not.toHaveBeenCalled()
    })

    test('confirming deletes that one transfer', async () => {
        const w = withRow()
        await w.find('.settle-item .btn-ghost').trigger('click')
        await w.find('.confirm-dialog .btn-danger').trigger('click')
        expect(router.delete).toHaveBeenCalledTimes(1)
        expect(router.delete.mock.calls[0][0]).toBe('/app.internal-transfers.destroy/7')
    })
})

describe('paging', () => {
    test('shows page links only when there is more than one page', () => {
        const links = [{ url: null, label: '&laquo; Previous' }, { url: '/p1', label: '1', active: true }, { url: '/p2', label: '2' }, { url: '/p2', label: 'Next &raquo;' }]
        expect(open({ transfers: transfers([row()], links) }).findAll('a').length).toBeGreaterThan(0)
        expect(open({ transfers: transfers([row()], []) }).findAll('a')).toHaveLength(0)
    })
})
