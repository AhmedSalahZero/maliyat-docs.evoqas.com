// ══════════════════════════════════════════════════════════════════
//  adminPages.test.js — the platform owner's screens
//
//  Overview numbers, Activity log (filters, grouping by day),
//  Companies (add, users list, subscription end date, switch off,
//  permanent delete that needs the company name typed).
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import { router } from '@inertiajs/vue3'

import AdminDashboard from '@/Pages/Admin/Dashboard.vue'
import Activity from '@/Pages/Admin/Activity/Index.vue'
import Companies from '@/Pages/Admin/Companies/Index.vue'
import AdminLayout from '@/Layouts/AdminLayout.vue'

const layout = { AdminLayout: { template: '<div><slot /></div>' } }
const open = (page, props) => openPage(page, props, layout)
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => {
    saved.length = 0; router.get.mockReset(); router.patch.mockReset()
    signedIn({ role: 'super_admin', currency: 'EGP', businessTypes: [] })
})
afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

describe('Platform overview', () => {
    test('shows the three counts', () => {
        const w = open(AdminDashboard, { companies_count: 1200, active_companies_count: 1100, users_count: 5 })
        const values = w.findAll('.adm-kpi-card__value').map((e) => e.text())
        expect(values).toEqual(['1,200', '1,100', '5'])
    })

    test('has a link to the companies list', () => {
        expect(open(AdminDashboard, {}).find('a, [href]').attributes('href')).toBe('/admin.companies.index')
    })

    test('with nothing yet it shows zeros', () => {
        expect(open(AdminDashboard, {}).findAll('.adm-kpi-card__value').map((e) => e.text())).toEqual(['0', '0', '0'])
    })
})

describe('Logout button', () => {
    test('is sent while the background worker is still installing', async () => {
        router.post.mockReset()
        Object.defineProperty(window, 'caches', { configurable: true, value: { keys: async () => [] } })
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { getRegistrations: async () => [{ unregister: () => new Promise(() => {}) }] } })
        const route = (name) => (name ? `/${name}` : { current: () => false })
        const w = openPage(AdminLayout, {}, {}, { mocks: { route } })
        await btn(w, 'Logout').trigger('click')
        await flushPromises()
        delete navigator.serviceWorker
        expect(router.post).toHaveBeenCalledWith('/logout')
    })
})

describe('Activity', () => {
    const row = (over = {}) => ({ date: '2026-12-01', time: '09:10', user_id: 1, user_name: 'Omar', user_email: 'o@x.com', company_name: 'Nile Star', user_role: 'employee', is_active: true, ...over })
    const props = (rows = [], filters = {}) => ({
        rows: { data: rows, links: [] }, summary: { today: 3, this_week: 9, this_month: 20, total_users: 40 },
        companies: [{ id: 1, name: 'Nile Star' }], filters: { from: '2026-12-01', to: '2026-12-10', ...filters },
    })

    test('shows the four headline numbers', () => {
        expect(open(Activity, props()).findAll('.adm-activity__stat-value').map((e) => e.text())).toEqual(['3', '9', '20', '40'])
    })

    test('nobody opened the app: says so', () => {
        expect(open(Activity, props()).text()).toContain('Nobody opened the app in this range.')
    })

    test('people are grouped by day, with a count that agrees in number', () => {
        const w = open(Activity, props([row(), row({ user_id: 2, user_name: 'Mona' }), row({ date: '2026-11-30', user_id: 3 })]))
        const days = w.findAll('.adm-activity__day')
        expect(days).toHaveLength(2)
        expect(days[0].find('.adm-activity__day-count').text()).toBe('2 people')
        expect(days[1].find('.adm-activity__day-count').text()).toBe('1 person')
    })

    test('only neighbouring rows of the same date are merged', () => {
        const w = open(Activity, props([row(), row({ date: '2026-11-30', user_id: 2 }), row({ user_id: 3 })]))
        expect(state(w).grouped).toHaveLength(3)
    })

    test('a deactivated person is marked; roles read Admin / Employee', () => {
        const w = open(Activity, props([row({ is_active: false, user_role: 'company_admin' })]))
        expect(w.text()).toContain('Deactivated')
        expect(w.text()).toContain('Admin')
        expect(state(w).roleLabel('employee')).toBe('Employee')
    })

    test('the day heading is a readable date', () => {
        expect(state(open(Activity, props())).weekday('2026-12-01')).toMatch(/^Tuesday,? 1 Dec 2026$/)
    })

    test('Apply sends the filters; blank ones are left out', () => {
        const w = open(Activity, props())
        state(w).applyFilters()
        expect(router.get.mock.calls[0][1]).toEqual({ from: '2026-12-01', to: '2026-12-10', company_id: undefined, q: undefined })
        expect(router.get.mock.calls[0][0]).toBe('/admin.activity.index')
    })

    test('dates entered the wrong way round are swapped', () => {
        const w = open(Activity, props([], { from: '2026-12-10', to: '2026-12-01' }))
        state(w).applyFilters()
        expect(router.get.mock.calls[0][1]).toMatchObject({ from: '2026-12-01', to: '2026-12-10' })
        expect(state(w).form.from).toBe('2026-12-01')
    })

    test('picking a company filters by it', async () => {
        const w = open(Activity, props())
        await w.find('#act-company').setValue('1')
        expect(router.get.mock.calls.at(-1)[1].company_id).toBe(1)
    })

    test('typing in the search waits, then asks once', async () => {
        vi.useFakeTimers()
        const w = open(Activity, props())
        state(w).form.q = 'o'; await w.vm.$nextTick()
        state(w).form.q = 'om'; await w.vm.$nextTick()
        expect(router.get).not.toHaveBeenCalled()
        vi.advanceTimersByTime(400)
        expect(router.get).toHaveBeenCalledTimes(1)
        expect(router.get.mock.calls[0][1].q).toBe('om')
    })

    test('Reset clears everything and asks with no filters', async () => {
        const w = open(Activity, props([], { q: 'x', company_id: 1 }))
        await btn(w, 'Reset').trigger('click')
        expect(state(w).form).toEqual({ from: '', to: '', company_id: '', q: '' })
        expect(router.get.mock.calls.at(-1)[1]).toEqual({})
    })
})

describe('Companies', () => {
    const company = (over = {}) => ({
        id: 3, name: 'Nile Star', name_ar: 'نجم النيل', currency: 'EGP', users_count: 2, created_at: '2026-01-05', is_active: true,
        trial_ends_at: '2027-01-01', trial_ends_time: null, trial_days_left: 30, trial_lapsed: false,
        users: [{ id: 1, name: 'Hana', email: 'h@x.com', phone: null, role: 'company_admin', last_login_at: null, is_active: true }], ...over,
    })
    const open2 = (rows = [company()]) => open(Companies, { companies: { data: rows, links: [] } })

    test('lists each company with currency, users, dates and status', () => {
        const text = open2().find('tbody').text()
        for (const p of ['Nile Star', 'نجم النيل', 'EGP', '2026-01-05', '30 days left', 'Active']) expect(text).toContain(p)
    })

    test('an empty list says so', () => {
        expect(open2([]).text()).toContain('No companies yet.')
    })

    test('the subscription cell: no end date, ended, one day, last day', () => {
        expect(open2([company({ trial_ends_at: null })]).text()).toContain('No end date')
        expect(open2([company({ trial_lapsed: true })]).text()).toContain('Ended')
        const w = open2()
        expect(state(w).daysLeftLabel({ trial_days_left: 1 })).toBe('1 day left')
        expect(state(w).daysLeftLabel({ trial_days_left: 0 })).toBe('Last day today')
        expect(state(w).daysLeftLabel({ trial_days_left: 0, trial_ends_time: '18:00' })).toBe('Ends today at 18:00')
        expect(state(w).endsOn({ trial_ends_at: '2027-01-01', trial_ends_time: '18:00' })).toBe('2027-01-01 18:00')
    })

    test('the last week is flagged as soon', () => {
        expect(open2([company({ trial_days_left: 5 })]).find('.adm-companies__days-left--soon').exists()).toBe(true)
        expect(open2().find('.adm-companies__days-left--soon').exists()).toBe(false)
    })

    test('an inactive company shows Inactive', () => {
        expect(open2([company({ is_active: false })]).find('tbody .badge.warn').text()).toBe('Inactive')
    })

    describe('adding', () => {
        test('+ Add company opens an empty sheet with EGP', async () => {
            const w = open2()
            await btn(w, '+ Add company').trigger('click')
            expect(state(w).showAddSheet).toBe(true)
            expect(state(w).form).toMatchObject({ name: '', currency: 'EGP' })
        })

        test('submitting posts the company and its first admin; success closes the sheet', async () => {
            const w = open2()
            await btn(w, '+ Add company').trigger('click')
            Object.assign(state(w).form, { name: 'New Co', admin_name: 'Sara', admin_email: 's@x.com', admin_password: 'Secret#123', admin_password_confirmation: 'Secret#123' })
            await w.find('form').trigger('submit')
            expect(saved[0]).toMatchObject({ method: 'post', url: '/admin.companies.store' })
            expect(saved[0].data).toMatchObject({ name: 'New Co', admin_email: 's@x.com' })
            saved[0].options.onSuccess()
            expect(state(w).showAddSheet).toBe(false)
        })

        test('Cancel closes it', async () => {
            const w = open2()
            await btn(w, '+ Add company').trigger('click')
            await btn(w, 'Cancel').trigger('click')
            expect(state(w).showAddSheet).toBe(false)
        })

        test('opening it again starts empty', async () => {
            const w = open2()
            await btn(w, '+ Add company').trigger('click')
            state(w).form.name = 'typed'
            state(w).showAddSheet = false
            await btn(w, '+ Add company').trigger('click')
            expect(state(w).form.name).toBe('')
        })
    })

    describe('users', () => {
        test('Users opens the list for that company, and Close shuts it', async () => {
            const w = open2()
            await btn(w, 'Users').trigger('click')
            expect(w.text()).toContain('Nile Star — Users (1)')
            expect(w.text()).toContain('h@x.com')
            expect(w.text()).toContain('Never')
            await btn(w, 'Close').trigger('click')
            expect(state(w).usersTarget).toBeNull()
        })
    })

    describe('subscription end date', () => {
        const openSheet = async (c = company()) => { const w = open2([c]); await btn(w, 'Subscription').trigger('click'); return w }

        test('the sheet starts with the current end date', async () => {
            const w = await openSheet()
            expect(state(w).trialForm).toMatchObject({ trial_ends_at: '2027-01-01', unlimited: false })
        })

        test('a company with no end date starts as unlimited', async () => {
            const w = await openSheet(company({ trial_ends_at: null }))
            expect(state(w).trialForm.unlimited).toBe(true)
        })

        test('a lapsed date is not offered again', async () => {
            const w = await openSheet(company({ trial_lapsed: true, trial_ends_at: '2025-01-01' }))
            expect(state(w).trialForm.trial_ends_at).toBe('')
        })

        test('saving sends the date only; unlimited sends just that', async () => {
            const w = await openSheet()
            state(w).submitTrial()
            expect(saved[0]).toMatchObject({ method: 'patch', url: '/admin.companies.trial/3', data: { unlimited: false, trial_ends_at: '2027-01-01' } })
            state(w).trialForm.unlimited = true
            state(w).submitTrial()
            expect(saved[1].data).toEqual({ unlimited: true })
            saved[1].options.onSuccess()
            expect(state(w).trialTarget).toBeNull()
        })

        test('a deactivated company shows a warning on the sheet', async () => {
            expect((await openSheet(company({ is_active: false }))).text()).toContain('This company is deactivated.')
        })

        test('the date cannot be in the past', async () => {
            const w = await openSheet()
            expect(w.find('input[type=date]').attributes('min')).toBe(state(w).todayLocal())
        })
    })

    describe('switching off', () => {
        test('asks first; the question names the company; yes sends the toggle', () => {
            const confirm = vi.fn(() => true)
            vi.stubGlobal('confirm', confirm)
            const w = open2()
            state(w).toggleActive(company())
            expect(confirm).toHaveBeenCalledWith('Deactivate Nile Star?')
            expect(router.patch).toHaveBeenCalledWith('/admin.companies.toggle-active/3', {}, { preserveScroll: true })
        })

        test('no means nothing happens', () => {
            vi.stubGlobal('confirm', vi.fn(() => false))
            state(open2()).toggleActive(company())
            expect(router.patch).not.toHaveBeenCalled()
        })

        test('an inactive company is asked about reactivating', () => {
            const confirm = vi.fn(() => false)
            vi.stubGlobal('confirm', confirm)
            state(open2()).toggleActive(company({ is_active: false }))
            expect(confirm).toHaveBeenCalledWith('Reactivate Nile Star?')
        })
    })

    describe('permanent delete', () => {
        const openSheet = async () => { const w = open2(); await w.find('.adm-companies__delete-btn').trigger('click'); return w }
        const deleteButton = (w) => w.find('.btn-danger')

        test('the sheet warns how many users go with it', async () => {
            const w = await openSheet()
            expect(w.text()).toContain('2 user accounts')
            expect(w.text()).toContain('cannot be undone')
        })

        test('the button stays off until the exact company name is typed', async () => {
            const w = await openSheet()
            expect(deleteButton(w).attributes('disabled')).toBeDefined()
            await w.find('.modal-sheet input[type=text]').setValue('nile star')
            expect(deleteButton(w).attributes('disabled')).toBeDefined()
            await w.find('.modal-sheet input[type=text]').setValue('Nile Star')
            expect(deleteButton(w).attributes('disabled')).toBeUndefined()
        })

        test('with a wrong name nothing is sent, even by pressing Enter', async () => {
            const w = await openSheet()
            state(w).deleteConfirmText = 'wrong'
            state(w).confirmDelete()
            expect(saved).toHaveLength(0)
        })

        test('with the right name it sends the delete and closes', async () => {
            const w = await openSheet()
            await w.find('.modal-sheet input[type=text]').setValue('Nile Star')
            await deleteButton(w).trigger('click')
            expect(saved[0]).toMatchObject({ method: 'delete', url: '/admin.companies.destroy/3' })
            saved[0].options.onSuccess()
            expect(state(w).deleteTarget).toBeNull()
        })

        test('Cancel closes and forgets what was typed', async () => {
            const w = await openSheet()
            state(w).deleteConfirmText = 'Nile'
            await btn(w, 'Cancel').trigger('click')
            expect(state(w).deleteTarget).toBeNull()
            expect(state(w).deleteConfirmText).toBe('')
        })

        test('a single user is written in the singular', async () => {
            const w = open2([company({ users_count: 1 })])
            await w.find('.adm-companies__delete-btn').trigger('click')
            expect(w.text()).toContain('1 user account')
            expect(w.text()).not.toContain('1 user accounts')
        })
    })
})
