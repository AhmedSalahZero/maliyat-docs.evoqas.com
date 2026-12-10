// ══════════════════════════════════════════════════════════════════
//  _helpers.js
//
//  Small shared helpers for the JavaScript tests: walking folders,
//  flattening the translation tree, reading files. Not a test itself.
//
//  @layer    Test support (frontend)
// ══════════════════════════════════════════════════════════════════

import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')
export const JS_DIR = path.join(ROOT, 'resources/js')

/** All files under `dir` whose name ends with `ext`, as absolute paths. */
export function walk(dir, ext, acc = []) {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name)
        if (entry.isDirectory()) walk(full, ext, acc)
        else if (full.endsWith(ext)) acc.push(full)
    }
    return acc
}

export const read = (file) => fs.readFileSync(file, 'utf8')
export const rel = (file) => path.relative(ROOT, file).split(path.sep).join('/')
