import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, ref } from 'vue'
import {
    TabulaPlugin,
    useServerTable,
    type ActionDryRunState,
    type AiChartPreviewPayload,
    type AiChartProposalSpec,
    type AiQueryProposalResponse,
    type FunctionActionSchema,
    type TableHttpClient,
    type TableHttpRequest,
    type TableHttpResponse,
    type TableInitialPayload,
    type TableRow,
    type TreeGridViewProps,
    type UseFrozenSnapshotsReturn,
    type UseServerTableReturn,
} from '@tabula'
import {
    useBreakGlassReveal,
    useTableComments,
    useTableExport,
    useTableImport,
    useTableMerge,
} from '@tabula/headless'
import { useTreeGrid } from '@tabula/composables/useTreeGrid'
import {
    createColumnSchema,
    createMergeAction,
    createMockTransport,
    createTablePayload,
    createTableRow,
    TableHttpError,
    type CreateTablePayloadOverrides,
} from '@tabula/testing'
import TableActionDryRunPreview from '@tabula/components/TableActionDryRunPreview.vue'
import TableAiChartPreview from '@tabula/components/TableAiChartPreview.vue'
import TableErrorBanner from '@tabula/components/TableErrorBanner.vue'
import TableViewsBar from '@tabula/components/TableViewsBar.vue'
import TableCalendarView from '@tabula/views/TableCalendarView.vue'
import TableGanttView from '@tabula/views/TableGanttView.vue'
import TableKanbanView from '@tabula/views/TableKanbanView.vue'
import { resolveHttpErrorMessage, translate } from '@tabula/formatters'

type RowCells = {
    name: string
    amount: number
    tax_id?: string
}

const DEFAULT_UNAUTHORIZED = 'You do not have permission to perform this action.'

function make403(message: string, options: { code?: string; data?: unknown } = {}): TableHttpError {
    return new TableHttpError({
        message,
        status: 403,
        code: options.code ?? null,
        data: options.data ?? { message },
    })
}

function makeMockHttpClient(
    handler: (request: TableHttpRequest) => Promise<TableHttpResponse<unknown>>,
): TableHttpClient {
    return {
        request<TResponse = unknown>(input: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
            return handler(input) as Promise<TableHttpResponse<TResponse>>
        },
    }
}

function makePayload(
    overrides: CreateTablePayloadOverrides<RowCells> = {},
): TableInitialPayload<RowCells> {
    return createTablePayload<RowCells, TableRow<RowCells>>({
        schema: {
            name: 'orders',
            inertia_prop: 'ordersTable',
            transport: 'fetch',
            preference_driver: 'database',
            selection: {
                enabled: true,
            },
            capabilities: {
                ai_query: true,
                ai_chart_composer: true,
                saved_views: true,
                row_selection: true,
                exports: true,
                imports: true,
                comments: true,
                frozen_snapshots: true,
                break_glass_reveal: true,
                attachments: true,
                change_history: true,
                record_merge: true,
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: false,
                chart_composer: true,
            },
            comments: {
                enabled: true,
            },
            frozen_snapshots: {
                can_create: true,
                can_view: true,
                can_sign_off: false,
                can_delete: false,
                can_export: false,
                export_formats: [],
                can_diff_live: false,
                require_period_label: false,
                require_attestation_note: false,
                sign_off_roles: [],
                required_sign_offs: 0,
                disallow_creator_sign_off: false,
                default_retention_days: null,
                is_permanently_locked: false,
                max_rows: 100,
            },
            ...overrides.schema,
        },
        endpoints: {
            set: '/tables/orders/set',
            action: '/tables/orders/action',
            action_preview: '/tables/orders/action-preview',
            export: '/tables/orders/export',
            import: '/tables/orders/import',
            import_preview: '/tables/orders/import-preview',
            reveal: '/tables/orders/reveal',
            attachments: '/tables/orders/attachments/{row}/{column}',
            comments: '/tables/orders/comments/{row}',
            frozen_snapshots: '/tables/orders/snapshots',
            tree_children: '/tables/orders/tree-children/{row}',
            ai_query: '/tables/orders/ai/query',
            ai_chart_resolve: '/tables/orders/ai/chart-resolve',
            ...overrides.endpoints,
        },
        columns: overrides.columns ?? [
            createColumnSchema({ key: 'name', label: 'Name', sortable: true }),
            createColumnSchema({ key: 'amount', label: 'Amount', sortable: true }),
        ],
        data: overrides.data ?? [
            createTableRow<RowCells>({ _key: '1', cells: { name: 'Order 1', amount: 100 } }),
            createTableRow<RowCells>({ _key: '2', cells: { name: 'Order 2', amount: 200 } }),
        ],
        meta: overrides.meta,
        dynamic: overrides.dynamic,
        state: overrides.state,
    })
}

function mountComposable<T>(factory: () => T): { result: T; unmount: () => void } {
    let captured!: T
    const Wrapper = defineComponent({
        setup() {
            captured = factory()
            return () => h('div')
        },
    })
    const wrapper = mount(Wrapper, {
        global: {
            plugins: [TabulaPlugin],
        },
    })
    return {
        result: captured,
        unmount: () => wrapper.unmount(),
    }
}

describe('Unauthorized error resolution & 403 handling', () => {
    it('defines clearer default errors.unauthorized and resolves 403 placeholders vs server messages', () => {
        expect(translate(null, undefined, 'errors.unauthorized')).toBe(DEFAULT_UNAUTHORIZED)

        const guestMsg = 'Sign in required: guests do not have permission to export data.'
        expect(resolveHttpErrorMessage(make403(guestMsg))).toBe(guestMsg)
        expect(
            resolveHttpErrorMessage({ status: 403, payload: { error: guestMsg }, message: 'Forbidden' }),
        ).toBe(guestMsg)

        for (const placeholder of ['Forbidden', 'Unauthorized', 'HTTP 403', '', '   ', '<html>403</html>']) {
            expect(
                resolveHttpErrorMessage(make403(placeholder, { data: { message: placeholder } })),
            ).toBe(DEFAULT_UNAUTHORIZED)
        }

        const customSchema = makePayload({
            schema: {
                i18n: {
                    'errors.unauthorized': 'Custom schema permission error.',
                },
            },
        }).schema
        expect(resolveHttpErrorMessage(make403('Forbidden', { data: {} }), customSchema)).toBe(
            'Custom schema permission error.',
        )
        expect(
            resolveHttpErrorMessage(make403('Forbidden', { data: {} }), customSchema, (key) =>
                key === 'errors.unauthorized' ? 'Plugin translator unauthorized.' : key,
            ),
        ).toBe('Plugin translator unauthorized.')

        expect(
            resolveHttpErrorMessage(new TableHttpError({ status: 500, message: '' })),
        ).toBe('Something went wrong. Please try again.')
        expect(
            resolveHttpErrorMessage(
                new TableHttpError({ status: 500, message: 'Internal Server Error' }),
            ),
        ).toBe('Internal Server Error')
    })

    it('handles HTTP 403 cleanly in useTableAi and renders chartPreviewError in TableAiChartPreview', async () => {
        const guestMsg = 'Sign in required: guests do not have permission to use the AI assistant.'
        const spec: AiChartProposalSpec = {
            key: 'rev_by_name',
            chart_type: 'bar',
            title: 'Revenue by Name',
            x_column: 'name',
            date_bucket: null,
            aggregate: 'sum',
            metric_column: 'amount',
            series_column: null,
            limit: 10,
            include_other: false,
            sort_direction: 'desc',
        }
        const preview: AiChartPreviewPayload = {
            series: {
                key: 'rev_by_name',
                label: 'Amount',
                type: 'bar',
                labels: ['Order 1'],
                values: [100],
            },
            multi_series: [],
            currency_status: 'not_applicable',
            currency_warning: null,
            truncated: false,
            bucket_count: 1,
            based_on_row_count: 1,
        }
        const payload = makePayload()
        let nextQueryError: TableHttpError | null = make403(guestMsg)
        let nextChartError: TableHttpError = make403('Forbidden', { data: {} })

        const httpClient = makeMockHttpClient(async (req) => {
            if (req.url === '/tables/orders/ai/query') {
                if (nextQueryError !== null) {
                    throw nextQueryError
                }
                const response: AiQueryProposalResponse<RowCells> = {
                    proposal_id: 'prop-1',
                    schema_hash: payload.schema_hash,
                    patch: {},
                    chart_proposal: spec,
                    chart_preview: preview,
                    validated_state: payload.state,
                    applied_chips: [],
                    explanation: 'Chart proposal ready.',
                    confidence: 0.9,
                    ambiguities: [],
                    dropped_fields: [],
                    cached: false,
                }
                return { status: 200, headers: {}, data: response }
            }
            if (req.url === '/tables/orders/ai/chart-resolve') {
                throw nextChartError
            }
            throw new Error(`Unexpected request: ${req.url}`)
        })

        const transport = createMockTransport<TableRow<RowCells>>()
        const { result: table, unmount } = mountComposable(() =>
            useServerTable<RowCells>(() => payload, {
                transport,
                httpClient,
                syncUrl: false,
            }),
        )

        await table.ai.submitAiQuery('show revenue by order')
        expect(table.ai.queryStatus.value).toBe('error')
        expect(table.ai.queryError.value).toBe(guestMsg)

        nextQueryError = make403('Forbidden', { data: {} })
        await table.ai.submitAiQuery('show revenue by order')
        expect(table.ai.queryStatus.value).toBe('error')
        expect(table.ai.queryError.value).toBe(DEFAULT_UNAUTHORIZED)

        nextQueryError = null
        await table.ai.submitAiQuery('show revenue by order')
        expect(table.ai.queryStatus.value).toBe('proposal')

        await table.ai.updateProposedChartSpec({ chart_type: 'line' })
        expect(table.ai.chartPreviewStatus.value).toBe('error')
        expect(table.ai.chartPreviewError?.value).toBe(DEFAULT_UNAUTHORIZED)

        const chartWrapper = mount(TableAiChartPreview, {
            props: {
                table: table as unknown as UseServerTableReturn<Record<string, unknown>>,
                spec,
                preview,
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        await flushPromises()
        expect(chartWrapper.text()).toContain(DEFAULT_UNAUTHORIZED)

        const chartPermissionMsg = 'You do not have permission to resolve custom AI charts.'
        nextChartError = make403(chartPermissionMsg)
        await table.ai.updateProposedChartSpec({ chart_type: 'donut' })
        await flushPromises()
        expect(table.ai.chartPreviewError?.value).toBe(chartPermissionMsg)
        expect(chartWrapper.text()).toContain(chartPermissionMsg)

        chartWrapper.unmount()
        unmount()
    })

    it('handles HTTP 403 cleanly in useTreeGrid reparent and lazy child fetches', async () => {
        const reparentMsg = 'Sign in required: guests do not have permission to reorganize tree items.'
        let mutateError: TableHttpError = make403(reparentMsg)
        let childrenError: TableHttpError = make403('Forbidden', { data: {} })

        const transport = createMockTransport<TableRow<RowCells>>({
            setHandler: async () => {
                throw mutateError
            },
        })
        const httpClient = makeMockHttpClient(async () => {
            throw childrenError
        })
        const payload = makePayload({
            data: [
                createTableRow<RowCells>({
                    _key: 'parent-1',
                    cells: { name: 'Parent', amount: 10 },
                    _tree: {
                        parent_key: null,
                        depth: 0,
                        has_children: true,
                        children_count: 1,
                        is_leaf: false,
                        expanded: false,
                        matched: true,
                        is_ancestor_context: false,
                        depth_capped: false,
                        can_reparent: true,
                        can_accept_children: true,
                    },
                }),
                createTableRow<RowCells>({
                    _key: 'child-1',
                    cells: { name: 'Child', amount: 5 },
                    _tree: {
                        parent_key: null,
                        depth: 0,
                        has_children: false,
                        children_count: 0,
                        is_leaf: true,
                        expanded: false,
                        matched: true,
                        is_ancestor_context: false,
                        depth_capped: false,
                        can_reparent: true,
                        can_accept_children: true,
                    },
                }),
            ],
        })
        const viewProps: Partial<TreeGridViewProps> = {
            strategy: 'lazy',
            can_reparent: true,
            allow_root_drop: true,
        }

        const { result, unmount } = mountComposable(() => {
            const table = useServerTable<RowCells>(() => payload, {
                transport,
                httpClient,
                syncUrl: false,
            })
            const tree = useTreeGrid<RowCells>(table, viewProps)
            return { tree }
        })

        expect(await result.tree.reparentRow('child-1', 'parent-1', 'inside')).toBe(false)
        expect(result.tree.reparentError.value).toBe(reparentMsg)

        mutateError = make403('Forbidden', { data: {} })
        expect(await result.tree.reparentRow('child-1', 'parent-1', 'inside')).toBe(false)
        expect(result.tree.reparentError.value).toBe(DEFAULT_UNAUTHORIZED)

        await result.tree.toggleNode('parent-1')
        expect(result.tree.childBuckets.value.get('parent-1')?.error).toBe(DEFAULT_UNAUTHORIZED)

        childrenError = make403('You do not have permission to view child rows.')
        result.tree.collapseNode('parent-1')
        await result.tree.toggleNode('parent-1')
        expect(result.tree.childBuckets.value.get('parent-1')?.error).toBe(
            'You do not have permission to view child rows.',
        )

        unmount()
    })

    it('keeps step_up_auth_required intact while mapping generic 403 in useBreakGlassReveal', async () => {
        let nextError: TableHttpError = make403('Recent authentication is required.', {
            code: 'step_up_auth_required',
            data: {
                code: 'step_up_auth_required',
                reauth_url: 'https://example.test/reauth',
            },
        })
        const payload = makePayload()
        const httpClient = makeMockHttpClient(async () => {
            throw nextError
        })

        const { result: reveal, unmount } = mountComposable(() =>
            useBreakGlassReveal<RowCells>({
                schema: computed(() => payload.schema),
                endpoints: computed(() => payload.endpoints),
                rows: computed(() => payload.data),
                httpClient,
            }),
        )

        const revealConfig = {
            ttl_seconds: 30,
            reason_required: false,
            reason_min_length: 0,
            reason_max_length: 200,
            reason_codes: [],
            allow_custom_note: false,
            allow_copy: false,
            audit_copy: false,
            require_recent_auth: false,
            rate_limit: null,
            blur_on_window_lose_focus: false,
            remask_on_print: false,
        }

        reveal.openRevealPrompt({
            rowKey: '1',
            columnKey: 'tax_id',
            columnLabel: 'Tax ID',
            config: revealConfig,
        })
        expect(await reveal.submitReveal()).toBeNull()
        expect(reveal.stepUpRequired.value).toBe(true)
        expect(reveal.reauthUrl.value).toBe('https://example.test/reauth')

        nextError = make403('Forbidden', { data: {} })
        expect(await reveal.submitReveal()).toBeNull()
        expect(reveal.stepUpRequired.value).toBe(false)
        expect(reveal.submitError.value).toBe(DEFAULT_UNAUTHORIZED)

        const customRevealMsg = 'You do not have permission to reveal sensitive values.'
        nextError = make403(customRevealMsg)
        expect(await reveal.submitReveal()).toBeNull()
        expect(reveal.stepUpRequired.value).toBe(false)
        expect(reveal.submitError.value).toBe(customRevealMsg)

        unmount()
    })

    it('handles HTTP 403 in useTableActions dry-run and TableActionDryRunPreview', async () => {
        const dryRunAction: FunctionActionSchema = {
            key: 'bulk_archive',
            label: 'Archive',
            type: 'function',
            icon: null,
            variant: 'danger',
            confirm: null,
            fields: [],
            route: null,
            frontend: null,
            modal: null,
            dry_run: {
                enabled: true,
                auto_preview: false,
                live_preview: false,
                live_preview_debounce_ms: 300,
                require_preview: true,
                skip_ineligible: false,
            },
        }
        const dryRunMsg = 'Sign in required: guests do not have permission to preview this action.'
        let nextPreviewError: TableHttpError = make403('Forbidden', { data: {} })

        const transport = createMockTransport<TableRow<RowCells>>({
            actionPreviewHandler: async () => {
                throw nextPreviewError
            },
        })
        const payload = makePayload({
            schema: { bulk_actions: [dryRunAction] },
        })
        const { result: table, unmount } = mountComposable(() =>
            useServerTable<RowCells>(() => payload, {
                transport,
                syncUrl: false,
            }),
        )

        const firstRow = payload.data[0]!
        table.toggleRowSelection(firstRow, true)
        await table.triggerAction(dryRunAction, 'bulk')
        await table.requestActionDryRun()

        expect(table.actionDryRun.value?.status).toBe('error')
        expect(table.actionDryRun.value?.error).toBe(DEFAULT_UNAUTHORIZED)

        nextPreviewError = make403(dryRunMsg)
        await table.requestActionDryRun()
        expect(table.actionDryRun.value?.status).toBe('error')
        expect(table.actionDryRun.value?.error).toBe(dryRunMsg)

        const dryRunState: ActionDryRunState = {
            step: 'preview',
            status: 'error',
            result: null,
            error: 'Forbidden',
        }
        const previewWrapper = mount(TableActionDryRunPreview, {
            props: {
                dryRun: dryRunState,
                schema: payload.schema,
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        await flushPromises()
        expect(previewWrapper.text()).toContain(DEFAULT_UNAUTHORIZED)

        await previewWrapper.setProps({
            dryRun: { ...dryRunState, error: dryRunMsg },
        })
        await flushPromises()
        expect(previewWrapper.text()).toContain(dryRunMsg)

        previewWrapper.unmount()
        unmount()
    })

    it('handles HTTP 403 across audited composables (comments, snapshots, attachments, merge, export, import, saved views)', async () => {
        const guestViewMsg = 'Sign in required: guests do not have permission to save or manage views.'
        const serverCommentMsg = 'You do not have permission to view comments.'
        const serverAttachMsg = 'Sign in required: guests do not have permission to view attachments.'
        const serverMergeMsg = 'You do not have permission to merge records.'

        let nextSetError: TableHttpError = make403('Forbidden', { data: {} })
        let nextHttpError: TableHttpError = make403('Forbidden', { data: {} })
        let nextMergeError: TableHttpError = make403('Forbidden', { data: {} })
        let nextExportError: TableHttpError = make403('Forbidden', { data: {} })
        let nextImportError: TableHttpError = make403('Forbidden', { data: {} })

        const transport = createMockTransport<TableRow<RowCells>>({
            setHandler: async () => {
                throw nextSetError
            },
            mergePreviewHandler: async () => {
                throw nextMergeError
            },
            exportHandler: async () => {
                throw nextExportError
            },
            importPreviewHandler: async () => {
                throw nextImportError
            },
            attachmentsListHandler: async () => {
                throw nextHttpError
            },
        })
        const httpClient = makeMockHttpClient(async () => {
            throw nextHttpError
        })
        const mergeAction = createMergeAction({ key: 'merge_orders', label: 'Merge' })
        const payload = makePayload({
            schema: { bulk_actions: [mergeAction] },
        })

        const onError = vi.fn()
        const { result, unmount } = mountComposable(() => {
            const table = useServerTable<RowCells>(() => payload, {
                transport,
                httpClient,
                onError,
                syncUrl: false,
            })
            const comments = useTableComments<RowCells>({
                schema: table.schema,
                endpoints: table.endpoints,
                httpClient,
                mutateSet: table.mutateSet,
                onError,
            })
            const snapshots: UseFrozenSnapshotsReturn<RowCells> = table.frozenSnapshots!
            const merge = useTableMerge<RowCells>({
                schema: table.schema,
                endpoints: table.endpoints,
                transport,
                connection: {
                    rows: table.rows,
                    meta: table.meta,
                    summaries: table.summaries,
                    groups: table.groups,
                    charts: table.charts,
                    dynamic: table.dynamic,
                    pivot: table.pivot,
                    serverState: computed(() => table.queryState.value),
                    isFetching: table.isFetching,
                    isPlaceholderData: table.isPlaceholderData,
                    isError: table.isError,
                    error: table.error,
                    debug: table.debug,
                    refresh: async () => {},
                    patchRow: () => {},
                },
                clearSelection: table.clearSelection,
                onError,
            })
            const exporter = useTableExport({
                schema: table.schema,
                endpoints: table.endpoints,
                queryState: table.queryState,
                meta: table.meta,
                selectedKeys: computed(() => []),
                excludedKeys: computed(() => []),
                selectAllMatching: ref(false),
                selectedCount: computed(() => 0),
                visibleColumnKeys: computed(() => ['name']),
                transport,
                onError,
            })
            const importer = useTableImport({
                schema: table.schema,
                endpoints: table.endpoints,
                transport,
                httpClient,
                onError,
            })
            return { table, comments, snapshots, merge, exporter, importer }
        })

        await result.table.saveView({ name: 'Team View' })
        expect(result.table.viewError.value).toBe(DEFAULT_UNAUTHORIZED)
        nextSetError = make403(guestViewMsg)
        await result.table.saveView({ name: 'Team View' })
        expect(result.table.viewError.value).toBe(guestViewMsg)

        nextHttpError = make403('Forbidden', { data: {} })
        await result.comments.openRowComments('1')
        expect(result.comments.error.value).toBe(DEFAULT_UNAUTHORIZED)
        nextHttpError = make403(serverCommentMsg)
        await result.comments.openRowComments('2')
        expect(result.comments.error.value).toBe(serverCommentMsg)

        nextHttpError = make403('Forbidden', { data: {} })
        await result.snapshots.fetchSnapshots()
        expect(result.snapshots.error.value).toBe(DEFAULT_UNAUTHORIZED)
        const snapMsg = 'You do not have permission to view frozen snapshots.'
        nextHttpError = make403(snapMsg)
        await result.snapshots.fetchSnapshots()
        expect(result.snapshots.error.value).toBe(snapMsg)

        nextHttpError = make403('Forbidden', { data: {} })
        await result.table.openAttachmentDrawer('1', 'name')
        expect(result.table.attachmentDrawer.value?.error).toBe(DEFAULT_UNAUTHORIZED)
        nextHttpError = make403(serverAttachMsg)
        await result.table.openAttachmentDrawer('2', 'name')
        expect(result.table.attachmentDrawer.value?.error).toBe(serverAttachMsg)

        await result.merge.open(mergeAction, payload.data)
        expect(result.merge.previewError.value).toBe(DEFAULT_UNAUTHORIZED)
        nextMergeError = make403(serverMergeMsg)
        await result.merge.open(mergeAction, payload.data)
        expect(result.merge.previewError.value).toBe(serverMergeMsg)

        await result.exporter.startExport({ format: 'csv', scope: 'filtered' })
        expect(result.exporter.exportState.value.error).toBe(DEFAULT_UNAUTHORIZED)
        const exportMsg = 'Sign in required: guests do not have permission to export data.'
        nextExportError = make403(exportMsg)
        await result.exporter.startExport({ format: 'csv', scope: 'filtered' })
        expect(result.exporter.exportState.value.error).toBe(exportMsg)

        const csvFile = new File(['name,amount\nA,10\n'], 'orders.csv', { type: 'text/csv' })
        await result.importer.uploadImportPreview(csvFile)
        expect(result.importer.importState.value.error).toBe(DEFAULT_UNAUTHORIZED)
        const importMsg = 'You do not have permission to import data.'
        nextImportError = make403(importMsg)
        await result.importer.uploadImportPreview(csvFile)
        expect(result.importer.importState.value.error).toBe(importMsg)

        unmount()
    })

    it('renders localized unauthorized messages instead of raw Forbidden in TableErrorBanner, TableKanbanView, TableCalendarView, and TableGanttView', async () => {
        const bannerPayload = makePayload()
        const emptyBanner = mount(TableErrorBanner, {
            props: {
                error: make403('Forbidden', { data: {} }),
                schema: bannerPayload.schema,
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        expect(emptyBanner.text()).toContain(DEFAULT_UNAUTHORIZED)
        expect(emptyBanner.text()).not.toContain('Forbidden')
        emptyBanner.unmount()

        const guestTableMsg = 'Sign in required: guests do not have permission to view this table.'
        const serverBanner = mount(TableErrorBanner, {
            props: {
                error: make403(guestTableMsg),
                schema: bannerPayload.schema,
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })
        expect(serverBanner.text()).toContain(guestTableMsg)
        serverBanner.unmount()

        type ViewRowCells = {
            title: string
            status: string
            due_date: string
            end_date: string
            owner: string
        }

        const viewRows: TableRow<ViewRowCells>[] = [
            createTableRow<ViewRowCells>({
                _key: 'task-1',
                cells: {
                    title: 'Ship release',
                    status: 'todo',
                    due_date: '2026-04-01',
                    end_date: '2026-04-05',
                    owner: 'alice',
                },
                _interactions: {
                    status: ['update'],
                    due_date: ['update'],
                },
                meta: {
                    gantt: {
                        can_reschedule: true,
                        can_resize: false,
                        can_reassign: false,
                    },
                },
            }),
        ]

        const viewPayload = createTablePayload<ViewRowCells>({
            schema: {
                name: 'tasks',
                inertia_prop: 'tasksTable',
                capabilities: {
                    component_interactions: true,
                },
            },
            columns: [
                createColumnSchema({ key: 'title', label: 'Title' }),
                createColumnSchema({
                    key: 'status',
                    label: 'Status',
                    component: {
                        name: 'tabula:select',
                        props: {
                            options: [
                                { value: 'todo', label: 'To Do' },
                                { value: 'done', label: 'Done' },
                            ],
                        },
                    },
                }),
                createColumnSchema({ key: 'due_date', label: 'Due Date' }),
                createColumnSchema({ key: 'end_date', label: 'End Date' }),
                createColumnSchema({ key: 'owner', label: 'Owner' }),
            ],
            data: viewRows,
            state: {
                now: '2026-04-10',
                date_start: '2026-04-01',
                date_end: '2026-04-30',
                date_period: 'month',
            },
        })

        const stubCell = defineComponent({
            props: { value: { type: null, default: null } },
            setup(props) {
                return () => h('span', String(props.value ?? ''))
            },
        })

        let nextViewError: TableHttpError = make403('Forbidden', { data: {} })
        const transport = createMockTransport<TableRow<ViewRowCells>>()
        const { result: viewTable, unmount } = mountComposable(() =>
            useServerTable<ViewRowCells>(() => viewPayload, {
                transport,
                syncUrl: false,
            }),
        )

        const failingInvokeCellInteraction: UseServerTableReturn<ViewRowCells>['invokeCellInteraction'] =
            async () => {
                throw nextViewError
            }
        const failingInvokeViewModeAction: UseServerTableReturn<ViewRowCells>['invokeViewModeAction'] =
            async () => {
                throw nextViewError
            }

        const kanbanWrapper = mount(TableKanbanView, {
            props: {
                table: viewTable as unknown as UseServerTableReturn<Record<string, unknown>>,
                rows: viewRows,
                schema: viewPayload.schema,
                meta: viewPayload.meta,
                viewProps: {
                    group_by: 'status',
                    card_title: 'title',
                },
                isFetching: false,
                isPlaceholderData: false,
                resolveCellComponent: () => stubCell,
                invokeCellInteraction:
                    failingInvokeCellInteraction as UseServerTableReturn<Record<string, unknown>>['invokeCellInteraction'],
                triggerRowAction: vi.fn(),
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })

        await kanbanWrapper.get('select[data-tabula-kanban-move="task-1"]').setValue('done')
        await flushPromises()
        expect(kanbanWrapper.get('[data-tabula-kanban-error]').text()).toContain(DEFAULT_UNAUTHORIZED)
        expect(kanbanWrapper.get('[data-tabula-kanban-error]').text()).not.toContain('Forbidden')

        const kanbanGuestMsg =
            'Sign in required: guests do not have permission to move Kanban cards.'
        nextViewError = make403(kanbanGuestMsg)
        await kanbanWrapper.get('select[data-tabula-kanban-move="task-1"]').setValue('done')
        await flushPromises()
        expect(kanbanWrapper.get('[data-tabula-kanban-error]').text()).toContain(kanbanGuestMsg)
        kanbanWrapper.unmount()

        nextViewError = make403('Forbidden', { data: {} })
        const calendarWrapper = mount(TableCalendarView, {
            props: {
                table: viewTable as unknown as UseServerTableReturn<Record<string, unknown>>,
                rows: viewRows,
                schema: viewPayload.schema,
                meta: viewPayload.meta,
                viewProps: {
                    date_column: 'due_date',
                    title_column: 'title',
                    default_mode: 'day',
                },
                isFetching: false,
                isPlaceholderData: false,
                resolveCellComponent: () => stubCell,
                invokeCellInteraction:
                    failingInvokeCellInteraction as UseServerTableReturn<Record<string, unknown>>['invokeCellInteraction'],
                triggerRowAction: vi.fn(),
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })

        await calendarWrapper.get('[data-tabula-calendar-mode="day"]').trigger('click')
        await calendarWrapper.get('input[data-tabula-calendar-reschedule="task-1"]').setValue('2026-04-14')
        await flushPromises()
        expect(calendarWrapper.get('[role="alert"]').text()).toBe(DEFAULT_UNAUTHORIZED)

        const calendarGuestMsg =
            'Sign in required: guests do not have permission to reschedule calendar events.'
        nextViewError = make403(calendarGuestMsg)
        await calendarWrapper.get('input[data-tabula-calendar-reschedule="task-1"]').setValue('2026-04-15')
        await flushPromises()
        expect(calendarWrapper.get('[role="alert"]').text()).toBe(calendarGuestMsg)
        calendarWrapper.unmount()

        nextViewError = make403('Forbidden', { data: {} })
        const ganttWrapper = mount(TableGanttView, {
            props: {
                table: viewTable as unknown as UseServerTableReturn<Record<string, unknown>>,
                rows: viewRows,
                schema: viewPayload.schema,
                meta: viewPayload.meta,
                viewProps: {
                    start_date_column: 'due_date',
                    end_date_column: 'end_date',
                    title_column: 'title',
                    resource_column: 'owner',
                },
                isFetching: false,
                isPlaceholderData: false,
                resolveCellComponent: () => stubCell,
                invokeCellInteraction:
                    failingInvokeCellInteraction as UseServerTableReturn<Record<string, unknown>>['invokeCellInteraction'],
                invokeViewModeAction:
                    failingInvokeViewModeAction as UseServerTableReturn<Record<string, unknown>>['invokeViewModeAction'],
                triggerRowAction: vi.fn(),
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })

        await ganttWrapper
            .get('[data-tabula-gantt-bar="task-1"]')
            .trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(ganttWrapper.get('[data-tabula-gantt-error]').text()).toContain(DEFAULT_UNAUTHORIZED)
        expect(ganttWrapper.get('[data-tabula-gantt-error]').text()).not.toContain('Forbidden')

        const ganttGuestMsg =
            'Sign in required: guests do not have permission to reschedule timeline items.'
        nextViewError = make403(ganttGuestMsg)
        await ganttWrapper
            .get('[data-tabula-gantt-bar="task-1"]')
            .trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(ganttWrapper.get('[data-tabula-gantt-error]').text()).toContain(ganttGuestMsg)
        ganttWrapper.unmount()

        unmount()
    })

    it('renders a dismissible role="alert" banner in TableViewsBar for duplicate, delete, and snapshot 403s without leaking modal errors', async () => {
        const duplicateGuestMsg =
            'Sign in required: guests do not have permission to save or manage views.'
        const snapshotGuestMsg =
            'Sign in required: guests do not have permission to create shareable snapshots.'

        let nextSetHandler: () => Promise<unknown> = async () => {
            throw make403(duplicateGuestMsg)
        }

        const transport = createMockTransport<TableRow<RowCells>>({
            setHandler: async () => nextSetHandler(),
        })

        const payload = makePayload({
            schema: {
                capabilities: {
                    saved_views: true,
                    shareable_snapshots: true,
                },
            },
            dynamic: {
                views: [
                    {
                        id: 'view-team',
                        name: 'Open Orders',
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: {},
                    },
                ],
            },
        })

        const { result: table, unmount } = mountComposable(() =>
            useServerTable<RowCells>(() => payload, {
                transport,
                syncUrl: false,
            }),
        )

        const wrapper = mount(TableViewsBar, {
            props: {
                table: table as unknown as UseServerTableReturn<Record<string, unknown>>,
            },
            global: {
                plugins: [TabulaPlugin],
            },
        })

        expect(wrapper.find('[data-tabula-views-error]').exists()).toBe(false)

        // 1. Duplicate 403 surfaces accessible alert banner with server message
        await wrapper.get('[data-tabula-view-duplicate="view-team"]').trigger('click')
        await flushPromises()

        const dupAlert = wrapper.get('[data-tabula-views-error]')
        expect(dupAlert.attributes('role')).toBe('alert')
        expect(dupAlert.text()).toContain(duplicateGuestMsg)
        expect(dupAlert.classes()).toEqual(
            expect.arrayContaining(['border-rose-200', 'bg-rose-50', 'text-rose-900']),
        )

        const dismissBtn = wrapper.get('[data-tabula-views-error-dismiss]')
        expect(dismissBtn.attributes('aria-label')).toBe('Close')
        expect(dismissBtn.classes()).toEqual(
            expect.arrayContaining(['min-h-6', 'min-w-6', 'focus-visible:outline-2']),
        )

        // 2. Dismiss hides the error banner
        await dismissBtn.trigger('click')
        expect(wrapper.find('[data-tabula-views-error]').exists()).toBe(false)

        // 3. Delete 403 with raw "Forbidden" falls back to localized unauthorized message
        nextSetHandler = async () => {
            throw make403('Forbidden', { data: {} })
        }
        await wrapper.get('[data-tabula-view-delete="view-team"]').trigger('click')
        await flushPromises()

        const deleteAlert = wrapper.get('[data-tabula-views-error]')
        expect(deleteAlert.text()).toContain(DEFAULT_UNAUTHORIZED)
        expect(deleteAlert.text()).not.toContain('Forbidden')

        // 4. Switching views clears the stale error banner
        await wrapper.get('[data-tabula-view-reset]').trigger('click')
        expect(wrapper.find('[data-tabula-views-error]').exists()).toBe(false)

        // 5. Copy snapshot 403 displays alert banner and re-enables Copy link button
        nextSetHandler = async () => {
            throw make403(snapshotGuestMsg)
        }
        await wrapper.get('[data-tabula-copy-snapshot-btn]').trigger('click')
        await flushPromises()

        expect(wrapper.get('[data-tabula-views-error]').text()).toContain(snapshotGuestMsg)
        expect(
            wrapper.get('[data-tabula-copy-snapshot-btn]').attributes('disabled'),
        ).toBeUndefined()

        // 6. Successful snapshot copy clears prior error, then failing duplicate clears "Link copied"
        nextSetHandler = async () => ({
            snapshot_id: 'snap-1',
            url: 'https://example.test/orders?tabula_snapshot=snap-1',
        })
        await wrapper.get('[data-tabula-copy-snapshot-btn]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-views-error]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-snapshot-copied]').exists()).toBe(true)

        nextSetHandler = async () => {
            throw make403(duplicateGuestMsg)
        }
        await wrapper.get('[data-tabula-view-duplicate="view-team"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-snapshot-copied]').exists()).toBe(false)
        expect(wrapper.get('[data-tabula-views-error]').text()).toContain(duplicateGuestMsg)

        // 7. Opening modal clears toolbar error; modal 403 stays inside modal and does not leak on close
        await wrapper.get('[data-tabula-save-view-btn]').trigger('click')
        expect(wrapper.find('[data-tabula-views-error]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-views-modal]').exists()).toBe(true)

        await wrapper.get('[data-tabula-views-modal] input[type="text"]').setValue('My View')
        await wrapper.get('[data-tabula-views-modal] form').trigger('submit')
        await flushPromises()

        expect(wrapper.get('[data-tabula-views-modal] [role="alert"]').text()).toContain(
            duplicateGuestMsg,
        )
        expect(wrapper.find('[data-tabula-views-error]').exists()).toBe(false)

        await wrapper.get('[data-tabula-views-modal] [aria-label="Close dialog"]').trigger('click')
        expect(wrapper.find('[data-tabula-views-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-views-error]').exists()).toBe(false)

        wrapper.unmount()
        unmount()
    })
})
