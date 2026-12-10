import { defineConfig } from 'vitest/config';
import vue from '@vitejs/plugin-vue';
import { resolve } from 'path';
import { fileURLToPath } from 'url';

// ══════════════════════════════════════════════════════════════════
//  Maliyat Docs — settings for the JavaScript tests (npm test)
//
//  Kept apart from vite.config.js on purpose: the build config loads
//  the PWA and Laravel plug-ins, which the tests do not need.
//  "@" means resources/js, exactly as in the real build.
// ══════════════════════════════════════════════════════════════════

const here = fileURLToPath(new URL('.', import.meta.url));

// Pictures such as /images/logo-light.png live in public/ and are only
// needed by the browser. In the tests they are replaced by their own
// name, so a page that shows a logo still opens.
function stubPublicImages() {
    return {
        name: 'stub-public-images',
        enforce: 'pre',
        resolveId(id) {
            return /^\/(images|build)\/.*\.(png|jpe?g|svg|webp|gif|ico)$/.test(id) ? `\0image:${id}` : null;
        },
        load(id) {
            return id.startsWith('\0image:') ? `export default ${JSON.stringify(id.slice(7))};` : null;
        },
    };
}

export default defineConfig({
    plugins: [stubPublicImages(), vue()],
    resolve: { alias: { '@': resolve(here, 'resources/js') } },
    test: {
        environment: 'jsdom',
        include: ['tests/js/**/*.test.js'],
        restoreMocks: true,
        testTimeout: 20000,
    },
});
