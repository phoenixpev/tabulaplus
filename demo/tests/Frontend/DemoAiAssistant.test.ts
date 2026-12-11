import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { TabulaPlugin, type TableInitialPayload, type TableRow } from '@tabula'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import AiAssistantPage from '@/Pages/Demo/AiAssistant.vue'
import AiObservabilityPage from '@/Pages/Demo/AiObservability.vue'
import {
    DEMO_THEME_PRESETS,
    type DemoAiCapabilityConfig,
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
    Link: defineComponent({
        name: 'InertiaLinkStub',
        props: {
            href: {
                type: String,
                required: true,
            },
        },
        setup(props, { slots }) {
            return () => h('a', { href: props.href }, slots.default?.())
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
            expect(wrapper.text()).toContain('AI Assistant')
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
            expect(promptsSection.findAll('li')).toHaveLength(3)
            expect(promptsSection.text()).toContain(
                'Show high-value processing software orders above $500 sorted by amount descending',
            )
            expect(promptsSection.text()).toContain(
                'Group pending electronics orders by category and highlight orders over $1,000',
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
                'Clipboard API unavailable',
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

    it('renders AI token budgets, model tiers, searchable capabilities explorer, and RTL/voice guide on AiObservability.vue', async () => {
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

        const aiPayload = makeAiPayload({ allExtensions: true })
        const aiCapabilityConfig: DemoAiCapabilityConfig = {
            ai: aiPayload.schema.ai ?? null,
            capabilities: aiPayload.schema.capabilities,
        }

        const wrapper = mount(AiObservabilityPage, {
            props: {
                aiTokenUsageSummary: tokenUsage,
                aiObservabilitySummary: observabilitySummary,
                aiCapabilityConfig,
            },
        })
        await flushPromises()

        try {
            const budgetPanel = wrapper.get('[data-testid="ai-token-budget-panel"]')
            expect(budgetPanel.text()).toContain('team:1')
            expect(budgetPanel.text()).toContain('14250 / 250000')
            expect(budgetPanel.text()).toContain('38900 / 1000000')
            expect(budgetPanel.text()).toContain('24 reqs')

            const modelTierPanel = wrapper.get('[data-testid="ai-model-tier-panel"]')
            expect(modelTierPanel.get('[data-testid="ai-telemetry-status"]').text()).toContain('Enabled')
            expect(modelTierPanel.get('[data-testid="ai-feedback-status"]').text()).toContain('Enabled')
            expect(modelTierPanel.findAll('[data-testid="ai-model-tier-badge"]')).toHaveLength(3)
            expect(modelTierPanel.text()).toContain('query')
            expect(modelTierPanel.text()).toContain('routing')
            expect(modelTierPanel.text()).toContain('php artisan tabula:ai-eval')
            expect(modelTierPanel.text()).toContain('tabula/ai-evals/golden.json')
            expect(modelTierPanel.text()).toContain('14 cases')

            const explorer = wrapper.get('[data-testid="ai-capabilities-explorer"]')
            expect(explorer.findAll('[data-ai-capability]')).toHaveLength(29)

            await explorer.get('button[data-capability-group="insights"]').trigger('click')
            expect(explorer.findAll('[data-ai-capability]')).toHaveLength(8)
            expect(explorer.find('[data-ai-capability="FEAT-29"]').exists()).toBe(true)
            expect(explorer.find('[data-ai-capability="FEAT-48"]').exists()).toBe(true)

            const searchInput = explorer.get('input[type="search"]')
            await explorer.get('button[data-capability-group="all"]').trigger('click')
            await searchInput.setValue('FEAT-48')
            expect(explorer.findAll('[data-ai-capability]')).toHaveLength(1)
            expect(explorer.find('[data-ai-capability="FEAT-48"]').exists()).toBe(true)

            const localeGuide = wrapper.get('[data-testid="ai-multilang-voice-guide"]')
            expect(localeGuide.text()).toContain('FEAT-33')
            expect(localeGuide.text()).toContain('FEAT-34')
        } finally {
            wrapper.unmount()
        }
    })
})
