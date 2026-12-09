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
                    'export const hasTanStackQuery = false',
                    'export const createTanStackQueryTransport = undefined',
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
                find: /^@tabula$/,
                replacement: fileURLToPath(new URL('./resources/js/index.ts', import.meta.url)),
            },
            {
                find: '@tabula/headless',
                replacement: fileURLToPath(new URL('./resources/js/headless.ts', import.meta.url)),
            },
            {
                find: '@tabula/testing',
                replacement: fileURLToPath(new URL('./resources/js/testing.ts', import.meta.url)),
            },
            {
                find: '@tabula/transports/fetch',
                replacement: fileURLToPath(new URL('./resources/js/transports/fetchTransport.ts', import.meta.url)),
            },
            {
                find: '@tabula/transports/tanstack-query',
                replacement: fileURLToPath(new URL('./resources/js/transports/tanstackQueryTransport.ts', import.meta.url)),
            },
            {
                find: '@tabula/transports/inertia',
                replacement: fileURLToPath(new URL('./resources/js/transports/inertiaTransport.ts', import.meta.url)),
            },
            {
                find: '@tabula',
                replacement: fileURLToPath(new URL('./resources/js', import.meta.url)),
            },
        ],
    },
    test: {
        environment: 'happy-dom',
        include: ['tests/Frontend/**/*.test.ts'],
        pool: 'threads',
        maxWorkers: 2,
        clearMocks: true,
        restoreMocks: true,
    },
})
