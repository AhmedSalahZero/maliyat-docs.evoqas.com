// ══════════════════════════════════════════════════════════════════
//  reportPages.test.js — the report screens
//
//  Date filters, picking a customer / supplier / owner / item,
//  whole-history buttons, running totals, the profit-and-loss
//  layout, Excel / PDF links, and the auditor's views.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { openPage, state, signedIn } from './_pageHelpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import { router } from '@inertiajs/vue3'

import CashFlow from '@/Pages/App/Reports/CashFlow.vue'
import CustomerStatement from '@/Pages/App/Reports/CustomerStatement.vue'
import SupplierStatement from '@/Pages/App/Reports/SupplierStatement.vue'
import InventoryStatement from '@/Pages/App/Reports/InventoryStatement.vue'
import OwnerStatement from '@/Pages/App/Reports/OwnerStatement.vue'
import ProfitAndLoss from '@/Pages/App/Reports/ProfitAndLoss.vue'
import Ledger from '@/Pages/App/Reports/Ledger.vue'
import ExternalAudit from '@/Pages/App/Reports/ExternalAudit.vue'
import ReportsIndex from '@/Pages/App/Reports/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' }, ReportToolbar: true, DonutChart3D: true }
const open = (page, props = {}) => openPage(page, props, layout)
const toolbar = (w) => w.findComponent({ name: 'ReportToolbar' })
const lastGet = () => router.get.mock.calls.at(-1)
const keep = { preserveState: true, preserveScroll: true, replace: true }

beforeEach(() => {
    router.get.mockReset()
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
})

describe('Reports hub', () => {
    test('lists every report as a link to its screen', () => {
        const links = open(ReportsIndex).findAll('a, [href]')
        const hrefs = links.map((l) => l.attributes('href')).filter(Boolean)
        for (const r of ['ledger', 'profit-loss', 'customer-statement', 'supplier-statement', 'cash-flow', 'owner-statement', 'external-audit', 'inventory-statement'])
            expect(hrefs).toContain(`/app.reports.${r}`)
    })

    test('a service business is not offered the inventory statement', () => {
        signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['service'] })
        const hrefs = open(ReportsIndex).findAll('[href]').map((l) => l.attributes('href'))
        expect(hrefs).not.toContain('/app.reports.inventory-statement')
        expect(hrefs).toContain('/app.reports.ledger')
    })
})

describe('Cash flow', () => {
    const props = { from: '2026-01-01', to: '2026-12-31', beginning_cash: 100, cash_in: 500, cash_out: 200, net_flow: 300, current_cash: 400,
        by_method: [{ method: 'cash', direction: 'in', total: '300' }, { method: 'cash', direction: 'out', total: 50 }, { method: 'bank', direction: 'in', total: 200 }] }

    test('Apply asks the server for the chosen dates', async () => {
        const w = open(CashFlow, props)
        state(w).fromInput = '2026-02-01'; state(w).toInput = '2026-02-28'
        await w.find('.report-filters__apply').trigger('click')
        expect(lastGet()).toEqual(['/app.reports.cash-flow', { from: '2026-02-01', to: '2026-02-28' }, keep])
    })

    test('money in and out are grouped per payment method; missing side is zero', () => {
        const rows = state(open(CashFlow, props)).methodRows
        expect(rows).toEqual([{ method: 'cash', in: 300, out: 50 }, { method: 'bank', in: 200, out: 0 }])
    })

    test('the export links carry the period', () => {
        const w = open(CashFlow, props)
        expect(toolbar(w).props('excelHref')).toBe('/app.reports.cash-flow.export?format=excel&from=2026-01-01&to=2026-12-31')
        expect(toolbar(w).props('pdfHref')).toContain('format=pdf')
    })

    test('shows the headline figures', () => {
        const text = open(CashFlow, props).text()
        for (const p of ['100.00', '500.00', '200.00', '400.00']) expect(text).toContain(p)
    })
})

describe('Ledger', () => {
    const props = { from: '2026-01-01', to: '2026-12-31', entries: [
        { id: 1, type: 'sale', date: '2026-03-01', party: 'Salma', amount: 100, balance: 100, status: 'paid' },
        { id: 2, type: 'expense', date: '2026-03-02', party: null, amount: 40, balance: 60, status: 'unpaid' },
    ] }

    test('shows each entry with type, party (— when none), amounts and status', () => {
        const rows = open(Ledger, props).findAll('tbody tr')
        expect(rows).toHaveLength(2)
        expect(rows[0].text()).toContain('Salma')
        expect(rows[0].text()).toContain('EGP 100.00')
        expect(rows[1].text()).toContain('—')
    })

    test('paid and unpaid are coloured differently', () => {
        const badges = open(Ledger, props).findAll('.badge')
        expect(badges[0].classes()).toContain('ok')
        expect(badges[1].classes()).toContain('warn')
    })

    test('an empty period says there are no entries', () => {
        expect(open(Ledger, { ...props, entries: [] }).find('.empty').exists()).toBe(true)
    })

    test('Apply sends the dates; export links carry them', async () => {
        const w = open(Ledger, props)
        state(w).fromInput = '2026-03-01'
        await w.find('.report-filters__apply').trigger('click')
        expect(lastGet()).toEqual(['/app.reports.ledger', { from: '2026-03-01', to: '2026-12-31' }, keep])
        expect(toolbar(w).props('pdfHref')).toBe('/app.reports.ledger.export?format=pdf&from=2026-01-01&to=2026-12-31')
    })
})

describe.each([
    ['Customer statement', CustomerStatement, 'customers', 'customer', 'customer-statement', 'customer'],
    ['Supplier statement', SupplierStatement, 'vendors', 'vendor', 'supplier-statement', 'vendor'],
])('%s', (_name, Page, listKey, oneKey, slug, exportKey) => {
    const list = [{ id: 1, name: 'Salma' }, { id: 2, name: 'Omar' }]
    const entries = [{ date: '2026-03-01', ref: 'INV-1', debit: 100, credit: 0, running_balance: 100 }, { date: '2026-03-05', ref: 'PAY-1', debit: 0, credit: 40, running_balance: 60 }]
    const props = (over = {}) => ({ [listKey]: list, [oneKey]: { id: 1, name: 'Salma' }, entries, balance: 60, opening_balance: 0, from: null, to: null, ...over })

    test('with nobody chosen it asks to choose and shows no toolbar', () => {
        const w = open(Page, props({ [oneKey]: null }))
        expect(w.find('.empty').exists()).toBe(true)
        expect(toolbar(w).exists()).toBe(false)
    })

    test('choosing a person loads that person, keeping any date range', async () => {
        const w = open(Page, props({ [oneKey]: null, from: '2026-01-01' }))
        state(w).from = '2026-01-01'
        await w.find('select').setValue('2')
        expect(lastGet()).toEqual([`/app.reports.${slug}/2`, { from: '2026-01-01' }, keep])
    })

    test('choosing the blank option goes back to the unfiltered screen', async () => {
        const w = open(Page, props())
        await w.find('select').setValue('')
        expect(lastGet()[0]).toBe(`/app.reports.${slug}`)
    })

    test('changing a date reloads the same person with the range', async () => {
        const w = open(Page, props())
        await w.find('input[type=date]').setValue('2026-02-01')
        expect(lastGet()).toEqual([`/app.reports.${slug}/1`, { from: '2026-02-01' }, keep])
    })

    test('shows the entries and the closing balance', () => {
        const w = open(Page, props())
        expect(w.findAll('tbody tr')).toHaveLength(2)
        expect(w.find('.balance-strip').text()).toContain('EGP 60.00')
        expect(w.find('tfoot').text()).toContain('EGP 60.00')
    })

    test('with a date range the first row is "brought forward" with the opening balance', () => {
        const w = open(Page, props({ from: '2026-03-01', opening_balance: 25 }))
        const first = w.find('tbody tr.brought-forward')
        expect(first.exists()).toBe(true)
        expect(first.text()).toContain('EGP 25.00')
    })

    test('whole history clears both dates and reloads', async () => {
        const w = open(Page, props({ from: '2026-03-01', to: '2026-03-31' }))
        const clear = w.find('.field--action button')
        await clear.trigger('click')
        expect(state(w).from).toBe('')
        expect(state(w).to).toBe('')
        expect(lastGet()).toEqual([`/app.reports.${slug}/1`, {}, keep])
    })

    test('the whole-history button appears only when a range is set', () => {
        expect(open(Page, props()).find('.field--action').exists()).toBe(false)
        expect(open(Page, props({ to: '2026-03-31' })).find('.field--action').exists()).toBe(true)
    })

    test('export links name the person and carry the range', () => {
        const w = open(Page, props({ from: '2026-03-01' }))
        state(w).from = '2026-03-01'
        return w.vm.$nextTick().then(() => {
            expect(toolbar(w).props('excelHref')).toBe(`/app.reports.${slug}.export?${exportKey}=1&format=excel&from=2026-03-01`)
        })
    })
})

describe('Owner statement', () => {
    const props = (over = {}) => ({ owners: [{ id: 1, name: 'Karim' }], owner: { id: 1, name: 'Karim' }, type: 'withdrawals', entries: [],
        total_in: 100, total_out: 400, net: -300, opening_balance: 50, closing_balance: 70, running_balance: false, from: null, to: null, ...over })

    test('the headline: net for withdrawals, closing balance when running, total out for profit', () => {
        expect(state(open(OwnerStatement, props())).headlineAmount).toBe(-300)
        expect(state(open(OwnerStatement, props({ running_balance: true }))).headlineAmount).toBe(70)
        expect(state(open(OwnerStatement, props({ type: 'profit' }))).headlineAmount).toBe(400)
    })

    test('switching the type reloads with it; pressing the current type does nothing', () => {
        const w = open(OwnerStatement, props())
        state(w).setType('withdrawals')
        expect(router.get).not.toHaveBeenCalled()
        state(w).setType('profit')
        expect(lastGet()).toEqual(['/app.reports.owner-statement/1', { type: 'profit' }, keep])
    })

    test('choosing another owner keeps the type', () => {
        const w = open(OwnerStatement, props())
        state(w).onOwnerChange({ target: { value: '2' } })
        expect(lastGet()).toEqual(['/app.reports.owner-statement/2', { type: 'withdrawals' }, keep])
    })

    test('"brought forward" shows only for a running balance with a start date', () => {
        expect(state(open(OwnerStatement, props({ running_balance: true, from: '2026-01-01' }))).showBroughtForward).toBe(true)
        expect(state(open(OwnerStatement, props({ running_balance: true }))).showBroughtForward).toBe(false)
        expect(state(open(OwnerStatement, props({ from: '2026-01-01' }))).showBroughtForward).toBe(false)
    })

    test('export links carry owner, type and range', () => {
        const w = open(OwnerStatement, props({ from: '2026-01-01' }))
        state(w).from = '2026-01-01'
        return w.vm.$nextTick().then(() => {
            expect(toolbar(w).props('pdfHref')).toBe('/app.reports.owner-statement.export?format=pdf&type=withdrawals&from=2026-01-01&owner=1')
        })
    })

    test('whole history clears the dates', () => {
        const w = open(OwnerStatement, props({ from: '2026-01-01' }))
        state(w).clearRange()
        expect(state(w).from).toBe('')
        expect(lastGet()[1]).toEqual({ type: 'withdrawals' })
    })
})

describe('Inventory statement', () => {
    const props = (over = {}) => ({ items: [], product_options: [{ id: 1, name: 'Cola' }], total_stock_value: 0, selected_item_id: null, selected: null, history: [], mode: 'quantity', from: null, to: null, ...over })

    test('choosing a product asks for it, keeping the mode', () => {
        const w = open(InventoryStatement, props())
        state(w).onProductChange({ target: { value: '1' } })
        expect(lastGet()).toEqual(['/app.reports.inventory-statement', { item_id: '1', mode: 'quantity' }, keep])
    })

    test('back to all products drops the product', () => {
        const w = open(InventoryStatement, props({ selected_item_id: 1 }))
        state(w).backToAll()
        expect(lastGet()[1].item_id).toBeUndefined()
    })

    test('switching between quantity and value reloads; the same mode does nothing', () => {
        const w = open(InventoryStatement, props({ selected_item_id: 1 }))
        state(w).setMode('quantity')
        expect(router.get).not.toHaveBeenCalled()
        state(w).setMode('value')
        expect(lastGet()[1]).toEqual({ item_id: 1, mode: 'value' })
    })

    test('stock badges: negative, out of stock, healthy', () => {
        const w = open(InventoryStatement, props())
        expect(state(w).stockBadge({ is_negative: true }).cls).toBe('stock-negative')
        expect(state(w).stockBadge({ is_out_of_stock: true }).cls).toBe('stock-out')
        expect(state(w).stockBadge({})).toBeNull()
    })

    test('history rows are named, and priced with the right word', () => {
        const w = open(InventoryStatement, props())
        expect(state(w).historyTypeLabel('purchase')).not.toBe(state(w).historyTypeLabel('sale'))
        expect(state(w).historyTypeLabel('weird')).toBe('weird')
        expect(state(w).priceLabelForRow('sale')).toBe(state(w).priceLabelForRow('sale_return'))
        expect(state(w).priceLabelForRow('purchase')).not.toBe(state(w).priceLabelForRow('sale'))
    })

    test('quantities are formatted for the screen language', async () => {
        const w = open(InventoryStatement, props())
        expect(state(w).qty(1234.567)).toBe('1,234.57')
        useAuthStore().locale = 'ar'
        await w.vm.$nextTick()
        expect(state(w).qty(1234.567)).toBe('1,234.57')
    })

    test('range applies and clears', () => {
        const w = open(InventoryStatement, props({ selected_item_id: 1, from: '2026-01-01' }))
        state(w).from = '2026-02-01'
        state(w).applyRange()
        expect(lastGet()[1]).toEqual({ item_id: 1, mode: 'quantity', from: '2026-02-01' })
        state(w).clearRange()
        expect(lastGet()[1]).toEqual({ item_id: 1, mode: 'quantity' })
    })

    test('export links carry the product and range', () => {
        const w = open(InventoryStatement, props({ selected_item_id: 1 }))
        expect(toolbar(w).props('excelHref')).toBe('/app.reports.inventory-statement.export?format=excel&item_id=1')
    })
})

describe('Profit and loss', () => {
    const props = (over = {}) => ({
        from: '2026-01-01', to: '2026-12-31', revenue: 1000, revenue_percent: 100, cost_of_goods_sold: 600, cost_of_goods_sold_percent: 60,
        gross_profit: 400, gross_profit_percent: 40, operating_expenses: 150, operating_expenses_percent: 15, net_profit: 250, net_profit_percent: 25,
        owners_profit_pay: 0, owners_profit_pay_percent: 0, net_profit_after_owners_draw: 250, net_profit_after_owners_draw_percent: 25,
        income_by_item: [{ item: 'Cola', total: 1000, percent_of_revenue: 100 }],
        expenses_by_category: [{ category: 'Rent', total: 150, percent_of_revenue: 15 }],
        cost_of_goods_sold_by_item: [{ item: 'Cola', total: 600, percent_of_revenue: 60 }, { kind: 'labor_variance', item: null, total: 0, percent_of_revenue: 0 }],
        show_cost_of_goods_sold_by_item: true, ...over })
    const kinds = (w) => state(w).rows.map((r) => r.kind)

    test('layout: revenue block, cost block with gross profit, expenses block, net profit', () => {
        const w = open(ProfitAndLoss, props())
        expect(kinds(w)).toEqual(['heading', 'child', 'total', 'heading', 'child', 'child', 'total', 'result', 'heading', 'child', 'total', 'result'])
        expect(state(w).rows.filter((r) => r.kind === 'result').map((r) => r.amount)).toEqual([400, 250])
    })

    test('the cost block and gross profit are left out when the business has none', () => {
        const w = open(ProfitAndLoss, props({ show_cost_of_goods_sold_by_item: false }))
        expect(kinds(w)).toEqual(['heading', 'child', 'total', 'heading', 'child', 'total', 'result'])
    })

    test('a labour-variance line gets its own name instead of an item', () => {
        const labels = state(open(ProfitAndLoss, props())).rows.map((r) => r.label)
        expect(labels).not.toContain(null)
    })

    test('the owners profit section appears only when the owner took profit', () => {
        expect(kinds(open(ProfitAndLoss, props()))).not.toContain('spacer')
        const w = open(ProfitAndLoss, props({ owners_profit_pay: 100, net_profit_after_owners_draw: 150 }))
        expect(kinds(w).slice(-5)).toEqual(['spacer', 'heading', 'note', 'child', 'total'])
        expect(state(w).rows.at(-1).amount).toBe(150)
    })

    test('percentages show one decimal', () => {
        const w = open(ProfitAndLoss, props())
        expect(state(w).pct(12.345)).toBe('12.3%')
        expect(state(w).pct(null)).toBe('0.0%')
    })

    test('nothing recorded: the empty flag is on', () => {
        const w = open(ProfitAndLoss, props({ income_by_item: [], expenses_by_category: [], cost_of_goods_sold_by_item: [] }))
        expect(state(w).hasAnyRows).toBe(false)
    })

    test('Apply and the export links use the dates', async () => {
        const w = open(ProfitAndLoss, props())
        state(w).toInput = '2026-06-30'
        await w.find('.report-filters__apply').trigger('click')
        expect(lastGet()).toEqual(['/app.reports.profit-loss', { from: '2026-01-01', to: '2026-06-30' }, keep])
        expect(toolbar(w).props('excelHref')).toBe('/app.reports.profit-loss.export?format=excel&from=2026-01-01&to=2026-12-31')
    })
})

describe('External audit (trial balance, balance sheet, journal, account statement)', () => {
    const base = { tb_from: '2026-01-01', tb_to: '2026-12-31', bs_as_of: '2026-12-31', from: '2026-01-01', to: '2026-12-31' }
    const props = (view, over = {}) => ({ view, ...base, trialBalance: { rows: [], total_debit: 0, total_credit: 0, is_balanced: true }, ...over })

    test('each view asks the server with only its own dates', () => {
        const w = open(ExternalAudit, props('trial-balance'))
        state(w).go('trial-balance')
        expect(lastGet()[1]).toEqual({ view: 'trial-balance', tb_from: '2026-01-01', tb_to: '2026-12-31' })
        state(w).go('balance-sheet')
        expect(lastGet()[1]).toEqual({ view: 'balance-sheet', bs_as_of: '2026-12-31' })
        state(w).go('journal')
        expect(lastGet()[1]).toEqual({ view: 'journal', from: '2026-01-01', to: '2026-12-31' })
    })

    test('the account statement asks with the account only once one is picked', () => {
        const w = open(ExternalAudit, props('account-statement', { st_from: '2026-01-01', st_to: '2026-12-31', accounts: [{ id: 7, code: '1000', name: 'Cash', name_ar: 'النقدية' }] }))
        state(w).go('account-statement')
        expect(lastGet()[1]).toEqual({ view: 'account-statement', st_from: '2026-01-01', st_to: '2026-12-31' })
        state(w).pickAccount(7)
        expect(lastGet()[1].account_id).toBe(7)
    })

    test('the toolbar is hidden on the account statement until an account is chosen', () => {
        expect(state(open(ExternalAudit, props('account-statement', { accounts: [] }))).showToolbar).toBe(false)
        expect(state(open(ExternalAudit, props('trial-balance'))).showToolbar).toBe(true)
    })

    test('export links follow the active view', () => {
        expect(toolbar(open(ExternalAudit, props('trial-balance'))).props('excelHref'))
            .toBe('/app.reports.trial-balance.export?tb_from=2026-01-01&tb_to=2026-12-31&format=excel')
        expect(toolbar(open(ExternalAudit, props('balance-sheet'))).props('pdfHref'))
            .toBe('/app.reports.balance-sheet.export?bs_as_of=2026-12-31&format=pdf')
        expect(toolbar(open(ExternalAudit, props('journal', { entries: [] }))).props('excelHref'))
            .toBe('/app.reports.journal.export?from=2026-01-01&to=2026-12-31&format=excel')
    })

    test('account options carry the code, in both languages', () => {
        const w = open(ExternalAudit, props('account-statement', { accounts: [{ id: 7, code: '1000', name: 'Cash', name_ar: 'النقدية' }, { id: 8, code: '2000', name: 'Payables', name_ar: null }] }))
        expect(state(w).accountOptions).toEqual([
            { id: 7, name: '1000 – Cash', name_ar: '1000 – النقدية' },
            { id: 8, name: '2000 – Payables', name_ar: null },
        ])
    })

    test('balances are written with Dr / Cr', () => {
        const w = open(ExternalAudit, props('trial-balance'))
        expect(state(w).balanceText(100, 'debit')).toBe('EGP 100.00 Dr')
        expect(state(w).balanceText(100, 'credit')).toBe('EGP 100.00 Cr')
        expect(state(w).balanceText(0, null)).toBe('EGP 0.00')
    })

    test('account names follow the screen language, falling back to English', async () => {
        const w = open(ExternalAudit, props('trial-balance'))
        expect(state(w).accountName({ name: 'Cash', name_ar: 'النقدية' })).toBe('Cash')
        useAuthStore().locale = 'ar'
        await w.vm.$nextTick()
        expect(state(w).accountName({ name: 'Cash', name_ar: 'النقدية' })).toBe('النقدية')
        expect(state(w).accountName({ name: 'Cash', name_ar: null })).toBe('Cash')
    })

    test('new dates from the server replace what was typed', async () => {
        const w = open(ExternalAudit, props('trial-balance'))
        await w.setProps({ tb_from: '2026-05-01' })
        expect(state(w).tbFrom).toBe('2026-05-01')
    })
})
