// ══════════════════════════════════════════════════════════════════
//  _pageHelpers.js
//
//  Shared stand-ins for the tests that open a component or a page:
//    - inertiaMock : replaces @inertiajs/vue3 (links, router, usePage,
//                    useForm). useForm keeps the typed values like the
//                    real one and RECORDS every save in `saved`, so a
//                    test can check exactly what would be sent.
//    - setPage     : sets what usePage().props contains (who is signed
//                    in, which company, which business types…).
//    - route       : a simple stand-in for the Ziggy route() helper.
//    - openPage    : mounts a component with Pinia, route() and the
//                    heavy child components replaced by stubs.
//    - fakeFetch   : answers fetch() calls from a table of url -> json.
//
//  Not a test itself.
//
//  @layer    Test support (frontend)
// ══════════════════════════════════════════════════════════════════

import { reactive } from 'vue'
import { vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'

export const saved = []

/** What usePage().props answers. Change it with setPage(). */
export const pageProps = reactive({})

export function setPage(props = {}) {
    for (const key of Object.keys(pageProps)) delete pageProps[key]
    Object.assign(pageProps, props)
}

/** A signed-in page: role, company currency and business types. */
export function signedIn({ role = 'company_admin', currency = 'EGP', businessTypes = ['trading'], extra = {} } = {}) {
    setPage({
        auth: { user: { id: 1, name: 'Test User', email: 'test@example.com', role, company: { id: 1, currency, business_types: businessTypes } } },
        ...extra,
    })
}

export const route = (name, params) => {
    if (params === undefined) return `/${name}`
    if (typeof params !== 'object') return `/${name}/${params}`
    const clean = Object.fromEntries(Object.entries(params).filter(([, v]) => v !== undefined))
    return `/${name}?${new URLSearchParams(clean)}`
}

export const inertiaMock = {
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    Head: { template: '<span />' },
    router: {
        patch: vi.fn(), put: vi.fn(), delete: vi.fn(), reload: vi.fn(),
        visit: vi.fn(), get: vi.fn(), post: vi.fn(), on: vi.fn(() => () => {}),
    },
    usePage: () => ({ props: pageProps, url: '/', component: pageProps.__component }),
    useForm: (data) => {
        const initial = JSON.parse(JSON.stringify(data))
        let transformer = (d) => d
        const send = (method) => (url, options) => {
            const plain = JSON.parse(JSON.stringify(form))
            for (const k of ['errors', 'processing']) delete plain[k]
            saved.push({ method, url, data: transformer(plain), options })
        }
        const form = reactive({
            ...data, errors: {}, processing: false,
            post: send('post'), put: send('put'), patch: send('patch'),
            delete: send('delete'),
            transform: (fn) => { transformer = fn; return form },
            reset: (...f) => { (f.length ? f : Object.keys(initial)).forEach((k) => { form[k] = initial[k] }) },
            clearErrors: (...f) => { if (f.length) f.forEach((k) => delete form.errors[k]); else form.errors = {} },
            setError: (k, v) => { form.errors[k] = v },
        })
        return form
    },
}

/** A fresh Pinia store for each test, with route() available everywhere. */
export function freshPinia() {
    const pinia = createPinia()
    setActivePinia(pinia)
    globalThis.route = route
    return pinia
}

export function openPage(component, props = {}, extraStubs = {}, globalExtra = {}) {
    const pinia = freshPinia()
    return mount(component, {
        props,
        global: {
            ...globalExtra,
            plugins: [pinia, ...(globalExtra.plugins ?? [])],
            mocks: { route, ...(globalExtra.mocks ?? {}) },
            stubs: { Link: true, ...extraStubs },
        },
    })
}

/** The component's own variables and functions (what the template can see). */
export const state = (wrapper) => wrapper.vm.$.setupState

/** fetch() answers from { 'part of url': json }. Anything not listed answers {}. */
export function fakeFetch(table = {}) {
    const calls = []
    vi.stubGlobal('fetch', vi.fn(async (url, options) => {
        calls.push({ url: String(url), options })
        const key = Object.keys(table).find((k) => String(url).includes(k))
        const body = key ? table[key] : {}
        return { ok: true, status: 200, json: async () => body }
    }))
    return calls
}
