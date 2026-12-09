import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableAiSummaryDrawer from '../../resources/js/components/TableAiSummaryDrawer.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type { AiSummaryResponse } from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createStubHttpClient(
    handler: (
        req: TableHttpRequest,
    ) => TableHttpResponse | Promise<TableHttpResponse>,
): {
    client: TableHttpClient
    calls: TableHttpRequest[]
} {
    const calls: TableHttpRequest[] = []
    const client: TableHttpClient = {
        async request<TResponse = unknown>(
            input: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            calls.push(input)
            const response = await handler(input)
            return response as TableHttpResponse<TResponse>
        },
    }
    return { client, calls }
}

function makeSummaryResponse(overrides?: Partial<AiSummaryResponse>): AiSummaryResponse {
    return {
        headline: 'Overdue EMEA orders rose 18% this quarter.',
        bullets: ['Total overdue balance is $412,500 across 24 orders.'],
        anomalies: [
            {
                severity: 'critical',
                title: 'Concentration risk',
                detail: 'Top 3 accounts represent 76% of total.',
                metric: '76%',
            },
        ],
        suggested_follow_ups: ['Filter by overdue EMEA'],
        based_on_row_count: 24,
        included_row_sample: false,
        cached: false,
        generated_at: '2026-12-09T01:15:50Z',
        ...overrides,
    }
}

function makeBriefPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: overrideCaps,
        ai: overrideAi,
        tabs: overrideTabs,
        group_by_options: overrideGroupBy,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_brief',
            dir: restSchema.dir ?? 'ltr',
            ...restSchema,
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_copyable_brief: true,
                shareable_snapshots: true,
                ...(overrideCaps ?? {}),
            },
            ai:
                overrideAi === null
                    ? null
                    : {
                          query: true,
                          summarize: true,
                          import_assist: false,
                          copyable_brief: true,
                          copyable_brief_default_snapshot: false,
                          copyable_brief_audit: false,
                          brief_title: 'Enterprise Orders',
                          snapshot_ttl_days: 14,
                          max_prompt_length: 200,
                          merge_mode: 'merge',
                          example_prompts: [],
                          allow_row_sample: false,
                          ...(overrideAi ?? {}),
                      },
            tabs: overrideTabs ?? [
                { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                { key: 'open', label: 'Open', badge_tone: 'info', defaults: null },
            ],
            group_by_options: overrideGroupBy ?? [{ key: 'region', label: 'Region' }],
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'overdue', label: 'Overdue' },
                    { value: 'paid', label: 'Paid' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, total: 412500 } }),
        ],
        state: {
            tab: 'open',
            search: 'acme',
            filters: { status: 'overdue' },
            sort: [{ column: 'total', direction: 'desc' }],
            group_by: 'region',
            ...(overrides?.state ?? {}),
        },
    })
}

describe('TableAiSummaryDrawer executive brief & snapshot integration', () => {
    const tempDirs: string[] = []
    const validUlid = '01JQR4C8V2W6P9M3K7N5T1X8YZ'

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        vi.unstubAllGlobals()
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('hides executive brief bar by default when ai_copyable_brief is false', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeSummaryResponse(),
        }))

        const payload = makeBriefPayload({
            schema: {
                capabilities: { ai_copyable_brief: false },
                ai: { copyable_brief: false },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-brief-bar]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('renders copy buttons without snapshot toggle when shareable_snapshots is false and executes 0 HTTP calls on copy', async () => {
        vi.useFakeTimers()
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText },
            configurable: true,
        })

        const transport = createMockTransport()
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeSummaryResponse(),
        }))

        const payload = makeBriefPayload({
            schema: {
                capabilities: {
                    ai_summarize: true,
                    ai_copyable_brief: true,
                    shareable_snapshots: false,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-brief-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-brief-snapshot-toggle]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-brief-copy="slack"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-brief-copy="email"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-brief-copy="markdown"]').exists()).toBe(true)

        await wrapper.find('[data-tabula-ai-brief-copy="slack"]').trigger('click')
        await flushPromises()

        expect(writeText).toHaveBeenCalledTimes(1)
        expect(writeText.mock.calls[0]?.[0]).toContain('*Enterprise Orders — AI Executive Brief*')
        expect(transport.setCalls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-ai-brief-copy="slack"]').text()).toBe('Copied!')
        expect(wrapper.find('[data-tabula-ai-brief-feedback]').text()).toBe(
            'Copied Slack brief to clipboard.',
        )

        vi.advanceTimersByTime(2000)
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-brief-copy="slack"]').text()).toBe('Copy for Slack')

        wrapper.unmount()
    })

    it('freezes summaryQueryState, deduplicates 1 snapshot across Slack/Email/Markdown, handles live filter drift, and invalidates on regenerate', async () => {
        const writeMock = vi.fn().mockResolvedValue(undefined)
        const writeTextMock = vi.fn().mockResolvedValue(undefined)
        class FakeClipboardItem {
            readonly items: Record<string, Blob | Promise<Blob>>
            constructor(items: Record<string, Blob | Promise<Blob>>) {
                this.items = items
            }
        }
        vi.stubGlobal('ClipboardItem', FakeClipboardItem)
        Object.defineProperty(navigator, 'clipboard', {
            value: { write: writeMock, writeText: writeTextMock },
            configurable: true,
        })

        const transport = createMockTransport()
        transport.setSetHandler((call) => {
            if (call.payload.operation === 'create_snapshot') {
                const id =
                    transport.setCalls.length === 1
                        ? validUlid
                        : '01JQR4C8V2W6P9M3K7N5T1X999'
                return {
                    ok: true,
                    snapshot_id: id,
                    url: `/orders?snapshot=${id}`,
                    expires_at: '2026-12-23T01:15:50Z',
                    ttl_days: 14,
                }
            }
            return { ok: true }
        })

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeSummaryResponse(),
        }))

        const payload = makeBriefPayload()
        let tableRef!: ReturnType<typeof useServerTable>

        const Harness = {
            components: { TableAiSummaryDrawer },
            setup() {
                tableRef = useServerTable(payload, {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                })
                return { tableRef }
            },
            template: '<TableAiSummaryDrawer :table="tableRef" :open="true" />',
        }

        const wrapper = mount(Harness, { attachTo: document.body })
        await flushPromises()

        // Toggle starts OFF -> 0 snapshot calls on summary load
        const toggle = wrapper.find<HTMLInputElement>('[data-tabula-ai-brief-snapshot-toggle]')
        expect(toggle.exists()).toBe(true)
        expect(toggle.attributes('role')).toBe('switch')
        expect(toggle.attributes('aria-checked')).toBe('false')
        expect(transport.setCalls).toHaveLength(0)

        // Mutate live query state AFTER summary generation (should NOT drift summaryQueryState!)
        tableRef.setFilter('status', 'paid')
        tableRef.setPage(4)
        await flushPromises()
        expect(tableRef.ai.summaryQueryState.value?.filters).toEqual({ status: 'overdue' })
        expect('page' in (tableRef.ai.summaryQueryState.value ?? {})).toBe(false)

        // Toggle ON -> pre-mints exactly 1 snapshot using frozen summaryQueryState
        await toggle.setValue(true)
        await flushPromises()
        expect(toggle.attributes('aria-checked')).toBe('true')
        expect(transport.setCalls).toHaveLength(1)
        const firstCreateCall = transport.setCalls[0]
        expect(firstCreateCall?.payload.operation).toBe('create_snapshot')
        if (firstCreateCall?.payload.operation === 'create_snapshot') {
            expect(firstCreateCall.payload.source).toBe('ai_brief')
            expect(firstCreateCall.payload.state.filters).toEqual({ status: 'overdue' })
            expect(firstCreateCall.payload.state.page).toBeUndefined()
        }
        expect(wrapper.find('[data-tabula-ai-brief-snapshot-status]').text()).toBe(
            'Snapshot link ready · Expires in 14 days',
        )

        // Copy Slack, Email, and Markdown -> all reuse the single cached snapshot (0 new HTTP calls)
        await wrapper.find('[data-tabula-ai-brief-copy="slack"]').trigger('click')
        await flushPromises()
        expect(writeTextMock).toHaveBeenCalledTimes(1)
        expect(writeTextMock.mock.calls[0]?.[0]).toContain('Status: Overdue')
        expect(writeTextMock.mock.calls[0]?.[0]).not.toContain('Status: Paid')
        expect(writeTextMock.mock.calls[0]?.[0]).toContain(validUlid)

        await wrapper.find('[data-tabula-ai-brief-copy="email"]').trigger('click')
        await flushPromises()
        expect(writeMock).toHaveBeenCalledTimes(1)
        const emailItem = writeMock.mock.calls[0]?.[0]?.[0] as FakeClipboardItem
        expect(await (emailItem.items['text/html'] as Blob).text()).toContain(validUlid)

        await wrapper.find('[data-tabula-ai-brief-copy="markdown"]').trigger('click')
        await flushPromises()
        expect(writeTextMock).toHaveBeenCalledTimes(2)
        expect(writeTextMock.mock.calls[1]?.[0]).toContain(validUlid)
        expect(transport.setCalls).toHaveLength(1)

        // Regenerate summary with the new filter state -> invalidates prior snapshot and re-mints for new state
        await wrapper.find('[data-tabula-ai-summary-regenerate]').trigger('click')
        await flushPromises()
        expect(transport.setCalls).toHaveLength(2)
        const secondCreateCall = transport.setCalls[1]
        if (secondCreateCall?.payload.operation === 'create_snapshot') {
            expect(secondCreateCall.payload.state.filters).toEqual({ status: 'paid' })
        }
        expect(tableRef.ai.briefSnapshot.value?.snapshotId).toBe('01JQR4C8V2W6P9M3K7N5T1X999')

        wrapper.unmount()
    })

    it('recovers cleanly on snapshot failure with retry button while keeping copy functional without link', async () => {
        const writeTextMock = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText: writeTextMock },
            configurable: true,
        })

        const transport = createMockTransport()
        transport.enqueueSetResponse(new Error('Snapshot store down'))

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeSummaryResponse(),
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: makeBriefPayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find<HTMLInputElement>('[data-tabula-ai-brief-snapshot-toggle]').setValue(true)
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-brief-snapshot-status]').text()).toContain(
            'Could not create snapshot link.',
        )
        expect(wrapper.find('[data-tabula-ai-brief-snapshot-retry]').exists()).toBe(true)

        // Copy still works without snapshot link when snapshot errored
        await wrapper.find('[data-tabula-ai-brief-copy="markdown"]').trigger('click')
        await flushPromises()
        expect(writeTextMock).toHaveBeenCalledTimes(1)
        expect(writeTextMock.mock.calls[0]?.[0]).not.toContain('snapshot=')

        // Retry succeeds
        await wrapper.find('[data-tabula-ai-brief-snapshot-retry]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-brief-snapshot-retry]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-brief-snapshot-status]').text()).toBe(
            'Snapshot link ready · Expires in 14 days',
        )

        wrapper.unmount()
    })

    it('displays accessible blocked-clipboard fallback textarea and Retry copy button, and wires opt-in audit beacon cleanly', async () => {
        const writeTextMock = vi.fn().mockRejectedValue(new Error('NotAllowedError'))
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText: writeTextMock },
            configurable: true,
        })
        Object.defineProperty(document, 'execCommand', {
            value: vi.fn(() => false),
            configurable: true,
        })

        const transport = createMockTransport()
        // Reject audit request to verify audit errors never disrupt copy UI!
        transport.setSetHandler((call) => {
            if (call.payload.operation === 'audit_ai_brief_copy') {
                return Promise.reject(new Error('Audit server timeout'))
            }
            return {
                ok: true,
                snapshot_id: validUlid,
                url: `/orders?snapshot=${validUlid}`,
                expires_at: '2026-12-23T01:15:50Z',
                ttl_days: 14,
            }
        })

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeSummaryResponse(),
        }))

        const payload = makeBriefPayload({
            schema: {
                dir: 'rtl',
                ai: {
                    copyable_brief: true,
                    copyable_brief_default_snapshot: true,
                    copyable_brief_audit: true,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Default snapshot ON pre-minted automatically when summary became ready
        expect(transport.setCalls.filter((c) => c.payload.operation === 'create_snapshot')).toHaveLength(1)

        // Blocked clipboard -> reveals fallback panel and does NOT fire audit beacon yet
        await wrapper.find('[data-tabula-ai-brief-copy="slack"]').trigger('click')
        await flushPromises()

        const fallbackPanel = wrapper.find('[data-tabula-ai-brief-copy-fallback]')
        expect(fallbackPanel.exists()).toBe(true)
        const textarea = fallbackPanel.find<HTMLTextAreaElement>('textarea')
        expect(textarea.attributes('readonly')).toBeDefined()
        expect(textarea.element.value).toContain('*Enterprise Orders — AI Executive Brief*')
        expect(textarea.element.value).toContain(validUlid)
        expect(wrapper.find('[data-tabula-ai-brief-feedback]').text()).toBe(
            'Clipboard access was blocked by your browser. Click Retry copy or copy the text below.',
        )
        expect(
            transport.setCalls.filter((c) => c.payload.operation === 'audit_ai_brief_copy'),
        ).toHaveLength(0)

        // Restore clipboard permission and click Retry copy -> succeeds, hides fallback, fires audit beacon (swallowing audit rejection!)
        writeTextMock.mockResolvedValueOnce(undefined)
        await wrapper.find('[data-tabula-ai-brief-copy-retry]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-brief-copy-fallback]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-brief-feedback]').text()).toBe(
            'Copied Slack brief with shareable snapshot link to clipboard.',
        )
        const auditCalls = transport.setCalls.filter(
            (c) => c.payload.operation === 'audit_ai_brief_copy',
        )
        expect(auditCalls).toHaveLength(1)
        expect(auditCalls[0]?.payload).toEqual({
            operation: 'audit_ai_brief_copy',
            format: 'slack',
            included_snapshot: true,
            snapshot_id: validUlid,
        })

        // Verify RTL logical spacing classes & zero v-html / inline styles on brief bar
        const briefBar = wrapper.find('[data-tabula-ai-brief-bar]')
        expect(briefBar.html()).toContain('ps-6')
        expect(briefBar.html()).not.toContain('style=')
        expect(wrapper.find('[data-tabula-ai-summary-drawer]').attributes('class')).toContain(
            'border-s',
        )

        wrapper.unmount()
    })

    it('deduplicates concurrent in-flight snapshot minting on rapid copy click using deferred ClipboardItem and clears state on clearAiSummary', async () => {
        const writeMock = vi.fn().mockResolvedValue(undefined)
        class FakeClipboardItem {
            readonly items: Record<string, Blob | Promise<Blob>>
            constructor(items: Record<string, Blob | Promise<Blob>>) {
                this.items = items
            }
        }
        vi.stubGlobal('ClipboardItem', FakeClipboardItem)
        Object.defineProperty(navigator, 'clipboard', {
            value: { write: writeMock, writeText: vi.fn().mockResolvedValue(undefined) },
            configurable: true,
        })

        let resolveSnapshot!: (res: unknown) => void
        const snapshotPromise = new Promise((resolve) => {
            resolveSnapshot = resolve
        })

        const transport = createMockTransport()
        transport.setSetHandler(() => snapshotPromise)

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: makeSummaryResponse(),
        }))

        let tableRef!: ReturnType<typeof useServerTable>
        const Harness = {
            components: { TableAiSummaryDrawer },
            setup() {
                tableRef = useServerTable(makeBriefPayload(), {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                })
                return { tableRef }
            },
            template: '<TableAiSummaryDrawer :table="tableRef" :open="true" />',
        }

        const wrapper = mount(Harness, { attachTo: document.body })
        await flushPromises()

        // Toggle ON -> starts in-flight create_snapshot
        await wrapper.find<HTMLInputElement>('[data-tabula-ai-brief-snapshot-toggle]').setValue(true)
        expect(tableRef.ai.briefSnapshotStatus.value).toBe('creating')
        expect(transport.setCalls).toHaveLength(1)

        // Click Copy for Email while create_snapshot is still pending -> zero extra create_snapshot calls, synchronous ClipboardItem write
        await wrapper.find('[data-tabula-ai-brief-copy="email"]').trigger('click')
        expect(transport.setCalls).toHaveLength(1)
        expect(writeMock).toHaveBeenCalledTimes(1)
        const deferredItem = writeMock.mock.calls[0]?.[0]?.[0] as FakeClipboardItem
        expect(deferredItem.items['text/html']).toBeInstanceOf(Promise)

        resolveSnapshot({
            ok: true,
            snapshot_id: validUlid,
            url: `/orders?snapshot=${validUlid}`,
            expires_at: '2026-12-23T01:15:50Z',
            ttl_days: 14,
        })
        await flushPromises()

        expect(tableRef.ai.briefSnapshotStatus.value).toBe('ready')
        expect(await (await deferredItem.items['text/html'] as Blob).text()).toContain(validUlid)

        // clearAiSummary clears summary, summaryQueryState, and briefSnapshot
        tableRef.ai.clearAiSummary()
        expect(tableRef.ai.summary.value).toBeNull()
        expect(tableRef.ai.summaryQueryState.value).toBeNull()
        expect(tableRef.ai.briefSnapshot.value).toBeNull()
        expect(tableRef.ai.briefSnapshotStatus.value).toBe('idle')

        wrapper.unmount()
    })

    it('excludes aiBriefFormatter.ts from the DataTable entry chunk and keeps it exclusively inside the lazy drawer chunk', async () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const useTableAiSource = fs.readFileSync(
            path.join(packageRoot, 'resources/js/composables/useTableAi.ts'),
            'utf8',
        )
        const useServerTableSource = fs.readFileSync(
            path.join(packageRoot, 'resources/js/composables/useServerTable.ts'),
            'utf8',
        )
        expect(useTableAiSource).not.toContain('aiBriefFormatter')
        expect(useServerTableSource).not.toContain('aiBriefFormatter')

        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-brief-vite-'))
        tempDirs.push(projectRoot)
        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )

        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(entryPath, `import { DataTable } from '@tabula'\nexport { DataTable }\n`)

        const result = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tabula({ hasTanStackQuery: false }), vue()],
            build: {
                write: false,
                minify: true,
                rollupOptions: { input: entryPath },
            },
        })
        const rawOutputs = Array.isArray(result) ? result : [result]
        const chunks = rawOutputs
            .flatMap((item) => ('output' in item ? item.output : []))
            .filter(
                (chunk): chunk is Extract<typeof chunk, { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )

        const entryChunk = chunks.find((c) => c.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)

        expect(entryModules.some((id) => id.endsWith('/aiBriefFormatter.ts'))).toBe(false)
        expect(asyncModules.some((id) => id.endsWith('/aiBriefFormatter.ts'))).toBe(true)
    }, 30_000)
})
