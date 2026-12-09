import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiWhatIfSimulationResponse,
    AiWhatIfSpecOverride,
} from '../../resources/js/types/wire'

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

function createAbortablePromise<T>(signal?: AbortSignal): {
    promise: Promise<T>
    resolve: (value: T) => void
    reject: (reason?: unknown) => void
} {
    let resolveFn!: (value: T) => void
    let rejectFn!: (reason?: unknown) => void
    const promise = new Promise<T>((resolve, reject) => {
        resolveFn = resolve
        rejectFn = reject
        if (signal) {
            if (signal.aborted) {
                reject(new DOMException('Aborted', 'AbortError'))
                return
            }
            signal.addEventListener(
                'abort',
                () => reject(new DOMException('Aborted', 'AbortError')),
                { once: true },
            )
        }
    })
    return { promise, resolve: resolveFn, reject: rejectFn }
}

function createWhatIfEnabledPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            capabilities: {
                ai_what_if_simulation: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: false,
                summarize: false,
                import_assist: false,
                what_if_simulation: true,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                what_if_example_prompts: ['10% discount on Enterprise orders'],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            tabs: overrides?.schema?.tabs ?? [
                { key: 'all', label: 'All', badge_tone: 'neutral', defaults: null },
                { key: 'pending', label: 'Pending', badge_tone: 'info', defaults: null },
            ],
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'total_cents', label: 'Total', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [{ value: 'paid', label: 'Paid' }],
            }),
            createFilterSchema({
                key: 'plan',
                label: 'Plan',
                type: 'select',
                options: [{ value: 'enterprise', label: 'Enterprise' }],
            }),
        ],
    })
}

function createSimulationResponse(
    overrides?: Partial<AiWhatIfSimulationResponse>,
): AiWhatIfSimulationResponse {
    const summaryBucket = {
        currency: 'USD',
        exponent: 2,
        in_cents: true,
        total_rows: 100,
        affected_rows: 40,
        unaffected_rows: 60,
        null_target_rows: 0,
        overall: {
            before: '10000.00',
            after: '9600.00',
            delta: '-400.00',
            delta_percent: -4.0,
            before_raw: 1000000,
            after_raw: 960000,
            delta_raw: -40000,
        },
        affected_subset: {
            before: '4000.00',
            after: '3600.00',
            delta: '-400.00',
            delta_percent: -10.0,
            before_raw: 400000,
            after_raw: 360000,
            delta_raw: -40000,
        },
        groups: [],
    }

    return {
        simulation_id: 'sim_01TEST',
        read_only: true,
        target_column: 'total_cents',
        target_column_label: 'Total',
        target_kind: 'money',
        target_format: {
            in_cents: true,
            decimals: 2,
            prefix: null,
            suffix: null,
            unit: null,
            locale: null,
        },
        spec: {
            target_column: 'total_cents',
            operation: 'discount_percent',
            value: 10,
            clamp_min: null,
            clamp_max: null,
            scope_application: 'active_view',
            scope_patch: { filters: { plan: 'enterprise' } },
            scope_chips: [
                { type: 'filter', key: 'plan', label: 'Plan', value_label: 'Enterprise' },
            ],
            group_by: null,
            available_dimensions: [{ key: 'region', label: 'Region' }],
        },
        multi_currency: false,
        combined_total_omitted_reason: null,
        summary: summaryBucket,
        currencies: [summaryBucket],
        group_by: null,
        truncated: false,
        evaluated_rows: 100,
        truncation_cap: null,
        execution_mode: 'sql',
        scenario_label: '10% discount on Enterprise orders',
        explanation: 'Applies a 10% discount to Total for Enterprise orders.',
        confidence: 0.95,
        ambiguities: [],
        dropped_fields: [],
        handoffs: {
            filter_view: { available: true },
            batch_edit: { available: false, prompt: null, reason_unavailable: 'not_enabled' },
            bulk_action: { available: false, prompt: null, reason_unavailable: 'not_enabled' },
        },
        cached: false,
        computed_at: '2026-12-09T01:20:00Z',
        ...overrides,
    }
}

describe('useTableAi — What-If Simulation', () => {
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
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('gates canWhatIfSimulation on capability, schema flag, and endpoint', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: createSimulationResponse(),
        }))

        const disabledCases = [
            createTablePayload(),
            createWhatIfEnabledPayload({ schema: { capabilities: { ai_what_if_simulation: false } } }),
            createWhatIfEnabledPayload({ schema: { ai: { what_if_simulation: false } } }),
            createWhatIfEnabledPayload({ endpoints: { ai_what_if: null } }),
        ]

        for (const payload of disabledCases) {
            const { table } = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })
            expect(table.ai.canWhatIfSimulation.value).toBe(false)
            expect(table.ai.whatIfStatus.value).toBe('idle')
            expect(await table.ai.submitWhatIfSimulation('10% off')).toBeNull()
            expect(
                await table.ai.recalculateWhatIfSimulation({
                    target_column: 'total_cents',
                    operation: 'discount_percent',
                    value: 15,
                }),
            ).toBeNull()
        }
        expect(calls).toHaveLength(0)

        const { table: enabledTable } = createScopedTable(createWhatIfEnabledPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(enabledTable.ai.canWhatIfSimulation.value).toBe(true)
        expect(calls).toHaveLength(0)
    })

    it('submits non-paginated state and prompt, ignores empty prompt, and never mutates queryState', async () => {
        const transport = createMockTransport()
        const simResponse = createSimulationResponse()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: simResponse,
        }))

        const payload = createWhatIfEnabledPayload({
            state: {
                page: 3,
                per_page: 25,
                cursor: 'cur_abc',
                filters: { status: 'paid' },
                search: 'acme',
            },
        })

        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const initialSnapshot = JSON.parse(JSON.stringify(table.queryState.value))

        // Blank prompt does not dispatch
        expect(await table.ai.submitWhatIfSimulation('   ')).toBeNull()
        expect(calls).toHaveLength(0)

        table.ai.setWhatIfPrompt('  10% discount on Enterprise  ')
        const returned = await table.ai.submitWhatIfSimulation()

        expect(returned).toEqual(simResponse)
        expect(table.ai.whatIfStatus.value).toBe('ready')
        expect(table.ai.whatIfResult.value).toEqual(simResponse)
        expect(table.queryState.value).toEqual(initialSnapshot)
        expect(transport.getCalls).toHaveLength(0)

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/what-if')
        expect(calls[0]?.method).toBe('POST')
        expect(calls[0]?.body).toMatchObject({
            prompt: '10% discount on Enterprise',
            state: {
                filters: { status: 'paid' },
                search: 'acme',
            },
        })
        const sentState = (calls[0]?.body as Record<string, unknown>)['state'] as Record<string, unknown>
        expect(sentState['page']).toBeUndefined()
        expect(sentState['cursor']).toBeUndefined()
        expect(sentState['per_page']).toBeUndefined()
    })

    it('recalculates via spec_override without prompt and handles abort/race conditions cleanly', async () => {
        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        const deferreds: Array<ReturnType<typeof createAbortablePromise<TableHttpResponse>>> = []

        const { client, calls } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            const d = createAbortablePromise<TableHttpResponse>(req.signal)
            deferreds.push(d)
            return d.promise
        })

        const payload = createWhatIfEnabledPayload()
        const { scope, table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        table.ai.setWhatIfPrompt('Initial scenario')
        const firstPromise = table.ai.submitWhatIfSimulation()
        expect(table.ai.whatIfStatus.value).toBe('loading')
        expect(signals[0]?.aborted).toBe(false)

        const override: AiWhatIfSpecOverride = {
            target_column: 'total_cents',
            operation: 'discount_percent',
            value: 15,
            scope_application: 'active_view',
            scope_patch: { filters: { plan: 'enterprise' } },
            group_by: 'region',
        }
        const secondPromise = table.ai.recalculateWhatIfSimulation(override)
        expect(signals[0]?.aborted).toBe(true)
        expect(signals[1]?.aborted).toBe(false)

        await firstPromise
        expect(table.ai.whatIfStatus.value).toBe('loading')

        const updatedResponse = createSimulationResponse({
            scenario_label: '15% discount on Enterprise orders',
            spec: {
                ...createSimulationResponse().spec,
                value: 15,
                group_by: 'region',
            },
        })
        deferreds[1]?.resolve({ status: 200, headers: {}, data: updatedResponse })
        const result = await secondPromise

        expect(result).toEqual(updatedResponse)
        expect(table.ai.whatIfStatus.value).toBe('ready')
        expect(table.ai.whatIfPrompt.value).toBe('Initial scenario')
        expect(calls[1]?.body).toMatchObject({ spec_override: override })
        expect((calls[1]?.body as Record<string, unknown>)['prompt']).toBeUndefined()

        // cancelAiRequests aborts in-flight what-if request and restores status to 'ready'
        const thirdPromise = table.ai.submitWhatIfSimulation('20% off')
        expect(signals[2]?.aborted).toBe(false)
        table.ai.cancelAiRequests()
        expect(signals[2]?.aborted).toBe(true)
        await thirdPromise
        expect(table.ai.whatIfStatus.value).toBe('ready')

        // Scope disposal aborts active request
        const fourthPromise = table.ai.submitWhatIfSimulation('25% off')
        expect(signals[3]?.aborted).toBe(false)
        scope.stop()
        expect(signals[3]?.aborted).toBe(true)
        await fourthPromise
    })

    it('surfaces sanitized server errors and localized fallbacks, and clears state on clearWhatIfSimulation', async () => {
        const transport = createMockTransport()
        let nextError: TableHttpError | null = null
        const { client } = createStubHttpClient(() => {
            if (nextError) {
                return Promise.reject(nextError)
            }
            return Promise.resolve({ status: 200, headers: {}, data: createSimulationResponse() })
        })

        const payload = createWhatIfEnabledPayload()
        let table!: ReturnType<typeof useServerTable>
        const Harness = defineComponent({
            setup() {
                table = useServerTable(payload, {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                })
                return () => h('div')
            },
        })
        const wrapper = mount(Harness, {
            global: {
                plugins: [
                    [
                        TabulaPlugin,
                        {
                            t: (key: string) =>
                                key === 'ai.unavailable' ? 'Localized unavailable msg' : key,
                        },
                    ],
                ],
            },
        })

        nextError = new TableHttpError({
            message: 'No visible numeric or currency columns are available for What-If simulation.',
            status: 422,
            code: 'ai_simulation_no_columns',
            detail: 'Visible columns excluded by policy.',
        })
        await table.ai.submitWhatIfSimulation('10% discount')
        expect(table.ai.whatIfStatus.value).toBe('error')
        expect(table.ai.whatIfError.value).toBe(
            'No visible numeric or currency columns are available for What-If simulation.',
        )
        expect(table.ai.whatIfErrorDetail.value).toBe('Visible columns excluded by policy.')

        // Generic 503 falls back to localized ai.unavailable
        nextError = new TableHttpError({
            message: 'Service Unavailable',
            status: 503,
            code: 'ai_driver_unavailable',
        })
        await table.ai.submitWhatIfSimulation('10% discount')
        expect(table.ai.whatIfError.value).toBe('Localized unavailable msg')
        expect(table.ai.whatIfErrorDetail.value).toBeNull()

        // Successful run clears errors
        nextError = null
        await table.ai.submitWhatIfSimulation('10% discount')
        expect(table.ai.whatIfStatus.value).toBe('ready')
        expect(table.ai.whatIfError.value).toBeNull()
        expect(table.ai.whatIfErrorDetail.value).toBeNull()

        // clearWhatIfSimulation resets state cleanly
        table.ai.clearWhatIfSimulation()
        expect(table.ai.whatIfStatus.value).toBe('idle')
        expect(table.ai.whatIfResult.value).toBeNull()
        expect(table.ai.whatIfError.value).toBeNull()

        wrapper.unmount()
    })

    it('applies scope_patch read-only (active_view merge & full_table replace) and Undo restores exact prior state', async () => {
        const transport = createMockTransport()
        let nextResponse = createSimulationResponse({
            spec: {
                ...createSimulationResponse().spec,
                scope_application: 'active_view',
                scope_patch: { filters: { plan: 'enterprise' } },
            },
        })
        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextResponse,
        }))

        const payload = createWhatIfEnabledPayload({
            state: {
                page: 4,
                search: 'vip',
                filters: { status: 'paid' },
                tab: 'pending',
            },
        })
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // Guard returns false when no simulation result exists
        expect(table.ai.applyWhatIfScopeToView()).toBe(false)

        const priorSnapshot = JSON.parse(JSON.stringify(table.queryState.value))

        // 1. active_view merges onto existing filters/search/tab
        await table.ai.submitWhatIfSimulation('10% discount on enterprise')
        expect(table.ai.applyWhatIfScopeToView()).toBe(true)
        await flushPromises()

        expect(table.ai.queryStatus.value).toBe('applied')
        expect(table.queryState.value.filters).toEqual({ status: 'paid', plan: 'enterprise' })
        expect(table.queryState.value.search).toBe('vip')
        expect(table.queryState.value.tab).toBe('pending')
        expect(table.queryState.value.page).toBe(1)

        // Standard Undo restores exact prior queryState including page 4
        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(table.ai.queryStatus.value).toBe('idle')
        expect(table.queryState.value).toEqual(priorSnapshot)

        // 2. full_table replaces active view filters/search/tab before applying scope_patch
        nextResponse = createSimulationResponse({
            spec: {
                ...createSimulationResponse().spec,
                scope_application: 'full_table',
                scope_patch: { filters: { plan: 'enterprise' } },
            },
        })
        await table.ai.submitWhatIfSimulation('10% discount on enterprise across all orders')
        expect(table.ai.applyWhatIfScopeToView()).toBe(true)
        await flushPromises()

        expect(table.queryState.value.filters).toEqual({ plan: 'enterprise' })
        expect(table.queryState.value.search).toBe('')
        expect(table.queryState.value.tab).toBe('all')

        table.ai.undoLastAiQuery()
        await flushPromises()
        expect(table.queryState.value).toEqual(priorSnapshot)
    })
})
