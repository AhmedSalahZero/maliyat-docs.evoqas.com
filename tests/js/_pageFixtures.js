// ══════════════════════════════════════════════════════════════════
//  _pageFixtures.js
//
//  Typical data for each page, shaped like what the controllers send.
//  Used by pagesRender.test.js. Not a test itself.
// ══════════════════════════════════════════════════════════════════

const paged = (data = []) => ({ data, links: [], current_page: 1, last_page: 1, total: data.length })

const vendors = [{ id: 1, name: 'Nile Supplies' }]
const customers = [{ id: 1, name: 'Cash customer' }, { id: 2, name: 'Ahmed Trading' }]
const categories = [{ id: 1, name: 'Rent', name_ar: 'إيجار' }]
const channels = [{ id: 1, name: 'Cash', type: 'cash' }, { id: 2, name: 'Bank', type: 'bank' }]
const items = [{ id: 1, name: 'Tea box', uom: 'carton', qty_per_uom: 24, base_unit_name: 'piece' }]
const range = { from: '2026-01-01', to: '2026-12-31' }

export const fixtures = {
    'Admin/Activity/Index': { role: 'super_admin', props: { rows: paged(), summary: {}, companies: [], filters: {} } },
    'Admin/Companies/Index': { role: 'super_admin', props: { companies: paged() } },
    'Admin/Dashboard': { role: 'super_admin', props: { companies_count: 3, active_companies_count: 2, users_count: 9 } },
    'Admin/Feedback/Index': { role: 'super_admin', props: { rows: paged(), counts: { all: 0, new: 0, in_progress: 0, done: 0 }, filters: { status: '', q: '' } } },

    'App/Custodies/Index': { props: { vendors, categories, paymentChannels: channels, custodies: paged() } },
    'App/Dashboard': { props: { period: 'year', period_from: '2026-01-01', period_to: '2026-12-31', revenue: 1000, net_profit: 200 } },
    'App/EquipmentPurchases/Index': { props: { vendors, categories, paymentChannels: channels, purchases: paged() } },
    'App/Expenses/Index': { props: { vendors, categories, paymentChannels: channels, expenses: paged(), recurringSeries: [] } },
    'App/InternalTransfers/Index': { props: { balances: { cash: 100, bank: 200, wallet: 0 }, transfers: paged() } },
    'App/InventoryPurchases/Index': { props: { vendors, items, paymentChannels: channels, purchases: paged() } },
    'App/Lookups/Index': { props: { tab: 'customers', rows: paged(), categories: paged() } },
    'App/OwnerTransactions/Index': { props: { owners: [{ id: 1, name: 'Owner One' }], paymentChannels: channels, transactions: paged() } },
    'App/Payments/Index': { props: { paymentChannels: channels } },
    'App/ProductionOrders/Index': { props: { products: [], rawMaterials: [], orders: paged() } },
    'App/Profile/Index': { props: { user: { id: 1, name: 'Test User', email: 'test@example.com', language: 'en', role: 'company_admin' }, businessTypes: ['trading'] } },
    'App/Reports/CashFlow': { props: { ...range } },
    'App/Reports/CustomerStatement': { props: { customers } },
    'App/Reports/ExternalAudit': { props: { view: 'trial-balance', tb_from: range.from, tb_to: range.to, bs_as_of: range.to, ...range, trialBalance: { rows: [], total_debit: 0, total_credit: 0, is_balanced: true } } },
    'App/Reports/Index': { props: {} },
    'App/Reports/InventoryStatement': { props: { items: [], product_options: [] } },
    'App/Reports/Ledger': { props: { entries: [], ...range } },
    'App/Reports/OwnerStatement': { props: { owners: [] } },
    'App/Reports/ProfitAndLoss': { props: { ...range } },
    'App/Reports/SupplierStatement': { props: { vendors } },
    'App/Sales/Index': { props: { customers, items, paymentChannels: channels, salesChannels: [{ id: 1, name: 'Shop' }], defaultSalesChannelId: 1, cashCustomerId: 1, sales: paged(), drafts: [] } },
    'App/Settings/OpeningBalance': { props: { header: { status: 'draft', opening_date: '2026-01-01', cash_amount: 0, bank_amount: 0 }, lines: null, canManage: true }  },
    'App/Team/Index': { props: { employees: [] } },

    'Auth/ConfirmPassword': { props: {} },
    'Auth/ForgotPassword': { props: {} },
    'Auth/Login': { props: {} },
    'Auth/Register': { props: {} },
    'Auth/ResetPassword': { props: { email: 'a@b.com', token: 'tok' } },
    'Auth/VerifyEmail': { props: { email: 'a@b.com' } },
}
