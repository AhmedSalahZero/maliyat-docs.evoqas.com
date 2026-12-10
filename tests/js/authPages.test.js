// ══════════════════════════════════════════════════════════════════
//  authPages.test.js — Login, Register, Forgot / Reset password,
//  Verify email
//
//  What is sent when the person presses the button, what is shown
//  when the server refuses, the language and theme switches, the
//  6-box verification code (including Arabic-keyboard digits and
//  pasting), and the hidden anti-bot field.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'
import { saved, openPage, state, setPage, inertiaMock } from './_pageHelpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)

import { router } from '@inertiajs/vue3'
import Login from '@/Pages/Auth/Login.vue'
import Register from '@/Pages/Auth/Register.vue'
import ForgotPassword from '@/Pages/Auth/ForgotPassword.vue'
import ResetPassword from '@/Pages/Auth/ResetPassword.vue'
import VerifyEmail from '@/Pages/Auth/VerifyEmail.vue'

const stubs = { Link: inertiaMock.Link }
const open = (page, props = {}) => openPage(page, props, stubs)
const errorsOf = (w) => w.findAll('.ip-login__error').map((e) => e.text())

beforeEach(() => { saved.length = 0; setPage({}); localStorage.clear() })

describe('Login', () => {
    test('has an email box, a password box, remember-me and a Sign in button', () => {
        const w = open(Login)
        expect(w.find('#email').exists()).toBe(true)
        expect(w.find('#password').attributes('type')).toBe('password')
        expect(w.find('input[type="checkbox"]').exists()).toBe(true)
        expect(w.find('button[type="submit"]').exists()).toBe(true)
    })

    test('pressing Sign in sends the email, password, remember choice and language', async () => {
        const w = open(Login)
        await w.find('#email').setValue('admin@nilestar-demo.com')
        await w.find('#password').setValue('Secret#123')
        await w.find('input[type="checkbox"]').setValue(true)
        await w.find('form').trigger('submit')

        expect(saved).toHaveLength(1)
        expect(saved[0].url).toBe('/login')
        expect(saved[0].data).toEqual({ email: 'admin@nilestar-demo.com', password: 'Secret#123', remember: true, locale: 'en' })
    })

    test('the password box is emptied after the attempt, the email stays', async () => {
        const w = open(Login)
        await w.find('#email').setValue('a@b.com')
        await w.find('#password').setValue('Secret#123')
        await w.find('form').trigger('submit')
        saved[0].options.onFinish()
        await nextTick()
        expect(state(w).form.password).toBe('')
        expect(state(w).form.email).toBe('a@b.com')
    })

    test('a refused sign-in shows the server\'s message under the right box', async () => {
        const w = open(Login)
        state(w).form.errors.email = 'These credentials do not match our records.'
        await nextTick()
        expect(errorsOf(w)).toEqual(['These credentials do not match our records.'])
    })

    test('an account that is not verified yet gets a link to the verification page', async () => {
        const w = open(Login)
        state(w).form.email = 'new@shop.com'
        state(w).form.errors.needs_verification = '1'
        state(w).form.errors.email = 'Unverified'
        await nextTick()
        const link = w.find('a[href*="verification.notice"]')
        expect(link.exists()).toBe(true)
        expect(link.attributes('href')).toContain('new%40shop.com')
        expect(errorsOf(w)).not.toContain('Unverified')
    })

    test('says a new code was sent when the server just sent one', async () => {
        const w = open(Login)
        state(w).form.errors.needs_verification = '1'
        state(w).form.errors.verification_code_sent = '1'
        await nextTick()
        expect(w.text()).toContain('A new verification code has been sent')
    })

    test('shows a status message from the server (for example "password reset")', () => {
        expect(open(Login, { status: 'Your password has been reset.' }).text()).toContain('Your password has been reset.')
    })

    test('the forgot-password link can be switched off', () => {
        expect(open(Login, { canResetPassword: true }).find('a[href="/password.request"]').exists()).toBe(true)
        expect(open(Login, { canResetPassword: false }).find('a[href="/password.request"]').exists()).toBe(false)
    })

    test('has a Create account link', () => {
        expect(open(Login).find('a[href="/register"]').exists()).toBe(true)
    })

    test('the language button switches to Arabic, flips the page and tells the server', async () => {
        const w = open(Login)
        await w.find('.ip-login__ctrl-btn').trigger('click')
        expect(useAuthStore().locale).toBe('ar')
        expect(document.documentElement.getAttribute('dir')).toBe('rtl')
        expect(router.post).toHaveBeenCalledWith('/guest.locale', { locale: 'ar' })
        await w.find('.ip-login__ctrl-btn').trigger('click')
        expect(useAuthStore().locale).toBe('en')
        expect(router.post).toHaveBeenLastCalledWith('/guest.locale', { locale: 'en' })
    })

    test('the language chosen in Arabic is what the server receives on sign-in', async () => {
        const w = open(Login)
        await w.find('.ip-login__ctrl-btn').trigger('click')
        await w.find('form').trigger('submit')
        expect(saved[0].data.locale).toBe('ar')
    })

    test('the theme button toggles light and dark and remembers it', async () => {
        const w = open(Login)
        const themeButton = w.findAll('.ip-login__ctrl-btn')[1]
        await themeButton.trigger('click')
        expect(useAuthStore().theme).toBe('dark')
        expect(localStorage.getItem('ip_theme')).toBe('dark')
        await themeButton.trigger('click')
        expect(useAuthStore().theme).toBe('light')
    })

    test('both controls have names a screen reader can read', () => {
        const names = open(Login).findAll('.ip-login__ctrl-btn').map((b) => b.attributes('aria-label'))
        expect(names.every(Boolean)).toBe(true)
    })

    test('starts in the language saved on this device', () => {
        localStorage.setItem('ip_locale', 'ar')
        open(Login)
        expect(useAuthStore().locale).toBe('ar')
    })
})

describe('Register', () => {
    const fill = async (w) => {
        await w.find('#name').setValue('Mona Ali')
        await w.find('#company_name').setValue('Nile Star')
        await w.find('#reg-email').setValue('mona@nile.com')
        await w.find('#reg-password').setValue('Strong#123')
        await w.find('#reg-password-confirm').setValue('Strong#123')
    }

    test('a normal sign-up sends everything and an empty hidden field', async () => {
        const w = open(Register)
        await fill(w)
        await w.find('form').trigger('submit')

        expect(saved).toHaveLength(1)
        expect(saved[0].url).toBe('/register')
        expect(saved[0].data).toMatchObject({
            name: 'Mona Ali', company_name: 'Nile Star', email: 'mona@nile.com', currency: 'EGP',
            business_types: ['trading'], language: 'en', password: 'Strong#123', password_confirmation: 'Strong#123', _hp: '',
        })
    })

    test('both password boxes are emptied after the attempt', async () => {
        const w = open(Register)
        await fill(w)
        await w.find('form').trigger('submit')
        saved[0].options.onFinish()
        await nextTick()
        expect(state(w).form.password).toBe('')
        expect(state(w).form.password_confirmation).toBe('')
        expect(state(w).form.email).toBe('mona@nile.com')
    })

    test('the hidden anti-bot field cannot be seen or tabbed to, and refuses autofill', () => {
        const hp = open(Register).find('input[name="mdx_leave_blank"]')
        expect(hp.attributes('tabindex')).toBe('-1')
        expect(hp.attributes('autocomplete')).toBe('off')
        expect(hp.element.closest('[aria-hidden="true"]')).not.toBeNull()
    })

    test('a bot that fills the hidden field sends it (the server then refuses)', async () => {
        const w = open(Register)
        await fill(w)
        await w.find('input[name="mdx_leave_blank"]').setValue('http://spam')
        await w.find('form').trigger('submit')
        expect(saved[0].data._hp).toBe('http://spam')
    })

    test('the business types: Trading is on, others can be added, and one always stays on', async () => {
        const w = open(Register)
        const boxes = w.findAll('input[type="checkbox"]')
        const [service, trading, production] = boxes
        expect(trading.element.checked).toBe(true)

        await production.setValue(true)
        expect(state(w).form.business_types.sort()).toEqual(['production', 'trading'])

        await trading.setValue(false)
        await production.setValue(false)
        expect(state(w).form.business_types).toEqual(['trading'])
        expect(trading.element.checked).toBe(true)

        await service.setValue(true)
        expect(state(w).form.business_types).toContain('service')
    })

    test('shows the password rules until there is an error, then the error instead', async () => {
        const w = open(Register)
        expect(w.find('.ip-login__hint').exists()).toBe(true)
        state(w).form.errors.password = 'Too short'
        await nextTick()
        expect(w.find('.ip-login__hint').exists()).toBe(false)
        expect(errorsOf(w)).toContain('Too short')
    })

    test('shows an error for each field the server refused', async () => {
        const w = open(Register)
        Object.assign(state(w).form.errors, { name: 'N', company_name: 'C', email: 'E', currency: 'U', business_types: 'B', password_confirmation: 'P' })
        await nextTick()
        expect(errorsOf(w)).toEqual(expect.arrayContaining(['N', 'C', 'E', 'U', 'B', 'P']))
    })

    test('an error for a field with no box (such as the bot check) is still shown', async () => {
        const w = open(Register)
        state(w).form.errors.mdx_leave_blank = 'Please try again.'
        await nextTick()
        expect(w.text()).toContain('Please try again.')
    })

    test('the language button changes the form language and tells the server', async () => {
        const w = open(Register)
        await w.find('.ip-login__ctrl-btn').trigger('click')
        expect(state(w).form.language).toBe('ar')
        expect(router.post).toHaveBeenCalledWith('/guest.locale', { locale: 'ar' }, expect.any(Object))
    })

    test('has a link back to sign in', () => {
        expect(open(Register).find('a[href="/login"]').exists()).toBe(true)
    })
})

describe('Forgot password', () => {
    test('sends the email and the language to the reset-link address', async () => {
        const w = open(ForgotPassword)
        await w.find('#email').setValue('mona@nile.com')
        await w.find('form').trigger('submit')
        expect(saved).toHaveLength(1)
        expect(saved[0].url).toBe('/password.email')
        expect(saved[0].data).toEqual({ email: 'mona@nile.com', locale: 'en' })
    })

    test('does not send twice while the first is still working', async () => {
        const w = open(ForgotPassword)
        await w.find('#email').setValue('mona@nile.com')
        state(w).form.processing = true
        await w.find('form').trigger('submit')
        expect(saved).toHaveLength(0)
    })

    test('shows the server\'s answer and an error', async () => {
        const w = open(ForgotPassword, { status: 'We have emailed your reset link.' })
        expect(w.text()).toContain('We have emailed your reset link.')
        state(w).form.errors.email = 'We cannot find that user.'
        await nextTick()
        expect(errorsOf(w)).toEqual(['We cannot find that user.'])
    })

    test('the button and the box lock while sending', async () => {
        const w = open(ForgotPassword)
        state(w).form.processing = true
        await nextTick()
        expect(w.find('button[type="submit"]').attributes('disabled')).toBeDefined()
        expect(w.find('#email').attributes('disabled')).toBeDefined()
    })

    test('has a way back to sign in', () => {
        expect(open(ForgotPassword).find('a[href="/login"]').exists()).toBe(true)
    })
})

describe('Reset password', () => {
    test('sends the link\'s token and email with the new password twice', async () => {
        const w = open(ResetPassword, { email: 'mona@nile.com', token: 'abc123' })
        await w.find('#password').setValue('NewStrong#1')
        await w.find('#password_confirmation').setValue('NewStrong#1')
        await w.find('form').trigger('submit')
        expect(saved[0].url).toBe('/password.store')
        expect(saved[0].data).toEqual({ token: 'abc123', email: 'mona@nile.com', password: 'NewStrong#1', password_confirmation: 'NewStrong#1', locale: 'en' })
    })

    test('empties both password boxes afterwards', async () => {
        const w = open(ResetPassword, { email: 'a@b.com', token: 't' })
        await w.find('#password').setValue('x')
        await w.find('form').trigger('submit')
        saved[0].options.onFinish()
        await nextTick()
        expect(state(w).form.password).toBe('')
        expect(state(w).form.token).toBe('t')
    })

    test('an expired or used link says so (the error is on a hidden field)', async () => {
        const w = open(ResetPassword, { email: 'a@b.com', token: 't' })
        state(w).form.errors.token = 'This password reset token is invalid.'
        await nextTick()
        expect(w.find('[role="alert"]').text()).toContain('invalid')
    })

    test('a weak password shows its reasons under the box', async () => {
        const w = open(ResetPassword, { email: 'a@b.com', token: 't' })
        state(w).form.errors.password = 'Needs a number.'
        state(w).form.errors.password_confirmation = 'Does not match.'
        await nextTick()
        expect(errorsOf(w)).toEqual(expect.arrayContaining(['Needs a number.', 'Does not match.']))
    })
})

describe('Verify email', () => {
    const digitBoxes = (w) => w.findAll('.ip-verify-digit')
    const type = async (w, i, value) => { const b = digitBoxes(w)[i]; b.element.value = value; await b.trigger('input') }

    test('shows the address the code went to, not an editable box', () => {
        const w = open(VerifyEmail, { email: 'mona@nile.com' })
        expect(w.find('.ip-verify-address__value').text()).toBe('mona@nile.com')
        expect(w.find('input[type="email"]').exists()).toBe(false)
    })

    test('has six boxes and the button is locked until all are filled', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        expect(digitBoxes(w)).toHaveLength(6)
        const button = () => w.find('button[type="submit"]')
        expect(button().attributes('disabled')).toBeDefined()
        for (let i = 0; i < 5; i++) await type(w, i, String(i + 1))
        expect(button().attributes('disabled')).toBeDefined()
        await type(w, 5, '6')
        expect(button().attributes('disabled')).toBeUndefined()
    })

    test('typing in a box moves on to the next one', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        const boxes = digitBoxes(w)
        const focus = vi.spyOn(boxes[1].element, 'focus')
        await type(w, 0, '7')
        expect(focus).toHaveBeenCalled()
    })

    test('only digits are accepted, and only one per box', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        await type(w, 0, 'x')
        expect(digitBoxes(w)[0].element.value).toBe('')
        await type(w, 1, '85')
        expect(digitBoxes(w)[1].element.value).toBe('5')
    })

    test('digits typed on an Arabic keyboard are turned into ordinary digits', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        const arabic = '٣٤٥٦٧٨'
        for (let i = 0; i < 6; i++) await type(w, i, arabic[i])
        await w.find('form').trigger('submit')
        expect(saved[0].data.code).toBe('345678')
    })

    test('digits from the Persian keyboard work too', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        const persian = '۱۲۳۴۵۶'
        for (let i = 0; i < 6; i++) await type(w, i, persian[i])
        expect(state(w).form.code).toBe('123456')
    })

    test('pasting a whole code fills the boxes', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        await w.find('.ip-verify-digits').trigger('paste', { clipboardData: { getData: () => ' 482 913 ' } })
        await nextTick()
        expect(state(w).form.code).toBe('482913')
    })

    test('Backspace on an empty box goes back one', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        const boxes = digitBoxes(w)
        const focus = vi.spyOn(boxes[0].element, 'focus')
        await boxes[1].trigger('keydown', { key: 'Backspace' })
        expect(focus).toHaveBeenCalled()
    })

    test('Verify sends the address and the code', async () => {
        const w = open(VerifyEmail, { email: 'mona@nile.com' })
        for (let i = 0; i < 6; i++) await type(w, i, String(i))
        await w.find('form').trigger('submit')
        expect(saved[0].url).toBe('/verification.verify-code')
        expect(saved[0].data).toEqual({ email: 'mona@nile.com', code: '012345', locale: 'en' })
    })

    test('a wrong code is shown under the boxes and the boxes turn red', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        state(w).form.errors.code = 'That code is not right.'
        await nextTick()
        expect(errorsOf(w)).toEqual(['That code is not right.'])
        expect(digitBoxes(w)[0].classes()).toContain('ip-verify-digit--error')
    })

    test('Resend asks for a new code for this address and keeps the scroll', async () => {
        const w = open(VerifyEmail, { email: 'mona@nile.com' })
        await w.find('.ip-login__link-btn').trigger('click')
        expect(saved[0].url).toBe('/verification.resend')
        expect(saved[0].data).toEqual({ email: 'mona@nile.com', locale: 'en' })
        expect(saved[0].options.preserveScroll).toBe(true)
    })

    test('can be resent more than once', async () => {
        const w = open(VerifyEmail, { email: 'a@b.com' })
        await w.find('.ip-login__link-btn').trigger('click')
        await w.find('.ip-login__link-btn').trigger('click')
        expect(saved).toHaveLength(2)
    })

    test('confirms a new code was sent', () => {
        expect(open(VerifyEmail, { email: 'a@b.com', status: 'verification-code-sent' }).text()).toContain('A new verification code has been sent')
    })

    test('with no address there is no dead form, just an explanation', () => {
        const w = open(VerifyEmail, { email: '' })
        expect(w.find('.ip-verify-digit').exists()).toBe(false)
        expect(w.find('button[type="submit"]').exists()).toBe(false)
        expect(w.find('.ip-login__status--warn').exists()).toBe(true)
    })
})
