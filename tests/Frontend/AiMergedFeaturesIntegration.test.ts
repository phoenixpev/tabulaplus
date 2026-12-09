import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    TabulaSpeechRecognitionErrorEvent,
    TabulaSpeechRecognitionEvent,
    TabulaSpeechRecognitionInstance,
} from '../../resources/js/types/speech'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiPromptLibraryListResponse,
    AiPromptTemplateSchema,
    AiSummaryResponse,
} from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

class FakeSpeechRecognition implements TabulaSpeechRecognitionInstance {
    static instances: FakeSpeechRecognition[] = []

    lang = ''
    continuous = false
    interimResults = false
    maxAlternatives = 1
    onstart: ((event: Event) => void) | null = null
    onresult: ((event: TabulaSpeechRecognitionEvent) => void) | null = null
    onerror: ((event: TabulaSpeechRecognitionErrorEvent) => void) | null = null
    onend: ((event: Event) => void) | null = null
    onspeechend: ((event: Event) => void) | null = null

    aborted = false

    constructor() {
        FakeSpeechRecognition.instances.push(this)
    }

    start(): void {
        this.onstart?.(new Event('start'))
    }

    stop(): void {
        this.onend?.(new Event('end'))
    }

    abort(): void {
        this.aborted = true
        this.onend?.(new Event('end'))
    }
}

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

function makeAllAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    const {
        capabilities: capOverride,
        ai: aiOverride,
        ...restSchema
    } = overrides?.schema ?? {}

    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_all_ai',
            locale: 'en-US',
            timezone: 'UTC',
            ...restSchema,
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_copyable_brief: true,
                ai_voice_input: true,
                ai_prompt_library: true,
                shareable_snapshots: true,
                ...(capOverride ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: false,
                copyable_brief: true,
                copyable_brief_default_snapshot: false,
                copyable_brief_audit: false,
                brief_title: 'Orders Operations',
                snapshot_ttl_days: 14,
                voice_input: true,
                voice_auto_submit_to_preview: false,
                voice_max_duration_seconds: 30,
                prompt_library: {
                    enabled: true,
                    can_save: true,
                    can_share: true,
                    max_saved_prompts: 25,
                    code_prompt_count: 2,
                },
                max_prompt_length: 250,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(aiOverride ?? {}),
            },
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'paid', label: 'Paid' },
                    { value: 'overdue', label: 'Overdue' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, customer: 'Acme' } }),
        ],
    })
}

function makeSummaryResponse(headline = 'Orders summary ready'): AiSummaryResponse {
    return {
        headline,
        bullets: ['Total overdue balance is $12,000.'],
        anomalies: [],
        suggested_follow_ups: [],
        based_on_row_count: 1,
        included_row_sample: false,
        cached: false,
        generated_at: '2026-12-09T10:00:00Z',
    }
}

describe('Merged FEAT-30 + FEAT-31 + FEAT-34 + FEAT-35 integration', () => {
    const activeScopes: EffectScope[] = []
    const validUlid = '01JQR4C8V2W6P9M3K7N5T1X8YZ'

    function createScopedTable(
        ...args: Parameters<typeof useServerTable>
    ): ReturnType<typeof useServerTable> {
        const scope = effectScope()
        activeScopes.push(scope)
        let instance: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            instance = useServerTable(...args)
        })
        if (!instance) {
            throw new Error('Failed to create scoped table.')
        }
        return instance
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
        FakeSpeechRecognition.instances = []
        vi.stubGlobal('isSecureContext', true)
        vi.stubGlobal('SpeechRecognition', FakeSpeechRecognition)
        vi.stubGlobal('webkitSpeechRecognition', FakeSpeechRecognition)
    })

    afterEach(() => {
        document.body.innerHTML = ''
        vi.unstubAllGlobals()
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('updates summaryQueryState, invalidates stale briefSnapshot, and clears/sets summaryBudgetExceeded on summarize prompt templates', async () => {
        const transport = createMockTransport()
        transport.setSetHandler(() => ({
            ok: true,
            snapshot_id: validUlid,
            url: `/orders?snapshot=${validUlid}`,
            expires_at: '2026-12-23T10:00:00Z',
            ttl_days: 14,
        }))

        let summaryMode: 'ok' | 'budget' | 'ok_next' = 'ok'
        const { client } = createStubHttpClient((req) => {
            if (req.url === '/tabula/test-table/ai/summarize') {
                if (summaryMode === 'budget') {
                    return Promise.reject(
                        new TableHttpError({
                            message: 'Budget reached',
                            status: 429,
                            code: 'ai_token_budget_exceeded',
                            budgetScope: 'user_daily',
                            resetAt: '2026-12-10T00:00:00Z',
                            retryAfter: 1200,
                        }),
                    )
                }
                return Promise.resolve({
                    status: 200,
                    headers: {},
                    data: makeSummaryResponse(
                        summaryMode === 'ok_next' ? 'Updated region summary' : 'Initial summary',
                    ),
                })
            }
            return Promise.resolve({ status: 200, headers: {}, data: {} })
        })

        const table = createScopedTable(makeAllAiPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.requestAiSummary()
        expect(table.ai.summaryQueryState.value?.search).toBe('')

        const snapshot = await table.ai.ensureBriefSnapshot()
        expect(snapshot?.snapshotId).toBe(validUlid)
        expect(table.ai.briefSnapshot.value?.snapshotId).toBe(validUlid)

        const summarizeTpl: AiPromptTemplateSchema = {
            id: 'code:region_summary',
            title: 'Region Summary',
            description: 'Summarize orders for a region.',
            category: 'Ops',
            target: 'summarize',
            template: 'Summarize {region} performance',
            merge_mode: null,
            parameters: [
                { key: 'region', label: 'Region', type: 'string', required: true },
            ],
            source: 'code',
            scope: 'code',
            is_pinned: true,
            can_edit: false,
            can_delete: false,
            owner_name: null,
        }

        // First trigger a 429 budget error on the summarize template
        summaryMode = 'budget'
        const failedRun = await table.ai.runPromptTemplate(summarizeTpl, { region: 'EMEA' })
        expect(failedRun).toBeNull()
        expect(table.ai.summaryStatus.value).toBe('error')
        expect(table.ai.summaryBudgetExceeded.value?.scope).toBe('user_daily')

        // Change query state, then run summarize template successfully -> clears budget error, updates summaryQueryState, and invalidates stale briefSnapshot
        table.setFilter('status', 'overdue')
        summaryMode = 'ok_next'
        const okRun = await table.ai.runPromptTemplate(summarizeTpl, { region: 'EMEA' })
        expect(okRun && 'headline' in okRun ? okRun.headline : null).toBe('Updated region summary')
        expect(table.ai.summary.value?.headline).toBe('Updated region summary')
        expect(table.ai.summaryStatus.value).toBe('ready')
        expect(table.ai.summaryBudgetExceeded.value).toBeNull()
        expect(table.ai.summaryQueryState.value?.filters).toEqual({ status: 'overdue' })
        expect(table.ai.briefSnapshot.value).toBeNull()
        expect(table.ai.briefSnapshotStatus.value).toBe('idle')
    })

    it('coordinates voice dictation, prompt library popover/param form Escape precedence, insert-text voice abort, and summary budget/brief drawer states', async () => {
        const transport = createMockTransport()
        const paramQueryTpl: AiPromptTemplateSchema = {
            id: 'code:orders_by_status',
            title: 'Orders by Status',
            description: 'Filter orders by status.',
            category: 'Sales',
            target: 'query',
            template: 'Show {status} orders',
            merge_mode: null,
            parameters: [
                {
                    key: 'status',
                    label: 'Status',
                    type: 'enum',
                    required: true,
                    default: 'overdue',
                    options: [
                        { value: 'paid', label: 'Paid' },
                        { value: 'overdue', label: 'Overdue' },
                    ],
                },
            ],
            source: 'code',
            scope: 'code',
            is_pinned: false,
            can_edit: false,
            can_delete: false,
            owner_name: null,
        }

        let summaryShouldFailBudget = true
        const { client } = createStubHttpClient((req) => {
            if (req.url === '/tabula/test-table/ai/prompts') {
                const data: AiPromptLibraryListResponse = {
                    prompts: [paramQueryTpl],
                    can_save: true,
                    can_share: true,
                    max_saved_prompts: 25,
                    owned_count: 0,
                }
                return Promise.resolve({ status: 200, headers: {}, data })
            }
            if (req.url === '/tabula/test-table/ai/summarize') {
                if (summaryShouldFailBudget) {
                    return Promise.reject(
                        new TableHttpError({
                            message: 'Tenant budget exceeded',
                            status: 429,
                            code: 'ai_token_budget_exceeded',
                            budgetScope: 'tenant_monthly',
                            resetAt: '2026-12-31T23:59:00Z',
                            retryAfter: 3600,
                        }),
                    )
                }
                return Promise.resolve({
                    status: 200,
                    headers: {},
                    data: makeSummaryResponse('Merged executive brief'),
                })
            }
            return Promise.resolve({ status: 200, headers: {}, data: {} })
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: makeAllAiPayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Open AI assistant bar
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-prompts-trigger]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-voice-toggle]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-submit]').exists()).toBe(true)

        // Start voice AND open prompt popover -> Escape 1 aborts voice & keeps bar + popover open, Escape 2 closes popover & focuses trigger
        await wrapper.find('[data-tabula-ai-voice-toggle]').trigger('click')
        await flushPromises()
        const rec1 = FakeSpeechRecognition.instances[0]!

        await wrapper.find('[data-tabula-ai-prompts-trigger]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-prompt-popover]').exists()).toBe(true)

        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(rec1.aborted).toBe(true)
        expect(wrapper.find('[data-tabula-ai-prompt-popover]').exists()).toBe(true)
        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-ai-prompt-input]').element,
        )

        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-prompt-popover]').exists()).toBe(false)
        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-ai-prompts-trigger]').element,
        )

        // Open parameterized template form, start voice, click "Edit as text" -> aborts voice & populates input
        await wrapper.find('[data-tabula-ai-prompts-trigger]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-prompt-item="code:orders_by_status"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-template-form="code:orders_by_status"]').exists()).toBe(
            true,
        )

        await wrapper.find('[data-tabula-ai-voice-toggle]').trigger('click')
        await flushPromises()
        const rec2 = FakeSpeechRecognition.instances[1]!

        await wrapper.find('[data-tabula-ai-template-insert]').trigger('click')
        await flushPromises()
        expect(rec2.aborted).toBe(true)
        expect(wrapper.find('[data-tabula-ai-template-form="code:orders_by_status"]').exists()).toBe(
            false,
        )
        expect(
            wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]').element.value,
        ).toBe('Show Overdue orders')

        // Open param form again -> Escape cancels param form, next Escape closes bar
        await wrapper.find('[data-tabula-ai-prompts-trigger]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-ai-prompt-item="code:orders_by_status"]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-template-form="code:orders_by_status"]').exists()).toBe(
            true,
        )

        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-template-form="code:orders_by_status"]').exists()).toBe(
            false,
        )
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)

        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)

        // Open Summary Drawer: 429 renders budget exceeded alert; regenerate succeeds and shows copyable brief bar
        await wrapper.find('[data-tabula-ai-summarize-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(
            wrapper.find('[data-tabula-ai-summary-error]').attributes('data-tabula-ai-budget-exceeded'),
        ).toBe('tenant_monthly')
        expect(wrapper.find('[data-tabula-ai-brief-bar]').exists()).toBe(false)

        summaryShouldFailBudget = false
        await wrapper.find('[data-tabula-ai-summary-regenerate]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-summary-error]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-brief-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-brief-copy="slack"]').exists()).toBe(true)

        wrapper.unmount()
    })
})
