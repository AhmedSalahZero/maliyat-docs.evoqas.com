// ══════════════════════════════════════════════════════════════════
//  dashboardPage.test.js — the Home dashboard
//
//  Period buttons, profit and cash figures, the cost-of-goods card
//  that service businesses never see, ranking panels, quick actions.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { openPage, state, signedIn } from './_pageHelpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/Dashboard.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' }, DonutChart3D: true }
const base = {
    period: 'year', period_from: '2026-01-01', period_to: '2026-12-31', revenue: 120000, cost_of_goods_sold: 70000,
    operating_expenses: 20000, net_profit: 30000, beginning_cash: 5000, total_cash_in: 90000, total_cash_out: 60000, cash_balance: 35000,
    open_invoices_count: 4, open_bills_count: 2,
}
const open = (over = {}) => openPage(Page, { ...base, ...over }, layout)

beforeEach(() => {
    router.get.mockReset()
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
})

describe('figures', () => {
    test('shows sales, cost of goods, expenses and profit with the currency, in whole numbers', () => {
        const text = open().find('.home-stats').text()
        for (const p of ['EGP 120,000', 'EGP 70,000', 'EGP 20,000', 'EGP 30,000']) expect(text).toContain(p)
    })

    test('profit is green, a loss is red', () => {
        expect(open().find('.home-stat--net .home-stat__value').classes()).toContain('text-success')
        expect(open({ net_profit: -500 }).find('.home-stat--net .home-stat__value').classes()).toContain('text-danger')
    })

    test('a loss of exactly zero counts as profit colour', () => {
        expect(open({ net_profit: 0 }).find('.home-stat--net .home-stat__value').classes()).toContain('text-success')
    })

    test('the cash row shows beginning, in, out and balance', () => {
        const text = open().find('.stats-row').text()
        for (const p of ['EGP 5,000', 'EGP 90,000', 'EGP 60,000', 'EGP 35,000']) expect(text).toContain(p)
    })

    test('a service-only business does not see the cost of goods card', () => {
        signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['service'] })
        expect(open().find('.home-stat--cogs').exists()).toBe(false)
    })

    test('trading and production businesses do', () => {
        expect(open().find('.home-stat--cogs').exists()).toBe(true)
        signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['production'] })
        expect(open().find('.home-stat--cogs').exists()).toBe(true)
    })

    test('the currency follows the company', () => {
        signedIn({ role: 'company_admin', currency: 'USD', businessTypes: ['trading'] })
        expect(open().find('.home-stats').text()).toContain('USD 120,000')
    })

    test('numbers use the digits 1 2 3 when the screen is Arabic', async () => {
        const w = open()
        useAuthStore().locale = 'ar'
        await w.vm.$nextTick()
        expect(w.find('.home-stats').text()).toContain('120,000')
        expect(w.find('.home-stats').text()).not.toMatch(/[٠-٩]/)
    })

    test('open invoices and bills link to the Payments screen', () => {
        const links = open().findAll('.stat-box--link')
        expect(links).toHaveLength(2)
        expect(links[0].attributes('href')).toBe('/app.payments.index')
        expect(links[0].text()).toContain('4')
        expect(links[1].text()).toContain('2')
    })
})

describe('periods', () => {
    test('three buttons, the current one pressed', () => {
        const buttons = open({ period: 'quarter' }).findAll('.dash-period')
        expect(buttons).toHaveLength(3)
        expect(buttons.map((b) => b.attributes('aria-pressed'))).toEqual(['false', 'true', 'false'])
    })

    test('choosing another period asks the server for it, keeping the page', async () => {
        const w = open()
        await w.findAll('.dash-period')[0].trigger('click')
        expect(router.get).toHaveBeenCalledWith('/app.dashboard', { period: 'month' }, { preserveState: true, preserveScroll: true, replace: true })
    })

    test('choosing the period already shown does nothing', async () => {
        const w = open()
        await w.findAll('.dash-period')[2].trigger('click')
        expect(router.get).not.toHaveBeenCalled()
    })
})

describe('rankings and charts', () => {
    const rows = [
        { name: 'Cola', value: 500, volume: 10, transactions: 9 },
        { name: 'Water', value: 300, volume: 80, transactions: 2 },
        { name: 'Juice', value: 100, volume: 5, transactions: 30 },
    ]

    test('the leader is picked separately by value, volume and number of sales', () => {
        const w = open({ sku_sales: rows })
        const [items] = state(w).panels
        const names = Object.fromEntries(items.measures.map((m) => [m.key, m.leader.name]))
        expect(names).toEqual({ value: 'Cola', volume: 'Water', transactions: 'Juice' })
    })

    test('an empty list is marked empty and has no leader', () => {
        const [items] = state(open()).panels
        expect(items.empty).toBe(true)
        expect(items.measures[0].leader).toBeNull()
        expect(open().text()).toContain('Nothing recorded in this period yet.')
    })

    test('three panels: items, customers, suppliers', () => {
        expect(state(open({ top_customers: rows, top_suppliers: rows })).panels.map((p) => p.titleKey))
            .toEqual(['rank_top_item', 'rank_top_customer', 'rank_top_supplier'])
    })

    test('the leader value is written as money', () => {
        const w = open({ top_customers: rows })
        expect(state(w).panels[1].measures[0].format(rows[0])).toBe('EGP 500')
    })

    test('chart slices are built from the chart rows only', () => {
        const w = open({ sku_sales_chart: [{ name: 'Cola', value: 5, extra: 1 }], sku_sales_total: 5 })
        expect(state(w).donutSlices).toEqual([{ name: 'Cola', value: 5 }])
        expect(state(w).skuTotal).toBe(5)
    })

    test('sales channels are named in Arabic on the Arabic screen, falling back to English', async () => {
        const w = open({ sales_by_channel: [{ name: 'Shop', name_ar: 'المحل', value: 10 }, { name: 'Online', name_ar: null, value: 5 }], sales_by_channel_total: 15 })
        expect(state(w).channelLabel({ name: 'Shop', name_ar: 'المحل' })).toBe('Shop')
        useAuthStore().locale = 'ar'
        await w.vm.$nextTick()
        expect(state(w).channelLabel({ name: 'Shop', name_ar: 'المحل' })).toBe('المحل')
        expect(state(w).channelLabel({ name: 'Online', name_ar: null })).toBe('Online')
        expect(state(w).channelTotal).toBe(15)
    })

    test('big totals are shortened for the middle of the chart', () => {
        const w = open({ sku_sales_total: 1500000, sales_by_channel: [{ name: 'Shop', value: 2500 }], sales_by_channel_total: 2500 })
        expect(state(w).skuTotalCompact).toBe('EGP 1.5M')
        expect(state(w).channelTotalCompact).toBe('EGP 2.5K')
    })
})

describe('quick actions', () => {
    test('a service business is not offered stock actions', () => {
        const trading = open().findAll('.home-action').length
        signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['service'] })
        expect(open().findAll('.home-action').length).toBeLessThan(trading)
    })

    test('every quick action links to a real screen', () => {
        for (const link of open().findAll('.home-action')) expect(link.attributes('href')).toMatch(/^\/app\./)
    })
})
