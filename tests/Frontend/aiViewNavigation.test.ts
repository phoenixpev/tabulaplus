import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, ref, computed, defineComponent, h, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { isViewModeDatePaginated } from '../../resources/js/composables/useTableAi'
import {
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import { createInertiaTransport } from '../../resources/js/transports/inertiaTransport'
import { normalizeQueryStateForKey } from '../../resources/js/transports/tanstackQueryTransport'
import { buildFlatQueryParams, serializeQueryStateKey } from '../../resources/js/transports/types'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { AiQueryProposalResponse } from '../../resources/js/types/wire'
import {
    cloneQueryState,
    resetFingerprint,
    toNonPaginatedQueryState,
} from '../../resources/js/utils/queryState'
import {
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
} from '../../resources/js/utils/urlQueryState'

const inertiaSpies = vi.hoisted(() => ({
    get: vi.fn(),
    reload: vi.fn(),
    prefetch: vi.fn(),
}))

vi.mock('@inertiajs/vue3', () => ({
    router: inertiaSpies,
}))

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

function createViewNavPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'roadmap',
            dir: 'ltr',
            timezone: 'Europe/Berlin',
            capabilities: {
                ai_query: true,
                ai_view_navigation: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                view_navigation: true,
                max_prompt_length: 250,
                merge_mode: 'merge',
                example_prompts: ['Show me next month on the Gantt chart for Europe'],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            view_modes: overrides?.schema?.view_modes ?? [
                {
                    key: 'table',
                    label: 'Table',
                    icon: 'list',
                    component: 'tabula:view-table',
                    default: true,
                    date_paginated: false,
                    props: {},
                },
                {
                    key: 'kanban',
                    label: 'Kanban',
                    icon: 'kanban',
                    component: 'tabula:view-kanban',
                    default: false,
                    date_paginated: false,
                    props: {
                        group_by: 'status',
                        card_title: 'title',
                        columns: [
                            { key: 'backlog', label: 'Backlog' },
                            { key: 'in_progress', label: 'In Progress' },
                        ],
                    },
                },
                {
                    key: 'calendar',
                    label: 'Calendar',
                    icon: 'calendar',
                    component: 'tabula:view-calendar',
                    default: false,
                    date_paginated: true,
                    props: {
                        date_column: 'starts_at',
                        title_column: 'title',
                    },
                },
                {
                    key: 'gantt',
                    label: 'Gantt',
                    icon: 'clock',
                    component: 'tabula:view-timeline',
                    default: false,
                    date_paginated: true,
                    props: {
                        start_date_column: 'starts_at',
                        end_date_column: 'ends_at',
                        title_column: 'title',
                        orientation: 'horizontal',
                    },
                },
                {
                    key: 'grid',
                    label: 'Grid',
                    icon: 'layoutGrid',
                    component: 'tabula:view-grid',
                    default: false,
                    date_paginated: false,
                    props: {
                        items_per_row: 3,
                        default_rows_per_page: 2,
                        rows_per_page_options: [2, 4],
                    },
                },
            ],
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'title', label: 'Title', searchable: true }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                component: {
                    name: 'tabula:badge',
                    props: {
                        labels: { backlog: 'Backlog', in_progress: 'In Progress' },
                    },
                    interactions: [],
                },
            }),
            createColumnSchema({
                key: 'priority',
                label: 'Priority',
                component: {
                    name: 'tabula:badge',
                    props: {
                        options: [
                            { value: 'high', label: 'High' },
                            { value: 'low', label: 'Low' },
                        ],
                    },
                    interactions: [],
                },
            }),
            createColumnSchema({ key: 'starts_at', label: 'Start' }),
            createColumnSchema({ key: 'ends_at', label: 'End' }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'region',
                label: 'Region',
                type: 'select',
                options: [
                    { value: 'europe', label: 'Europe' },
                    { value: 'us', label: 'US' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: '1',
                cells: {
                    id: 1,
                    title: 'EU Launch',
                    status: 'in_progress',
                    priority: 'high',
                    starts_at: '2026-11-05',
                    ends_at: '2026-11-20',
                },
            }),
        ],
    })
}

describe('FEAT-22: AI View Mode Switching & Date-Window Navigation', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): {
        scope: EffectScope
        table: ReturnType<typeof useServerTable>
    } {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table: instance }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        inertiaSpies.get.mockReset()
        inertiaSpies.reload.mockReset()
        inertiaSpies.prefetch.mockReset()
    })

    afterEach(() => {
        delete (Object.prototype as Record<string, unknown>)['polluted']
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('F1 & F2: renders semantic view, date_window, and view_option chips and applies atomically in 1 request', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01JABC000000000000000010',
            schema_hash: 'mock-schema-hash',
            patch: {
                mode: 'gantt',
                filters: { region: 'europe' },
                date_start: '2026-11-01',
                date_end: '2026-11-30',
                date_period: 'month',
                view_options: { orientation: 'horizontal' },
            },
            validated_state: {
                ...createViewNavPayload().state,
                mode: 'gantt',
                filters: { region: 'europe' },
                date_start: '2026-11-01',
                date_end: '2026-11-30',
                date_period: 'month',
                view_options: { orientation: 'horizontal' },
            },
            applied_chips: [
                {
                    type: 'filter',
                    key: 'region',
                    label: 'Region',
                    value_label: 'Europe',
                },
                {
                    type: 'mode',
                    key: 'gantt',
                    label: 'View',
                    value_label: 'Gantt',
                    meta: { view_type: 'gantt', date_paginated: true },
                },
                {
                    type: 'date_window',
                    key: 'date_window',
                    label: 'Date window',
                    value_label: 'November 2026 (Month · 2026-11-01 – 2026-11-30)',
                    meta: {
                        start: '2026-11-01',
                        end: '2026-11-30',
                        period: 'month',
                        timezone: 'Europe/Berlin',
                        mode: 'gantt',
                    },
                },
                {
                    type: 'view_option',
                    key: 'orientation',
                    label: 'Timeline layout',
                    value_label: 'Horizontal',
                    meta: { mode: 'gantt' },
                },
            ],
            explanation: 'Showing Europe projects for November 2026 in Gantt view.',
            confidence: 0.96,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createViewNavPayload()
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper
            .find('[data-tabula-ai-prompt-input]')
            .setValue('Show me next month on the Gantt chart for Europe')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.body).not.toBeNull()
        // F6/Contract: stale page-load `now` is omitted when canViewNavigation is true
        const sentState = (calls[0]?.body as { state: Record<string, unknown> }).state
        expect('now' in sentState).toBe(false)

        const modeChip = wrapper.find('[data-tabula-ai-proposal-chip="mode:gantt"]')
        const dateChip = wrapper.find('[data-tabula-ai-proposal-chip="date_window:date_window"]')
        const optionChip = wrapper.find('[data-tabula-ai-proposal-chip="view_option:orientation"]')

        expect(modeChip.exists()).toBe(true)
        expect(modeChip.attributes('data-tabula-ai-chip-type')).toBe('mode')
        expect(modeChip.attributes('aria-pressed')).toBe('true')
        expect(modeChip.find('svg').attributes('aria-hidden')).toBe('true')
        expect(modeChip.text()).toContain('View:')
        expect(modeChip.text()).toContain('Gantt')

        expect(dateChip.exists()).toBe(true)
        expect(dateChip.attributes('data-tabula-ai-chip-type')).toBe('date_window')
        expect(dateChip.attributes('aria-pressed')).toBe('true')
        expect(dateChip.find('svg').attributes('aria-hidden')).toBe('true')
        expect(dateChip.text()).toContain('November 2026 (Month · 2026-11-01 – 2026-11-30)')

        expect(optionChip.exists()).toBe(true)
        expect(optionChip.attributes('data-tabula-ai-chip-type')).toBe('view_option')
        expect(optionChip.attributes('aria-pressed')).toBe('true')
        expect(optionChip.find('svg').attributes('aria-hidden')).toBe('true')
        expect(optionChip.text()).toContain('Horizontal')

        // Atomic 1-click Apply dispatches exactly 1 data GET request and renders Gantt view
        expect(transport.getCalls).toHaveLength(0)
        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(transport.getCalls).toHaveLength(1)
        expect(transport.getCalls[0]?.state).toMatchObject({
            mode: 'gantt',
            filters: { region: 'europe' },
            date_start: '2026-11-01',
            date_end: '2026-11-30',
            date_period: 'month',
            view_options: { orientation: 'horizontal' },
        })
        expect(wrapper.find('[data-tabula-timeline-mode="horizontal"]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('F2 & DataTableContent: merges view_options.group_by dynamically on KanbanView and clears static columns', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01JABC_KANBAN_1',
            schema_hash: 'mock-schema-hash',
            patch: {
                mode: 'kanban',
                view_options: { group_by: 'priority' },
            },
            validated_state: {
                ...createViewNavPayload().state,
                mode: 'kanban',
                view_options: { group_by: 'priority' },
            },
            applied_chips: [
                {
                    type: 'mode',
                    key: 'kanban',
                    label: 'View',
                    value_label: 'Kanban',
                    meta: { view_type: 'kanban', date_paginated: false },
                },
                {
                    type: 'view_option',
                    key: 'group_by',
                    label: 'Board grouping',
                    value_label: 'Priority',
                    meta: { mode: 'kanban' },
                },
            ],
            explanation: 'Switching to Kanban grouped by Priority.',
            confidence: 0.97,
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
            props: {
                initial: createViewNavPayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Kanban by priority')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Static status columns ('backlog', 'in_progress') are replaced by dynamic priority columns ('high', 'low')
        const kanbanCols = wrapper
            .findAll('[data-tabula-kanban-column]')
            .map((el) => el.attributes('data-tabula-kanban-column'))
        expect(kanbanCols).toEqual(['high', 'low'])

        wrapper.unmount()

        // Custom view mode component receives both merged viewProps and explicit viewOptions prop
        let receivedViewProps: Record<string, unknown> | undefined
        let receivedViewOptions: Record<string, unknown> | undefined
        const CustomBoard = defineComponent({
            props: {
                viewProps: { type: Object, required: true },
                viewOptions: { type: Object, default: undefined },
            },
            setup(props) {
                receivedViewProps = props.viewProps
                receivedViewOptions = props.viewOptions
                return () => h('div', { 'data-custom-board': 'true' })
            },
        })

        const customWrapper = mount(DataTable, {
            props: {
                initial: createViewNavPayload({
                    state: {
                        mode: 'custom_board',
                        view_options: { group_by: 'priority', swimlane_by: null },
                    },
                    schema: {
                        view_modes: [
                            {
                                key: 'custom_board',
                                label: 'Custom Board',
                                icon: null,
                                component: 'custom:board',
                                default: true,
                                date_paginated: false,
                                props: {
                                    group_by: 'status',
                                    swimlane_by: 'team',
                                    columns: [{ key: 'backlog', label: 'Backlog' }],
                                },
                            },
                        ],
                    },
                }),
                transport: createMockTransport(),
                views: { 'custom:board': CustomBoard },
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(customWrapper.find('[data-custom-board="true"]').exists()).toBe(true)
        expect(receivedViewProps).toEqual({
            group_by: 'priority',
            swimlane_by: null,
        })
        expect(receivedViewOptions).toEqual({
            group_by: 'priority',
            swimlane_by: null,
        })

        customWrapper.unmount()
    })

    it('F3: restores prior mode, strips date_* and view_options from URL & query params, and announces Undo', async () => {
        const transport = createMockTransport()
        const phpStylePayload = createViewNavPayload({
            state: {
                mode: 'table',
                date_start: null,
                date_end: null,
                date_period: null,
            },
        })

        const proposal: AiQueryProposalResponse = {
            proposal_id: '01JABC_UNDO_1',
            schema_hash: 'mock-schema-hash',
            patch: {
                mode: 'gantt',
                date_start: '2026-11-01',
                date_end: '2026-11-30',
                date_period: 'month',
                view_options: { orientation: 'horizontal' },
            },
            validated_state: {
                ...phpStylePayload.state,
                mode: 'gantt',
                date_start: '2026-11-01',
                date_end: '2026-11-30',
                date_period: 'month',
                view_options: { orientation: 'horizontal' },
            },
            applied_chips: [
                {
                    type: 'mode',
                    key: 'gantt',
                    label: 'View',
                    value_label: 'Gantt',
                    meta: { view_type: 'gantt', date_paginated: true },
                },
                {
                    type: 'date_window',
                    key: 'date_window',
                    label: 'Date window',
                    value_label: 'November 2026 (Month · 2026-11-01 – 2026-11-30)',
                    meta: {
                        start: '2026-11-01',
                        end: '2026-11-30',
                        period: 'month',
                        timezone: 'Europe/Berlin',
                        mode: 'gantt',
                    },
                },
                {
                    type: 'view_option',
                    key: 'orientation',
                    label: 'Timeline layout',
                    value_label: 'Horizontal',
                    meta: { mode: 'gantt' },
                },
            ],
            explanation: 'Showing November 2026 on Gantt.',
            confidence: 0.95,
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
            props: {
                initial: phpStylePayload,
                transport,
                options: { syncUrl: true, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('next month on gantt')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(window.location.search).toContain('mode=gantt')
        expect(window.location.search).toContain('date_start=2026-11-01')
        expect(window.location.search).toContain('view_options[orientation]=horizontal')

        const liveRegion = wrapper.find('[data-tabula-ai-assistant-bar] [aria-live="polite"]')
        expect(liveRegion.text()).toBe('Applied from AI query')

        await wrapper.find('[data-tabula-ai-undo]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(liveRegion.text()).toBe('Reverted last AI query')
        expect(window.location.search).toBe('')
        expect(transport.getCalls.at(-1)?.state).toMatchObject({
            mode: 'table',
            date_start: null,
            date_end: null,
            date_period: null,
        })
        expect(transport.getCalls.at(-1)?.state.view_options).toBeUndefined()
        expect(transport.getCalls.at(-1)?.url).not.toContain('date_start')
        expect(transport.getCalls.at(-1)?.url).not.toContain('view_options')

        wrapper.unmount()
    })

    it('F4: handles independent and coupled mode chip exclusion and disables dependent chips cleanly', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01JABC_COUPLED_1',
            schema_hash: 'mock-schema-hash',
            patch: {
                mode: 'gantt',
                filters: { region: 'europe' },
                date_start: '2026-11-01',
                date_end: '2026-11-30',
                date_period: 'month',
                view_options: { orientation: 'horizontal' },
            },
            validated_state: createViewNavPayload().state,
            applied_chips: [
                { type: 'filter', key: 'region', label: 'Region', value_label: 'Europe' },
                {
                    type: 'mode',
                    key: 'gantt',
                    label: 'View',
                    value_label: 'Gantt',
                    meta: { view_type: 'gantt', date_paginated: true },
                },
                {
                    type: 'date_window',
                    key: 'date_window',
                    label: 'Date window',
                    value_label: 'November 2026',
                    meta: { mode: 'gantt' },
                },
                {
                    type: 'view_option',
                    key: 'orientation',
                    label: 'Timeline layout',
                    value_label: 'Horizontal',
                    meta: { mode: 'gantt' },
                },
            ],
            explanation: 'Showing Europe in Gantt for November 2026.',
            confidence: 0.94,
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
            props: {
                initial: createViewNavPayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Europe on gantt next month')
        await wrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const modeChip = wrapper.find('[data-tabula-ai-proposal-chip="mode:gantt"]')
        const dateChip = wrapper.find('[data-tabula-ai-proposal-chip="date_window:date_window"]')
        const optionChip = wrapper.find('[data-tabula-ai-proposal-chip="view_option:orientation"]')
        const filterChip = wrapper.find('[data-tabula-ai-proposal-chip="filter:region"]')

        // Excluding mode:gantt while on non-date-paginated 'table' coupled-disables date_window & view_option
        await modeChip.trigger('click')
        await flushPromises()

        expect(modeChip.attributes('aria-pressed')).toBe('false')
        expect(dateChip.attributes('data-tabula-ai-chip-coupled-disabled')).toBe('true')
        expect(dateChip.attributes('aria-disabled')).toBe('true')
        expect(dateChip.attributes('aria-pressed')).toBe('false')
        expect(optionChip.attributes('data-tabula-ai-chip-coupled-disabled')).toBe('true')
        expect(optionChip.attributes('aria-disabled')).toBe('true')
        expect(optionChip.attributes('aria-pressed')).toBe('false')

        // Clicking coupled-disabled chip does not toggle it
        await dateChip.trigger('click')
        expect(dateChip.attributes('data-tabula-ai-chip-coupled-disabled')).toBe('true')

        // Excluding remaining filter chip disables Apply (all chips effectively excluded)
        await filterChip.trigger('click')
        expect(wrapper.find('[data-tabula-ai-apply]').attributes('disabled')).toBeDefined()

        // Re-including filter chip enables Apply; only filter:region applies
        await filterChip.trigger('click')
        expect(wrapper.find('[data-tabula-ai-apply]').attributes('disabled')).toBeUndefined()

        // Toggling mode:gantt back on immediately re-enables dependent chips, then toggle off again for apply check
        await modeChip.trigger('click')
        expect(dateChip.attributes('data-tabula-ai-chip-coupled-disabled')).toBeUndefined()
        expect(optionChip.attributes('data-tabula-ai-chip-coupled-disabled')).toBeUndefined()
        await modeChip.trigger('click')

        await wrapper.find('[data-tabula-ai-apply]').trigger('click')
        await flushPromises()

        expect(transport.getCalls.at(-1)?.state).toMatchObject({
            mode: 'table',
            filters: { region: 'europe' },
        })
        expect(transport.getCalls.at(-1)?.state.date_start).toBeUndefined()
        expect(transport.getCalls.at(-1)?.state.view_options).toBeUndefined()

        wrapper.unmount()
    })

    it('F4 (independent date exclusion & date-paginated fallback): keeps mode without dates or keeps date_window on calendar fallback', async () => {
        const transport = createMockTransport()
        const proposal: AiQueryProposalResponse = {
            proposal_id: '01JABC_COUPLED_2',
            schema_hash: 'mock-schema-hash',
            patch: {
                mode: 'gantt',
                date_start: '2026-11-01',
                date_end: '2026-11-30',
                date_period: 'month',
            },
            validated_state: createViewNavPayload().state,
            applied_chips: [
                {
                    type: 'mode',
                    key: 'gantt',
                    label: 'View',
                    value_label: 'Gantt',
                    meta: { view_type: 'gantt', date_paginated: true },
                },
                {
                    type: 'date_window',
                    key: 'date_window',
                    label: 'Date window',
                    value_label: 'November 2026',
                    meta: { mode: 'gantt' },
                },
            ],
            explanation: 'Gantt for November 2026.',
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

        const { table } = createScopedTable(
            createViewNavPayload({
                state: { mode: 'calendar', date_start: '2026-10-01', date_end: '2026-10-31', date_period: 'month' },
            }),
            { transport, httpClient: client, syncUrl: false },
        )

        // Exclude date_window -> switches to gantt while retaining prior calendar dates
        await table.ai.submitAiQuery('gantt next month')
        table.ai.toggleProposalChip('date_window:date_window')
        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.queryState.value.mode).toBe('gantt')
        expect(table.queryState.value.date_start).toBe('2026-10-01')

        // Now exclude mode:gantt while already on date-paginated gantt -> date_window still applies
        await table.ai.submitAiQuery('gantt next month')
        table.ai.toggleProposalChip('mode:gantt')
        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.queryState.value.mode).toBe('gantt')
        expect(table.queryState.value.date_start).toBe('2026-11-01')
    })

    it('F5: clears stale date_* and view_options when switching to a non-date-paginated mode and reconciles GridView per_page', async () => {
        const transport = createMockTransport()
        let nextProposal!: AiQueryProposalResponse
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextProposal,
        }))

        const initial = createViewNavPayload({
            state: {
                mode: 'gantt',
                per_page: 15,
                date_start: '2026-11-01',
                date_end: '2026-11-30',
                date_period: 'month',
                view_options: { orientation: 'horizontal' },
            },
        })

        const { table } = createScopedTable(initial, {
            transport,
            httpClient: client,
            syncUrl: true,
        })

        nextProposal = {
            proposal_id: '01JABC_KANBAN_SWITCH',
            schema_hash: 'mock-schema-hash',
            patch: { mode: 'kanban' },
            validated_state: {
                ...initial.state,
                mode: 'kanban',
                date_start: null,
                date_end: null,
                date_period: null,
            },
            applied_chips: [
                {
                    type: 'mode',
                    key: 'kanban',
                    label: 'View',
                    value_label: 'Kanban',
                    meta: { view_type: 'kanban', date_paginated: false },
                },
            ],
            explanation: 'Switching to Kanban.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        await table.ai.submitAiQuery('Switch to Kanban')
        table.ai.applyAiProposal()
        await flushPromises()

        expect(table.queryState.value.mode).toBe('kanban')
        expect(table.queryState.value.date_start).toBeNull()
        expect(table.queryState.value.date_end).toBeNull()
        expect(table.queryState.value.date_period).toBeNull()
        expect(window.location.search).toBe('?mode=kanban')

        // Switch via AI into GridView without explicit patch.per_page -> reconciles grid default (3 * 2 = 6)
        nextProposal = {
            proposal_id: '01JABC_GRID_SWITCH',
            schema_hash: 'mock-schema-hash',
            patch: { mode: 'grid' },
            validated_state: { ...initial.state, mode: 'grid', per_page: 6 },
            applied_chips: [
                {
                    type: 'mode',
                    key: 'grid',
                    label: 'View',
                    value_label: 'Grid',
                    meta: { view_type: 'grid', date_paginated: false },
                },
            ],
            explanation: 'Switching to Grid.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        await table.ai.submitAiQuery('Switch to Grid')
        table.ai.applyAiProposal()
        await flushPromises()
        expect(table.queryState.value.mode).toBe('grid')
        expect(table.queryState.value.per_page).toBe(6)

        // Manual setViewMode back to 'table' reconciles per_page back to 15 and resets view_options
        table.setViewMode('table')
        await flushPromises()
        expect(table.queryState.value.mode).toBe('table')
        expect(table.queryState.value.per_page).toBe(15)
        expect(table.queryState.value.view_options).toBeUndefined()
    })

    it('F6: enforces opt-in flag, escapes XSS, supports RTL + aria-live, and preserves queryState/URL/transport invariants', async () => {
        const transport = createMockTransport()
        const disabledPayload = createViewNavPayload({
            schema: {
                capabilities: { ai_query: true, ai_view_navigation: false },
                ai: { query: true, view_navigation: false },
            },
        })
        const { client: disabledClient, calls: disabledCalls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {
                proposal_id: 'p_disabled',
                schema_hash: 'mock-schema-hash',
                patch: { search: 'acme' },
                validated_state: disabledPayload.state,
                applied_chips: [],
                explanation: 'Searching acme',
                confidence: 0.9,
                ambiguities: [],
                dropped_fields: [],
                cached: false,
            } satisfies AiQueryProposalResponse,
        }))
        const { table: disabledTable } = createScopedTable(disabledPayload, {
            transport,
            httpClient: disabledClient,
            syncUrl: false,
        })
        expect(disabledTable.ai.canQuery.value).toBe(true)
        expect(disabledTable.ai.canViewNavigation.value).toBe(false)
        await disabledTable.ai.submitAiQuery('acme')
        const disabledSentState = (disabledCalls[0]?.body as { state: Record<string, unknown> }).state
        expect('now' in disabledSentState).toBe(true)

        // isViewModeDatePaginated checks explicit flags, props.date_paginated, and built-in schedule keys
        expect(isViewModeDatePaginated(disabledPayload.schema, 'gantt')).toBe(true)
        expect(isViewModeDatePaginated(disabledPayload.schema, 'calendar')).toBe(true)
        expect(isViewModeDatePaginated(disabledPayload.schema, 'kanban')).toBe(false)
        expect(
            isViewModeDatePaginated(
                {
                    view_modes: [
                        {
                            key: 'custom_schedule',
                            label: 'Schedule',
                            icon: null,
                            component: 'custom:schedule',
                            default: false,
                            props: { date_paginated: true },
                        },
                    ],
                },
                'custom_schedule',
            ),
        ).toBe(true)

        // Empty / undefined view_options omitted everywhere
        const baseState = disabledPayload.state
        const emptyOptState = { ...baseState, view_options: {} }
        expect('view_options' in cloneQueryState(emptyOptState)).toBe(false)
        expect('view_options' in toNonPaginatedQueryState(emptyOptState)).toBe(false)
        expect(resetFingerprint(emptyOptState)).toBe(resetFingerprint(baseState))
        expect(serializeQueryStateKey(emptyOptState)).toBe(serializeQueryStateKey(baseState))
        expect('view_options' in normalizeQueryStateForKey(emptyOptState)).toBe(false)
        expect(buildFlatQueryParams(emptyOptState).toString()).toBe(
            buildFlatQueryParams(baseState).toString(),
        )
        expect(
            formatQueryString(serializeUrlQueryParams(emptyOptState, disabledPayload.schema)),
        ).toBe('')

        // Non-empty view_options round-trip URL & isolate keys while rejecting prototype pollution
        const populatedState = {
            ...baseState,
            mode: 'kanban',
            view_options: {
                group_by: 'priority',
                collapsed: false,
            },
        }
        const qs = formatQueryString(
            serializeUrlQueryParams(populatedState, disabledPayload.schema, '?utm=1'),
        )
        expect(qs).toContain('view_options[group_by]=priority')
        expect(qs).toContain('view_options[collapsed]=0')
        expect(buildFlatQueryParams(populatedState).get('view_options[group_by]')).toBe('priority')
        expect(serializeQueryStateKey(populatedState)).not.toBe(
            serializeQueryStateKey({ ...baseState, mode: 'kanban' }),
        )

        const parsed = parseUrlQueryState(
            `?${qs}&view_options[__proto__][polluted]=1&view_options[constructor]=evil&view_options[prototype]=bad`,
            disabledPayload.schema,
            baseState,
        )
        expect(Reflect.get({}, 'polluted')).toBeUndefined()
        expect(parsed.view_options).toEqual({
            group_by: 'priority',
            collapsed: '0',
        })

        // Inertia visit params omit empty view_options and include non-empty view_options
        const inertiaPayload = createViewNavPayload({
            schema: { transport: 'inertia', url_param_prefix: 'tasks' },
            endpoints: { page: '/tasks' },
        })
        const inertiaTransport = createInertiaTransport()
        const inertiaState = ref({ ...inertiaPayload.state })
        const inertiaScope = effectScope()
        activeScopes.push(inertiaScope)
        const Host = defineComponent({
            setup() {
                inertiaTransport.connect({
                    initial: inertiaPayload,
                    queryState: inertiaState,
                    schema: computed(() => inertiaPayload.schema),
                    endpoints: computed(() => inertiaPayload.endpoints),
                    schemaHash: ref(inertiaPayload.schema_hash),
                    httpClient: createStubHttpClient(() => ({
                        status: 200,
                        headers: {},
                        data: {},
                    })).client,
                })
                return () => null
            },
        })
        const hostWrapper = mount(Host)
        inertiaState.value = { ...inertiaState.value, mode: 'kanban', view_options: {} }
        await flushPromises()
        expect(inertiaSpies.get).toHaveBeenCalledWith(
            '/tasks',
            { tasks: { mode: 'kanban' } },
            expect.any(Object),
        )
        inertiaState.value = {
            ...inertiaState.value,
            mode: 'kanban',
            view_options: { group_by: 'priority' },
        }
        await flushPromises()
        expect(inertiaSpies.get).toHaveBeenLastCalledWith(
            '/tasks',
            { tasks: { mode: 'kanban', view_options: { group_by: 'priority' } } },
            expect.any(Object),
        )
        hostWrapper.unmount()

        // XSS & RTL rendering in TableAiAssistantBar
        const xssPayload = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'
        const xssResponse: AiQueryProposalResponse = {
            proposal_id: '01JABC_XSS',
            schema_hash: 'mock-schema-hash',
            patch: { mode: 'gantt' },
            validated_state: baseState,
            applied_chips: [
                { type: 'mode', key: 'gantt', label: 'View', value_label: xssPayload },
                { type: 'date_window', key: 'date_window', label: 'Date window', value_label: xssPayload },
            ],
            explanation: `Switched ${xssPayload}`,
            confidence: 0.9,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: xssResponse,
        }))
        const rtlWrapper = mount(DataTable, {
            props: {
                initial: createViewNavPayload({ schema: { dir: 'rtl' } }),
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(rtlWrapper.find('[data-tabula-table]').attributes('dir')).toBe('rtl')
        await rtlWrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await rtlWrapper.find('[data-tabula-ai-prompt-input]').setValue('test xss')
        await rtlWrapper.find('[data-tabula-ai-assistant-bar] form').trigger('submit')
        await flushPromises()

        const bar = rtlWrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.text()).toContain(xssPayload)
        expect(bar.findAll('img')).toHaveLength(0)
        expect(bar.findAll('script')).toHaveLength(0)
        expect(bar.find('[aria-live="polite"]').text()).toContain(xssPayload)

        rtlWrapper.unmount()
    })
})
