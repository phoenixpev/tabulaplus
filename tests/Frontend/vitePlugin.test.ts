import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import type { Alias, AliasOptions } from 'vite'
import { afterEach, describe, expect, it } from 'vitest'
import tabula from '../../resources/js/vite-plugin.mjs'

function isAliasArray(value: AliasOptions | undefined): value is readonly Alias[] {
    return Array.isArray(value)
}

describe('vite-plugin.mjs & entry point import hygiene', () => {
    const tempDirs: string[] = []

    function createTempProject(): string {
        const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-vite-test-'))
        tempDirs.push(dir)
        return dir
    }

    function ensureFile(filePath: string, content = ''): void {
        fs.mkdirSync(path.dirname(filePath), { recursive: true })
        fs.writeFileSync(filePath, content, 'utf8')
    }

    afterEach(() => {
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('resolves @tabula aliases and custom vendor-dir from composer.json', () => {
        const root = createTempProject()
        ensureFile(
            path.join(root, 'composer.json'),
            JSON.stringify({
                config: {
                    'vendor-dir': 'custom-vendor',
                },
            }),
        )

        const plugin = tabula()
        expect(plugin.name).toBe('tabula')
        expect(plugin.enforce).toBe('pre')

        const configResult = plugin.config({ root })
        const expectedJsDir = path.resolve(
            root,
            'custom-vendor',
            'resurgencebird',
            'tabulaplus',
            'resources',
            'js',
        )

        const aliases = configResult.resolve?.alias
        expect(isAliasArray(aliases)).toBe(true)
        if (!isAliasArray(aliases)) {
            throw new Error('Expected alias array.')
        }

        const findReplacement = (target: string | RegExp): string | undefined => {
            const match = aliases.find((entry) =>
                target instanceof RegExp
                    ? entry.find instanceof RegExp && entry.find.source === target.source
                    : entry.find === target,
            )
            return match?.replacement
        }

        expect(findReplacement(/^@tabula$/)).toBe(path.join(expectedJsDir, 'index.ts'))
        expect(findReplacement('@tabula/headless')).toBe(path.join(expectedJsDir, 'headless.ts'))
        expect(findReplacement('@tabula/testing')).toBe(path.join(expectedJsDir, 'testing.ts'))
        expect(findReplacement('@tabula/transports/fetch')).toBe(
            path.join(expectedJsDir, 'transports', 'fetchTransport.ts'),
        )
        expect(findReplacement('@tabula/transports/tanstack-query')).toBe(
            path.join(expectedJsDir, 'transports', 'tanstackQueryTransport.ts'),
        )
        expect(findReplacement('@tabula/transports/inertia')).toBe(
            path.join(expectedJsDir, 'transports', 'inertiaTransport.ts'),
        )
        expect(findReplacement('@tabula/components')).toBe(path.join(expectedJsDir, 'components'))
        expect(findReplacement('@tabula')).toBe(expectedJsDir)
        expect(configResult.server?.fs?.allow).toEqual([
            path.resolve(root, 'custom-vendor', 'resurgencebird', 'tabulaplus', 'resources'),
        ])
    })

    it('resolves @tabula/components/* with local ejection override and vendor fallback', () => {
        const root = createTempProject()
        const vendorDataTable = path.join(
            root,
            'vendor',
            'resurgencebird',
            'tabulaplus',
            'resources',
            'js',
            'components',
            'DataTable.vue',
        )
        const vendorGrid = path.join(
            root,
            'vendor',
            'resurgencebird',
            'tabulaplus',
            'resources',
            'js',
            'components',
            'TableGrid.vue',
        )
        const ejectedDataTable = path.join(
            root,
            'resources',
            'js',
            'vendor',
            'tabula',
            'components',
            'DataTable.vue',
        )

        ensureFile(vendorDataTable, '<template><div /></template>')
        ensureFile(vendorGrid, '<template><table /></template>')
        ensureFile(ejectedDataTable, '<template><div class="ejected" /></template>')

        const plugin = tabula()
        plugin.configResolved({ root })

        expect(plugin.resolveId('@tabula/components/DataTable.vue')).toBe(ejectedDataTable)
        expect(plugin.resolveId('@tabula/components/DataTable')).toBe(ejectedDataTable)
        expect(plugin.resolveId('@tabula/components/TableGrid.vue')).toBe(vendorGrid)
        expect(plugin.resolveId('@tabula/components/TableGrid')).toBe(vendorGrid)
        expect(plugin.resolveId('vue')).toBeNull()
    })

    it('generates virtual:tabula-env based on @tanstack/vue-query availability', () => {
        const rootWithoutQuery = createTempProject()
        const pluginWithout = tabula()
        pluginWithout.configResolved({ root: rootWithoutQuery })

        const resolvedId = pluginWithout.resolveId('virtual:tabula-env')
        expect(resolvedId).toBe('\0virtual:tabula-env')
        if (resolvedId === null) {
            throw new Error('Expected virtual:tabula-env to resolve.')
        }
        expect(pluginWithout.load(resolvedId)).toContain('export const hasTanStackQuery = false;')
        expect(pluginWithout.load(resolvedId)).toContain(
            'export const createTanStackQueryTransport = undefined;',
        )
        expect(pluginWithout.load('unrelated-id')).toBeNull()

        const rootWithQuery = createTempProject()
        ensureFile(
            path.join(rootWithQuery, 'node_modules', '@tanstack', 'vue-query', 'package.json'),
            '{"name":"@tanstack/vue-query"}',
        )
        const pluginWith = tabula()
        pluginWith.configResolved({ root: rootWithQuery })

        const loadedWith = pluginWith.load('\0virtual:tabula-env')
        expect(loadedWith).toContain('export const hasTanStackQuery = true;')
        expect(loadedWith).toContain(
            "export { createTanStackQueryTransport } from '@tabula/transports/tanstack-query';",
        )
    })

    it('keeps index.ts and headless.ts free of forbidden static imports', () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const jsDir = path.resolve(currentDir, '../../resources/js')
        const indexSource = fs.readFileSync(path.join(jsDir, 'index.ts'), 'utf8')
        const headlessSource = fs.readFileSync(path.join(jsDir, 'headless.ts'), 'utf8')

        expect(indexSource).not.toContain('@tanstack/vue-query')
        expect(indexSource).not.toContain('tanstackQueryTransport')

        expect(headlessSource).not.toContain('@tanstack/vue-query')
        expect(headlessSource).not.toContain('tanstackQueryTransport')
        expect(headlessSource).not.toContain('.vue')
        expect(headlessSource).not.toContain('@tabula/components')
        expect(headlessSource).not.toContain('componentRegistry')
    })
})
