// What the review of 26 December 2026 found, walked through the screens.
import { start, signIn, open, post, props, shot, check, noSidewaysScroll, results } from './kit.mjs'

const browser = await start()
const page = await signIn(browser)
const day = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return d.toLocaleDateString('en-CA') }
const year = new Date().getFullYear()
const saveBtn = (p) => p.locator('.submit-row button').first()
async function sent(p, method, press) {
    const done = p.waitForResponse((r) => r.request().method() === method && r.url().includes('/app/'))
        .then(() => p.waitForResponse((r) => r.request().method() === 'GET' && r.request().headers()['x-inertia'] === 'true'))
    await press()
    await (await done).finished()
    await p.waitForTimeout(900)
}

await open(page, 'dashboard')
await post(page, 'opening-balance', { opening_date: `${year}-01-01`, cash_amount: 100000, bank_amount: 0 })
await post(page, 'vendors', { name: 'Delta Supplies', type: 'vendor' })
const customer = await post(page, 'customers', { name: 'Cairo Mart' })
const rice = await post(page, 'items', { name: 'Rice', type: 'trading' })

// ── 1: an item on the list that was never bought ─────────────
await open(page, 'inventory-purchases')
const row = page.locator('table.lines tbody tr').first()
async function fillLine() {
    await page.locator('.sentence select').first().selectOption({ label: 'Delta Supplies' })
    await row.locator('input[type=number]').nth(0).fill('10')
    await row.locator('.price-cell input').fill('500')
}
await fillLine()
await row.locator('input[type=text]').first().fill('Sack')
await row.locator('[data-role=qtyperuom]').fill('10')
await row.locator('[data-role=baseunit]').fill('kg')
await row.locator('select').first().selectOption({ label: 'Rice' })
check('1. pieces typed before picking the item stay', await row.locator('[data-role=qtyperuom]').inputValue() === '10')
await shot(page, 'f1-never-bought')
await sent(page, 'POST', () => saveBtn(page).click())
await fillLine()
await row.locator('select').first().selectOption({ label: 'Rice' })
check('1. a second purchase on the same screen fills 10 a sack', await row.locator('[data-role=qtyperuom]').inputValue() === '10' && await row.locator('[data-role=baseunit]').inputValue() === 'kg')

await row.locator('select').first().selectOption('__new__')
await row.locator('.combo-select-new input').fill('Hat')
await row.locator('.combo-select-new input').press('Enter')
await page.waitForFunction(() => !document.querySelector('.combo-select-new'))
check('1. a new item does not take the sack of the one picked before it', await row.locator('[data-role=qtyperuom]').inputValue() === '1' && await row.locator('[data-role=baseunit]').inputValue() === 'unit')

// ── 9: below cost is per kilo ────────────────────────────────
await open(page, 'sales')
const line = page.locator('table.lines tbody tr').first()
await line.locator('select').first().selectOption({ label: 'Rice' })
await line.locator('input[type=number]').first().fill('1')
await line.locator('input[placeholder="0.00"]').fill('10')
const warning = await page.locator('.line-warning').first().textContent()
check('9. the warning says per kg', warning.includes('50.00 per kg'), warning)

// ── 2: a payment made inside the edit form ───────────────────
await post(page, 'sales', { customer_id: customer.id, date: day(0), mode: 'installment', installment_count: 3, installment_interval_days: 30, lines: [{ item_id: rice.id, qty: 30, unit_price: 100 }] })
await open(page, 'sales')
await page.getByRole('button', { name: /^edit$/i }).first().click()
const due = page.locator('#edit-due-date')
check('2. the form opens on the first installment', await due.inputValue() === day(30), await due.inputValue())
check('8. "leave empty" is not offered', !(await page.locator('body').innerText()).includes('Leave empty for no due date'))
await page.locator('.edit-payments__add-btn').click()
await page.fill('#edit-payment-amount', '1000')
await page.locator('.edit-payments__actions .btn-primary').click()
await page.waitForSelector('.edit-payments__row')
await page.waitForTimeout(900)
check('2. the date moves to the second installment', await due.inputValue() === day(60), await due.inputValue())
await due.scrollIntoViewIfNeeded()
await shot(page, 'f2-due-date')
// A record with a payment asks first.
await page.getByRole('button', { name: 'Save changes' }).click()
await sent(page, 'PUT', () => page.locator('.confirm-dialog__actions .btn').last().click())
await open(page, 'sales')
const sale = (await props(page)).sales.data[0]
check('2. and it is still there after the save', sale.due_date === day(60), sale.due_date)

// The form is open while the second installment is paid on another screen.
await page.getByRole('button', { name: /^edit$/i }).first().click()
const cashier = await signIn(browser)
await open(cashier, 'payments')
await post(cashier, 'payments/receive', { sale_id: sale.id, date: day(0), amount: 1000, method: 'cash' })
await cashier.context().close()
await page.getByRole('button', { name: 'Save changes' }).click()
await sent(page, 'PUT', () => page.locator('.confirm-dialog__actions .btn').last().click())
await open(page, 'sales')
const later = (await props(page)).sales.data[0]
check('2. an open form does not bring the old date back', later.due_date === day(90), later.due_date)

// ── 4 + 9: totals and the bank line ──────────────────────────
for (let i = 1; i <= 7; i++) {
    const channel = await post(page, 'sales-channels', { name: `Shop ${i}` })
    await post(page, 'sales', { customer_id: customer.id, sales_channel_id: channel?.id, date: day(0), mode: 'now', method: 'visa', lines: [{ item_id: rice.id, qty: 1, unit_price: 100 }] })
}
await open(page, 'dashboard')
const home = await props(page)
check('4. seven more channels: the total is every sale', home.sales_by_channel.length === 6 && home.sales_by_channel.at(-1).name === 'Other' && home.sales_by_channel.reduce((n, r) => n + r.value, 0) === home.sku_sales_total && home.sales_by_channel_total === home.sku_sales_total, [home.sales_by_channel.length, home.sales_by_channel_total, home.sku_sales_total])
await shot(page, 'f4-dashboard', true)
for (const [locale, words] of [['en', 'Bank (with Visa and InstaPay)'], ['ar', 'البنك (مع فيزا وإنستاباي)']]) {
    const p = await signIn(browser, { locale, size: 'phone' })
    await open(p, 'reports/cash-flow')
    check(`9. ${locale}: the bank line says what it holds`, (await p.locator('.cash-accounts').innerText()).includes(words))
    await noSidewaysScroll(p, `cash flow ${locale}`)
    await p.locator('.cash-accounts').scrollIntoViewIfNeeded()
    await shot(p, `f9-bank-${locale}`)
    await p.context().close()
}

// ── 6: a refusal whose message is by its own field ───────────
for (const [locale, size] of [['ar', 'phone'], ['en', 'desktop']]) {
    const p = await signIn(browser, { locale, size })
    for (const path of ['sales', 'inventory-purchases', 'equipment-purchases', 'expenses']) {
        await open(p, path)
        await p.locator('input[type=date]').first().fill('2031-01-01')
        await saveBtn(p).evaluate((e) => scrollBy(0, e.getBoundingClientRect().bottom - (innerHeight - 80)))
        await p.waitForTimeout(300)
        // The sales screen stops before sending when no customer is chosen.
        await saveBtn(p).click()
        await p.waitForSelector('.form-error, .save-problems')
        await p.waitForTimeout(1200)
        const at = await p.evaluate(() => { const e = document.querySelector('.save-problems') ?? document.querySelector('.form-error, .alert.warning'); const r = e?.getBoundingClientRect(); return r && { top: r.top, bottom: r.bottom, h: innerHeight, text: e.textContent.trim() } })
        check(`6. ${locale} ${path}: a reason is on the screen`, at && at.top >= 60 && at.bottom <= at.h - (size === 'phone' ? 64 : 0), at)
        await shot(p, `f6-${locale}-${path}`)
    }
    await p.context().close()
}

await browser.close()
console.log(`${results.filter(Boolean).length} of ${results.length} passed`)
process.exit(results.every(Boolean) ? 0 : 1)
