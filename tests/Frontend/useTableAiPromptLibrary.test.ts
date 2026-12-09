import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { effectScope, shallowRef, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type {
    AiPromptDeleteResponse,
    AiPromptLibraryListResponse,
    AiPromptMutationResponse,
    AiPromptTemplateSchema,
    AiQueryProposalResponse,
    AiSummaryResponse,
} from '../../resources/js/types/wire'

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

function makePromptTemplate(
    overrides: Partial<AiPromptTemplateSchema> = {},
): AiPromptTemplateSchema {
    return {
        id: 'code:orders_by_status',
        title: 'Orders by Status',
        description: 'Filter orders by status and minimum amount.',
        category: 'Sales',
        target: 'query',
        template: 'Show {status} orders over {amount}',
        merge_mode: null,
        parameters: [
            {
                key: 'status',
                label: 'Status',
                type: 'enum',
                required: true,
                default: 'paid',
                options: [
                    { value: 'paid', label: 'Paid' },
                    { value: 'unpaid', label: 'Unpaid' },
                ],
                options_source: { type: 'filter', filter_key: 'status' },
            },
            {
                key: 'amount',
                label: 'Amount',
                type: 'number',
                required: true,
                default: 100,
                min: 0,
            },
        ],
        source: 'code',
        scope: 'code',
        is_pinned: true,
        can_edit: false,
        can_delete: false,
        owner_name: null,
        ...overrides,
    }
}

function createPromptLibraryPayload(
    overrides?: Parameters<typeof createTablePayload>[0],
) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_prompt_library: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: false,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                prompt_library: {
                    enabled: true,
                    can_save: true,
                    can_share: true,
                    max_saved_prompts: 25,
                    code_prompt_count: 1,
                },
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'paid', label: 'Paid' },
                    { value: 'unpaid', label: 'Unpaid' },
                ],
            }),
        ],
    })
}

describe('useTableAi Prompt Library', () => {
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

    it('keeps useTableAi.ts free of static imports of aiPromptTemplates.ts', () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const source = fs.readFileSync(
            path.resolve(currentDir, '../../resources/js/composables/useTableAi.ts'),
            'utf8',
        )
        expect(source).not.toMatch(/import\s+[\s\S]*from\s+['"][^'"]*aiPromptTemplates['"]/)
        expect(source).toContain("import('../utils/aiPromptTemplates')")
    })

    it('gates capabilities across disabled, code-only, summarize-only, and full modes with zero eager HTTP calls', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))

        const disabledPayload = createTablePayload()
        const { table: disabledTable } = createScopedTable(disabledPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(disabledTable.ai.canPromptLibrary.value).toBe(false)
        expect(disabledTable.ai.canSavePrompts.value).toBe(false)
        expect(disabledTable.ai.canSharePrompts.value).toBe(false)
        expect(await disabledTable.ai.loadPromptLibrary()).toEqual([])
        expect(
            await disabledTable.ai.savePromptTemplate({
                title: 'Test',
                target: 'query',
                template: 'Show orders',
                parameters: [],
            }),
        ).toBeNull()
        expect(calls).toHaveLength(0)

        const codeOnlyPayload = createPromptLibraryPayload({
            schema: {
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    prompt_library: {
                        enabled: true,
                        can_save: false,
                        can_share: false,
                        max_saved_prompts: 25,
                        code_prompt_count: 1,
                    },
                },
            },
        })
        const { table: codeOnlyTable } = createScopedTable(codeOnlyPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(codeOnlyTable.ai.canPromptLibrary.value).toBe(true)
        expect(codeOnlyTable.ai.canSavePrompts.value).toBe(false)
        expect(codeOnlyTable.ai.canSharePrompts.value).toBe(false)

        const summarizeOnlyPayload = createPromptLibraryPayload({
            schema: {
                capabilities: {
                    ai_query: false,
                    ai_summarize: true,
                    ai_prompt_library: true,
                },
                ai: {
                    query: false,
                    summarize: true,
                    import_assist: false,
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    prompt_library: {
                        enabled: true,
                        can_save: false,
                        can_share: false,
                        max_saved_prompts: 25,
                        code_prompt_count: 1,
                    },
                },
            },
        })
        const { table: summarizeOnlyTable } = createScopedTable(summarizeOnlyPayload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        expect(summarizeOnlyTable.ai.canQuery.value).toBe(false)
        expect(summarizeOnlyTable.ai.canSummarize.value).toBe(true)
        expect(summarizeOnlyTable.ai.canPromptLibrary.value).toBe(true)
    })

    it('lazy-loads and deduplicates prompt library by schema_hash and refetches on schema_hash change or force=true', async () => {
        const transport = createMockTransport()
        const initialTpl = makePromptTemplate()
        const updatedTpl = makePromptTemplate({
            id: 'code:orders_v2',
            title: 'Orders v2',
        })
        let fetchCount = 0
        const { client, calls } = createStubHttpClient(() => {
            fetchCount++
            const data: AiPromptLibraryListResponse = {
                prompts: [fetchCount === 1 ? initialTpl : updatedTpl],
                can_save: true,
                can_share: true,
                max_saved_prompts: 25,
                owned_count: fetchCount,
            }
            return { status: 200, headers: {}, data }
        })

        const payloadRef = shallowRef(
            createPromptLibraryPayload({ schema_hash: 'hash-1' }),
        )
        const { table } = createScopedTable(() => payloadRef.value, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        // Concurrent calls share the same in-flight request
        const [first, second] = await Promise.all([
            table.ai.loadPromptLibrary(),
            table.ai.loadPromptLibrary(),
        ])
        expect(calls).toHaveLength(1)
        expect(calls[0]?.method).toBe('GET')
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/prompts')
        expect(first).toEqual([initialTpl])
        expect(second).toEqual([initialTpl])
        expect(table.ai.promptLibraryStatus.value).toBe('ready')
        expect(table.ai.promptOwnedCount.value).toBe(1)

        // Cached subsequent call makes 0 HTTP requests
        await table.ai.loadPromptLibrary()
        expect(calls).toHaveLength(1)

        // Changing schema_hash invalidates cache and triggers fresh fetch on next load
        payloadRef.value = createPromptLibraryPayload({ schema_hash: 'hash-2' })
        await flushPromises()
        const nextList = await table.ai.loadPromptLibrary()
        expect(calls).toHaveLength(2)
        expect(nextList).toEqual([updatedTpl])
        expect(table.ai.promptOwnedCount.value).toBe(2)

        // force=true refetches even on same schema_hash
        await table.ai.loadPromptLibrary(true)
        expect(calls).toHaveLength(3)
    })

    it('validates client-side and executes query & summarize templates with template_id and template_params', async () => {
        const transport = createMockTransport()
        const queryProposal: AiQueryProposalResponse = {
            proposal_id: 'prop_tpl_1',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'unpaid' } },
            validated_state: createPromptLibraryPayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
            ],
            explanation: 'Showing unpaid orders over 10000.',
            confidence: 0.96,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const summaryRes: AiSummaryResponse = {
            headline: 'Executive Summary for EMEA',
            bullets: ['Revenue up 12%'],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 15,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-01-01T00:00:00Z',
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                return { status: 200, headers: {}, data: summaryRes }
            }
            return { status: 200, headers: {}, data: queryProposal }
        })

        const payload = createPromptLibraryPayload()
        const beforeState = JSON.parse(JSON.stringify(payload.state))
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const queryTpl = makePromptTemplate({ merge_mode: 'replace' })

        // Invalid parameter fails client-side with 0 HTTP requests
        const invalidRes = await table.ai.runPromptTemplate(queryTpl, {
            status: 'invalid_enum',
            amount: 100,
        })
        expect(invalidRes).toBeNull()
        expect(table.ai.queryStatus.value).toBe('error')
        expect(table.ai.queryError.value).toBeTruthy()
        expect(calls).toHaveLength(0)

        // Valid query template submits { template_id, template_params, state, merge_mode }
        const res = await table.ai.runPromptTemplate(queryTpl, {
            status: 'unpaid',
            amount: 10000,
        })
        expect(res).toEqual(queryProposal)
        expect(table.ai.prompt.value).toBe('Show Unpaid orders over 10000')
        expect(table.ai.queryStatus.value).toBe('proposal')
        // Never mutates queryState prior to human Apply confirmation
        expect(table.queryState.value).toEqual(beforeState)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/query')
        expect(calls[0]?.body).toMatchObject({
            template_id: 'code:orders_by_status',
            template_params: { status: 'unpaid', amount: 10000 },
            merge_mode: 'replace',
        })

        // Summarize template sets loading synchronously and populates summary
        const summaryTpl = makePromptTemplate({
            id: 'code:exec_summary',
            title: 'Executive Summary',
            target: 'summarize',
            template: 'Summarize {region}',
            parameters: [
                {
                    key: 'region',
                    label: 'Region',
                    type: 'string',
                    required: true,
                },
            ],
        })
        const sumPromise = table.ai.runPromptTemplate(summaryTpl, { region: 'EMEA' })
        expect(table.ai.summaryStatus.value).toBe('loading')
        const sumResult = await sumPromise
        expect(sumResult).toEqual(summaryRes)
        expect(table.ai.summaryStatus.value).toBe('ready')
        expect(table.ai.summary.value).toEqual(summaryRes)
        expect(calls[1]?.url).toBe('/tabula/test-table/ai/summarize')
        expect(calls[1]?.body).toMatchObject({
            template_id: 'code:exec_summary',
            template_params: { region: 'EMEA' },
        })
    })

    it('supports savePromptTemplate, updatePromptTemplate, deletePromptTemplate, and aborts on scope disposal', async () => {
        const transport = createMockTransport()
        const createdTpl = makePromptTemplate({
            id: 'stored:team/1',
            title: 'My Saved Query',
            source: 'stored',
            scope: 'personal',
            is_pinned: false,
            can_edit: true,
            can_delete: true,
            owner_name: 'Alice',
        })
        const updatedTpl: AiPromptTemplateSchema = {
            ...createdTpl,
            title: 'Updated Team Query',
            scope: 'team',
        }

        const abortableSignals: AbortSignal[] = []
        let holdLoad = false
        const { client, calls } = createStubHttpClient((req) => {
            if (req.signal) {
                abortableSignals.push(req.signal)
            }
            if (holdLoad && req.method === 'GET') {
                return createAbortablePromise<TableHttpResponse>(req.signal).promise
            }
            if (req.method === 'GET') {
                const data: AiPromptLibraryListResponse = {
                    prompts: [],
                    can_save: true,
                    can_share: true,
                    max_saved_prompts: 25,
                    owned_count: 0,
                }
                return { status: 200, headers: {}, data }
            }
            if (req.method === 'POST') {
                const data: AiPromptMutationResponse = { ok: true, prompt: createdTpl }
                return { status: 201, headers: {}, data }
            }
            if (req.method === 'PATCH') {
                const data: AiPromptMutationResponse = { ok: true, prompt: updatedTpl }
                return { status: 200, headers: {}, data }
            }
            const data: AiPromptDeleteResponse = { ok: true, deleted_id: 'stored:team/1' }
            return { status: 200, headers: {}, data }
        })

        const payload = createPromptLibraryPayload()
        const { scope, table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        await table.ai.loadPromptLibrary()

        const saved = await table.ai.savePromptTemplate({
            title: 'My Saved Query',
            target: 'query',
            template: 'Show {status} orders over {amount}',
            parameters: [
                { key: 'status', type: 'enum', required: true },
                { key: 'amount', type: 'number', required: true },
            ],
        })
        expect(saved).toEqual(createdTpl)
        expect(table.ai.promptTemplates.value).toEqual([createdTpl])
        expect(table.ai.promptOwnedCount.value).toBe(1)
        expect(calls.at(-1)?.method).toBe('POST')

        table.ai.selectPromptTemplate('stored:team/1')
        expect(table.ai.activePromptTemplateId.value).toBe('stored:team/1')

        const patched = await table.ai.updatePromptTemplate('stored:team/1', {
            title: 'Updated Team Query',
            scope: 'team',
        })
        expect(patched).toEqual(updatedTpl)
        expect(table.ai.promptTemplates.value[0]?.title).toBe('Updated Team Query')
        expect(calls.at(-1)?.method).toBe('PATCH')
        expect(calls.at(-1)?.url).toBe('/tabula/test-table/ai/prompts/stored%3Ateam%2F1')

        const deleted = await table.ai.deletePromptTemplate('stored:team/1')
        expect(deleted).toBe(true)
        expect(table.ai.promptTemplates.value).toEqual([])
        expect(table.ai.activePromptTemplateId.value).toBeNull()
        expect(table.ai.promptOwnedCount.value).toBe(0)
        expect(calls.at(-1)?.method).toBe('DELETE')
        expect(calls.at(-1)?.url).toBe('/tabula/test-table/ai/prompts/stored%3Ateam%2F1')

        // Error handling on failed save
        const { client: errClient } = createStubHttpClient(() =>
            Promise.reject(
                new TableHttpError({
                    message: 'Prompt limit reached.',
                    status: 422,
                    errors: { title: ['Maximum saved prompts reached.'] },
                }),
            ),
        )
        const { table: errTable } = createScopedTable(payload, {
            transport,
            httpClient: errClient,
            syncUrl: false,
        })
        const failSave = await errTable.ai.savePromptTemplate({
            title: 'Over quota',
            target: 'query',
            template: 'Show orders',
            parameters: [],
        })
        expect(failSave).toBeNull()
        expect(errTable.ai.promptLibraryError.value).toBe('Maximum saved prompts reached.')

        // Abort on scope disposal
        holdLoad = true
        const pendingLoad = table.ai.loadPromptLibrary(true)
        const pendingSignal = abortableSignals.at(-1)
        expect(pendingSignal?.aborted).toBe(false)
        scope.stop()
        expect(pendingSignal?.aborted).toBe(true)
        await pendingLoad
    })

    it('clears prior budget exceeded state when starting runPromptTemplate (including on client validation failure) and handles HTTP 429 ai_token_budget_exceeded', async () => {
        const transport = createMockTransport()
        let mode: 'budget' | 'ok' = 'budget'

        const queryProposal: AiQueryProposalResponse = {
            proposal_id: 'prop_tpl_budget_ok',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'paid' } },
            validated_state: createPromptLibraryPayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Paid' },
            ],
            explanation: 'Showing paid orders over 100.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }
        const summaryRes: AiSummaryResponse = {
            headline: 'EMEA Summary',
            bullets: ['On target'],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 10,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-12-09T00:00:00Z',
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.url.endsWith('/ai/summarize')) {
                if (mode === 'budget') {
                    return Promise.reject(
                        new TableHttpError({
                            message: 'Server UTC 2026-12-10T00:00:00Z',
                            status: 429,
                            code: 'ai_token_budget_exceeded',
                            budgetScope: 'tenant_daily',
                            resetAt: '2026-12-10T00:00:00Z',
                            retryAfter: 7200,
                        }),
                    )
                }
                return { status: 200, headers: {}, data: summaryRes }
            }

            if (mode === 'budget') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Server UTC 2026-12-10T00:00:00Z',
                        status: 429,
                        code: 'ai_token_budget_exceeded',
                        budgetScope: 'user_daily',
                        resetAt: '2026-12-10T00:00:00Z',
                        retryAfter: 3600,
                    }),
                )
            }
            return { status: 200, headers: {}, data: queryProposal }
        })

        const payload = createPromptLibraryPayload({
            schema: {
                locale: 'en-US',
                timezone: 'America/New_York',
            },
        })
        const { table } = createScopedTable(payload, {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const queryTpl = makePromptTemplate()
        const summaryTpl = makePromptTemplate({
            id: 'code:exec_summary',
            title: 'Executive Summary',
            target: 'summarize',
            template: 'Summarize {region}',
            parameters: [
                {
                    key: 'region',
                    label: 'Region',
                    type: 'string',
                    required: true,
                },
            ],
        })

        // 1) Query template receives HTTP 429 ai_token_budget_exceeded -> populates queryBudgetExceeded & localized reset message
        const budgetQueryRes = await table.ai.runPromptTemplate(queryTpl, {
            status: 'paid',
            amount: 100,
        })
        expect(budgetQueryRes).toBeNull()
        expect(table.ai.queryStatus.value).toBe('error')
        expect(table.ai.queryError.value).toContain(
            'Your daily AI token budget has been reached. Resets at ',
        )
        expect(table.ai.queryError.value).not.toContain('2026-12-10T00:00:00Z')
        expect(table.ai.queryError.value).toMatch(/Dec 9, 2026.*0?7:00 PM/)
        expect(table.ai.queryBudgetExceeded.value).toEqual({
            scope: 'user_daily',
            resetAt: '2026-12-10T00:00:00Z',
            retryAfter: 3600,
            formattedResetAt: expect.stringMatching(/Dec 9, 2026.*0?7:00 PM/),
        })
        expect(calls).toHaveLength(1)

        // 2) Starting a query template run with invalid params clears queryBudgetExceeded immediately and leaves it null after client validation fails
        const invalidQueryPromise = table.ai.runPromptTemplate(queryTpl, {
            status: 'invalid_enum',
            amount: 100,
        })
        expect(table.ai.queryBudgetExceeded.value).toBeNull()
        expect(await invalidQueryPromise).toBeNull()
        expect(table.ai.queryStatus.value).toBe('error')
        expect(table.ai.queryBudgetExceeded.value).toBeNull()
        expect(calls).toHaveLength(1)

        // 3) Summarize template receives HTTP 429 ai_token_budget_exceeded -> populates summaryBudgetExceeded & localized reset message
        const budgetSummaryRes = await table.ai.runPromptTemplate(summaryTpl, { region: 'EMEA' })
        expect(budgetSummaryRes).toBeNull()
        expect(table.ai.summaryStatus.value).toBe('error')
        expect(table.ai.summaryError.value).toContain(
            "Your workspace's daily AI token budget has been reached. Resets at ",
        )
        expect(table.ai.summaryError.value).not.toContain('2026-12-10T00:00:00Z')
        expect(table.ai.summaryError.value).toMatch(/Dec 9, 2026.*0?7:00 PM/)
        expect(table.ai.summaryBudgetExceeded.value).toEqual({
            scope: 'tenant_daily',
            resetAt: '2026-12-10T00:00:00Z',
            retryAfter: 7200,
            formattedResetAt: expect.stringMatching(/Dec 9, 2026.*0?7:00 PM/),
        })
        expect(calls).toHaveLength(2)

        // 4) Starting a summarize template run with invalid params clears summaryBudgetExceeded immediately and leaves it null after client validation fails
        const invalidSummaryPromise = table.ai.runPromptTemplate(summaryTpl, { region: '' })
        expect(table.ai.summaryBudgetExceeded.value).toBeNull()
        expect(await invalidSummaryPromise).toBeNull()
        expect(table.ai.summaryStatus.value).toBe('error')
        expect(table.ai.summaryBudgetExceeded.value).toBeNull()
        expect(calls).toHaveLength(2)

        // 5) Re-trigger budget errors then verify valid template runs succeed and clear budget exceeded states
        await table.ai.runPromptTemplate(queryTpl, { status: 'paid', amount: 100 })
        await table.ai.runPromptTemplate(summaryTpl, { region: 'EMEA' })
        expect(table.ai.queryBudgetExceeded.value?.scope).toBe('user_daily')
        expect(table.ai.summaryBudgetExceeded.value?.scope).toBe('tenant_daily')

        mode = 'ok'
        const okQuery = await table.ai.runPromptTemplate(queryTpl, { status: 'paid', amount: 100 })
        const okSummary = await table.ai.runPromptTemplate(summaryTpl, { region: 'EMEA' })
        expect(okQuery).toEqual(queryProposal)
        expect(okSummary).toEqual(summaryRes)
        expect(table.ai.queryBudgetExceeded.value).toBeNull()
        expect(table.ai.summaryBudgetExceeded.value).toBeNull()
    })
})
