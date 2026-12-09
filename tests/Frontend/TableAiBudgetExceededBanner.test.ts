import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, effectScope, h, type EffectScope } from 'vue'
import TableAiAssistantBar from '../../resources/js/components/TableAiAssistantBar.vue'
import TableAiImportSuggestions from '../../resources/js/components/TableAiImportSuggestions.vue'
import TableAiSummaryDrawer from '../../resources/js/components/TableAiSummaryDrawer.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { TabulaPlugin } from '../../resources/js/plugin'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
} from '../../resources/js/testing'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiImportAssistResponse,
    AiQueryProposalResponse,
    AiSummaryResponse,
    ImportPreviewResponse,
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
            name: 'orders_ai',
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
                max_prompt_length: 200,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            imports: overrides?.schema?.imports ?? {
                formats: ['csv'],
                max_rows: 100,
                max_file_size_kb: 1024,
                columns: [
                    { key: 'email', label: 'Email', required: true, default: null },
                    { key: 'total', label: 'Total', required: false, default: null },
                ],
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', sortable: true }),
        ],
    })
}

const CustomClockIcon = defineComponent({
    name: 'CustomClockIcon',
    setup() {
        return () => h('svg', { 'data-custom-clock-icon': 'true', 'aria-hidden': 'true' })
    },
})

function assertNoExcludedAiControls(html: string, root: { findAll: (selector: string) => unknown[] }) {
    expect(root.findAll('select')).toHaveLength(0)
    expect(html.toLowerCase()).not.toContain('thinking_budget')
    expect(html.toLowerCase()).not.toContain('prompt_tokens')
    expect(html.toLowerCase()).not.toContain('completion_tokens')
    expect(html.toLowerCase()).not.toContain('billable_tokens')
    expect(html.toLowerCase()).not.toContain('token_usage')
}

describe('FEAT-35 AI Budget Exceeded Banners & Exclusion Invariants', () => {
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
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
    })

    afterEach(() => {
        document.body.innerHTML = ''
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
    })

    it('renders accessible role="alert" + data-tabula-ai-budget-exceeded banner with clock icon in TableAiAssistantBar', async () => {
        const transport = createMockTransport()
        let nextMode: 'budget' | 'unknown_scope' | 'driver_err' | 'ok' = 'budget'
        const xssDetail = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'

        const okProposal: AiQueryProposalResponse = {
            proposal_id: 'p_ok',
            schema_hash: 'mock-schema-hash',
            patch: { search: 'acme' },
            validated_state: createAiTablePayload().state,
            applied_chips: [
                { type: 'search', key: 'search', label: 'Search', value_label: 'acme' },
            ],
            explanation: 'Filtered to acme',
            confidence: 0.92,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => {
            if (nextMode === 'budget') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Server UTC message',
                        status: 429,
                        code: 'ai_token_budget_exceeded',
                        budgetScope: 'tenant_monthly',
                        resetAt: '2026-12-10T00:00:00Z',
                        retryAfter: 3600,
                        detail: xssDetail,
                    }),
                )
            }
            if (nextMode === 'unknown_scope') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Server UTC message',
                        status: 429,
                        code: 'ai_token_budget_exceeded',
                        budgetScope: null,
                        resetAt: null,
                        retryAfter: 60,
                    }),
                )
            }
            if (nextMode === 'driver_err') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Upstream 502 error',
                        status: 502,
                        code: 'ai_driver_error',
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

        const wrapper = mount(TableAiAssistantBar, {
            props: { table, open: true },
            global: {
                plugins: [[TabulaPlugin, { icons: { clock: CustomClockIcon } }]],
            },
            attachTo: document.body,
        })

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('paid orders')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        const alertEl = wrapper.find('[data-tabula-ai-error]')
        expect(alertEl.exists()).toBe(true)
        expect(alertEl.attributes('role')).toBe('alert')
        expect(alertEl.attributes('data-tabula-ai-budget-exceeded')).toBe('tenant_monthly')
        expect(alertEl.classes()).toContain('border-amber-300')
        expect(alertEl.classes()).toContain('bg-amber-50/90')
        expect(alertEl.classes()).toContain('text-amber-950')
        expect(alertEl.find('[data-custom-clock-icon="true"]').exists()).toBe(true)
        expect(alertEl.text()).toContain(
            "Your workspace's monthly AI token budget has been reached. Resets at",
        )
        expect(alertEl.text()).toMatch(/Dec 9, 2026.*0?7:00 PM/)
        expect(wrapper.find('[aria-live="polite"]').text()).toMatch(/Dec 9, 2026.*0?7:00 PM/)

        // XSS detail is escaped as text, never injected as HTML
        expect(wrapper.find('[data-tabula-ai-error-detail]').text()).toBe(xssDetail)
        expect(alertEl.findAll('img')).toHaveLength(0)
        expect(alertEl.findAll('script')).toHaveLength(0)

        // Unknown scope falls back to data-tabula-ai-budget-exceeded="unknown"
        nextMode = 'unknown_scope'
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(
            wrapper.find('[data-tabula-ai-error]').attributes('data-tabula-ai-budget-exceeded'),
        ).toBe('unknown')

        // Normal non-budget error omits data-tabula-ai-budget-exceeded and keeps rose styling
        nextMode = 'driver_err'
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        const nonBudgetAlert = wrapper.find('[data-tabula-ai-error]')
        expect(nonBudgetAlert.attributes('data-tabula-ai-budget-exceeded')).toBeUndefined()
        expect(nonBudgetAlert.classes()).toContain('border-rose-200')
        expect(nonBudgetAlert.find('[data-custom-clock-icon="true"]').exists()).toBe(false)

        // Normal 200 OK response renders zero excluded controls or token-usage badges
        nextMode = 'ok'
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-error]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-proposal]').exists()).toBe(true)
        assertNoExcludedAiControls(wrapper.html(), wrapper)

        wrapper.unmount()

        // Also verifies default built-in clock icon renders when no custom icon override is registered
        nextMode = 'budget'
        const defaultTable = createScopedTable(createAiTablePayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        const defaultWrapper = mount(TableAiAssistantBar, {
            props: { table: defaultTable, open: true },
            attachTo: document.body,
        })
        await defaultWrapper.find('[data-tabula-ai-prompt-input]').setValue('paid orders')
        await defaultWrapper.find('form').trigger('submit')
        await flushPromises()
        const defaultAlert = defaultWrapper.find('[data-tabula-ai-error]')
        expect(defaultAlert.attributes('data-tabula-ai-budget-exceeded')).toBe('tenant_monthly')
        expect(defaultAlert.find('svg[aria-hidden="true"]').exists()).toBe(true)
        defaultWrapper.unmount()
    })

    it('renders accessible role="alert" + data-tabula-ai-budget-exceeded banner in TableAiSummaryDrawer and omits badges on 200 OK', async () => {
        const transport = createMockTransport()
        let nextMode: 'budget' | 'ok' = 'budget'

        const okSummary: AiSummaryResponse = {
            headline: 'Pipeline up 12%',
            bullets: ['Enterprise leads volume'],
            anomalies: [],
            suggested_follow_ups: ['Filter enterprise'],
            based_on_row_count: 15,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-12-09T00:00:00Z',
        }

        const { client } = createStubHttpClient(() => {
            if (nextMode === 'budget') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Server UTC message',
                        status: 429,
                        code: 'ai_token_budget_exceeded',
                        budgetScope: 'tenant_monthly',
                        resetAt: '2026-12-10T00:00:00Z',
                        retryAfter: 7200,
                    }),
                )
            }
            return Promise.resolve({ status: 200, headers: {}, data: okSummary })
        })

        const table = createScopedTable(createAiTablePayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const wrapper = mount(TableAiSummaryDrawer, {
            props: { table, open: true },
            global: {
                plugins: [[TabulaPlugin, { icons: { clock: CustomClockIcon } }]],
            },
            attachTo: document.body,
        })
        await flushPromises()

        const alertEl = wrapper.find('[data-tabula-ai-summary-error]')
        expect(alertEl.exists()).toBe(true)
        expect(alertEl.attributes('role')).toBe('alert')
        expect(alertEl.attributes('data-tabula-ai-budget-exceeded')).toBe('tenant_monthly')
        expect(alertEl.classes()).toContain('border-amber-300')
        expect(alertEl.classes()).toContain('bg-amber-50/90')
        expect(alertEl.classes()).toContain('text-amber-950')
        expect(alertEl.find('[data-custom-clock-icon="true"]').exists()).toBe(true)
        expect(alertEl.text()).toContain(
            "Your workspace's monthly AI token budget has been reached. Resets at",
        )
        expect(alertEl.text()).toMatch(/Dec 9, 2026.*0?7:00 PM/)

        // Regenerate with 200 OK clears alert and renders zero token-usage badges or model controls
        nextMode = 'ok'
        await wrapper.find('[data-tabula-ai-summary-regenerate]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-summary-error]').exists()).toBe(false)
        expect(wrapper.text()).toContain('Pipeline up 12%')
        assertNoExcludedAiControls(wrapper.html(), wrapper)

        wrapper.unmount()
    })

    it('renders accessible role="alert" + data-tabula-ai-budget-exceeded banner in TableAiImportSuggestions and omits badges on 200 OK', async () => {
        const transport = createMockTransport()
        const preview: ImportPreviewResponse = {
            import_token: 'imp_tok_budget',
            headers: ['Email', 'Total'],
            detected_mapping: {},
            detected_encoding: 'UTF-8',
            detected_delimiter: ',',
            total_rows: 1,
            valid_rows: 1,
            invalid_rows: 0,
            sample_rows: [],
            errors: [],
        }
        transport.enqueueImportPreviewResponse(preview)

        let nextMode: 'budget' | 'ok' = 'budget'
        const okImport: AiImportAssistResponse = {
            import_token: 'imp_tok_budget',
            suggestions: [
                {
                    column_key: 'email',
                    suggested_header: 'Email',
                    confidence: 0.96,
                    reason: 'Exact header match',
                    source: 'ai',
                },
            ],
            normalizations: [],
            unmapped_headers: [],
            warnings: [],
            cached: false,
        }

        const { client } = createStubHttpClient(() => {
            if (nextMode === 'budget') {
                return Promise.reject(
                    new TableHttpError({
                        message: 'Server UTC message',
                        status: 429,
                        code: 'ai_token_budget_exceeded',
                        budgetScope: 'user_daily',
                        resetAt: '2026-12-10T00:00:00Z',
                        retryAfter: 1200,
                    }),
                )
            }
            return Promise.resolve({ status: 200, headers: {}, data: okImport })
        })

        const table = createScopedTable(createAiTablePayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })

        const file = new File(['Email,Total\na@b.com,10'], 'orders.csv', { type: 'text/csv' })
        await table.uploadImportPreview(file)

        const wrapper = mount(TableAiImportSuggestions, {
            props: { table },
            global: {
                plugins: [[TabulaPlugin, { icons: { clock: CustomClockIcon } }]],
            },
            attachTo: document.body,
        })

        await wrapper.find('[data-tabula-ai-import-assist-trigger]').trigger('click')
        await flushPromises()

        const alertEl = wrapper.find('[data-tabula-ai-import-error]')
        expect(alertEl.exists()).toBe(true)
        expect(alertEl.attributes('role')).toBe('alert')
        expect(alertEl.attributes('data-tabula-ai-budget-exceeded')).toBe('user_daily')
        expect(alertEl.classes()).toContain('border-amber-300')
        expect(alertEl.classes()).toContain('bg-amber-50/90')
        expect(alertEl.classes()).toContain('text-amber-950')
        expect(alertEl.find('[data-custom-clock-icon="true"]').exists()).toBe(true)
        expect(alertEl.text()).toContain(
            'Your daily AI token budget has been reached. Resets at',
        )
        expect(alertEl.text()).toMatch(/Dec 9, 2026.*0?7:00 PM/)

        // Subsequent 200 OK clears alert and renders zero token-usage badges or model controls
        nextMode = 'ok'
        await wrapper.find('[data-tabula-ai-import-assist-trigger]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-import-error]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-import-confidence]').text()).toBe('96%')
        assertNoExcludedAiControls(wrapper.html(), wrapper)

        wrapper.unmount()
    })
})
