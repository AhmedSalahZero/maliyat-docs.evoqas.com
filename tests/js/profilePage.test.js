// ══════════════════════════════════════════════════════════════════
//  profilePage.test.js — my profile: name, business types, password
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { saved, openPage, state, signedIn } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import Page from '@/Pages/App/Profile/Index.vue'

const layout = { AppLayout: { template: '<div><slot /></div>' } }
const open = (types = ['trading']) => openPage(Page, { user: { id: 1, name: 'Hana', email: 'hana@x.com' }, businessTypes: types }, layout)

beforeEach(() => { saved.length = 0; signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] }) })

describe('name', () => {
    test('shows my name and a locked email', () => {
        const w = open()
        expect(state(w).profileForm.name).toBe('Hana')
        expect(w.find('#profile-email').attributes('disabled')).toBeDefined()
    })

    test('Save sends only the name by PATCH', async () => {
        const w = open()
        state(w).profileForm.name = 'Hana M'
        await w.findAll('form')[0].trigger('submit')
        expect(saved[0]).toMatchObject({ method: 'patch', url: '/app.profile.update' })
        expect(saved[0].data).toEqual({ name: 'Hana M' })
    })

    test('a server problem shows under the name', async () => {
        const w = open()
        state(w).profileForm.setError('name', 'Name is required.')
        await w.vm.$nextTick()
        expect(w.text()).toContain('Name is required.')
    })
})

describe('business types', () => {
    test('only the company admin sees them', () => {
        expect(open().findAll('input[type=checkbox]')).toHaveLength(3)
        signedIn({ role: 'employee', currency: 'EGP', businessTypes: ['trading'] })
        expect(open().findAll('input[type=checkbox]')).toHaveLength(0)
    })

    test('ticking adds a type, unticking removes it', async () => {
        const w = open()
        const [service] = w.findAll('input[type=checkbox]')
        await service.setValue(true)
        expect(state(w).businessTypeForm.business_types).toContain('service')
        await service.setValue(false)
        expect(state(w).businessTypeForm.business_types).not.toContain('service')
    })

    test('the last type cannot be removed — it falls back to trading', () => {
        const w = open(['production'])
        state(w).toggleBusinessType('production', null)
        expect(state(w).businessTypeForm.business_types).toEqual(['trading'])
    })

    test('Save sends the chosen types', async () => {
        const w = open(['trading', 'production'])
        await w.findAll('form')[1].trigger('submit')
        expect(saved[0]).toMatchObject({ method: 'patch', url: '/app.profile.business-types' })
        expect(saved[0].data.business_types).toEqual(['trading', 'production'])
    })
})

describe('password', () => {
    test('sends current, new and confirmation', async () => {
        const w = open()
        Object.assign(state(w).passwordForm, { current_password: 'Old#1234', password: 'New#12345', password_confirmation: 'New#12345' })
        await w.findAll('form').at(-1).trigger('submit')
        expect(saved[0]).toMatchObject({ method: 'patch', url: '/app.profile.password' })
        expect(saved[0].data).toEqual({ current_password: 'Old#1234', password: 'New#12345', password_confirmation: 'New#12345' })
    })

    test('after success all three boxes are emptied', async () => {
        const w = open()
        Object.assign(state(w).passwordForm, { current_password: 'a', password: 'b', password_confirmation: 'b' })
        await w.findAll('form').at(-1).trigger('submit')
        saved[0].options.onSuccess()
        expect(state(w).passwordForm.password).toBe('')
        expect(state(w).passwordForm.current_password).toBe('')
    })

    test('after a failure only the current password is emptied', async () => {
        const w = open()
        Object.assign(state(w).passwordForm, { current_password: 'a', password: 'b', password_confirmation: 'b' })
        await w.findAll('form').at(-1).trigger('submit')
        saved[0].options.onError()
        expect(state(w).passwordForm.current_password).toBe('')
        expect(state(w).passwordForm.password).toBe('b')
    })
})
