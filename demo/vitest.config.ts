import { fileURLToPath, URL } from 'node:url'
import vue from '@vitejs/plugin-vue'
import type { Plugin } from 'vite'
import { defineConfig } from 'vitest/config'

function tabulaVirtualEnvPlugin(): Plugin {
    const virtualId = 'virtual:tabula-env'
    const resolvedVirtualId = `\0${virtualId}`

    return {
        name: 'tabula-test-virtual-env',
        enforce: 'pre',
        resolveId(id) {
            if (id === virtualId) {
                return resolvedVirtualId
            }
            return null
        },
        load(id) {
            if (id === resolvedVirtualId) {
                return [
                    'export const hasTanStackQuery = true',
                    "export { createTanStackQueryTransport } from '@tabula/transports/tanstack-query'",
                ].join('\n')
            }
            return null
        },
    }
}

export default defineConfig({
    plugins: [tabulaVirtualEnvPlugin(), vue()],
    resolve: {
        alias: [
            {
                find: '@',
                replacement: fileURLToPath(new URL('./resources/js', import.meta.url)),
            },
            {
                find: /^@tabula$/,
                replacement: fileURLToPath(
                    new URL('./vendor/resurgencebird/tabulaplus/resources/js/index.ts', import.meta.url),
                ),
            },
            {
                find: '@tabula/headless',
                replacement: fileURLToPath(
                    new URL('./vendor/resurgencebird/tabulaplus/resources/js/headless.ts', import.meta.url),
                ),
            },
            {
                find: '@tabula/testing',
                replacement: fileURLToPath(
                    new URL('./vendor/resurgencebird/tabulaplus/resources/js/testing.ts', import.meta.url),
                ),
            },
            {
                find: '@tabula/transports/fetch',
                replacement: fileURLToPath(
                    new URL(
                        './vendor/resurgencebird/tabulaplus/resources/js/transports/fetchTransport.ts',
                        import.meta.url,
                    ),
                ),
            },
            {
                find: '@tabula/transports/tanstack-query',
                replacement: fileURLToPath(
                    new URL(
                        './vendor/resurgencebird/tabulaplus/resources/js/transports/tanstackQueryTransport.ts',
                        import.meta.url,
                    ),
                ),
            },
            {
                find: '@tabula/transports/inertia',
                replacement: fileURLToPath(
                    new URL(
                        './vendor/resurgencebird/tabulaplus/resources/js/transports/inertiaTransport.ts',
                        import.meta.url,
                    ),
                ),
            },
            {
                find: '@tabula',
                replacement: fileURLToPath(
                    new URL('./vendor/resurgencebird/tabulaplus/resources/js', import.meta.url),
                ),
            },
        ],
        dedupe: ['vue', '@inertiajs/vue3', '@tanstack/vue-query', '@tanstack/vue-table'],
    },
    test: {
        environment: 'happy-dom',
        include: ['tests/Frontend/**/*.test.ts'],
        clearMocks: true,
        restoreMocks: true,
    },
})
