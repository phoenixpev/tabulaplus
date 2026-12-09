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
import { DEMO_THEME_PRESETS, type TabulaCellRecord } from '@/types/demo'
import type { AiAssistantShowcaseTableCells } from '@/types/tabula'

type AiAssistantCells = TabulaCellRecord<AiAssistantShowcaseTableCells>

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
                ordered_at: '2026-12-01T10:00:00Z',
            },
        },
        id - 1,
    )
}

function makeAiPayload(
    options: {
        examplePrompts?: string[]
        omitAiSchema?: boolean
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
                  },
            capabilities: {
                ai_query: true,
                ai_summarize: true,
                ai_import_assist: true,
                imports: true,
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

function mountAiAssistantPage(payload = makeAiPayload()) {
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
})
