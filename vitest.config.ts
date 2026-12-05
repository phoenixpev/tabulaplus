import { fileURLToPath, URL } from 'node:url'
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

export default defineConfig({
    plugins: [vue()],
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
        clearMocks: true,
        restoreMocks: true,
    },
})
