// ══════════════════════════════════════════════════════════════════
//  sharedComponents.test.js — the building blocks used on many screens
//
//  ConfirmDialog, RenameModal, ComboSelect, FormInstructions,
//  PasswordInput and AppIcon: what shows, what each button does,
//  and what the component tells its parent.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { freshPinia } from './_pageHelpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)

import ConfirmDialog from '@/Components/App/ConfirmDialog.vue'
import RenameModal from '@/Components/App/RenameModal.vue'
import ComboSelect from '@/Components/App/ComboSelect.vue'
import FormInstructions from '@/Components/App/FormInstructions.vue'
import PasswordInput from '@/Components/PasswordInput.vue'
import AppIcon from '@/Components/App/AppIcon.vue'

let pinia
beforeEach(() => { localStorage.clear(); pinia = freshPinia() })
const open = (component, props = {}, options = {}) => mount(component, { props, global: { plugins: [pinia] }, ...options })

describe('ConfirmDialog', () => {
    const props = { open: true, title: 'Delete this sale?', message: 'This cannot be undone.' }

    test('shows nothing while closed', () => {
        expect(open(ConfirmDialog, { ...props, open: false }).find('.confirm-dialog').exists()).toBe(false)
    })

    test('shows the title, the message and both buttons when open', () => {
        const w = open(ConfirmDialog, props)
        expect(w.text()).toContain('Delete this sale?')
        expect(w.text()).toContain('This cannot be undone.')
        expect(w.findAll('button').map((b) => b.text())).toEqual(['Cancel', 'Continue'])
    })

    test('uses the labels it is given', () => {
        const w = open(ConfirmDialog, { ...props, confirmLabel: 'Delete', cancelLabel: 'Keep it' })
        expect(w.findAll('button').map((b) => b.text())).toEqual(['Keep it', 'Delete'])
    })

    test('Continue closes the dialog and confirms', async () => {
        const w = open(ConfirmDialog, props)
        await w.findAll('button')[1].trigger('click')
        expect(w.emitted('confirm')).toHaveLength(1)
        expect(w.emitted('update:open')[0]).toEqual([false])
    })

    test('Cancel only closes — nothing is confirmed', async () => {
        const w = open(ConfirmDialog, props)
        await w.findAll('button')[0].trigger('click')
        expect(w.emitted('confirm')).toBeUndefined()
        expect(w.emitted('update:open')[0]).toEqual([false])
    })

    test('clicking outside the box cancels', async () => {
        const w = open(ConfirmDialog, props)
        await w.find('.modal-backdrop').trigger('click')
        expect(w.emitted('update:open')[0]).toEqual([false])
        expect(w.emitted('confirm')).toBeUndefined()
    })

    test('clicking inside the box does not cancel', async () => {
        const w = open(ConfirmDialog, props)
        await w.find('.confirm-dialog').trigger('click')
        expect(w.emitted('update:open')).toBeUndefined()
    })

    test('a dangerous action is drawn in the danger style', () => {
        const w = open(ConfirmDialog, { ...props, danger: true })
        expect(w.find('.btn-danger').exists()).toBe(true)
        expect(w.find('.confirm-dialog__title--danger').exists()).toBe(true)
        expect(open(ConfirmDialog, props).find('.btn-danger').exists()).toBe(false)
    })
})

describe('RenameModal', () => {
    const props = { open: true, currentName: 'Old Name' }

    test('starts with the current name in the box', () => {
        expect(open(RenameModal, props).find('input').element.value).toBe('Old Name')
    })

    test('Save sends the new name without stray spaces', async () => {
        const w = open(RenameModal, props)
        await w.find('input').setValue('  New Name  ')
        await w.find('.btn-primary').trigger('click')
        expect(w.emitted('save')[0]).toEqual(['New Name'])
    })

    test('Enter in the box saves too', async () => {
        const w = open(RenameModal, props)
        await w.find('input').setValue('Via Enter')
        await w.find('input').trigger('keydown.enter')
        expect(w.emitted('save')[0]).toEqual(['Via Enter'])
    })

    test('an empty name cannot be saved', async () => {
        const w = open(RenameModal, props)
        await w.find('input').setValue('   ')
        expect(w.find('.btn-primary').attributes('disabled')).toBeDefined()
        await w.find('input').trigger('keydown.enter')
        expect(w.emitted('save')).toBeUndefined()
    })

    test('Cancel closes without saving', async () => {
        const w = open(RenameModal, props)
        await w.find('.btn-ghost').trigger('click')
        expect(w.emitted('update:open')[0]).toEqual([false])
        expect(w.emitted('save')).toBeUndefined()
    })

    test('while saving, the box and Save are locked', () => {
        const w = open(RenameModal, { ...props, saving: true })
        expect(w.find('input').attributes('disabled')).toBeDefined()
        expect(w.find('.btn-primary').attributes('disabled')).toBeDefined()
    })

    test('reopening shows the current name again, not the half-typed one', async () => {
        const w = open(RenameModal, props)
        await w.find('input').setValue('typed but cancelled')
        await w.setProps({ open: false })
        await w.setProps({ open: true })
        expect(w.find('input').element.value).toBe('Old Name')
    })
})

describe('ComboSelect', () => {
    const options = [{ id: 1, name: 'Ahmed' }, { id: 2, name: 'Sara', name_ar: 'سارة' }]

    test('lists the options after a blank choice and an "add new" choice', () => {
        const w = open(ComboSelect, { modelValue: null, options })
        const texts = w.findAll('option').map((o) => o.text())
        expect(texts).toEqual(['—', 'Ahmed', 'Sara', '+ Add new…'])
    })

    test('can hide "add new"', () => {
        const w = open(ComboSelect, { modelValue: null, options, allowCreate: false })
        expect(w.findAll('option').map((o) => o.text())).not.toContain('+ Add new…')
    })

    test('shows the Arabic name when the app is in Arabic and one exists', () => {
        useAuthStore().setLocaleLocal('ar')
        const w = open(ComboSelect, { modelValue: null, options })
        expect(w.findAll('option').map((o) => o.text())).toContain('سارة')
        expect(w.findAll('option').map((o) => o.text())).toContain('Ahmed')
    })

    test('choosing an option tells the parent its id as a number', async () => {
        const w = open(ComboSelect, { modelValue: null, options })
        await w.find('select').setValue('2')
        expect(w.emitted('update:modelValue')[0]).toEqual([2])
    })

    test('choosing the blank option clears the choice', async () => {
        const w = open(ComboSelect, { modelValue: 1, options })
        await w.find('select').setValue('')
        expect(w.emitted('update:modelValue')[0]).toEqual([null])
    })

    test('"add new" opens a text box and sends the typed name once', async () => {
        const w = open(ComboSelect, { modelValue: null, options })
        await w.find('select').setValue('__new__')
        const input = w.find('input')
        expect(input.exists()).toBe(true)
        await input.setValue('  Mona  ')
        await input.trigger('keydown.enter')
        await input.trigger('blur') // the blur that follows Enter must not create a twin
        expect(w.emitted('create')).toEqual([['Mona']])
    })

    test('Escape closes the text box without creating', async () => {
        const w = open(ComboSelect, { modelValue: null, options })
        await w.find('select').setValue('__new__')
        await w.find('input').setValue('Draft')
        await w.find('input').trigger('keydown.esc')
        expect(w.find('input').exists()).toBe(false)
        expect(w.emitted('create')).toBeUndefined()
    })

    test('an empty name closes the box without creating', async () => {
        const w = open(ComboSelect, { modelValue: null, options })
        await w.find('select').setValue('__new__')
        await w.find('input').trigger('keydown.enter')
        expect(w.find('input').exists()).toBe(false)
        expect(w.emitted('create')).toBeUndefined()
    })

    test('the select is locked while the parent is creating', () => {
        const w = open(ComboSelect, { modelValue: null, options, creating: true })
        expect(w.find('select').attributes('disabled')).toBeDefined()
    })

    test('the parent can close the box once the record exists', async () => {
        const w = open(ComboSelect, { modelValue: null, options })
        await w.find('select').setValue('__new__')
        w.vm.finishAdding()
        await nextTick()
        expect(w.find('select').exists()).toBe(true)
    })
})

describe('FormInstructions', () => {
    const props = { formKey: 'sales', steps: ['howto_transfer_1', 'howto_transfer_2'], tipKey: 'howto_transfer_tip' }
    const body = (w) => w.find('.how-to__body')
    // v-show hides with display:none; checking the style needs no attached page.
    const shown = (w) => !/display:\s*none/.test(body(w).attributes('style') ?? '')

    test('is open the first time, with numbered steps in plain words', async () => {
        const w = open(FormInstructions, props)
        await nextTick()
        expect(shown(w)).toBe(true)
        expect(w.findAll('.how-to__step')).toHaveLength(2)
        expect(w.findAll('.how-to__num').map((n) => n.text())).toEqual(['1', '2'])
        expect(w.text()).toContain('Choose where the money is coming from')
    })

    test('shows the tip when there is one, and none when there is not', () => {
        expect(open(FormInstructions, props).find('.how-to__tip').exists()).toBe(true)
        expect(open(FormInstructions, { ...props, tipKey: '' }).find('.how-to__tip').exists()).toBe(false)
    })

    test('the header button folds and opens it', async () => {
        const w = open(FormInstructions, props)
        await nextTick()
        await w.find('.how-to__trigger').trigger('click')
        expect(shown(w)).toBe(false)
        expect(w.find('.how-to__trigger').attributes('aria-expanded')).toBe('false')
        await w.find('.how-to__trigger').trigger('click')
        expect(shown(w)).toBe(true)
    })

    test('remembers it was closed for that screen only', async () => {
        const first = open(FormInstructions, props)
        await nextTick()
        await first.find('.how-to__trigger').trigger('click')
        expect(localStorage.getItem('maliyat:instructions:sales')).toBe('closed')

        const again = open(FormInstructions, props)
        await nextTick()
        expect(shown(again)).toBe(false)

        const other = open(FormInstructions, { ...props, formKey: 'expenses' })
        await nextTick()
        expect(shown(other)).toBe(true)
    })

    test('still works when the browser refuses to store anything', async () => {
        const getItem = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked') })
        const setItem = vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => { throw new Error('blocked') })
        const w = open(FormInstructions, props)
        await nextTick()
        expect(shown(w)).toBe(true)
        await w.find('.how-to__trigger').trigger('click')
        expect(shown(w)).toBe(false)
        getItem.mockRestore(); setItem.mockRestore()
    })
})

describe('PasswordInput', () => {
    test('hides the password at first', () => {
        const w = open(PasswordInput, { id: 'pw', modelValue: 'secret' })
        expect(w.find('input').attributes('type')).toBe('password')
    })

    test('the eye button shows and hides it', async () => {
        const w = open(PasswordInput, { id: 'pw', modelValue: 'secret' })
        await w.find('button').trigger('click')
        expect(w.find('input').attributes('type')).toBe('text')
        expect(w.find('button').attributes('aria-pressed')).toBe('true')
        await w.find('button').trigger('click')
        expect(w.find('input').attributes('type')).toBe('password')
    })

    test('the button has a name a screen reader can read, in both languages', async () => {
        const w = open(PasswordInput, { id: 'pw' })
        expect(w.find('button').attributes('aria-label')).toBe('Show password')
        useAuthStore().setLocaleLocal('ar')
        await nextTick()
        expect(w.find('button').attributes('aria-label')).toBe('إظهار كلمة المرور')
    })

    test('typing updates the parent', async () => {
        const w = open(PasswordInput, { id: 'pw', modelValue: '' })
        await w.find('input').setValue('Abc!1234')
        expect(w.emitted('update:modelValue')[0]).toEqual(['Abc!1234'])
    })

    test('an error is drawn on the field', () => {
        expect(open(PasswordInput, { id: 'pw', hasError: true }).find('.ip-password-field--error').exists()).toBe(true)
    })

    test('the eye button never submits the form', async () => {
        const submit = vi.fn()
        const w = mount({ components: { PasswordInput }, template: '<form @submit.prevent="go"><PasswordInput id="pw" /></form>', methods: { go: submit } }, { global: { plugins: [pinia] } })
        await w.find('button').trigger('click')
        expect(submit).not.toHaveBeenCalled()
    })
})

describe('AppIcon', () => {
    test('draws a known icon', () => {
        const w = open(AppIcon, { name: 'sale' })
        expect(w.find('svg').exists()).toBe(true)
        expect(w.find('svg').html()).toContain('<path')
    })

    test('the new transfer and feedback icons exist', () => {
        expect(open(AppIcon, { name: 'transfer' }).html()).toMatch(/<(path|line|polyline|circle|rect)/)
        expect(open(AppIcon, { name: 'feedback' }).html()).toMatch(/<(path|line|polyline|circle|rect)/)
    })

    test('an unknown name draws an empty icon instead of failing', () => {
        const w = open(AppIcon, { name: 'does-not-exist' })
        expect(w.find('svg').exists()).toBe(true)
        expect(w.find('svg').element.children).toHaveLength(0)
    })

    test('inherits the text colour so it follows light and dark themes', () => {
        expect(open(AppIcon, { name: 'sale' }).find('svg').attributes('stroke')).toBe('currentColor')
    })
})
