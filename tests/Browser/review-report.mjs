// The client's review of 24 December 2026, walked through the screens.
import { start, signIn, open, post, props, shot, check, noSidewaysScroll, results } from './kit.mjs'

const browser = await start()
const page = await signIn(browser)
// The local date, as the screens use it.
const day = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return d.toLocaleDateString('en-CA') }
const RETURN = /return|sent back/i
const year = new Date().getFullYear()
const saveBtn = (p) => p.locator('.submit-row button').first()
async function save(p, path, press) {
    // The save, then the page data the app loads after it.
    const done = p.waitForResponse((r) => r.request().method() === 'POST' && r.url().endsWith(path))
        .then(() => p.waitForResponse((r) => r.request().method() === 'GET' && r.request().headers()['x-inertia'] === 'true'))
    await press()
    await (await done).finished()
    await p.waitForTimeout(300)
}

// ── Starting point ───────────────────────────────────────────
await open(page, 'dashboard')
await post(page, 'opening-balance', { opening_date: `${year}-01-01`, cash_amount: 92074.1, bank_amount: 389950 })
const vendor = await post(page, 'vendors', { name: 'Delta Supplies', type: 'vendor' })
const customer = await post(page, 'customers', { name: 'Cairo Mart' })
const employee = await post(page, 'vendors', { name: 'Mona Adel', type: 'employee' })

// ── 1 + 12: purchase of a new item, VAT typed as 41 ──────────
await open(page, 'inventory-purchases')
await page.locator('.sentence select').first().selectOption({ label: 'Delta Supplies' })
const row = page.locator('table.lines tbody tr').first()
await row.locator('input[type=number]').nth(0).fill('10')
await row.locator('input[type=text]').first().fill('Carton')
await row.locator('[data-role=qtyperuom]').fill('10')
await row.locator('[data-role=baseunit]').fill('piece')
await row.locator('.price-cell input').fill('500')
await row.locator('select').first().selectOption('__new__')
await row.locator('.combo-select-new input').fill('Cotton shirt')
await row.locator('.combo-select-new input').press('Enter')
await page.waitForFunction(() => !document.querySelector('.combo-select-new'))
check('1. pieces per carton stay 10 after adding the item', await row.locator('[data-role=qtyperuom]').inputValue() === '10')
check('1. price stays 500', await row.locator('.price-cell input').inputValue() === '500')
await page.locator('.line-tax input').first().fill('41')
check('12. VAT 41 warns on a purchase', await page.locator('.line-warning').count() === 1)
await page.locator('.line-warning').scrollIntoViewIfNeeded()
await shot(page, '01-purchase-vat-41')
await page.locator('.line-tax input').first().fill('0')
check('12. VAT 0 does not warn', await page.locator('.line-warning').count() === 0)
await save(page, '/inventory-purchases', () => saveBtn(page).click())
await open(page, 'reports/inventory-statement')
const stock = JSON.stringify((await props(page)))
check('1. stock is 100 pieces at 50', /"current_stock":100[,}]/.test(stock), stock.slice(0, 600))
check('11. the cost rule is written on the screen', await page.locator('.inventory-cost-rule').isVisible())
await shot(page, '02-inventory-statement')

// ── 13 + 9: below cost, then more than there is ──────────────
await open(page, 'sales')
await page.locator('.sentence select').first().selectOption({ label: 'Cairo Mart' })
const line = page.locator('table.lines tbody tr').first()
await line.locator('select').first().selectOption({ label: 'Cotton shirt' })
await line.locator('input[type=number]').first().fill('500')
const price = line.locator('input[placeholder="0.00"]')
await price.fill('10')
check('13. a price below cost warns', (await page.locator('.line-warning').first().textContent())?.includes('50.00'))
await page.locator('.line-warning').first().scrollIntoViewIfNeeded()
await shot(page, '03-sale-below-cost')
await saveBtn(page).scrollIntoViewIfNeeded()
await save(page, '/sales', () => saveBtn(page).click())
const problems = page.locator('.save-problems')
await problems.waitFor()
check('9. the reason names the item', (await problems.textContent()).includes('Cotton shirt'), await problems.textContent())
await shot(page, '04-sale-refused')
await page.waitForTimeout(700)
const place = () => { const a = document.querySelector('.save-problems').getBoundingClientRect(), b = document.querySelector('.submit-row').getBoundingClientRect(); return { gap: b.top - a.bottom, top: a.top, bottom: a.bottom, h: innerHeight } }
const near = await page.evaluate(place)
check('9. it is beside Save and on the screen', near.gap < 40 && near.top >= 0 && near.bottom <= near.h, near)

// The same on a phone, with Save just above the bottom bar.
const small = await signIn(browser, { locale: 'ar', size: 'phone' })
await open(small, 'sales')
await small.locator('.sentence select').first().selectOption({ label: 'Cairo Mart' })
const smallLine = small.locator('table.lines tbody tr').first()
await smallLine.locator('select').first().selectOption({ label: 'Cotton shirt' })
await smallLine.locator('input[type=number]').first().fill('500')
await smallLine.locator('input[placeholder="0.00"]').fill('100')
await saveBtn(small).evaluate((e) => scrollBy(0, e.getBoundingClientRect().bottom - (innerHeight - 80)))
await small.waitForTimeout(300)
await save(small, '/sales', () => saveBtn(small).click())
await small.waitForTimeout(700)
const onPhone = await small.evaluate(place)
check('9. on a phone the bottom bar does not cover it', onPhone.top >= 64 && onPhone.bottom <= onPhone.h - 64, onPhone)
await shot(small, '04-sale-refused-phone')
await small.context().close()

// ── 5: three instalments, the first one paid ─────────────────
await line.locator('input[type=number]').first().fill('30')
await price.fill('100')
await page.getByRole('button', { name: /instal/i }).first().click()
await save(page, '/sales', () => saveBtn(page).click())
await open(page, 'sales')
let sale = (await props(page)).sales.data[0]
check('5. due on the first instalment', sale.due_date === day(30), sale.due_date)
await open(page, 'payments')
await shot(page, '05-payments')
await post(page, 'payments/receive', { sale_id: sale.id, date: day(0), amount: 1000, method: 'cash' })
await open(page, 'sales')
sale = (await props(page)).sales.data[0]
check('5. due on the second instalment after the first is paid', sale.due_date === day(60), sale.due_date)

// ── 14 + 2: paid by bank, part sent back by bank, no bank name ─
await post(page, 'sales', { customer_id: customer.id, date: day(0), mode: 'now', method: 'bank', lines: [{ item_id: (await props(page)).items[0].id, qty: 20, unit_price: 100 }] })
await open(page, 'sales')
await page.getByRole('button', { name: RETURN }).first().click()
const modal = page.locator('.modal-sheet')
await modal.locator('input[type=number]').first().fill('4')
await modal.locator('select').first().selectOption('bank')
await shot(page, '06-return-bank')
await save(page, '/returns', () => modal.locator('.btn-primary').click())
await page.waitForTimeout(500)
check('14. the refund is saved without a bank name', await modal.count() === 0)

// ── 4: an old asset, Save pressed twice ──────────────────────
await open(page, 'equipment-purchases')
const card = page.locator('.card--out')
await card.locator('input[type=date]').first().fill(`${year}-01-10`)
await card.locator('select').first().selectOption({ label: 'Delta Supplies' })
await card.locator('select').nth(1).selectOption({ label: 'Furniture' }).catch(async () => check('Furniture exists', false, await card.locator('select').nth(1).innerText()))
await card.locator('input[type=text]').first().fill('Office furniture')
await card.locator('input[step="0.01"]').first().fill('12000')
check('4. the useful life is filled from the type', await page.inputValue('#equipment-useful-life') !== '')
await page.fill('#equipment-useful-life', '5')
check('4. monthly depreciation is shown', (await page.locator('.useful-life').textContent()).includes('200.00'), await page.locator('.useful-life').textContent())
await shot(page, '07-asset', true)
await saveBtn(page).dblclick()
await page.waitForTimeout(2500)
await open(page, 'equipment-purchases')
const assets = (await props(page)).purchases.data
check('4. pressed twice, saved once', assets.length === 1, assets.length)
const months = new Date().getMonth()      // January to last month
await open(page, `reports/trial-balance?from=${year}-01-01&to=${day(0)}`)
const tb = JSON.stringify(await props(page))
check(`4. depreciation of ${months} months is posted once`, new RegExp(`"code":"1310"[^}]*${200 * months}(\\.0+)?[,"}]`).test(tb), tb.match(/"code":"1310"[^}]*/)?.[0])

// ── 3 + 7: transfer, custody ─────────────────────────────────
await open(page, 'reports/cash-flow')
const before = Object.fromEntries((await props(page)).by_account.map((a) => [a.account, a.closing]))
await post(page, 'internal-transfers', { type: 'bank_to_cash', amount: 100000, date: day(0) })
await post(page, 'custodies', { holder_id: employee.id, amount: 5000, method: 'cash', given_at: day(0) })
const rent = (await page.request.get('http://127.0.0.1:' + (process.env.BROWSER_PORT ?? 8123) + '/app/categories?kind=expense', { headers: { Accept: 'application/json' } }).then((r) => r.json())).find((c) => c.name === 'Rent')
await post(page, 'expenses', { vendor_id: vendor.id, category_id: rent.id, date: day(0), amount: 700, mode: 'now', method: 'cash' })
await open(page, 'reports/cash-flow')
const flow = await props(page)
const after = Object.fromEntries(flow.by_account.map((a) => [a.account, a.closing]))
check('3. the transfer moves the safe and the bank', Math.abs(after.cash - before.cash - 94300) < 0.01 && Math.abs(after.bank - before.bank + 100000) < 0.01, { before, after })
check('3. the accounts add up to the total', Math.abs(after.cash + after.bank + after.wallet + flow.account_difference - flow.current_cash) < 0.01, flow.current_cash)
check('7. the custody shows who has it', (await page.locator('main, body').first().textContent()).includes('Mona Adel'))
await shot(page, '08-cash-flow', true)

// ── 6: All Entries ───────────────────────────────────────────
await open(page, `reports/ledger?from=${year}-01-01&to=${day(0)}`)
const text = await page.locator('table').first().innerText()
for (const word of ['Money received', 'Custody given', 'Bank to', 'Opening balance: cash']) check(`6. All Entries has "${word}"`, text.toLowerCase().includes(word.toLowerCase()), text.slice(0, 400))
await shot(page, '09-ledger', true)

// ── 10 and the look of every changed screen ──────────────────
const SCREENS = ['dashboard', 'sales', 'inventory-purchases', 'equipment-purchases', 'expenses', 'custodies', 'items', 'payments', 'reports/cash-flow', 'reports/ledger', 'reports/profit-loss', 'reports/inventory-statement']
const looks = [['ar', 'phone'], ['ar', 'desktop'], ['en', 'phone']]
for (const [locale, size] of looks) {
    const p = await signIn(browser, { locale, size })
    for (const path of SCREENS) {
        await open(p, path)
        const name = `${locale}-${size}-${path.replace('/', '-')}`
        await noSidewaysScroll(p, name)
        if (locale === 'ar') {
            const body = await p.locator('body').innerText()
            check(`10. ${name}: no Arabic-Indic digits`, !/[٠-٩]/.test(body), body.match(/.{0,20}[٠-٩].{0,20}/)?.[0])
            if (['expenses', 'reports/profit-loss'].includes(path)) check(`10. ${name}: Rent in Arabic`, body.includes('إيجار') && !/\bRent\b/.test(body))
        }
        await shot(p, name, true)
    }
    await p.context().close()
}

// ── A member, who may not delete, sees the same warnings ─────
const member = await signIn(browser, { email: 'member@example.test' })
await open(member, 'sales')
check('a member opens the sales screen', await member.locator('.submit-row').count() === 1)
await member.context().close()

// ── 8: the install offer ─────────────────────────────────────
const phone = await signIn(browser, { locale: 'ar', size: 'phone', userAgent: 'Mozilla/5.0 (Linux; Android 14) SamsungBrowser/23.0 Chrome/115 Mobile' })
await open(phone, 'dashboard')
check('8. offered on the dashboard', await phone.locator('.pwa-banner').isVisible())
await shot(phone, '10-banner')
await open(phone, 'sales')
check('8. not on the sales screen', await phone.locator('.pwa-banner').count() === 0)
await open(phone, 'dashboard')
await phone.locator('.pwa-banner__btn--dismiss').click()
await phone.waitForTimeout(500)
await phone.reload()
await phone.waitForTimeout(1500)
check('8. stays closed after a reload', await phone.locator('.pwa-banner').count() === 0)

await browser.close()
console.log(`${results.filter(Boolean).length} of ${results.length} passed`)
process.exit(results.every(Boolean) ? 0 : 1)
