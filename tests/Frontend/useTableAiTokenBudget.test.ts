import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, type EffectScope } from 'vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiImportAssistResponse,
    AiQueryProposalResponse,
    AiSummaryResponse,
    AiTokenBudgetScope,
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

function createAiTablePayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders',
            locale: 'en-US',
            timezone: 'America/New_York',
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_import_assist: true,
                imports: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: true,
                import_assist: true,
                max_prompt_length: 500,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'name', label: 'Customer', sortable: true }),
        ],
    })
}

describe('FEAT-35 AI Token Budget client parsing and useTableAi handling', () => {
    const activeScopes: EffectScope[] = []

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
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.unstubAllGlobals()
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    describe('createDefaultHttpClient() & TableHttpError', () => {
        it('parses 429 ai_token_budget_exceeded JSON fields into TableHttpError', async () => {
            const fetchSpy = vi.fn<typeof fetch>().mockResolvedValueOnce(
                new Response(
                    JSON.stringify({
                        error: 'Your daily AI token budget has been reached. Resets at 2026-12-10T00:00:00Z.',
                        code: 'ai_token_budget_exceeded',
                        message:
                            'Your daily AI token budget has been reached. Resets at 2026-12-10T00:00:00Z.',
                        provider: 'gemini',
                        model: 'gemini-3.5-flash-lite',
                        reason: 'token_budget_exceeded',
                        scope: 'user_daily',
                        reset_at: '2026-12-10T00:00:00Z',
                        retry_after: 31420,
                    }),
                    {
                        status: 429,
                        headers: {
                            'Content-Type': 'application/json',
                            'Retry-After': '31400',
                        },
                    },
                ),
            )
            vi.stubGlobal('fetch', fetchSpy)

            const client = createDefaultHttpClient()
            let caught: unknown
            try {
                await client.request({ url: '/tabula/orders/ai/query', method: 'POST', body: {} })
            } catch (err) {
                caught = err
            }

            expect(caught).toBeInstanceOf(TableHttpError)
            const err = caught as TableHttpError
            expect(err.status).toBe(429)
            expect(err.code).toBe('ai_token_budget_exceeded')
            expect(err.reason).toBe('token_budget_exceeded')
            expect(err.isTokenBudgetExceeded).toBe(true)
            expect(err.budgetScope).toBe('user_daily')
            expect(err.resetAt).toBe('2026-12-10T00:00:00Z')
            expect(err.retryAfter).toBe(31420)
        })

        it('falls back to numeric Retry-After header and rejects invalid scopes or non-positive retry values', async () => {
            const fetchSpy = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(
                    new Response(
                        JSON.stringify({
                            code: 'ai_token_budget_exceeded',
                            message: 'AI token budget reached.',
                            scope: 'tenant_monthly',
                            reset_at: '2027-01-01T00:00:00Z',
                        }),
                        {
                            status: 429,
                            headers: {
                                'Content-Type': 'application/json',
                                'Retry-After': ' 7200 ',
                            },
                        },
                    ),
                )
                .mockResolvedValueOnce(
                    new Response(
                        JSON.stringify({
                            code: 'ai_token_budget_exceeded',
                            message: 'AI token budget reached.',
                            scope: 'unknown_scope',
                            retry_after: 0,
                        }),
                        {
                            status: 429,
                            headers: {
                                'Content-Type': 'application/json',
                                'Retry-After': 'Wed, 21 Oct 2026 07:28:00 GMT',
                            },
                        },
                    ),
                )
            vi.stubGlobal('fetch', fetchSpy)

            const client = createDefaultHttpClient()

            let firstErr: unknown
            try {
                await client.request({ url: '/tabula/orders/ai/query', method: 'POST', body: {} })
            } catch (err) {
                firstErr = err
            }
            const typedFirst = firstErr as TableHttpError
            expect(typedFirst.isTokenBudgetExceeded).toBe(true)
            expect(typedFirst.budgetScope).toBe('tenant_monthly')
            expect(typedFirst.retryAfter).toBe(7200)

            let secondErr: unknown
            try {
                await client.request({ url: '/tabula/orders/ai/query', method: 'POST', body: {} })
            } catch (err) {
                secondErr = err
            }
            const typedSecond = secondErr as TableHttpError
            expect(typedSecond.isTokenBudgetExceeded).toBe(true)
            expect(typedSecond.budgetScope).toBeNull()
            expect(typedSecond.retryAfter).toBeNull()
            expect(typedSecond.resetAt).toBeNull()
        })

        it('distinguishes 429 ai_rate_limited from ai_token_budget_exceeded, reads payload fallbacks, and honors explicit null overrides', () => {
            const rateLimitErr = new TableHttpError({
                message: 'Too Many Requests',
                status: 429,
                code: 'ai_rate_limited',
            })
            expect(rateLimitErr.isTokenBudgetExceeded).toBe(false)
            expect(rateLimitErr.budgetScope).toBeNull()
            expect(rateLimitErr.resetAt).toBeNull()
            expect(rateLimitErr.retryAfter).toBeNull()

            const fromPayloadErr = new TableHttpError({
                message: 'Budget exceeded',
                status: 429,
                code: 'ai_token_budget_exceeded',
                data: {
                    retry_after: 900,
                    reset_at: '2026-12-10T00:00:00Z',
                    scope: 'tenant_daily',
                },
            })
            expect(fromPayloadErr.isTokenBudgetExceeded).toBe(true)
            expect(fromPayloadErr.retryAfter).toBe(900)
            expect(fromPayloadErr.resetAt).toBe('2026-12-10T00:00:00Z')
            expect(fromPayloadErr.budgetScope).toBe('tenant_daily')

            const overriddenErr = new TableHttpError({
                message: 'Budget exceeded',
                status: 429,
                code: 'ai_token_budget_exceeded',
                retryAfter: null,
                resetAt: null,
                budgetScope: null,
                data: {
                    retry_after: 900,
                    reset_at: '2026-12-10T00:00:00Z',
                    scope: 'tenant_daily',
                },
            })
            expect(overriddenErr.isTokenBudgetExceeded).toBe(true)
            expect(overriddenErr.retryAfter).toBeNull()
            expect(overriddenErr.resetAt).toBeNull()
            expect(overriddenErr.budgetScope).toBeNull()
        })
    })

    describe('useTableAi()', () => {
        it('formats reset_at in table locale and timezone instead of raw server UTC string across all four scopes', async () => {
            const transport = createMockTransport()
            let nextError: TableHttpError | null = null
            const { client } = createStubHttpClient(() => {
                if (nextError) {
                    return Promise.reject(nextError)
                }
                return Promise.resolve({ status: 200, headers: {}, data: {} })
            })

            const payload = createAiTablePayload({
                schema: {
                    locale: 'en-US',
                    timezone: 'America/New_York',
                },
            })
            const table = createScopedTable(payload, {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            const expectedPrefixByScope: Record<AiTokenBudgetScope, string> = {
                user_daily: 'Your daily AI token budget has been reached. Resets at ',
                user_monthly: 'Your monthly AI token budget has been reached. Resets at ',
                tenant_daily: "Your workspace's daily AI token budget has been reached. Resets at ",
                tenant_monthly:
                    "Your workspace's monthly AI token budget has been reached. Resets at ",
            }

            const scopes: AiTokenBudgetScope[] = [
                'user_daily',
                'user_monthly',
                'tenant_daily',
                'tenant_monthly',
            ]

            for (const scope of scopes) {
                nextError = new TableHttpError({
                    message: 'Server fallback UTC 2026-12-10T00:00:00Z',
                    status: 429,
                    code: 'ai_token_budget_exceeded',
                    budgetScope: scope,
                    resetAt: '2026-12-10T00:00:00Z',
                    retryAfter: 31420,
                    data: {
                        message: 'Server fallback UTC 2026-12-10T00:00:00Z',
                        code: 'ai_token_budget_exceeded',
                        scope,
                        reset_at: '2026-12-10T00:00:00Z',
                        retry_after: 31420,
                    },
                })

                await table.ai.submitAiQuery('paid orders')

                expect(table.ai.queryStatus.value).toBe('error')
                expect(table.ai.queryError.value).toContain(expectedPrefixByScope[scope])
                expect(table.ai.queryError.value).not.toContain('2026-12-10T00:00:00Z')
                // 2026-12-10T00:00:00Z in America/New_York (UTC-5) is Dec 9, 2026, 07:00 PM
                expect(table.ai.queryError.value).toMatch(/Dec 9, 2026.*0?7:00 PM/)

                expect(table.ai.queryBudgetExceeded.value).toEqual({
                    scope,
                    resetAt: '2026-12-10T00:00:00Z',
                    retryAfter: 31420,
                    formattedResetAt: expect.stringMatching(/Dec 9, 2026.*0?7:00 PM/),
                })
            }
        })

        it('handles missing, malformed, and unknown-scope reset_at using _no_reset fallbacks without echoing raw strings', async () => {
            const transport = createMockTransport()
            let nextError: TableHttpError | null = null
            const { client } = createStubHttpClient(() => {
                if (nextError) {
                    return Promise.reject(nextError)
                }
                return Promise.resolve({ status: 200, headers: {}, data: {} })
            })

            const table = createScopedTable(createAiTablePayload(), {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            nextError = new TableHttpError({
                message: 'Budget reached.',
                status: 429,
                code: 'ai_token_budget_exceeded',
                budgetScope: 'user_monthly',
                resetAt: '<img src=x onerror=alert(1)>',
                retryAfter: 600,
            })
            await table.ai.submitAiQuery('paid orders')
            expect(table.ai.queryError.value).toBe(
                'Your monthly AI token budget has been reached. Please try again next month.',
            )
            expect(table.ai.queryError.value).not.toContain('<img')
            expect(table.ai.queryBudgetExceeded.value).toEqual({
                scope: 'user_monthly',
                resetAt: '<img src=x onerror=alert(1)>',
                retryAfter: 600,
                formattedResetAt: null,
            })

            nextError = new TableHttpError({
                message: 'Budget reached.',
                status: 429,
                code: 'ai_token_budget_exceeded',
                budgetScope: null,
                resetAt: null,
                retryAfter: 120,
            })
            await table.ai.requestAiSummary()
            expect(table.ai.summaryError.value).toBe(
                'AI token budget has been reached. Please try again later.',
            )
            expect(table.ai.summaryBudgetExceeded.value).toEqual({
                scope: null,
                resetAt: null,
                retryAfter: 120,
                formattedResetAt: null,
            })

            nextError = new TableHttpError({
                message: 'Budget reached.',
                status: 429,
                code: 'ai_token_budget_exceeded',
                budgetScope: null,
                resetAt: '2026-12-10T00:00:00Z',
                retryAfter: 300,
            })
            await table.ai.requestAiImportAssist('imp_tok')
            expect(table.ai.importAssistError.value).toMatch(
                /^AI token budget has been reached\. Resets at Dec 9, 2026.*0?7:00 PM\.$/,
            )
            expect(table.ai.importAssistBudgetExceeded.value?.scope).toBeNull()
        })

        it('populates query, summary, and importAssist budget exceeded states independently and clears on transitions', async () => {
            const transport = createMockTransport()
            let queryMode: 'budget' | 'ok' | 'rate_limit' = 'budget'
            let summaryMode: 'budget' | 'ok' = 'budget'
            let importMode: 'budget' | 'ok' = 'budget'

            const okProposal: AiQueryProposalResponse = {
                proposal_id: 'p_ok',
                schema_hash: 'mock-schema-hash',
                patch: { search: 'acme' },
                validated_state: createAiTablePayload().state,
                applied_chips: [
                    { type: 'search', key: 'search', label: 'Search', value_label: 'acme' },
                ],
                explanation: 'Searching acme',
                confidence: 0.9,
                ambiguities: [],
                dropped_fields: [],
                cached: false,
            }
            const okSummary: AiSummaryResponse = {
                headline: 'Steady growth',
                bullets: ['All metrics normal'],
                anomalies: [],
                suggested_follow_ups: [],
                based_on_row_count: 10,
                included_row_sample: false,
                cached: false,
                generated_at: '2026-12-09T00:00:00Z',
            }
            const okImport: AiImportAssistResponse = {
                import_token: 'imp_1',
                suggestions: [],
                normalizations: [],
                unmapped_headers: [],
                warnings: [],
                cached: false,
            }

            const { client } = createStubHttpClient((req) => {
                if (req.url.endsWith('/ai/summarize')) {
                    if (summaryMode === 'budget') {
                        return Promise.reject(
                            new TableHttpError({
                                message: 'Summary budget reached.',
                                status: 429,
                                code: 'ai_token_budget_exceeded',
                                budgetScope: 'tenant_daily',
                                resetAt: '2026-12-10T00:00:00Z',
                                retryAfter: 1800,
                            }),
                        )
                    }
                    return Promise.resolve({ status: 200, headers: {}, data: okSummary })
                }

                if (req.url.endsWith('/ai/import-assist')) {
                    if (importMode === 'budget') {
                        return Promise.reject(
                            new TableHttpError({
                                message: 'Import budget reached.',
                                status: 429,
                                code: 'ai_token_budget_exceeded',
                                budgetScope: 'tenant_monthly',
                                resetAt: '2027-01-01T00:00:00Z',
                                retryAfter: 86400,
                            }),
                        )
                    }
                    return Promise.resolve({ status: 200, headers: {}, data: okImport })
                }

                if (queryMode === 'budget') {
                    return Promise.reject(
                        new TableHttpError({
                            message: 'Query budget reached.',
                            status: 429,
                            code: 'ai_token_budget_exceeded',
                            budgetScope: 'user_daily',
                            resetAt: '2026-12-10T00:00:00Z',
                            retryAfter: 900,
                        }),
                    )
                }
                if (queryMode === 'rate_limit') {
                    return Promise.reject(
                        new TableHttpError({
                            message: 'Too Many Requests',
                            status: 429,
                            code: 'ai_rate_limited',
                        }),
                    )
                }
                return Promise.resolve({ status: 200, headers: {}, data: okProposal })
            })

            const table = createScopedTable(createAiTablePayload(), {
                transport,
                httpClient: client,
                syncUrl: false,
            })

            await table.ai.submitAiQuery('acme')
            await table.ai.requestAiSummary()
            await table.ai.requestAiImportAssist('imp_1')

            expect(table.ai.queryBudgetExceeded.value?.scope).toBe('user_daily')
            expect(table.ai.summaryBudgetExceeded.value?.scope).toBe('tenant_daily')
            expect(table.ai.importAssistBudgetExceeded.value?.scope).toBe('tenant_monthly')

            // Clearing summary leaves query and importAssist intact
            table.ai.clearAiSummary()
            expect(table.ai.summaryBudgetExceeded.value).toBeNull()
            expect(table.ai.queryBudgetExceeded.value?.scope).toBe('user_daily')
            expect(table.ai.importAssistBudgetExceeded.value?.scope).toBe('tenant_monthly')

            // Existing 429 ai_rate_limited keeps *BudgetExceeded null and renders ai.rate_limited
            queryMode = 'rate_limit'
            await table.ai.submitAiQuery('acme')
            expect(table.ai.queryBudgetExceeded.value).toBeNull()
            expect(table.ai.queryError.value).toBe(
                'Too many AI requests. Please wait a moment and try again.',
            )

            // Re-trigger budget error then clear via discardAiProposal
            queryMode = 'budget'
            await table.ai.submitAiQuery('acme')
            expect(table.ai.queryBudgetExceeded.value?.scope).toBe('user_daily')
            table.ai.discardAiProposal()
            expect(table.ai.queryBudgetExceeded.value).toBeNull()

            // Successful requests clear budget exceeded states
            queryMode = 'ok'
            summaryMode = 'ok'
            importMode = 'ok'
            await table.ai.submitAiQuery('acme')
            expect(table.ai.queryBudgetExceeded.value).toBeNull()
            table.ai.applyAiProposal()
            expect(table.ai.queryBudgetExceeded.value).toBeNull()
            table.ai.undoLastAiQuery()
            expect(table.ai.queryBudgetExceeded.value).toBeNull()

            await table.ai.requestAiSummary()
            expect(table.ai.summaryBudgetExceeded.value).toBeNull()

            await table.ai.requestAiImportAssist('imp_1')
            expect(table.ai.importAssistBudgetExceeded.value).toBeNull()
        })

        it('respects TabulaPlugin translator and schema.i18n overrides for token budget messages', async () => {
            const transport = createMockTransport()
            const { client } = createStubHttpClient(() =>
                Promise.reject(
                    new TableHttpError({
                        message: 'Server UTC message',
                        status: 429,
                        code: 'ai_token_budget_exceeded',
                        budgetScope: 'tenant_daily',
                        resetAt: '2026-12-10T00:00:00Z',
                        retryAfter: 600,
                    }),
                ),
            )

            let table!: ReturnType<typeof useServerTable>
            const Harness = defineComponent({
                setup() {
                    table = useServerTable(createAiTablePayload(), {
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
                                t: (key: string, params?: Record<string, string | number>) =>
                                    key === 'ai.token_budget_exceeded_tenant_daily'
                                        ? `Quota exhausted until ${params?.['reset_at']}`
                                        : key,
                            },
                        ],
                    ],
                },
            })

            await table.ai.submitAiQuery('test')
            await flushPromises()
            expect(table.ai.queryError.value).toMatch(
                /^Quota exhausted until Dec 9, 2026.*0?7:00 PM$/,
            )
            wrapper.unmount()

            const schemaI18nTable = createScopedTable(
                createAiTablePayload({
                    schema: {
                        i18n: {
                            ai: {
                                token_budget_exceeded_tenant_daily:
                                    'Workspace cap reached; resets :reset_at',
                            },
                        },
                    },
                }),
                {
                    transport,
                    httpClient: client,
                    syncUrl: false,
                },
            )
            await schemaI18nTable.ai.submitAiQuery('test')
            expect(schemaI18nTable.ai.queryError.value).toMatch(
                /^Workspace cap reached; resets Dec 9, 2026.*0?7:00 PM$/,
            )
        })
    })
})
