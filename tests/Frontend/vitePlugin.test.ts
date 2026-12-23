import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { gzipSync } from 'node:zlib'
import { mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build, type Alias, type AliasOptions } from 'vite'
import { h } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import { defaultIcons, resolveIcon } from '../../resources/js/icons'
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

        const unwrapSource = fs.readFileSync(
            path.join(jsDir, 'registry', 'unwrapComponent.ts'),
            'utf8',
        )
        const useServerTableSource = fs.readFileSync(
            path.join(jsDir, 'composables', 'useServerTable.ts'),
            'utf8',
        )
        expect(unwrapSource).not.toContain('.vue')
        expect(useServerTableSource).not.toContain('.vue')
        expect(useServerTableSource).not.toContain('componentRegistry')
        expect(useServerTableSource).not.toContain('viewModeRegistry')
    })

    it('renders functional tree-shakeable SVG icons with merged attrs and expected component names', () => {
        const iconsSource = fs.readFileSync(
            path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../resources/js/icons.ts'),
            'utf8',
        )
        expect(iconsSource).toContain('/*#__PURE__*/')
        expect(iconsSource).not.toContain('defineComponent')

        const LockIcon = resolveIcon('lock') as { name?: string; displayName?: string }
        expect(LockIcon.name).toBe('TabulaIconLock')
        expect(LockIcon.displayName).toBe('TabulaIconLock')
        expect(Object.keys(defaultIcons)).toHaveLength(65)

        const wrapper = mount({
            render() {
                return h(resolveIcon('lock'), {
                    class: 'h-3.5 w-3.5 text-amber-500',
                    'data-test': 'lock-badge',
                })
            },
        })
        const svg = wrapper.find('svg')
        expect(svg.exists()).toBe(true)
        expect(svg.attributes('viewBox')).toBe('0 0 20 20')
        expect(svg.attributes('data-test')).toBe('lock-badge')
        expect(svg.classes()).toContain('shrink-0')
        expect(svg.classes()).toContain('text-amber-500')
        wrapper.unmount()
    })

    it(
        'bundles @tabula/headless with 0 .vue SFCs within size budgets and splits heavy @tabula UI into async chunks',
        { timeout: 30_000 },
        async () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const linkPackageIntoProject = (projectRoot: string): void => {
            const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
            fs.mkdirSync(vendorPkgParent, { recursive: true })
            fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
            fs.symlinkSync(
                path.join(packageRoot, 'node_modules'),
                path.join(projectRoot, 'node_modules'),
                'dir',
            )
        }

        const buildConsumer = async (
            projectRoot: string,
            entrySource: string,
            extraPlugins: Array<ReturnType<typeof tabula>> = [],
        ) => {
            const entryPath = path.join(projectRoot, 'entry.ts')
            ensureFile(entryPath, entrySource)

            const result = await build({
                root: projectRoot,
                logLevel: 'silent',
                plugins: [tabula({ hasTanStackQuery: false }), ...extraPlugins, vue()],
                build: {
                    write: false,
                    minify: true,
                    rollupOptions: {
                        input: entryPath,
                    },
                },
            })

            const rawOutputs = Array.isArray(result) ? result : [result]
            const outputs = rawOutputs.flatMap((item) => ('output' in item ? item.output : []))
            return outputs.filter(
                (chunk): chunk is Extract<(typeof outputs)[number], { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )
        }

        // 1. @tabula/headless bundle gate: 0 .vue SFCs, <= 180 KB raw, <= 55 KB gzip
        const headlessRoot = createTempProject()
        linkPackageIntoProject(headlessRoot)
        const headlessChunks = await buildConsumer(
            headlessRoot,
            `import { useServerTable, formatMoney, formatDate } from '@tabula/headless'\nexport { useServerTable, formatMoney, formatDate }\n`,
        )

        const allHeadlessModules = headlessChunks.flatMap((chunk) => chunk.moduleIds)
        expect(allHeadlessModules.some((id) => id.endsWith('.vue'))).toBe(false)

        const headlessTotalBytes = headlessChunks.reduce(
            (sum, chunk) => sum + Buffer.byteLength(chunk.code, 'utf8'),
            0,
        )
        const headlessGzipBytes = headlessChunks.reduce(
            (sum, chunk) => sum + gzipSync(Buffer.from(chunk.code, 'utf8')).byteLength,
            0,
        )
        expect(headlessTotalBytes).toBeLessThanOrEqual(180 * 1024)
        expect(headlessGzipBytes).toBeLessThanOrEqual(55 * 1024)

        // 2. @tabula DataTable bundle splitting gate + @tabula/components/* ejection override
        const fullRoot = createTempProject()
        linkPackageIntoProject(fullRoot)
        const ejectedModalPath = path.join(
            fullRoot,
            'resources',
            'js',
            'vendor',
            'tabula',
            'components',
            'TableExportModal.vue',
        )
        ensureFile(
            ejectedModalPath,
            `<template><div class="ejected-export-modal-marker">Custom Export</div></template>\n`,
        )

        const fullChunks = await buildConsumer(
            fullRoot,
            `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
        )

        const entryChunk = fullChunks.find((chunk) => chunk.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules: readonly string[] = entryChunk?.moduleIds ?? []

        const excludedFromEntryChunk = [
            'TableExportModal.vue',
            'TableImportModal.vue',
            'TableScheduleModal.vue',
            'TableAlertsModal.vue',
            'TableSlideOverDrawer.vue',
            'TableChangeHistoryDrawer.vue',
            'TableChangeHistoryPanel.vue',
            'TableActionModal.vue',
            'TableBreakGlassRevealModal.vue',
            'TableColumnCustomizer.vue',
            'TableExpandableRow.vue',
            'TableViewsBar.vue',
            'TableQuickCreateRow.vue',
            'TableBatchEditBar.vue',
            'TableMobileCards.vue',
            'TableManagedModal.vue',
            'TableFilters.vue',
            'SelectCell.vue',
            'EditableTextCell.vue',
            'EditableNumberCell.vue',
            'EditableMoneyCell.vue',
            'EditableDateCell.vue',
            'TruncatedTextCell.vue',
            'MaskedTextCell.vue',
            'AttachmentCell.vue',
            'TableDocumentPreviewDrawer.vue',
            'TableGanttView.vue',
            'TableRecordMergeModal.vue',
            'ganttGeometry.ts',
            'TableFrozenSnapshotBanner.vue',
            'TableFrozenSnapshotsModal.vue',
            'TableFrozenSnapshotDiffModal.vue',
            'TableCommentsDrawer.vue',
            'TableCellCommentPopover.vue',
            'TableMentionTextarea.vue',
            'commentMentions.ts',
        ]
        for (const excludedFile of excludedFromEntryChunk) {
            expect(
                entryModules.some((id) => id.endsWith(`/${excludedFile}`)),
                `${excludedFile} should not be in the initial entry chunk`,
            ).toBe(false)
        }

        const asyncModules = fullChunks
            .filter((chunk) => !chunk.isEntry)
            .flatMap((chunk) => chunk.moduleIds)
        expect(asyncModules.length).toBeGreaterThan(0)
        expect(asyncModules).toContain(ejectedModalPath)
        expect(
            asyncModules.some((id) => id.endsWith('/components/TableExportModal.vue') && id !== ejectedModalPath),
        ).toBe(false)
        expect(
            fullChunks.some((chunk) => chunk.code.includes('ejected-export-modal-marker')),
        ).toBe(true)
    })
})
