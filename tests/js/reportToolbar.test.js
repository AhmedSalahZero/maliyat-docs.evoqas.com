// ══════════════════════════════════════════════════════════════════
//  reportToolbar.test.js — Print / Excel / PDF buttons on reports
//
//  On a computer: Excel and PDF go to the download link. On a phone
//  that can share files: the file is fetched and handed to the
//  share sheet, with fallbacks if anything goes wrong.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { openPage } from './_pageHelpers.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
import Toolbar from '@/Components/App/ReportToolbar.vue'

const props = { excelHref: '/export/excel?x=1', pdfHref: '/export/pdf?x=1' }
const open = async () => { const w = openPage(Toolbar, props); await flushPromises(); return w }
let hrefSet

beforeEach(() => {
    hrefSet = vi.fn()
    Object.defineProperty(window, 'location', {
        configurable: true,
        value: { set href(v) { hrefSet(v) }, get href() { return '' } },
    })
    window.print = vi.fn()
    delete navigator.share; delete navigator.canShare
})
afterEach(() => { vi.unstubAllGlobals() })

const response = (ok = true, disposition = 'attachment; filename="Report.xlsx"') => ({
    ok, blob: async () => new Blob(['data']), headers: { get: () => disposition },
})

describe('on a computer (no file sharing)', () => {
    test('three buttons: print, Excel, PDF with plain labels', async () => {
        const w = await open()
        expect(w.findAll('button').map((b) => b.text())).toEqual(['Print', 'Excel', 'PDF'])
    })

    test('Print opens the browser print window', async () => {
        const w = await open()
        await w.findAll('button')[0].trigger('click')
        expect(window.print).toHaveBeenCalledTimes(1)
    })

    test('Excel and PDF go straight to their links', async () => {
        const w = await open()
        await w.find('.report-toolbar__btn--excel').trigger('click')
        expect(hrefSet).toHaveBeenLastCalledWith('/export/excel?x=1')
        await w.find('.report-toolbar__btn--pdf').trigger('click')
        expect(hrefSet).toHaveBeenLastCalledWith('/export/pdf?x=1')
    })

    test('the bar is hidden when printing', async () => {
        expect((await open()).find('.report-toolbar').classes()).toContain('no-print')
    })
})

describe('on a phone that can share files', () => {
    beforeEach(() => {
        navigator.share = vi.fn(async () => {})
        navigator.canShare = vi.fn(() => true)
    })

    test('the labels say Share', async () => {
        const w = await open()
        expect(w.findAll('button').slice(1).map((b) => b.text())).toEqual(['Share Excel', 'Share PDF'])
    })

    test('the file is fetched and handed to the share sheet under its server name', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => response()))
        const w = await open()
        await w.find('.report-toolbar__btn--excel').trigger('click')
        await flushPromises()
        expect(fetch).toHaveBeenCalledWith('/export/excel?x=1', { credentials: 'same-origin' })
        expect(navigator.share).toHaveBeenCalledTimes(1)
        expect(navigator.share.mock.calls[0][0].files[0].name).toBe('Report.xlsx')
        expect(hrefSet).not.toHaveBeenCalled()
    })

    test('without a file name from the server it uses report.pdf', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => response(true, '')))
        const w = await open()
        await w.find('.report-toolbar__btn--pdf').trigger('click')
        await flushPromises()
        expect(navigator.share.mock.calls[0][0].files[0].name).toBe('report.pdf')
    })

    test('a failed download falls back to the plain link', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => response(false)))
        const w = await open()
        await w.find('.report-toolbar__btn--pdf').trigger('click')
        await flushPromises()
        expect(hrefSet).toHaveBeenCalledWith('/export/pdf?x=1')
    })

    test('closing the share sheet is not an error and does not download again', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => response()))
        navigator.share = vi.fn(async () => { const e = new Error('x'); e.name = 'AbortError'; throw e })
        const w = await open()
        await w.find('.report-toolbar__btn--excel').trigger('click')
        await flushPromises()
        expect(hrefSet).not.toHaveBeenCalled()
    })

    test('the button is disabled while its file is loading, then free again', async () => {
        let release
        vi.stubGlobal('fetch', vi.fn(() => new Promise((r) => { release = () => r(response()) })))
        const w = await open()
        await w.find('.report-toolbar__btn--excel').trigger('click')
        expect(w.find('.report-toolbar__btn--excel').attributes('disabled')).toBeDefined()
        expect(w.find('.report-toolbar__btn--pdf').attributes('disabled')).toBeUndefined()
        release(); await flushPromises()
        expect(w.find('.report-toolbar__btn--excel').attributes('disabled')).toBeUndefined()
    })
})
