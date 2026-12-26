// Shared steps of the browser trials. See README.md.
import { createRequire } from 'node:module'
import { mkdirSync } from 'node:fs'

const { firefox } = createRequire(import.meta.url)(process.env.PLAYWRIGHT_DIR ?? 'playwright')

export const BASE = `http://127.0.0.1:${process.env.BROWSER_PORT ?? 8123}`
export const SIZES = { desktop: { width: 1366, height: 768 }, phone: { width: 390, height: 844 } }
export const results = []

export function check(name, pass, detail = '') {
    results.push(!!pass)
    console.log(`${pass ? 'PASS' : 'FAIL'}  ${name}${pass || detail === '' ? '' : `  -> ${JSON.stringify(detail)}`}`)
}

export async function start() {
    return firefox.launch()
}

/** A signed-in page of one user, in one language and size. */
export async function signIn(browser, { email = 'admin@example.test', locale = 'en', size = 'desktop', userAgent } = {}) {
    const context = await browser.newContext({ viewport: SIZES[size], serviceWorkers: 'block', ...(userAgent ? { userAgent } : {}) })
    await context.addInitScript((l) => localStorage.setItem('ip_locale', l), locale)
    const page = await context.newPage()
    page.setDefaultTimeout(8000)
    page.on('pageerror', (e) => check(`no script error on ${page.url()}`, false, e.message))
    await page.goto(`${BASE}/login`)
    await page.fill('input[type=email]', email)
    await page.fill('input[type=password]', 'password')
    await page.click('button[type=submit]')
    await page.waitForURL(/\/app\//)
    return page
}

export async function open(page, path) {
    await page.goto(`${BASE}/app/${path}`)
    await page.waitForSelector('.page-header, .home-stats')
}

/** Record something without its form, for data a trial only needs to exist. */
export async function post(page, path, data) {
    const cookies = await page.context().cookies()
    const token = decodeURIComponent(cookies.find((c) => c.name === 'XSRF-TOKEN')?.value ?? '')
    const r = await page.request.post(`${BASE}/app/${path}`, { data, headers: { 'X-XSRF-TOKEN': token, Accept: 'application/json' }, maxRedirects: 0 })
    if (r.status() >= 400) check(`POST ${path}`, false, `${r.status()} ${(await r.text()).slice(0, 300)}`)
    return r.headers()['content-type']?.includes('json') ? r.json().catch(() => null) : null
}

export const props = (page) => page.evaluate(() => JSON.parse(document.getElementById('app')?.dataset.page ?? document.querySelector('script[data-page]')?.textContent).props)

const folder = process.argv[2] ?? 'browser-trials'
mkdirSync(folder, { recursive: true })
export async function shot(page, name, fullPage = false) {
    await page.waitForTimeout(250)
    await page.screenshot({ path: `${folder}/${name}.png`, fullPage })
}

export async function noSidewaysScroll(page, name) {
    const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    check(`${name}: no sideways scroll`, over <= 1, over)
}
