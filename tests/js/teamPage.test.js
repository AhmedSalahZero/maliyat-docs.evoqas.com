// ══════════════════════════════════════════════════════════════════
//  teamPage.test.js — the Team screen (employees of the company)
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import { router } from '@inertiajs/vue3'
import Page from '@/Pages/App/Team/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' } }
const member = (over = {}) => ({ id: 2, name: 'Omar', email: 'omar@x.com', role: 'employee', is_active: true, last_login_at: null, ...over })
const open = (rows = [member()]) => openPage(Page, { employees: rows }, layout)
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)

beforeEach(() => {
    saved.length = 0; router.patch.mockReset()
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
})

describe('the list', () => {
    test('shows name, email, role and status', () => {
        const text = open().text()
        for (const p of ['Omar', 'omar@x.com', 'Active']) expect(text).toContain(p)
    })

    test('count says "1 team member" or "N team members"', () => {
        expect(open().find('.team__count').text()).toBe('1 team member')
        expect(open([member(), member({ id: 3 }), member({ id: 4 })]).find('.team__count').text()).toBe('3 team members')
    })

    test('someone who never signed in shows Never', () => {
        expect(open().text()).toContain('Never')
        expect(state(open()).formatLastLogin('not a date')).toBe(state(open()).formatLastLogin(null))
    })

    test('a real last-login date is formatted, not shown raw', () => {
        const text = state(open()).formatLastLogin('2026-12-01T10:00:00Z')
        expect(text).toContain('2026')
        expect(text).not.toContain('T10')
    })

    test('role label for an employee and an admin', () => {
        const w = open()
        expect(state(w).roleLabel('employee')).not.toBe(state(w).roleLabel('company_admin'))
    })

    test('an employee sees no add / edit / deactivate buttons', () => {
        signedIn({ role: 'employee', currency: 'EGP', businessTypes: ['trading'] })
        const w = open()
        expect(btn(w, '+ Add employee')).toBeUndefined()
        expect(btn(w, 'Edit')).toBeUndefined()
        expect(btn(w, 'Deactivate')).toBeUndefined()
    })
})

describe('adding', () => {
    test('+ Add employee opens an empty form and hides itself', async () => {
        const w = open()
        await btn(w, '+ Add employee').trigger('click')
        expect(w.find('form').exists()).toBe(true)
        expect(btn(w, '+ Add employee')).toBeUndefined()
        expect(state(w).form.name).toBe('')
    })

    test('submitting posts the new colleague', async () => {
        const w = open()
        await btn(w, '+ Add employee').trigger('click')
        Object.assign(state(w).form, { name: 'Mona', email: 'mona@x.com', password: 'Secret#123', password_confirmation: 'Secret#123' })
        await w.find('form').trigger('submit')
        expect(saved[0].method).toBe('post')
        expect(saved[0].url).toBe('/app.team.store')
        expect(saved[0].data).toMatchObject({ name: 'Mona', email: 'mona@x.com', password: 'Secret#123' })
        saved[0].options.onSuccess()
        expect(state(w).formOpen).toBe(false)
    })

    test('problems from the server appear under the fields', async () => {
        const w = open()
        await btn(w, '+ Add employee').trigger('click')
        state(w).form.setError('email', 'Email already used.')
        state(w).form.setError('password', 'Too short.')
        await flushPromises()
        expect(w.text()).toContain('Email already used.')
        expect(w.text()).toContain('Too short.')
    })

    test('Cancel closes and empties the form', async () => {
        const w = open()
        await btn(w, '+ Add employee').trigger('click')
        state(w).form.name = 'typed'
        await btn(w, 'Cancel').trigger('click')
        expect(state(w).formOpen).toBe(false)
        expect(state(w).form.name).toBe('')
    })
})

describe('correcting and switching off', () => {
    test('Edit fills name and email and saves with PATCH to that person', async () => {
        const w = open()
        await btn(w, 'Edit').trigger('click')
        expect(state(w).form).toMatchObject({ name: 'Omar', email: 'omar@x.com' })
        state(w).form.name = 'Omar Ali'
        await w.find('form').trigger('submit')
        expect(saved[0].method).toBe('patch')
        expect(saved[0].url).toBe('/app.team.update/2')
        expect(saved[0].data.name).toBe('Omar Ali')
    })

    test('Deactivate asks first and names the person; confirming sends the toggle', async () => {
        const w = open()
        await btn(w, 'Deactivate').trigger('click')
        expect(router.patch).not.toHaveBeenCalled()
        expect(state(w).confirmMessage).toContain('Omar')
        expect(state(w).confirmMessage).toContain('Deactivate')
        await w.find('.confirm-dialog .btn-danger, .confirm-dialog .btn-primary').trigger('click')
        expect(router.patch.mock.calls[0][0]).toBe('/app.team.toggle-active/2')
    })

    test('an inactive person offers Reactivate with its own question', async () => {
        const w = open([member({ is_active: false })])
        expect(w.text()).toContain('Inactive')
        await btn(w, 'Reactivate').trigger('click')
        expect(state(w).confirmMessage).toContain('Reactivate')
    })

    test('cancelling the question changes nothing', async () => {
        const w = open()
        await btn(w, 'Deactivate').trigger('click')
        await w.find('.confirm-dialog .btn-ghost').trigger('click')
        expect(router.patch).not.toHaveBeenCalled()
    })
})
