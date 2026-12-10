// ══════════════════════════════════════════════════════════════════
//  themeColors.test.js
//
//  Every colour the light theme defines must also be defined for the
//  dark theme.
//
//  Why: a colour with only a light value silently keeps that value in
//  dark mode. On Home, "Cost of goods sold" stayed pale blue behind
//  white text and its figure could not be read. Nothing failed — the
//  page just looked broken — so this is checked here instead.
//
//  The rule is deliberately simple: if a new "--color-…" is added to
//  :root, add its dark value too (or, if it really is the same in both
//  themes, list it in SAME_IN_BOTH_THEMES with the reason).
//
//  @layer    Test (frontend)
// ══════════════════════════════════════════════════════════════════

import { describe, it, expect } from 'vitest'
import path from 'node:path'
import { ROOT, read } from './_helpers.js'

/** Colours that are intentionally identical in both themes. */
const SAME_IN_BOTH_THEMES = new Set([])

/** The text between the braces of the first rule that starts with `selector`. */
function ruleBody(css, selector) {
    const start = css.indexOf(selector)
    expect(start, `${selector} block not found in app.css`).toBeGreaterThan(-1)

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

const colourNames = (body) =>
    [...body.matchAll(/(--color-[\w-]+)\s*:/g)].map((m) => m[1])

describe('light and dark theme colours', () => {
    const css = read(path.join(ROOT, 'resources/css/app.css'))
    const light = new Set(colourNames(ruleBody(css, ':root')))
    const dark = new Set(colourNames(ruleBody(css, '[data-theme="dark"]')))

    it('finds both theme blocks and a sensible number of colours in each', () => {
        expect(light.size).toBeGreaterThan(20)
        expect(dark.size).toBeGreaterThan(20)
    })

    it('every light-theme colour has a dark-theme value', () => {
        const missing = [...light].filter((name) => !dark.has(name) && !SAME_IN_BOTH_THEMES.has(name))

        expect(missing, `These colours have no dark-mode value: ${missing.join(', ')}`).toEqual([])
    })

    it('the Home cost-of-goods card has readable text in dark mode', () => {
        const home = read(path.join(ROOT, 'resources/js/Pages/App/Dashboard.vue'))

        expect(home).toMatch(/\[data-theme="dark"\]\s+\.home-stat--cogs\s+\.home-stat__value/)
        expect(home).toMatch(/\[data-theme="dark"\]\s+\.home-stat--cogs\s+\.home-stat__label/)
    })
})
