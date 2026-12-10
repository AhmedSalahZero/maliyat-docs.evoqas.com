// ══════════════════════════════════════════════════════════════════
//  vuePages.test.js
//
//  Safety net across ALL Vue files (pages, components, layouts).
//
//  A syntax slip in any one file only shows up when somebody opens
//  that exact screen. These tests compile every file the way the
//  build does and read the files' own imports, so a broken file or a
//  moved/renamed import is caught here instead of on screen.
//
//  1. Every .vue file parses, its <script setup> compiles and its
//     template compiles — with zero errors.
//  2. Every relative import and every '@/…' import points at a file
//     that exists.
//  3. Every page a controller asks Inertia to show exists.
//  4. Company pages use the company layout, admin pages the admin one.
// ══════════════════════════════════════════════════════════════════
import { describe, expect, test } from 'vitest'
import fs from 'node:fs'
import path from 'node:path'
import { compileScript, compileTemplate, parse } from '@vue/compiler-sfc'
import { JS_DIR, ROOT, read, rel, walk } from './_helpers.js'

const vueFiles = walk(JS_DIR, '.vue')
const jsFiles = walk(JS_DIR, '.js')

describe('the file inventory', () => {
    test('the scan finds the whole application (guard against checking nothing)', () => {
        expect(vueFiles.length).toBeGreaterThan(40)
        expect(jsFiles.length).toBeGreaterThan(10)
    })
})

describe('every Vue file compiles', () => {
    test('no syntax or template errors anywhere', () => {
        const problems = []

        for (const file of vueFiles) {
            const source = read(file)
            const { descriptor, errors } = parse(source, { filename: file })

            for (const e of errors) problems.push(`${rel(file)}: ${e.message}`)
            if (errors.length) continue

            try {
                const script = descriptor.script || descriptor.scriptSetup
                    ? compileScript(descriptor, { id: rel(file), inlineTemplate: false })
                    : null

                if (descriptor.template) {
                    const out = compileTemplate({
                        source: descriptor.template.content,
                        filename: file,
                        id: rel(file),
                        compilerOptions: script ? { bindingMetadata: script.bindings } : {},
                    })
                    for (const e of out.errors) problems.push(`${rel(file)}: template: ${typeof e === 'string' ? e : e.message}`)
                }
            } catch (e) {
                problems.push(`${rel(file)}: ${e.message}`)
            }
        }

        expect(problems, problems.join('\n')).toEqual([])
    })
})

describe('every import points at a real file', () => {
    const importPattern = /(?:import|export)\s[^'"]*?from\s*['"]([^'"]+)['"]|import\s*['"]([^'"]+)['"]|import\(\s*['"]([^'"]+)['"]\s*\)/g
    const extensions = ['', '.js', '.vue', '.json', '/index.js', '/index.vue']

    function exists(base) {
        return extensions.some((ext) => fs.existsSync(base + ext) && fs.statSync(base + ext).isFile())
    }

    function importsOf(file) {
        const source = read(file)
        const script = file.endsWith('.vue')
            ? [parse(source).descriptor.script?.content, parse(source).descriptor.scriptSetup?.content].filter(Boolean).join('\n')
            : source
        return [...script.matchAll(importPattern)].map((m) => m[1] ?? m[2] ?? m[3])
    }

    test('relative and @/ imports all resolve', () => {
        const broken = []

        for (const file of [...vueFiles, ...jsFiles]) {
            for (const spec of importsOf(file)) {
                let target = null
                if (spec.startsWith('@/')) target = path.join(JS_DIR, spec.slice(2))
                else if (spec.startsWith('.')) target = path.resolve(path.dirname(file), spec)
                // Packages (vendor/) are installed by composer, not part of the project files.
                if (target && !target.includes(`${path.sep}vendor${path.sep}`) && !exists(target)) broken.push(`${rel(file)} → ${spec}`)
            }
        }

        expect(broken, broken.join('\n')).toEqual([])
    })

    test('the @/ imports use the real capitalisation (Windows forgives a wrong one, the server does not)', () => {
        const wrong = []

        for (const file of [...vueFiles, ...jsFiles]) {
            for (const spec of importsOf(file)) {
                if (!spec.startsWith('@/')) continue
                const parts = spec.slice(2).split('/')
                let dir = JS_DIR
                for (const [i, part] of parts.entries()) {
                    const names = fs.existsSync(dir) ? fs.readdirSync(dir) : []
                    const isLast = i === parts.length - 1
                    const match = names.find((n) => n === part || (isLast && (n === `${part}.js` || n === `${part}.vue`)))
                    if (!match) { wrong.push(`${rel(file)} → ${spec} (no exact "${part}" in ${rel(dir)})`); break }
                    dir = path.join(dir, match)
                }
            }
        }

        expect(wrong, wrong.join('\n')).toEqual([])
    })
})

describe('pages and controllers agree', () => {
    test('every page a controller asks Inertia to show exists', () => {
        const missing = []
        const controllers = walk(path.join(ROOT, 'app/Http/Controllers'), '.php')

        for (const file of controllers) {
            for (const m of read(file).matchAll(/Inertia::render\(\s*'([^']+)'/g)) {
                const page = path.join(JS_DIR, 'Pages', `${m[1]}.vue`)
                if (!fs.existsSync(page)) missing.push(`${rel(file)} → ${m[1]}`)
            }
        }

        expect(missing, missing.join('\n')).toEqual([])
    })

    test('the controllers were really scanned', () => {
        const count = walk(path.join(ROOT, 'app/Http/Controllers'), '.php')
            .reduce((n, f) => n + [...read(f).matchAll(/Inertia::render\(/g)].length, 0)
        expect(count).toBeGreaterThan(20)
    })
})

describe('the layout rule', () => {
    const pagesIn = (folder) => vueFiles.filter((f) => f.includes(`${path.sep}Pages${path.sep}${folder}${path.sep}`))
    const uses = (file, layout) => new RegExp(`import\\s+\\w+\\s+from\\s+['"]@/Layouts/${layout}\\.vue['"]`).test(read(file))

    test('every company screen sits inside the company layout', () => {
        expect(pagesIn('App').length).toBeGreaterThan(15)
        const offenders = pagesIn('App').filter((f) => !uses(f, 'AppLayout')).map(rel)
        expect(offenders, offenders.join('\n')).toEqual([])
    })

    test('every super-admin screen sits inside the admin layout', () => {
        expect(pagesIn('Admin').length).toBeGreaterThan(3)
        const offenders = pagesIn('Admin').filter((f) => !uses(f, 'AdminLayout')).map(rel)
        expect(offenders, offenders.join('\n')).toEqual([])
    })

    test('no company screen borrows the admin layout, and no admin screen the company one', () => {
        const crossed = [
            ...pagesIn('App').filter((f) => uses(f, 'AdminLayout')),
            ...pagesIn('Admin').filter((f) => uses(f, 'AppLayout')),
        ].map(rel)
        expect(crossed, crossed.join('\n')).toEqual([])
    })

    test('the sign-in screens use no layout at all', () => {
        const offenders = pagesIn('Auth').filter((f) => /@\/Layouts\//.test(read(f))).map(rel)
        expect(offenders, offenders.join('\n')).toEqual([])
    })
})

describe('no leftovers', () => {
    test('no debugging output is left in the browser code', () => {
        const noisy = []
        for (const file of [...vueFiles, ...jsFiles]) {
            const code = read(file)
            if (/\bdebugger\b/.test(code)) noisy.push(`${rel(file)}: debugger`)
            if (/console\.log\(/.test(code)) noisy.push(`${rel(file)}: console.log`)
        }
        expect(noisy, noisy.join('\n')).toEqual([])
    })
})
