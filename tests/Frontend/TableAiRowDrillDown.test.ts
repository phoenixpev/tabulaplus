import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { tableLinkBus } from '../../resources/js/composables/useTableLinkBus'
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
import type { AiQueryProposalResponse, RowDetailPayload } from '../../resources/js/types/wire'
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

function createDrillDownOrdersPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            command_palette: true,
            capabilities: {
                row_expanding: true,
                ai_query: true,
                ai_row_drill_down: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            row_component:
                overrides?.schema?.row_component !== undefined
                    ? overrides.schema.row_component
                    : {
                          name: 'tabula:row-detail',
                          props: {},
                          interactions: [],
                          presentation: 'slide_over',
                          allow_multiple: false,
                          mode: 'lazy',
                      },
            ai:
                overrides?.schema?.ai !== undefined
                    ? overrides.schema.ai
                    : {
                          query: true,
                          summarize: false,
                          import_assist: false,
                          max_prompt_length: 500,
                          merge_mode: 'merge',
                          example_prompts: [],
                          allow_row_sample: false,
                          row_drill_down: {
                              enabled: true,
                              can_open_detail: true,
                              link_bus_mode: 'auto',
                              presentation: 'slide_over',
                              detail_tabs: [
                                  { key: 'overview', label: 'Overview' },
                                  { key: 'billing', label: 'Billing' },
                                  { key: 'items', label: 'Items' },
                              ],
                              sub_tables: [{ key: 'line_items', label: 'Order Line Items' }],
                              linked_tables: [{ key: 'invoices', label: 'Invoices' }],
                          },
                      },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'order_number', label: 'Order #', sortable: true, searchable: true }),
            createColumnSchema({ key: 'customer_name', label: 'Customer', searchable: true }),
            createColumnSchema({ key: 'status', label: 'Status' }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'pending', label: 'Pending' },
                    { value: 'paid', label: 'Paid' },
                ],
            }),
            createFilterSchema({
                key: 'region',
                label: 'Region',
                type: 'select',
                options: [
                    { value: 'US', label: 'United States' },
                    { value: 'EMEA', label: 'EMEA' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: 'tb1_ord_1',
                _expandable: true,
                cells: {
                    order_number: 'ORD-2026-1001',
                    customer_name: 'Alpha Ltd',
                    status: 'paid',
                    total: 1200,
                },
            }),
            createTableRow({
                _key: 'tb1_ord_2',
                _expandable: true,
                cells: {
                    order_number: 'ORD-2026-8841',
                    customer_name: 'Acme Corp',
                    status: 'pending',
                    total: 9800,
                },
            }),
        ],
    })
}

describe('FEAT-26: AI Row Detail / Sub-Table Drill-Down & Cross-Table Focus', () => {
    const tempDirs: string[] = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        tableLinkBus.reset()
    })

    afterEach(() => {
        vi.useRealTimers()
        tableLinkBus.reset()
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('keeps TableAiRowDrillDownPreview and TableDetailSection out of the DataTable entry chunk (0 KB unused impact)', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-drilldown-vite-'))
        tempDirs.push(projectRoot)
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )
        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(
            entryPath,
            `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
            'utf8',
        )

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

        for (const lazyFile of [
            'TableAiRowDrillDownPreview.vue',
            'TableDetailSection.vue',
        ]) {
            expect(entryModules.some((id) => id.endsWith(`/${lazyFile}`))).toBe(false)
            expect(asyncModules.some((id) => id.endsWith(`/${lazyFile}`))).toBe(true)
        }
    }, 30_000)

    it('gates opt-in and auto link-bus reactivity cleanly without sending linked_tables when disabled', async () => {
        const transport = createMockTransport()
        const queryProposal: AiQueryProposalResponse = {
            proposal_id: 'prop_query_only',
            schema_hash: 'mock-schema-hash',
            patch: { search: 'acme' },
            validated_state: createTablePayload().state,
            applied_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'acme' }],
            explanation: 'Filtered to acme',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: queryProposal,
        }))

        // 1. Query-only table (row_drill_down null) omits linked_tables and never mounts preview
        const disabledPayload = createTablePayload({
            schema: {
                name: 'customers_query_only',
                command_palette: true,
                capabilities: { ai_query: true, ai_row_drill_down: false },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    row_drill_down: null,
                },
            },
        })
        tableLinkBus.registerLink('invoices', 'customers_query_only')

        const disabledWrap = mount(DataTable, {
            props: { initial: disabledPayload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await disabledWrap.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(disabledWrap.find('[data-tabula-command-item="ai:row-drill-down"]').exists()).toBe(false)
        await disabledWrap.find('[data-tabula-command-palette-close]').trigger('click')

        await disabledWrap.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await disabledWrap.find('[data-tabula-ai-prompt-input]').setValue('acme')
        await disabledWrap.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.body).not.toHaveProperty('linked_tables')
        expect(disabledWrap.find('[data-tabula-ai-drill-down-preview]').exists()).toBe(false)
        disabledWrap.unmount()

        // 2. Auto link-bus mode on drill-down-only table without ExpandableRow
        tableLinkBus.reset()
        calls.length = 0
        const autoPayload = createTablePayload({
            schema: {
                name: 'customers',
                command_palette: true,
                capabilities: {
                    row_expanding: false,
                    ai_query: false,
                    ai_row_drill_down: false,
                },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    row_drill_down: {
                        enabled: true,
                        can_open_detail: false,
                        link_bus_mode: 'auto',
                        presentation: null,
                        detail_tabs: [],
                        sub_tables: [],
                        linked_tables: [],
                    },
                },
            },
        })

        const autoWrap = mount(DataTable, {
            props: { initial: autoPayload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Fail-closed until a sibling subscribes
        expect(autoWrap.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)

        const registration = tableLinkBus.registerLink('invoices', 'customers')
        await nextTick()
        await flushPromises()

        // Reactively upgrades to enabled and exposes Ask AI + command palette entry
        expect(autoWrap.find('[data-tabula-ai-query-trigger]').exists()).toBe(true)

        await autoWrap.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(autoWrap.find('[data-tabula-command-item="ai:row-drill-down"]').exists()).toBe(true)
        await autoWrap.find('[data-tabula-command-palette-close]').trigger('click')

        await autoWrap.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await autoWrap.find('[data-tabula-ai-prompt-input]').setValue('focus acme')
        await autoWrap.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(calls[0]?.body).toMatchObject({
            linked_tables: ['invoices'],
        })

        registration.unregister()
        await nextTick()
        expect(autoWrap.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)
        autoWrap.unmount()
    })

    it('renders preview card without silent mutation, supports empty match state, and handles off-page SlideOver drawer hydration', async () => {
        const transport = createMockTransport()
        const CustomRowBanner = defineComponent({
            name: 'CustomRowBanner',
            props: { row: { type: Object, required: true } },
            setup(props) {
                return () =>
                    h(
                        'div',
                        { 'data-tabula-custom-hydrated-customer': String(props.row.cells?.['customer_name'] ?? '') },
                        `Hydrated: ${String(props.row.cells?.['customer_name'] ?? '')}`,
                    )
            },
        })

        const offPageRow = createTableRow({
            _key: 'tb1_offpage_99',
            _expandable: true,
            cells: {
                order_number: 'ORD-2026-9999',
                customer_name: 'OffPage Enterprise',
                status: 'pending',
                total: 45000,
            },
        })

        const basePayload = createDrillDownOrdersPayload()
        let nextResponse: AiQueryProposalResponse = {
            proposal_id: 'prop_empty',
            schema_hash: 'mock-schema-hash',
            patch: {},
            validated_state: basePayload.state,
            applied_chips: [],
            row_drill_down: {
                matched: false,
                has_more_matches: false,
                rule: {
                    action: 'open_detail',
                    detail_tab: null,
                    sub_table_key: null,
                    target_linked_tables: [],
                    rule_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'MissingCo' }],
                },
                target: null,
            },
            explanation: 'No authorized row matched MissingCo.',
            confidence: 0.88,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextResponse,
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: basePayload,
                transport,
                components: { 'app:row-banner': CustomRowBanner },
                ui: { aiDrillDownPreview: 'custom-preview-class' },
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. Zero-match state disables Open button
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('MissingCo')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-drill-down-empty]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-apply]').attributes('disabled')).toBeDefined()

        // 2. Matched off-page SlideOver proposal previews safely without mutating before click
        nextResponse = {
            proposal_id: 'prop_slide_over',
            schema_hash: 'mock-schema-hash',
            patch: {},
            validated_state: basePayload.state,
            applied_chips: [],
            row_drill_down: {
                matched: true,
                has_more_matches: true,
                rule: {
                    action: 'open_detail',
                    detail_tab: 'billing',
                    sub_table_key: null,
                    target_linked_tables: [],
                    rule_chips: [
                        { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
                        { type: 'sort', key: 'total', label: 'Total', value_label: 'Desc' },
                    ],
                },
                target: {
                    key: 'tb1_offpage_99',
                    primary_label: 'ORD-2026-9999',
                    summary_cells: [
                        { key: 'customer_name', label: 'Customer', value: 'OffPage Enterprise' },
                        { key: 'total', label: 'Total', value: '$45,000' },
                    ],
                    presentation: 'slide_over',
                    detail_tab: 'billing',
                    detail_tab_label: 'Billing',
                    sub_table_key: null,
                    sub_table_label: null,
                    linked_tables: [],
                    row: offPageRow,
                },
            },
            explanation: 'Matched top pending order ORD-2026-9999.',
            confidence: 0.96,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('largest pending order')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const preview = wrapper.find('[data-tabula-ai-drill-down-preview]')
        expect(preview.exists()).toBe(true)
        expect(preview.classes()).toContain('custom-preview-class')
        expect(preview.find('[data-tabula-ai-drill-down-action]').text()).toContain('Open Detail Drawer')
        expect(preview.find('[data-tabula-ai-drill-down-more]').text()).toContain('Top of multiple matching records')
        expect(preview.find('[data-tabula-ai-drill-down-rule-chips]').text()).toContain('Status:')
        expect(preview.find('[data-tabula-ai-drill-down-primary-label]').text()).toBe('ORD-2026-9999')
        expect(preview.find('[data-tabula-ai-drill-down-summary]').text()).toContain('OffPage Enterprise')
        expect(preview.find('[data-tabula-ai-drill-down-tab-pill]').text()).toContain('Tab: Billing')

        // No silent drawer opening or GET /row/.../details call before user clicks Open
        expect(wrapper.find('[data-tabula-slide-over-drawer]').exists()).toBe(false)
        expect(transport.getCalls).toHaveLength(0)

        const applyBtn = wrapper.find('[data-tabula-ai-apply]')
        expect(applyBtn.text()).toBe('Open')
        expect(wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]').text()).toContain(
            'ORD-2026-9999',
        )

        transport.enqueueRowDetailsResponse({
            row_key: 'tb1_offpage_99',
            heading: 'Order ORD-2026-9999',
            sections: [
                {
                    key: 'ov',
                    tab: 'Overview',
                    type: 'component',
                    data: { component: 'app:row-banner', props: {} },
                },
                {
                    key: 'bill',
                    tab: 'Billing',
                    type: 'key_value',
                    data: { Terms: 'Net 30' },
                },
            ],
            actions: [],
        })

        await applyBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Drawer opened, flat Billing tab selected, and off-page row hydrated from drillDownRowCache
        const drawer = wrapper.find('[data-tabula-slide-over-drawer]')
        expect(drawer.exists()).toBe(true)
        expect(drawer.text()).toContain('Order ORD-2026-9999')
        expect(drawer.text()).toContain('Net 30')
        const activeTab = drawer.find('[role="tab"][aria-selected="true"]')
        expect(activeTab.text()).toBe('Billing')

        // Switching to Overview proves off-page row cells were hydrated via drillDownRowCache
        await drawer.find('[data-tabula-detail-tab="Overview"]').trigger('click')
        await nextTick()
        expect(drawer.find('[data-tabula-custom-hydrated-customer]').text()).toContain('OffPage Enterprise')

        // Main grid did not refetch on drill-down-only proposal
        expect(transport.getCalls).toHaveLength(0)

        // Undo / Close closes drawer cleanly and announces undo
        const undoBtn = wrapper.find('[data-tabula-ai-undo]')
        expect(undoBtn.text()).toBe('Undo / Close')
        await undoBtn.trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-slide-over-drawer]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]').text()).toContain(
            'Closed detail and restored previous selection',
        )

        wrapper.unmount()
    })

    it('supports DetailPresentation::Inline (on-page expand + off-page drawer fallback) and nested type=tabs + sub_table focusing with scroll & 2500ms highlight cleanup', async () => {
        vi.useFakeTimers()
        const transport = createMockTransport()
        const scrollSpy = vi.fn()
        Element.prototype.scrollIntoView = scrollSpy

        const subPayload = createTablePayload({
            schema: { name: 'order_line_items' },
            columns: [createColumnSchema({ key: 'sku', label: 'SKU' })],
            rows: [createTableRow({ _key: 'li_1', cells: { sku: 'SKU-WIDGET' } })],
        })

        const inlinePayload = createDrillDownOrdersPayload({
            schema: {
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'inline',
                    allow_multiple: false,
                    mode: 'lazy',
                },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    row_drill_down: {
                        enabled: true,
                        can_open_detail: true,
                        link_bus_mode: 'disabled',
                        presentation: 'inline',
                        detail_tabs: [
                            { key: 'overview', label: 'Overview' },
                            { key: 'items', label: 'Items' },
                        ],
                        sub_tables: [{ key: 'line_items', label: 'Order Line Items' }],
                        linked_tables: [],
                    },
                },
            },
        })

        const onPageRow = inlinePayload.data[1]!
        const offPageRow = createTableRow({
            _key: 'tb1_ord_offpage',
            _expandable: true,
            cells: {
                order_number: 'ORD-2026-OFF',
                customer_name: 'Remote Co',
                status: 'pending',
                total: 7000,
            },
        })

        let nextProposal: AiQueryProposalResponse = {
            proposal_id: 'prop_inline_on_page',
            schema_hash: 'mock-schema-hash',
            patch: {},
            validated_state: inlinePayload.state,
            applied_chips: [],
            row_drill_down: {
                matched: true,
                has_more_matches: false,
                rule: {
                    action: 'open_detail',
                    detail_tab: null,
                    sub_table_key: 'line_items',
                    target_linked_tables: [],
                    rule_chips: [],
                },
                target: {
                    key: onPageRow._key,
                    primary_label: 'ORD-2026-8841',
                    summary_cells: [],
                    presentation: 'inline',
                    detail_tab: null,
                    detail_tab_label: null,
                    sub_table_key: 'line_items',
                    sub_table_label: 'Order Line Items',
                    linked_tables: [],
                    row: onPageRow,
                },
            },
            explanation: 'Opening line items for ORD-2026-8841.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextProposal,
        }))

        const wrapper = mount(DataTable, {
            props: { initial: inlinePayload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Pre-expand row 2 already so we verify AI never collapses an already-expanded row
        const detailWithNestedTabs: RowDetailPayload = {
            row_key: onPageRow._key,
            heading: 'Order ORD-2026-8841',
            sections: [
                {
                    key: 'main_tabs',
                    type: 'tabs',
                    data: {
                        tabs: [
                            {
                                key: 'overview',
                                label: 'Overview',
                                sections: [
                                    {
                                        key: 'ov_kv',
                                        type: 'key_value',
                                        data: { Customer: 'Acme Corp' },
                                    },
                                ],
                            },
                            {
                                key: 'items',
                                label: 'Items',
                                sections: [
                                    {
                                        key: 'sub_table:line_items',
                                        title: 'Line Items',
                                        type: 'sub_table',
                                        data: { sub_table_key: 'line_items' },
                                    },
                                ],
                            },
                        ],
                    },
                },
            ],
            actions: [],
            sub_tables: {
                line_items: subPayload,
            },
        }
        transport.enqueueRowDetailsResponse(detailWithNestedTabs)
        await wrapper.find(`[data-tabula-expand-btn="${onPageRow._key}"]`).trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find(`[data-tabula-expanded-row="${onPageRow._key}"]`).exists()).toBe(true)

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('open line items for 8841')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-drill-down-action]').text()).toContain('Expand Row Detail')
        expect(wrapper.find('[data-tabula-ai-drill-down-subtable-pill]').text()).toContain(
            'Sub-table: Order Line Items',
        )

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const expandedRow = wrapper.find(`[data-tabula-expanded-row="${onPageRow._key}"]`)
        expect(expandedRow.exists()).toBe(true)

        // Nested tab 'items' was auto-selected because it contains line_items
        const selectedNestedTab = expandedRow.find('[role="tab"][aria-selected="true"]')
        expect(selectedNestedTab.text()).toBe('Items')

        // Sub-table rendered once (not duplicated by unreferencedSubTables) and scrolled/highlighted
        const subTables = expandedRow.findAll('[data-tabula-sub-table]')
        expect(subTables).toHaveLength(1)
        expect(subTables[0]?.attributes('data-tabula-sub-table')).toBe('sub_table:line_items')
        expect(subTables[0]?.attributes('data-tabula-sub-table-key')).toBe('line_items')
        expect(subTables[0]?.classes().join(' ')).toContain('ring-2')
        expect(subTables[0]?.text()).toContain('SKU-WIDGET')
        expect(scrollSpy).toHaveBeenCalled()

        // 2500ms highlight timer clears ring cleanly while sub-table is visible
        vi.advanceTimersByTime(2550)
        await nextTick()
        expect(expandedRow.find('[data-tabula-sub-table]').classes().join(' ')).not.toContain(
            'ring-2',
        )

        // Keyboard ArrowLeft moves back to Overview tab and ArrowRight returns to Items
        await selectedNestedTab.trigger('keydown', { key: 'ArrowLeft' })
        await nextTick()
        const overviewTab = expandedRow.find('[role="tab"][aria-selected="true"]')
        expect(overviewTab.text()).toBe('Overview')
        await overviewTab.trigger('keydown', { key: 'ArrowRight' })
        await nextTick()
        expect(expandedRow.find('[role="tab"][aria-selected="true"]').text()).toBe('Items')

        // Off-page inline proposal falls back gracefully to SlideOver drawer + shows off-page note
        nextProposal = {
            proposal_id: 'prop_inline_off_page',
            schema_hash: 'mock-schema-hash',
            patch: {},
            validated_state: inlinePayload.state,
            applied_chips: [],
            row_drill_down: {
                matched: true,
                has_more_matches: false,
                rule: {
                    action: 'open_detail',
                    detail_tab: null,
                    sub_table_key: null,
                    target_linked_tables: [],
                    rule_chips: [],
                },
                target: {
                    key: offPageRow._key,
                    primary_label: 'ORD-2026-OFF',
                    summary_cells: [],
                    presentation: 'inline',
                    detail_tab: null,
                    detail_tab_label: null,
                    sub_table_key: null,
                    sub_table_label: null,
                    linked_tables: [],
                    row: offPageRow,
                },
            },
            explanation: 'Matched off-page order ORD-2026-OFF.',
            confidence: 0.93,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        transport.enqueueRowDetailsResponse({
            row_key: offPageRow._key,
            heading: 'Order ORD-2026-OFF',
            sections: [],
            actions: [],
        })

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('open remote order')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-slide-over-drawer]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-off-page-note]').text()).toBe(
            'Opened in drawer (row is on another page)',
        )

        wrapper.unmount()
    })

    it('publishes off-page and on-page rows to tableLinkBus, filters linked sibling tables, and atomically reverts everything on 1-click Undo / Close', async () => {
        const masterTransport = createMockTransport()
        const childTransport = createMockTransport()

        const rowA = createTableRow({
            _key: 'tb1_cust_a',
            _expandable: true,
            cells: { id: 10, company: 'Alpha Co', region: 'US' },
        })
        const rowAcmeOffPage = createTableRow({
            _key: 'tb1_cust_acme',
            _expandable: true,
            cells: { id: 42, company: 'Acme Corp', region: 'EMEA' },
        })

        const masterPayload = createTablePayload({
            schema: {
                name: 'customers',
                capabilities: {
                    row_expanding: true,
                    ai_query: true,
                    ai_row_drill_down: true,
                },
                row_component: {
                    name: 'tabula:row-detail',
                    props: {},
                    interactions: [],
                    presentation: 'slide_over',
                },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    row_drill_down: {
                        enabled: true,
                        can_open_detail: true,
                        link_bus_mode: 'auto',
                        presentation: 'slide_over',
                        detail_tabs: [{ key: 'billing', label: 'Billing' }],
                        sub_tables: [],
                        linked_tables: [],
                    },
                },
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID' }),
                createColumnSchema({ key: 'company', label: 'Company', searchable: true }),
                createColumnSchema({ key: 'region', label: 'Region' }),
            ],
            filters: [
                createFilterSchema({
                    key: 'region',
                    label: 'Region',
                    type: 'select',
                    options: [
                        { value: 'US', label: 'US' },
                        { value: 'EMEA', label: 'EMEA' },
                    ],
                }),
                createFilterSchema({
                    key: 'status',
                    label: 'Status',
                    type: 'select',
                    options: [{ value: 'pending', label: 'Pending' }],
                }),
            ],
            rows: [rowA],
            state: {
                filters: { region: 'US' },
            },
        })

        const childPayload = createTablePayload({
            schema: {
                name: 'invoices',
                linked_from: {
                    source_table: 'customers',
                    target_filter: 'customer_id',
                    source_key: 'id',
                    empty_behavior: 'show_empty',
                },
            },
            columns: [createColumnSchema({ key: 'invoice_no', label: 'Invoice #' })],
            filters: [
                createFilterSchema({
                    key: 'customer_id',
                    label: 'Customer',
                    type: 'select',
                    options: [
                        { value: '10', label: 'Alpha Co' },
                        { value: '42', label: 'Acme Corp' },
                    ],
                }),
            ],
            rows: [createTableRow({ _key: 'inv_1', cells: { invoice_no: 'INV-100' } })],
        })

        let nextProposal: AiQueryProposalResponse = {
            proposal_id: 'prop_focus_only',
            schema_hash: 'mock-schema-hash',
            patch: {},
            validated_state: masterPayload.state,
            applied_chips: [],
            row_drill_down: {
                matched: true,
                has_more_matches: false,
                rule: {
                    action: 'focus_link_bus',
                    detail_tab: null,
                    sub_table_key: null,
                    target_linked_tables: ['invoices'],
                    rule_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: 'Acme Corp' }],
                },
                target: {
                    key: rowAcmeOffPage._key,
                    primary_label: 'Acme Corp',
                    summary_cells: [{ key: 'region', label: 'Region', value: 'EMEA' }],
                    presentation: 'slide_over',
                    detail_tab: null,
                    detail_tab_label: null,
                    sub_table_key: null,
                    sub_table_label: null,
                    linked_tables: [{ key: 'invoices', label: 'Invoices' }],
                    row: rowAcmeOffPage,
                },
            },
            explanation: 'Focus Acme Corp and filter Invoices.',
            confidence: 0.94,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextProposal,
        }))

        const childWrapper = mount(DataTable, {
            props: { initial: childPayload, transport: childTransport, options: { syncUrl: false } },
        })
        const masterWrapper = mount(DataTable, {
            props: {
                initial: masterPayload,
                transport: masterTransport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Child starts in empty_behavior when nothing is focused
        expect(childWrapper.find('[data-tabula-linked-empty]').exists()).toBe(true)

        // 1. Focus-only AI action on off-page Acme Corp
        await masterWrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await masterWrapper.find('[data-tabula-ai-prompt-input]').setValue('Focus Acme Corp')
        await masterWrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(calls[0]?.body).toMatchObject({ linked_tables: ['invoices'] })
        expect(masterWrapper.find('[data-tabula-ai-drill-down-linked-pill]').text()).toContain(
            'Filters: Invoices',
        )
        expect(masterWrapper.find('[data-tabula-ai-apply]').text()).toBe('Focus')
        // No premature publish before clicking Focus
        expect(childWrapper.find('[data-tabula-linked-empty]').exists()).toBe(true)

        await masterWrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(childWrapper.find('[data-tabula-linked-empty]').exists()).toBe(false)
        expect(childTransport.getCalls.at(-1)?.state.filters['customer_id']).toBe(42)

        // Undo returns child back to empty_behavior
        await masterWrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()
        expect(childWrapper.find('[data-tabula-linked-empty]').exists()).toBe(true)

        // 2. Now pre-publish Row A before running compound 'both' proposal
        tableLinkBus.publish('customers', rowA)
        await flushPromises()
        expect(childWrapper.find('[data-tabula-linked-empty]').exists()).toBe(false)
        expect(childTransport.getCalls.at(-1)?.state.filters['customer_id']).toBe(10)

        nextProposal = {
            proposal_id: 'prop_both_compound',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'pending' } },
            validated_state: {
                ...masterPayload.state,
                filters: { region: 'US', status: 'pending' },
            },
            applied_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' }],
            row_drill_down: {
                matched: true,
                has_more_matches: false,
                rule: {
                    action: 'both',
                    detail_tab: 'billing',
                    sub_table_key: null,
                    target_linked_tables: ['invoices'],
                    rule_chips: [],
                },
                target: {
                    key: rowAcmeOffPage._key,
                    primary_label: 'Acme Corp',
                    summary_cells: [],
                    presentation: 'slide_over',
                    detail_tab: 'billing',
                    detail_tab_label: 'Billing',
                    sub_table_key: null,
                    sub_table_label: null,
                    linked_tables: [{ key: 'invoices', label: 'Invoices' }],
                    row: rowAcmeOffPage,
                },
            },
            explanation: 'Filtered pending and opened/focused Acme Corp.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        masterTransport.enqueueRowDetailsResponse({
            row_key: rowAcmeOffPage._key,
            heading: 'Acme Corp Detail',
            sections: [{ key: 'bill', tab: 'Billing', type: 'key_value', data: { Plan: 'Enterprise' } }],
            actions: [],
        })

        await masterWrapper.find('[data-tabula-ai-prompt-input]').setValue('pending and open Acme')
        await masterWrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(masterWrapper.find('[data-tabula-ai-apply]').text()).toBe('Apply, Open & Focus')
        await masterWrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Both drawer opened, query state updated, AND sibling table filtered to Acme (42)
        expect(masterWrapper.find('[data-tabula-slide-over-drawer]').exists()).toBe(true)
        expect(masterTransport.getCalls.at(-1)?.state.filters).toEqual({
            region: 'US',
            status: 'pending',
        })
        expect(childTransport.getCalls.at(-1)?.state.filters['customer_id']).toBe(42)

        // 1-click Undo / Close restores drawer, Row A link-bus selection (customer_id: 10), AND query filters!
        await masterWrapper.find('[data-tabula-ai-undo]').trigger('click')
        await flushPromises()

        expect(masterWrapper.find('[data-tabula-slide-over-drawer]').exists()).toBe(false)
        expect(masterTransport.getCalls.at(-1)?.state.filters).toEqual({ region: 'US' })
        expect(tableLinkBus.getCurrentSelection('customers')?.rowKey).toBe(rowA._key)
        expect(childTransport.getCalls.at(-1)?.state.filters['customer_id']).toBe(10)

        masterWrapper.unmount()
        childWrapper.unmount()
    })

    it('escapes XSS payloads in every preview field and keeps Apply enabled for drill-down when all query chips are excluded', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__drillXss=1</script>'
        const payload = createDrillDownOrdersPayload()
        const targetRow = payload.data[0]!

        const proposal: AiQueryProposalResponse = {
            proposal_id: 'prop_xss_toggle',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'pending' } },
            validated_state: payload.state,
            applied_chips: [{ type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' }],
            row_drill_down: {
                matched: true,
                has_more_matches: false,
                rule: {
                    action: 'both',
                    detail_tab: 'billing',
                    sub_table_key: 'line_items',
                    target_linked_tables: ['invoices'],
                    rule_chips: [{ type: 'search', key: 'search', label: 'Search', value_label: xss }],
                },
                target: {
                    key: targetRow._key,
                    primary_label: xss,
                    summary_cells: [{ key: 'customer_name', label: xss, value: xss }],
                    presentation: 'slide_over',
                    detail_tab: 'billing',
                    detail_tab_label: xss,
                    sub_table_key: 'line_items',
                    sub_table_label: xss,
                    linked_tables: [{ key: 'invoices', label: xss }],
                    row: targetRow,
                },
            },
            explanation: 'XSS escape test',
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('test xss')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const preview = wrapper.find('[data-tabula-ai-drill-down-preview]')
        expect(preview.text()).toContain(xss)
        expect(preview.findAll('img')).toHaveLength(0)
        expect(preview.findAll('script')).toHaveLength(0)

        // Excluding the query chip keeps Apply enabled as pure 'Open & Focus' without triggering transport.get
        const chipBtn = wrapper.find('[data-tabula-ai-proposal-chip="filter:status"]')
        await chipBtn.trigger('click')
        const applyBtn = wrapper.find('[data-tabula-ai-apply]')
        expect(applyBtn.attributes('disabled')).toBeUndefined()
        expect(applyBtn.text()).toBe('Open & Focus')

        transport.enqueueRowDetailsResponse({
            row_key: targetRow._key,
            heading: 'Detail',
            sections: [],
            actions: [],
        })
        await applyBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(0)
        expect(wrapper.find('[data-tabula-slide-over-drawer]').exists()).toBe(true)
        expect(tableLinkBus.getCurrentSelection('orders')?.rowKey).toBe(targetRow._key)

        wrapper.unmount()
    })
})
