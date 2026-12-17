// ══════════════════════════════════════════════════════════════════
//  feedbackModal.test.js — Questions & Recommendations pop-up
//
//  The email is read-only, the mobile number is optional, a message
//  needs at least 5 characters. Replies from the super admin show
//  under My messages, and opening that tab clears the unread dot.
//  The pop-up opens on My messages whenever the user has sent any.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { nextTick } from 'vue'
import { freshPinia } from './_pageHelpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

import axios from 'axios'
import FeedbackModal from '@/Components/App/FeedbackModal.vue'

let pinia
const mine = (over = {}) => ({ id: 1, status: 'new', message: 'How do I print?', reply: null, unread: false, created_at: '2026-12-09 10:00', ...over })

const list = (messages = [], unread = 0, last_mobile = null) => ({ data: { messages, unread, last_mobile } })

async function open(props = {}, listing = list()) {
    axios.get.mockResolvedValue(listing)
    const w = mount(FeedbackModal, { props: { open: false, email: 'owner@shop.com', unread: 0, ...props }, global: { plugins: [pinia] } })
    await w.setProps({ open: true })
    await flushPromises()
    return w
}

beforeEach(() => { pinia = freshPinia(); axios.get.mockReset(); axios.post.mockReset(); delete window.__feedbackChecked })

describe('the New message tab', () => {
    test('shows nothing while closed', () => {
        const w = mount(FeedbackModal, { props: { open: false }, global: { plugins: [pinia] } })
        expect(w.find('.fb-sheet').exists()).toBe(false)
    })

    test('shows the email, which cannot be edited', async () => {
        const w = await open()
        const email = w.find('#fb-email')
        expect(email.element.value).toBe('owner@shop.com')
        expect(email.attributes('readonly')).toBeDefined()
    })

    test('has an optional mobile number and a message box', async () => {
        const w = await open()
        expect(w.find('#fb-mobile').exists()).toBe(true)
        expect(w.find('#fb-mobile').attributes('required')).toBeUndefined()
        expect(w.find('#fb-message').exists()).toBe(true)
    })

    test('the title is Questions & Recommendations', async () => {
        expect((await open()).find('.fb-title').text()).toBe('Questions & Recommendations')
        useAuthStore().setLocaleLocal('ar')
        const ar = await open()
        expect(ar.find('.fb-title').text()).toBe('أسئلة وتوصيات')
    })

    test('offers the mobile number used last time', async () => {
        const w = await open({}, list([], 0, '01012345678'))
        expect(w.find('#fb-mobile').element.value).toBe('01012345678')
    })

    test('Send is locked until the message has at least 5 characters', async () => {
        const w = await open()
        const send = () => w.find('button[type="submit"]')
        expect(send().attributes('disabled')).toBeDefined()
        await w.find('#fb-message').setValue('hi   ')
        expect(send().attributes('disabled')).toBeDefined()
        await w.find('#fb-message').setValue('Hello there')
        expect(send().attributes('disabled')).toBeUndefined()
    })

    test('Send is styled as the main button, like every other form', async () => {
        const send = (await open()).find('button[type="submit"]')
        expect(send.classes()).toEqual(expect.arrayContaining(['btn', 'btn-primary']))
    })

    test('Send posts the mobile and the message, then thanks the user and clears the box', async () => {
        axios.post.mockResolvedValue({ status: 201, data: {} })
        const w = await open()
        await w.find('#fb-mobile').setValue('0100')
        await w.find('#fb-message').setValue('Please add a barcode scanner')
        await w.find('form').trigger('submit')
        await flushPromises()

        expect(axios.post).toHaveBeenCalledTimes(1)
        expect(axios.post.mock.calls[0][0]).toBe('/app.feedback.store')
        expect(axios.post.mock.calls[0][1]).toEqual({ mobile: '0100', message: 'Please add a barcode scanner' })
        expect(w.find('.alert').text()).toContain('Thank you')
        expect(w.find('#fb-message').element.value).toBe('')
    })

    test('an empty mobile is sent as null, not as an empty text', async () => {
        axios.post.mockResolvedValue({ status: 201, data: {} })
        const w = await open()
        await w.find('#fb-message').setValue('A question for you')
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(axios.post.mock.calls[0][1].mobile).toBeNull()
    })

    test('the email is never part of what is sent (the server uses its own)', async () => {
        axios.post.mockResolvedValue({ status: 201, data: {} })
        const w = await open()
        await w.find('#fb-message').setValue('A question for you')
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(Object.keys(axios.post.mock.calls[0][1])).not.toContain('email')
    })

    test('refused input shows the server\'s words under the right box', async () => {
        axios.post.mockRejectedValue({ response: { status: 422, data: { errors: { mobile: ['Bad number'], message: ['Too short'] } } } })
        const w = await open()
        await w.find('#fb-message').setValue('A question for you')
        await w.find('form').trigger('submit')
        await flushPromises()
        const errors = w.findAll('.form-error').map((e) => e.text())
        expect(errors).toEqual(['Bad number', 'Too short'])
        expect(w.find('#fb-message').element.value).toBe('A question for you') // nothing typed is lost
    })

    test('too many messages in a row says to wait a minute', async () => {
        axios.post.mockRejectedValue({ response: { status: 429, data: {} } })
        const w = await open()
        await w.find('#fb-message').setValue('A question for you')
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(w.find('.form-error').text()).toContain('Too many messages')
    })

    test('any other failure says the message could not be sent', async () => {
        axios.post.mockRejectedValue(new Error('network'))
        const w = await open()
        await w.find('#fb-message').setValue('A question for you')
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(w.find('.form-error').text()).toContain('could not be sent')
    })

    test('a double click sends only one message', async () => {
        let release
        axios.post.mockReturnValue(new Promise((resolve) => { release = () => resolve({ status: 201, data: {} }) }))
        const w = await open()
        await w.find('#fb-message').setValue('A question for you')
        await w.find('form').trigger('submit')
        await w.find('form').trigger('submit')
        expect(axios.post).toHaveBeenCalledTimes(1)
        release(); await flushPromises()
    })

    test('Close and clicking outside both close it', async () => {
        const w = await open()
        await w.find('.fb-actions .btn-ghost').trigger('click')
        await w.find('.modal-backdrop').trigger('click')
        expect(w.emitted('update:open')).toEqual([[false], [false]])
    })
})

describe('the My messages tab', () => {
    test('says so when there is nothing yet', async () => {
        const w = await open()
        await w.findAll('.fb-tab')[1].trigger('click')
        expect(w.text()).toContain('You have not sent any messages yet.')
    })

    test('shows each message with its status, and "No reply yet" while waiting', async () => {
        const w = await open({}, list([mine(), mine({ id: 2, status: 'done' })]))
        await w.findAll('.fb-tab')[1].trigger('click')
        const items = w.findAll('.fb-item')
        expect(items).toHaveLength(2)
        expect(items[0].text()).toContain('How do I print?')
        expect(items[0].text()).toContain('Received')
        expect(items[0].text()).toContain('No reply yet.')
        expect(items[1].text()).toContain('Done')
    })

    test('shows the reply from the team', async () => {
        const w = await open({}, list([mine({ status: 'done', reply: 'Use the printer icon on any report.' })]))
        await w.findAll('.fb-tab')[1].trigger('click')
        expect(w.find('.fb-reply').text()).toContain('Reply from our team')
        expect(w.find('.fb-reply').text()).toContain('Use the printer icon on any report.')
        expect(w.find('.fb-item').text()).toContain('Done')
        expect(w.find('.fb-item').text()).not.toContain('No reply yet.')
    })

    test('the tab shows how many replies are unread', async () => {
        const w = await open({ unread: 2 }, list([mine({ reply: 'a', unread: true })], 2))
        expect(w.findAll('.fb-tab')[1].find('.fb-count').text()).toBe('2')
    })

    test('opens straight on My messages when there is an unread reply', async () => {
        const w = await open({ unread: 1 }, list([mine({ reply: 'Answer', unread: true })], 1))
        expect(w.findAll('.fb-tab')[1].classes()).toContain('fb-tab--active')
        expect(w.find('.fb-reply').exists()).toBe(true)
    })

    test('opens on New message when the user has not sent anything yet', async () => {
        const w = await open()
        expect(w.findAll('.fb-tab')[0].classes()).toContain('fb-tab--active')
    })

    test('opens on My messages when the user has sent messages, even with nothing unread', async () => {
        const w = await open({}, list([mine({ status: 'done', reply: 'Use the printer icon.' })]))
        expect(w.findAll('.fb-tab')[1].classes()).toContain('fb-tab--active')
        expect(w.find('.fb-item').text()).toContain('How do I print?')
        expect(axios.post).not.toHaveBeenCalled()
    })

    test('a tab the user clicks while the list loads is kept', async () => {
        let release
        axios.get.mockReturnValue(new Promise((resolve) => { release = () => resolve(list([mine()])) }))
        const w = mount(FeedbackModal, { props: { open: false, email: 'owner@shop.com', unread: 0 }, global: { plugins: [pinia] } })
        await w.setProps({ open: true })
        await w.findAll('.fb-tab')[0].trigger('click')
        release()
        await flushPromises()
        expect(w.findAll('.fb-tab')[0].classes()).toContain('fb-tab--active')
    })

    test('closing before the list loads does not mark any reply as read', async () => {
        let release
        axios.get.mockReturnValue(new Promise((resolve) => { release = () => resolve(list([mine({ status: 'done', reply: 'Answer', unread: true })], 1)) }))
        // The top-bar dot was still 0 from its cache; the list says 1. The parent
        // passes the count back in, as AppLayout does with v-model:unread.
        const w = mount(FeedbackModal, {
            props: { open: false, email: 'owner@shop.com', unread: 0, 'onUpdate:unread': (n) => w.setProps({ unread: n }) },
            global: { plugins: [pinia] },
        })
        await w.setProps({ open: true })
        await w.setProps({ open: false })
        release()
        await flushPromises()
        expect(axios.post).not.toHaveBeenCalled()
    })

    test('a user already typing a new message stays on New message when the list arrives', async () => {
        let release
        axios.get.mockReturnValue(new Promise((resolve) => { release = () => resolve(list([mine()])) }))
        const w = mount(FeedbackModal, { props: { open: false, email: 'owner@shop.com', unread: 0 }, global: { plugins: [pinia] } })
        await w.setProps({ open: true })
        await w.find('#fb-message').trigger('focus')
        await w.find('#fb-message').setValue('I want to ask about')
        release()
        await flushPromises()
        expect(w.findAll('.fb-tab')[0].classes()).toContain('fb-tab--active')
        expect(w.find('#fb-message').element.value).toBe('I want to ask about')
    })

    test('after sending a new message it stays on New message to say thanks', async () => {
        axios.post.mockResolvedValue({ status: 201, data: {} })
        const w = await open()
        await w.find('#fb-message').setValue('Hello there team')
        axios.get.mockResolvedValue(list([mine({ message: 'Hello there team' })]))
        await w.find('form').trigger('submit')
        await flushPromises()
        expect(w.findAll('.fb-tab')[0].classes()).toContain('fb-tab--active')
        expect(w.find('.alert').exists()).toBe(true)
    })

    test('reading the replies marks them read and clears the dot', async () => {
        axios.post.mockResolvedValue({ data: {} })
        const w = await open({ unread: 1 }, list([mine({ reply: 'Answer', unread: true })], 1))
        expect(axios.post).toHaveBeenCalledWith('/app.feedback.seen', {}, expect.any(Object))
        expect(w.emitted('update:unread').at(-1)).toEqual([0])
        expect(window.__feedbackChecked.unread).toBe(0)
        expect(w.find('.fb-item--unread').exists()).toBe(false)
    })

    test('with nothing unread, nothing is sent to mark anything', async () => {
        const w = await open()
        await w.findAll('.fb-tab')[1].trigger('click')
        expect(axios.post).not.toHaveBeenCalled()
    })

    test('a failure to load the list does not stop the user writing a message', async () => {
        axios.get.mockRejectedValue(new Error('offline'))
        const w = mount(FeedbackModal, { props: { open: false, email: 'a@b.com' }, global: { plugins: [pinia] } })
        await w.setProps({ open: true })
        await flushPromises()
        expect(w.find('#fb-message').exists()).toBe(true)
    })
})
