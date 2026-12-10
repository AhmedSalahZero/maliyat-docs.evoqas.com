// ══════════════════════════════════════════════════════════════════
//  importExcelDialog.test.js — the "Import from Excel" window
//
//  Template download (in the screen language), choosing a file,
//  uploading, waiting with a progress bar, success, rows with
//  problems, upload errors, timing out, and picking up a run that
//  was already going.
// ══════════════════════════════════════════════════════════════════
import { describe, test, expect, vi, beforeEach, afterEach } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { openPage, signedIn } from './_pageHelpers.js'
import { useAuthStore } from '@/stores/useAuthStore.js'

vi.mock('@inertiajs/vue3', async () => (await import('./_pageHelpers.js')).inertiaMock)
vi.mock('axios', () => ({ default: { get: vi.fn(), post: vi.fn() } }))

import axios from 'axios'
import { router } from '@inertiajs/vue3'
import Dialog from '@/Components/App/ImportExcelDialog.vue'

const state = (w) => w.vm.$.setupState
const run = (over = {}) => ({ id: 5, status: 'pending', total_rows: 0, processed_rows: 0, error_count: 0, errors: [], ...over })
const open = async (props = {}) => {
    const w = openPage(Dialog, { open: true, entity: 'customers', ...props }, {}, { stubs: {} })
    await flushPromises()
    return w
}
const btn = (w, text) => w.findAll('button').find((b) => b.text() === text)
const chooseFile = async (w, file = new File(['x'], 'customers.xlsx')) => {
    const input = w.find('input[type=file]')
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
    await input.trigger('change')
}

beforeEach(() => {
    signedIn({ role: 'company_admin', currency: 'EGP', businessTypes: ['trading'] })
    axios.get.mockReset(); axios.post.mockReset(); router.reload.mockReset()
    axios.get.mockResolvedValue({ status: 204, data: null })   // no earlier run
})
afterEach(() => { vi.useRealTimers() })

describe('before uploading', () => {
    test('shows the title for this list and the how-to', async () => {
        const w = await open()
        expect(w.find('.import-title').text()).toBe('Import customers from Excel')
        expect(w.find('.import-sheet').exists()).toBe(true)
    })

    test('nothing is drawn while closed', async () => {
        expect((await open({ open: false })).find('.import-sheet').exists()).toBe(false)
    })

    test('the template link names the list and the language on screen', async () => {
        const w = await open()
        expect(w.find('.import-template-btn').attributes('href')).toBe('/app.imports.template?entity=customers&lang=en')
        useAuthStore().locale = 'ar'
        await w.vm.$nextTick()
        expect(w.find('.import-template-btn').attributes('href')).toBe('/app.imports.template?entity=customers&lang=ar')
        expect(w.find('.import-template-btn').attributes('download')).toBeDefined()
    })

    test('the template link follows the list: items and categories too', async () => {
        for (const entity of ['items', 'categories', 'vendors', 'owners']) {
            const w = await open({ entity })
            expect(w.find('.import-template-btn').attributes('href')).toContain(`entity=${entity}`)
        }
    })

    test('Upload is disabled until a file is chosen; only Excel files are offered', async () => {
        const w = await open()
        expect(w.find('input[type=file]').attributes('accept')).toBe('.xlsx,.xls')
        expect(w.find('.btn-primary').attributes('disabled')).toBeDefined()
        await chooseFile(w)
        expect(w.find('.btn-primary').attributes('disabled')).toBeUndefined()
        expect(w.find('.import-drop__name').text()).toBe('customers.xlsx')
    })

    test('file size is written in friendly units', async () => {
        const w = await open()
        expect(state(w).fileSize(500)).toBe('500 B')
        expect(state(w).fileSize(2048)).toBe('2 KB')
        expect(state(w).fileSize(3 * 1024 * 1024)).toBe('3.0 MB')
    })

    test('dropping a file onto the box chooses it', async () => {
        const w = await open()
        const file = new File(['x'], 'dropped.xlsx')
        await w.find('.import-drop').trigger('drop', { dataTransfer: { files: [file] } })
        expect(state(w).file.name).toBe('dropped.xlsx')
    })

    test('Cancel asks the parent to close', async () => {
        const w = await open()
        await btn(w, 'Cancel').trigger('click')
        expect(w.emitted('update:open').at(-1)).toEqual([false])
    })
})

describe('uploading', () => {
    test('sends the file to this list, then starts following the run', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true })
        axios.post.mockResolvedValue({ data: { id: 5 } })
        const w = await open()
        axios.get.mockResolvedValue({ status: 200, data: run({ status: 'validating', total_rows: 10, processed_rows: 4 }) })
        await chooseFile(w)
        await w.find('.btn-primary').trigger('click')
        await flushPromises()
        expect(axios.post.mock.calls[0][0]).toBe('/app.imports.store/customers')
        expect(axios.post.mock.calls[0][1].get('file').name).toBe('customers.xlsx')
        expect(w.find('.import-status').text()).toContain('4')
        expect(w.find('.import-percent').text()).toBe('40%')
        state(w).stopPolling()
    })

    test('a signed-out reply (not a run) reloads the page', async () => {
        const reload = vi.fn()
        Object.defineProperty(window, 'location', { value: { ...window.location, reload }, configurable: true })
        axios.post.mockResolvedValue({ data: '<html>login</html>' })
        const w = await open()
        await chooseFile(w)
        await w.find('.btn-primary').trigger('click')
        await flushPromises()
        expect(reload).toHaveBeenCalled()
    })

    test('a server message (busy / maintenance) is shown as it is', async () => {
        axios.post.mockRejectedValue({ response: { status: 409, data: { message: 'Another import is running.' } } })
        const w = await open()
        await chooseFile(w)
        await w.find('.btn-primary').trigger('click')
        await flushPromises()
        expect(w.find('.form-error').text()).toBe('Another import is running.')
    })

    test('too many uploads in a minute (429) shows a plain wait message', async () => {
        axios.post.mockRejectedValue({ response: { status: 429, data: { message: 'Too Many Attempts.' } } })
        const w = await open()
        await chooseFile(w)
        await w.find('.btn-primary').trigger('click')
        await flushPromises()
        expect(w.find('.form-error').text()).toContain('wait a minute')
        expect(w.find('.form-error').text()).not.toContain('Too Many Attempts')
    })

    test('a file problem (422) shows the file message', async () => {
        axios.post.mockRejectedValue({ response: { status: 422, data: { errors: { file: ['Not an Excel file.'] } } } })
        const w = await open()
        await chooseFile(w)
        await w.find('.btn-primary').trigger('click')
        await flushPromises()
        expect(w.find('.form-error').text()).toBe('Not an Excel file.')
    })

    test('anything else shows the general upload error', async () => {
        axios.post.mockRejectedValue(new Error('network'))
        const w = await open()
        await chooseFile(w)
        await w.find('.btn-primary').trigger('click')
        await flushPromises()
        expect(w.find('.form-error').text()).toBe('The file could not be uploaded. Please try again.')
    })
})

describe('what the run shows', () => {
    const withRun = async (r, props = {}) => {
        axios.get.mockResolvedValue({ status: 200, data: r })
        const w = await open(props)
        state(w).stopPolling()
        return w
    }

    test('a finished run: how many rows were added, and Close', async () => {
        const w = await withRun(run({ status: 'completed', total_rows: 12 }))
        expect(w.find('.import-status--ok').text()).toBe('12 rows were added.')
        await btn(w, 'Close').trigger('click')
        expect(w.emitted('update:open').at(-1)).toEqual([false])
    })

    test('a run with problems lists row, column, value and reason; nothing was saved', async () => {
        const w = await withRun(run({
            status: 'failed_validation', error_count: 2,
            errors: [{ row: 3, column: 'Phone', value: '12', message: 'Too short' }, { row: 7, column: 'Name', value: null, message: 'Required' }],
        }))
        const rows = w.findAll('.import-errors tbody tr')
        expect(rows).toHaveLength(2)
        expect(rows[0].text()).toContain('3')
        expect(rows[0].text()).toContain('Too short')
        expect(rows[1].text()).toContain('—')
    })

    test('when more problems exist than are listed, it says how many are hidden', async () => {
        const w = await withRun(run({ status: 'failed_validation', error_count: 150, errors: Array.from({ length: 100 }, (_, i) => ({ row: i + 2, column: 'A', value: 'v', message: 'm' })) }))
        expect(state(w).hiddenErrors).toBe(50)
        expect(w.text()).toContain('50')
    })

    test('Try again goes back to choosing a file', async () => {
        const w = await withRun(run({ status: 'failed_validation', error_count: 1, errors: [{ row: 2, column: 'A', value: 'v', message: 'm' }] }))
        await btn(w, 'Upload another file').trigger('click')
        expect(state(w).run).toBeNull()
        expect(w.find('input[type=file]').exists()).toBe(true)
    })

    test('long values are shortened', async () => {
        const w = await withRun(run())
        expect(state(w).shortValue('x'.repeat(60))).toBe('x'.repeat(40) + '…')
        expect(state(w).shortValue('')).toBe('—')
        expect(state(w).shortValue(null)).toBe('—')
    })

    test('numbers in words follow the Arabic-style forms: one, two, few, many', async () => {
        const w = await withRun(run())
        expect(state(w).countText('import_done', 1)).toBe('1 row was added.')
        expect(state(w).countText('import_done', 2)).toBe('2 rows were added.')
        expect(state(w).countText('import_done', 7)).toBe('7 rows were added.')
        expect(state(w).countText('import_done', 40)).toBe('40 rows were added.')
    })

    test('while working, shows progress and a note that the window can be closed', async () => {
        const w = await withRun(run({ status: 'saving', total_rows: 10 }))
        expect(w.find('[role=progressbar]').exists()).toBe(true)
        expect(w.text()).toContain('Close')
    })
})

describe('polling', () => {
    test('when the run completes while watching, the list is reloaded', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true })
        axios.get
            .mockResolvedValueOnce({ status: 200, data: run({ status: 'saving' }) })
            .mockResolvedValue({ status: 200, data: run({ status: 'completed', total_rows: 3 }) })
        const w = await open()
        await vi.advanceTimersByTimeAsync(1600)
        await flushPromises()
        expect(router.reload).toHaveBeenCalledWith({ preserveScroll: true })
        expect(state(w).run.status).toBe('completed')
    })

    test('if the dialog is closed meanwhile, a toast says it is done and the strip disappears', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true })
        const toast = vi.fn()
        window.addEventListener('maliyat:toast', toast)
        axios.get
            .mockResolvedValueOnce({ status: 200, data: run({ status: 'saving' }) })
            .mockResolvedValueOnce({ status: 200, data: run({ status: 'saving' }) })
            .mockResolvedValue({ status: 200, data: run({ status: 'completed', total_rows: 3 }) })
        const w = await open({ open: false })
        expect(w.find('.import-strip').exists()).toBe(true)
        await vi.advanceTimersByTimeAsync(1600)
        await flushPromises()
        expect(toast).toHaveBeenCalled()
        expect(toast.mock.calls[0][0].detail).toMatchObject({ type: 'success' })
        expect(w.find('.import-strip').exists()).toBe(false)
        window.removeEventListener('maliyat:toast', toast)
    })

    test('a failed run left earlier shows a red strip; View reopens the window', async () => {
        axios.get.mockResolvedValue({ status: 200, data: run({ status: 'failed_validation', error_count: 1 }) })
        const w = await open({ open: false })
        expect(w.find('.import-strip--bad').exists()).toBe(true)
        await btn(w, 'View').trigger('click')
        expect(w.emitted('update:open').at(-1)).toEqual([true])
    })

    test('after 20 minutes it stops asking and offers Check again', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true })
        axios.get.mockResolvedValue({ status: 200, data: run({ status: 'saving' }) })
        const w = await open()
        vi.setSystemTime(Date.now() + 21 * 60 * 1000)
        await vi.advanceTimersByTimeAsync(1600)
        await flushPromises()
        expect(state(w).pollStopped).toBe(true)
        expect(btn(w, 'Check again')).toBeDefined()
        state(w).stopPolling()
    })

    test('a network blip during polling does not break anything', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true })
        axios.get
            .mockResolvedValueOnce({ status: 200, data: run({ status: 'saving' }) })
            .mockRejectedValueOnce(new Error('offline'))
            .mockResolvedValue({ status: 200, data: run({ status: 'completed', total_rows: 1 }) })
        const w = await open()
        await vi.advanceTimersByTimeAsync(5000)
        await flushPromises()
        expect(state(w).run.status).toBe('completed')
    })
})
