import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, nextTick } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import AiAssistantPage from '@/Pages/Demo/AiAssistant.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoAiObservabilitySummary,
    type DemoAiTokenUsageSummary,
    type DemoPersonaRole,
    type DemoSharedPageProps,
    type TabulaCellRecord,
} from '@/types/demo'
import type { AiAssistantShowcaseTableCells } from '@/types/tabula'

type AiAssistantCells = TabulaCellRecord<AiAssistantShowcaseTableCells>

const inertiaMocks = vi.hoisted(() => ({
    page: {
        url: '/demo/ai-assistant',
        props: {
            appName: 'Tabula Showcase',
            demoPersona: {
                role: 'admin' as DemoPersonaRole,
                name: 'Admin User',
                email: 'admin@tabula.test',
            },
        } as DemoSharedPageProps,
    },
}))

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        name: 'InertiaHeadStub',
        props: {
            title: {
                type: String,
                default: '',
            },
        },
        setup() {
            return () => null
        },
    }),
    usePage: () => inertiaMocks.page,
    router: {
        post: vi.fn(),
        get: vi.fn(),
        replace: vi.fn(),
        push: vi.fn(),
        reload: vi.fn(),
        on: vi.fn(() => vi.fn()),
    },
}))

function makeOrderRow(id: number): TableRow<AiAssistantCells> {
    return createTableRow<AiAssistantCells>(
        {
            _key: String(id),
            cells: {
                order_number: `ORD-2026-${String(id).padStart(4, '0')}`,
                customer_name: `Customer ${id}`,
                team_name: 'Core Platform',
                tax_id: '••-•••1234',
                status: 'pending',
                category: 'software',
                currency: 'USD',
                amount_cents: 65000,
                items_count: 3,
                notes: 'Priority review',
                ordered_at: '2026-12-01T10:00:00Z',
                unit_ticket_usd: '$216.67',
                margin_estimate: '$182.00',
            },
        },
        id - 1,
    )
}

function makeAiPayload(
    options: {
        examplePrompts?: string[]
        omitAiSchema?: boolean
        allExtensions?: boolean
    } = {},
): TableInitialPayload<AiAssistantCells> {
    return createTablePayload<AiAssistantCells>({
        schema: {
            name: 'ai_assistant_showcase',
            inertia_prop: 'aiAssistantTable',
            transport: 'tanstack-query',
            pagination_mode: 'offset',
            count_strategy: 'exact',
            per_page_options: [10, 25, 50],
            default_per_page: 10,
            command_palette: true,
            charts_enabled: true,
            ai: options.omitAiSchema
                ? null
                : {
                      query: true,
                      summarize: true,
                      import_assist: true,
                      max_prompt_length: 500,
                      merge_mode: 'merge',
                      example_prompts: options.examplePrompts ?? [
                          'Show pending USD orders over $500 sorted by amount descending',
                          'Completed software orders from last 30 days grouped by currency',
                      ],
                      allow_row_sample: false,
                      ...(options.allExtensions
                          ? {
                                column_visibility: true,
                                pin_rows: true,
                                actions: true,
                                bulk_actions: true,
                                batch_edits: true,
                                conditional_formatting: true,
                                saved_views: true,
                                formula_columns: true,
                                export_prefill: true,
                                schedule_prefill: true,
                                alert_prefill: true,
                                quick_create: true,
                                compare_rows: true,
                                view_navigation: true,
                                multi_turn: true,
                                outlier_investigation: true,
                                column_layout: true,
                                row_drill_down: {
                                    enabled: true,
                                    can_open_detail: true,
                                    link_bus_mode: 'enabled' as const,
                                    presentation: 'inline' as const,
                                    detail_tabs: [{ key: 'overview', label: 'Overview' }],
                                    sub_tables: [{ key: 'items', label: 'Items' }],
                                    linked_tables: [],
                                },
                                approval_triage: true,
                                diagnostics: true,
                                what_if_simulation: true,
                                copyable_brief: true,
                                prompt_library: {
                                    enabled: true,
                                    can_save: true,
                                    can_share: true,
                                    max_saved_prompts: 25,
                                    code_prompt_count: 2,
                                },
                                chart_composer: true,
                                multi_language: true,
                                voice_input: true,
                                intent_routing: true,
                                compound_proposals: true,
                                transient_highlights: true,
                                unit_grounding: true,
                                value_hints: true,
                                clarification_chips: true,
                                dry_run_preview: true,
                            }
                          : {}),
                  },
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_import_assist: true,
                imports: true,
                ...(options.allExtensions ? { ai_feedback: true } : {}),
            },
            imports: {
                formats: ['csv', 'xlsx'],
                max_rows: 1000,
                max_file_size_kb: 5120,
                columns: [
                    {
                        key: 'order_number',
                        label: 'Order Number',
                        required: true,
                        default: null,
                    },
                ],
            },
        },
        columns: [
            createColumnSchema({
                key: 'order_number',
                label: 'Order #',
                sortable: true,
                searchable: true,
            }),
            createColumnSchema({
                key: 'customer_name',
                label: 'Customer',
                sortable: true,
                searchable: true,
            }),
            createColumnSchema({
                key: 'tax_id',
                label: 'Customer Tax ID',
                sortable: false,
            }),
            createColumnSchema({
                key: 'status',
                label: 'Status',
                sortable: true,
            }),
            createColumnSchema({
                key: 'amount_cents',
                label: 'Amount',
                sortable: true,
            }),
        ],
        data: [makeOrderRow(1)],
        endpoints: {
            page: '/demo/ai-assistant',
            get: '/demo/ai-assistant/data',
            set: '/demo/ai-assistant/set',
            action: null,
            import: '/demo/ai-assistant/import',
            import_preview: '/demo/ai-assistant/import/preview',
            import_template: '/demo/ai-assistant/import/template',
            ai_query: '/demo/ai-assistant/ai/query',
            ai_summarize: '/demo/ai-assistant/ai/summarize',
            ai_import_assist: '/demo/ai-assistant/ai/import-assist',
        },
    })
}

function mountAiAssistantPage(
    payload = makeAiPayload(),
    aiTokenUsageSummary?: DemoAiTokenUsageSummary,
    aiObservabilitySummary?: DemoAiObservabilitySummary,
) {
    const queryClient = new QueryClient({
        defaultOptions: {
            queries: {
                staleTime: 30_000,
                retry: false,
                gcTime: Infinity,
                refetchOnWindowFocus: false,
            },
        },
    })

    return mount(AiAssistantPage, {
        props: {
            aiAssistantTable: payload,
            ...(aiTokenUsageSummary !== undefined ? { aiTokenUsageSummary } : {}),
            ...(aiObservabilitySummary !== undefined ? { aiObservabilitySummary } : {}),
            transport: createMockTransport<TableRow<AiAssistantCells>>(),
        },
        global: {
            plugins: [
                [VueQueryPlugin, { queryClient }],
                [TabulaPlugin, { themes: DEMO_THEME_PRESETS }],
            ],
        },
    })
}

describe('Demo/AiAssistant.vue', () => {
    const originalClipboard = Object.getOwnPropertyDescriptor(navigator, 'clipboard')

    beforeEach(() => {
        window.history.replaceState({}, '', '/demo/ai-assistant')
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        if (originalClipboard) {
            Object.defineProperty(navigator, 'clipboard', originalClipboard)
        } else {
            Reflect.deleteProperty(navigator, 'clipboard')
        }
    })

    it('renders AI toolbar actions, schema example prompts, sample CSV, and DataTable', async () => {
        const wrapper = mountAiAssistantPage()
        await flushPromises()

        try {
            expect(wrapper.text()).toContain('AI Assistant Showcase')
            expect(wrapper.find('[data-tabula-table="ai_assistant_showcase"]').exists()).toBe(true)
            expect(wrapper.get('[data-tabula-ai-query-trigger]').text()).toContain('Ask AI')
            expect(wrapper.get('[data-tabula-ai-summarize-trigger]').text()).toContain('Summarize')
            expect(wrapper.find('[data-tabula-command-palette-trigger]').exists()).toBe(true)
            expect(wrapper.find('[data-tabula-import-trigger]').exists()).toBe(true)

            const promptsSection = wrapper.get('[data-testid="ai-example-prompts"]')
            expect(promptsSection.text()).toContain(
                'Show pending USD orders over $500 sorted by amount descending',
            )
            expect(promptsSection.text()).toContain(
                'Completed software orders from last 30 days grouped by currency',
            )

            const sampleCsv = wrapper.get('[data-testid="ai-import-sample-csv"]').text()
            expect(sampleCsv).toContain(
                'ord_num,cust_name,cust_email,cat,state,qty,amt_cents,curr,notes',
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('falls back to default showcase prompts when schema.ai is omitted', async () => {
        const wrapper = mountAiAssistantPage(makeAiPayload({ omitAiSchema: true }))
        await flushPromises()

        try {
            const promptsSection = wrapper.get('[data-testid="ai-example-prompts"]')
            expect(promptsSection.findAll('li')).toHaveLength(4)
            expect(promptsSection.text()).toContain(
                'Highlight pending orders over $3,000 with an amber badge',
            )
            expect(promptsSection.text()).toContain(
                'Group all orders by status and sort by amount descending',
            )
        } finally {
            wrapper.unmount()
        }
    })

    it('copies example prompts and sample CSV, resets labels after timer, and clears timers on unmount', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        vi.useFakeTimers()

        const wrapper = mountAiAssistantPage()
        await flushPromises()

        const promptBtn = wrapper.get('[data-testid="copy-example-prompt-0"]')
        expect(promptBtn.text()).toBe('Copy')

        await promptBtn.trigger('click')
        await flushPromises()

        expect(writeText).toHaveBeenCalledWith(
            'Show pending USD orders over $500 sorted by amount descending',
        )
        expect(promptBtn.text()).toBe('Copied')

        vi.advanceTimersByTime(1800)
        await nextTick()
        expect(promptBtn.text()).toBe('Copy')

        const csvBtn = wrapper.get('[data-testid="copy-sample-csv"]')
        expect(csvBtn.text()).toBe('Copy CSV')

        await csvBtn.trigger('click')
        await flushPromises()

        expect(writeText).toHaveBeenCalledWith(
            expect.stringContaining('ord_num,cust_name,cust_email,cat,state,qty,amt_cents,curr,notes'),
        )
        expect(csvBtn.text()).toBe('Copied CSV')

        // Trigger prompt copy again and unmount before timer fires to assert clean onScopeDispose cleanup
        await promptBtn.trigger('click')
        await flushPromises()
        expect(vi.getTimerCount()).toBeGreaterThan(0)

        wrapper.unmount()
        expect(vi.getTimerCount()).toBe(0)
    })

    it('handles missing clipboard API and triggers sample CSV Blob download cleanly', async () => {
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: undefined,
        })

        const createObjectURL = vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock-csv')
        const revokeObjectURL = vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {})
        const anchorClick = vi
            .spyOn(HTMLAnchorElement.prototype, 'click')
            .mockImplementation(() => {})

        const wrapper = mountAiAssistantPage()
        await flushPromises()

        try {
            await wrapper.get('[data-testid="copy-example-prompt-0"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="ai-helper-notice"]').text()).toContain(
                'Clipboard API is unavailable',
            )

            await wrapper.get('[data-testid="download-sample-csv"]').trigger('click')
            expect(wrapper.find('[data-testid="ai-helper-notice"]').exists()).toBe(false)
            expect(createObjectURL).toHaveBeenCalledTimes(1)
            const blobArg = createObjectURL.mock.calls[0]?.[0]
            expect(blobArg).toBeInstanceOf(Blob)
            expect(anchorClick).toHaveBeenCalledTimes(1)
            expect(revokeObjectURL).toHaveBeenCalledWith('blob:mock-csv')
        } finally {
            wrapper.unmount()
        }
    })

    it('renders 29 AI capabilities explorer, live token budget metering, model tier observability panel, RTL/voice guide, and cleans up capability/locale timers', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined)
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        vi.useFakeTimers()

        const tokenUsage: DemoAiTokenUsageSummary = {
            enabled: true,
            tenant_scope: 'team:1',
            user_daily_limit: 250000,
            user_daily_used: 14250,
            tenant_daily_limit: 1000000,
            tenant_daily_used: 38900,
            request_count: 24,
            warning_threshold_percent: 80,
        }

        const observabilitySummary: DemoAiObservabilitySummary = {
            telemetry_enabled: true,
            feedback_enabled: true,
            model_tiers: {
                query: 'routing',
                summarize: 'fast',
                what_if_simulation: 'reasoning',
            },
            eval_command: 'php artisan tabula:ai-eval',
            eval_dataset_path: 'tabula/ai-evals/golden.json',
            eval_cases_count: 14,
        }

        const wrapper = mountAiAssistantPage(
            makeAiPayload({ allExtensions: true }),
            tokenUsage,
            observabilitySummary,
        )
        await flushPromises()

        try {
            const budgetPanel = wrapper.get('[data-testid="ai-token-budget-panel"]')
            expect(budgetPanel.text()).toContain('team:1')
            expect(budgetPanel.text()).toContain('14,250 / 250,000')
            expect(budgetPanel.text()).toContain('38,900 / 1,000,000')
            expect(budgetPanel.text()).toContain('24')

            const modelTierPanel = wrapper.get('[data-testid="ai-model-tier-panel"]')
            expect(modelTierPanel.get('[data-testid="ai-telemetry-status"]').text()).toContain('Enabled')
            expect(modelTierPanel.get('[data-testid="ai-feedback-status"]').text()).toContain('Enabled')
            expect(modelTierPanel.findAll('[data-testid="ai-model-tier-badge"]')).toHaveLength(3)
            expect(modelTierPanel.text()).toContain('query')
            expect(modelTierPanel.text()).toContain('routing')
            expect(modelTierPanel.text()).toContain('php artisan tabula:ai-eval')
            expect(modelTierPanel.text()).toContain('tabula/ai-evals/golden.json')
            expect(modelTierPanel.get('[data-testid="ai-eval-cases-count"]').text()).toContain('14 cases')

            const matrix = wrapper.get('[data-testid="ai-capability-matrix"]')
            expect(matrix.findAll('[data-ai-capability]')).toHaveLength(29)
            expect(matrix.text()).toContain('29 of 29 extensions active')

            await matrix.get('button[data-ai-cap-group="insights"]').trigger('click')
            expect(matrix.findAll('[data-ai-capability]')).toHaveLength(7)
            expect(matrix.find('[data-ai-capability="FEAT-29"]').exists()).toBe(true)
            expect(matrix.find('[data-ai-capability="FEAT-44"]').exists()).toBe(true)
            expect(matrix.find('[data-ai-capability="FEAT-46"]').exists()).toBe(true)

            const copyWhatIf = matrix.get('[data-testid="copy-capability-prompt-FEAT-29"]')
            await copyWhatIf.trigger('click')
            await flushPromises()
            expect(copyWhatIf.text()).toBe('Copied')

            const localeGuide = wrapper.get('[data-testid="ai-multilang-voice-guide"]')
            expect(localeGuide.text()).toContain('اعرض الطلبات المعلقة')
            expect(localeGuide.text()).toContain('FEAT-34')

            const localePromptAttrs = localeGuide.findAll('p[lang]').map((el) => ({
                lang: el.attributes('lang'),
                dir: el.attributes('dir'),
            }))
            expect(localePromptAttrs).toEqual([
                { lang: 'ar', dir: 'rtl' },
                { lang: 'es', dir: 'ltr' },
                { lang: 'fr', dir: 'ltr' },
                { lang: 'de', dir: 'ltr' },
            ])

            await matrix.get('button[data-ai-cap-group="experience"]').trigger('click')
            const feat33Arabic = matrix.get('[data-ai-capability="FEAT-33"] span[lang="ar"]')
            expect(feat33Arabic.attributes('dir')).toBe('rtl')
            expect(feat33Arabic.text()).toContain('اعرض الطلبات المعلقة')
            expect(matrix.find('[data-ai-capability="FEAT-31"] span[lang]').exists()).toBe(false)

            await localeGuide.get('button[data-copy-locale="ar"]').trigger('click')
            await flushPromises()
            expect(writeText).toHaveBeenCalledWith(expect.stringContaining('اعرض الطلبات المعلقة'))
        } finally {
            wrapper.unmount()
            expect(vi.getTimerCount()).toBe(0)
        }
    })

    it('handles token budget threshold warnings, >100% clamping, zero-limit safety, and omitted summary', async () => {
        const highUsage: DemoAiTokenUsageSummary = {
            enabled: true,
            tenant_scope: 'team:2',
            user_daily_limit: 0,
            user_daily_used: 500,
            tenant_daily_limit: 1000,
            tenant_daily_used: 1400,
            request_count: 99,
            warning_threshold_percent: 75,
        }

        const highWrapper = mountAiAssistantPage(makeAiPayload({ allExtensions: true }), highUsage)
        await flushPromises()

        try {
            const panel = highWrapper.get('[data-testid="ai-token-budget-panel"]')
            expect(panel.html()).toContain('bg-amber-50')
            expect(panel.text()).toContain('Warning threshold: 75%')
            expect(panel.text()).toContain('500 / 0 (0%)')
            expect(panel.text()).toContain('1,400 / 1,000 (100%)')
            expect(panel.html()).not.toContain('NaN%')
            expect(panel.html()).not.toContain('Infinity%')
        } finally {
            highWrapper.unmount()
        }

        // Omitting aiTokenUsageSummary hides panel and marks FEAT-35 inactive (28 of 29)
        const noBudgetWrapper = mountAiAssistantPage(makeAiPayload({ allExtensions: true }))
        await flushPromises()
        try {
            expect(noBudgetWrapper.find('[data-testid="ai-token-budget-panel"]').exists()).toBe(false)
            expect(noBudgetWrapper.find('[data-testid="ai-model-tier-panel"]').exists()).toBe(false)
            expect(noBudgetWrapper.get('[data-testid="ai-capability-matrix"]').text()).toContain(
                '28 of 29 extensions active',
            )
            expect(
                noBudgetWrapper.get('[data-ai-capability="FEAT-35"]').text(),
            ).toContain('Schema Off')
        } finally {
            noBudgetWrapper.unmount()
        }
    })

    it('partitions all 29 AI extensions across 5 groups, displays Manager+/Sign-In/Schema Off badges, detects SpeechRecognition, and catches clipboard rejection', async () => {
        const writeText = vi.fn().mockRejectedValue(new Error('Clipboard blocked by policy'))
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        vi.stubGlobal('SpeechRecognition', function MockSpeechRecognition() {})
        vi.useFakeTimers()

        const payload = makeAiPayload({ allExtensions: true })
        if (payload.schema.ai) {
            payload.schema.ai.actions = false
            payload.schema.ai.bulk_actions = false
            payload.schema.ai.saved_views = false
            payload.schema.ai.column_visibility = false
        }

        const tokenUsage: DemoAiTokenUsageSummary = {
            enabled: true,
            tenant_scope: 'team:1',
            user_daily_limit: 250000,
            user_daily_used: 1000,
            tenant_daily_limit: 1000000,
            tenant_daily_used: 1000,
            request_count: 1,
            warning_threshold_percent: 80,
        }

        const wrapper = mountAiAssistantPage(payload, tokenUsage)
        await flushPromises()

        try {
            const matrix = wrapper.get('[data-testid="ai-capability-matrix"]')
            const seenCodes = new Set<string>()
            for (const group of ['layout', 'mutations', 'authoring', 'insights', 'experience'] as const) {
                await matrix.get(`button[data-ai-cap-group="${group}"]`).trigger('click')
                const cards = matrix.findAll('[data-ai-capability]')
                expect(cards.length).toBeGreaterThan(0)
                for (const card of cards) {
                    const code = card.attributes('data-ai-capability')
                    if (code) {
                        seenCodes.add(code)
                    }
                }
            }
            expect(seenCodes.size).toBe(29)

            await matrix.get('button[data-ai-cap-group="all"]').trigger('click')
            expect(matrix.get('[data-ai-capability="FEAT-14"]').text()).toContain('Manager+')
            expect(matrix.get('[data-ai-capability="FEAT-17"]').text()).toContain('Sign-In')
            expect(matrix.get('[data-ai-capability="FEAT-12"]').text()).toContain('Schema Off')

            expect(wrapper.get('[data-testid="ai-multilang-voice-guide"]').text()).toContain(
                'Supported in this browser',
            )

            await wrapper.get('[data-testid="copy-example-prompt-0"]').trigger('click')
            await flushPromises()
            expect(wrapper.get('[data-testid="ai-helper-notice"]').text()).toContain(
                'Clipboard write permission was denied.',
            )
        } finally {
            vi.unstubAllGlobals()
            wrapper.unmount()
            expect(vi.getTimerCount()).toBe(0)
        }
    })
})
