// ══════════════════════════════════════════════════════════════════
//  mobileStyles.test.js — two phone-screen problems found by using
//  the app at 390px wide, pinned in the stylesheet.
//
//  1. The underlined "sentence" fields (Sell to, Item, Paid by …)
//     were 25px tall on a phone — too small for a thumb. They must
//     be at least 44px high below the phone breakpoint.
//  2. A secondary button in a form's button row ("Save as draft",
//     "Cancel edit") was drawn as a second solid blue button, because
//     `.submit-row button` out-ranked `.btn-ghost`. Ghost buttons in
//     a submit row must be explicitly drawn as secondary.
// ══════════════════════════════════════════════════════════════════
import { describe, it, expect } from 'vitest'
import path from 'node:path'
import { ROOT, read } from './_helpers.js'

const css = read(path.join(ROOT, 'resources/css/app.css'))

/** The text of the first block that starts with `header` (handles nested braces). */
function block(header) {
    const start = css.indexOf(header)
    expect(start, `${header} not found in app.css`).toBeGreaterThan(-1)
    let i = css.indexOf('{', start) + 1
    let depth = 1
    const from = i
    while (depth > 0 && i < css.length) {
        if (css[i] === '{') depth++
        if (css[i] === '}') depth--
        i++
    }
    return css.slice(from, i - 1)
}

describe('phone-sized forms', () => {
    const phone = block('@media (max-width: 640px) {\n    .sentence {')

    it('sentence-style dropdowns and boxes are at least 44px tall on a phone', () => {
        expect(phone).toMatch(/\.sentence select\.blank-select[\s\S]*?min-height:\s*44px/)
        expect(phone).toMatch(/\.sentence input\.blank-input[\s\S]*?min-height:\s*44px/)
    })

    it('the secondary button in a submit row is drawn as secondary, not as a second solid button', () => {
        const rule = block('.submit-row button.btn-ghost, .submit-row .btn.btn-ghost')
        expect(rule).toMatch(/background:\s*transparent/)
        expect(rule).toMatch(/border:\s*1\.5px solid var\(--color-primary\)/)
    })
})

describe('phone-sized line tables', () => {
    it('boxes and dropdowns inside a line are at least 44px tall on a phone', () => {
        const phoneLines = block('@media (max-width: 640px) {\n    table.lines tr.line-tax')
        expect(phoneLines).toMatch(/table\.lines input,\s*table\.lines select\s*\{[^}]*min-height:\s*44px/)
    })
})

describe('dashboard cards', () => {
    it('a card label that wraps onto two lines keeps tight line spacing', () => {
        const label = block('.stat-box__label')
        expect(label).toMatch(/line-height:\s*1\.[0-4]/)
    })
})
