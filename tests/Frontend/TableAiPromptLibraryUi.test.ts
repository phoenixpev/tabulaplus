import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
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
import tabula from '../../resources/js/vite-plugin.mjs'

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

function makeCodeTemplate(
    overrides: Partial<AiPromptTemplateSchema> = {},
): AiPromptTemplateSchema {
    return {
        id: 'code:orders_by_status_customer',
        title: 'Orders by Status & Customer',
        description: 'Filter orders above threshold.',
        category: 'Sales',
        target: 'query',
        template: 'Show {status} orders for {customer} over {amount} since {since}',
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
                key: 'customer',
                label: 'Customer',
                type: 'string',
                required: true,
                placeholder: 'Acme Corp',
                min_length: 1,
                max_length: 80,
            },
            {
                key: 'amount',
                label: 'Minimum Total',
                type: 'number',
                required: true,
                default: 5000,
                min: 0,
                max: 1000000,
            },
            {
                key: 'since',
                label: 'Start Date',
                type: 'date',
                required: false,
                min: '2026-01-01',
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

function createLibraryEnabledPayload(
    overrides?: Parameters<typeof createTablePayload>[0],
) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_prompts',
            command_palette: true,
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
                max_prompt_length: 200,
                merge_mode: 'merge',
                example_prompts: ['Static example prompt'],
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
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'id', label: 'ID', sortable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'total', label: 'Total', sortable: true }),
        ],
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
        rows: overrides?.rows ?? [
            createTableRow({ _key: '1', cells: { id: 1, customer: 'Acme Corp', total: 15000 } }),
        ],
    })
}

describe('AI Prompt Library Vue UI & Bundle Isolation', () => {
    const tempDirs: string[] = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('keeps TableAiAssistantBar, TableAiPromptLibraryPopover, TableAiPromptParamForm, and aiPromptTemplates.ts out of the core entry chunk (0 KB unused impact)', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-pl-vite-'))
        tempDirs.push(projectRoot)
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')

        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )
        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(
            entryPath,
            `import { DataTable } from '@tabula'\nexport { DataTable }\n`,
            'utf8',
        )

        const result = await build({
            root: projectRoot,
            logLevel: 'silent',
            plugins: [tabula({ hasTanStackQuery: false }), vue()],
            build: {
                write: false,
                minify: true,
                rollupOptions: { input: entryPath },
            },
        })
        const rawOutputs = Array.isArray(result) ? result : [result]
        const chunks = rawOutputs
            .flatMap((item) => ('output' in item ? item.output : []))
            .filter(
                (chunk): chunk is Extract<typeof chunk, { type: 'chunk' }> =>
                    chunk.type === 'chunk',
            )

        const entryChunk = chunks.find((c) => c.isEntry)
        expect(entryChunk).toBeDefined()
        const entryModules = entryChunk?.moduleIds ?? []
        const asyncModules = chunks.filter((c) => !c.isEntry).flatMap((c) => c.moduleIds)

        for (const excluded of [
            'TableAiAssistantBar.vue',
            'TableAiPromptLibraryPopover.vue',
            'TableAiPromptParamForm.vue',
            'aiPromptTemplates.ts',
        ]) {
            expect(entryModules.some((id) => id.endsWith(`/${excluded}`))).toBe(false)
            expect(asyncModules.some((id) => id.endsWith(`/${excluded}`))).toBe(true)
        }
    }, 30_000)

    it('hides prompt library controls when disabled while keeping regular AI query working', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))
        const payload = createLibraryEnabledPayload({
            schema: {
                capabilities: { ai_query: true, ai_prompt_library: false },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: ['Static prompt'],
                    allow_row_sample: false,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-prompts-toolbar-trigger]').exists()).toBe(false)
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-prompts-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-pinned-prompt]').exists()).toBe(false)
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('paid orders')
        expect(wrapper.find('[data-tabula-ai-save-prompt-trigger]').exists()).toBe(false)
        expect(calls).toHaveLength(0)

        wrapper.unmount()
    })

    it('renders pinned pills, validates & submits inline param form, supports Edit as text, and enforces Escape precedence', async () => {
        const transport = createMockTransport()
        const codeTpl = makeCodeTemplate()
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'prop_param_1',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'unpaid' } },
            validated_state: createLibraryEnabledPayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
            ],
            explanation: 'Showing unpaid Acme orders over 10000.',
            confidence: 0.93,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET' && req.url.endsWith('/ai/prompts')) {
                const list: AiPromptLibraryListResponse = {
                    prompts: [codeTpl],
                    can_save: true,
                    can_share: true,
                    max_saved_prompts: 25,
                    owned_count: 0,
                }
                return { status: 200, headers: {}, data: list }
            }
            return { status: 200, headers: {}, data: proposal }
        })

        const payload = createLibraryEnabledPayload()
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const queryTrigger = wrapper.find('[data-tabula-ai-query-trigger]')
        await queryTrigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Pinned quick-pick pill renders ahead of example prompts
        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        const pinnedBtn = wrapper.find(`[data-tabula-ai-pinned-prompt="${codeTpl.id}"]`)
        expect(pinnedBtn.exists()).toBe(true)
        expect(pinnedBtn.text()).toBe(codeTpl.title)
        const pillHtml = bar.html()
        expect(pillHtml.indexOf('data-tabula-ai-pinned-prompt')).toBeLessThan(
            pillHtml.indexOf('data-tabula-ai-example-prompt'),
        )

        // Clicking pinned pill opens inline param form
        await pinnedBtn.trigger('click')
        await flushPromises()

        const form = wrapper.find(`[data-tabula-ai-template-form="${codeTpl.id}"]`)
        expect(form.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-template-input="status"]').element.tagName).toBe('SELECT')
        expect(wrapper.find('[data-tabula-ai-template-input="customer"]').attributes('type')).toBe('text')
        expect(wrapper.find('[data-tabula-ai-template-input="amount"]').attributes('type')).toBe('number')
        expect(wrapper.find('[data-tabula-ai-template-input="since"]').attributes('type')).toBe('date')

        // Out-of-range number & date disable Run and display role="alert"
        await wrapper.find('[data-tabula-ai-template-input="customer"]').setValue('Acme Corp')
        await wrapper.find('[data-tabula-ai-template-input="amount"]').setValue('-5')
        await wrapper.find('[data-tabula-ai-template-input="since"]').setValue('2025-12-31')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-template-run]').attributes('disabled')).toBeDefined()
        expect(wrapper.find('[data-tabula-ai-template-error="amount"]').attributes('role')).toBe('alert')
        expect(wrapper.find('[data-tabula-ai-template-error="since"]').attributes('role')).toBe('alert')

        // Fix inputs -> preview updates live and Run submits POST /ai/query
        await wrapper.find('[data-tabula-ai-template-input="status"]').setValue('unpaid')
        await wrapper.find('[data-tabula-ai-template-input="amount"]').setValue('10000')
        await wrapper.find('[data-tabula-ai-template-input="since"]').setValue('2026-03-15')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-template-preview]').text()).toBe(
            'Show Unpaid orders for Acme Corp over 10000 since 2026-03-15',
        )
        expect(wrapper.find('[data-tabula-ai-template-run]').attributes('disabled')).toBeUndefined()

        await form.trigger('submit')
        await flushPromises()

        const queryCall = calls.find((c) => c.url.endsWith('/ai/query'))
        expect(queryCall?.body).toMatchObject({
            template_id: codeTpl.id,
            template_params: {
                status: 'unpaid',
                customer: 'Acme Corp',
                amount: 10000,
                since: '2026-03-15',
            },
        })
        expect(wrapper.find('[data-tabula-ai-proposal]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-apply]').exists()).toBe(true)

        // Edit as text inserts rendered prompt into main input and closes param form
        await wrapper.find('[data-tabula-ai-template-insert]').trigger('click')
        await flushPromises()
        expect(wrapper.find(`[data-tabula-ai-template-form="${codeTpl.id}"]`).exists()).toBe(false)
        expect(wrapper.find<HTMLInputElement>('[data-tabula-ai-prompt-input]').element.value).toBe(
            'Show Unpaid orders for Acme Corp over 10000 since 2026-03-15',
        )
        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-ai-prompt-input]').element,
        )

        // Escape precedence: popover -> param form -> assistant bar
        await wrapper.find('[data-tabula-ai-dismiss]').trigger('click')
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('')
        await wrapper.find(`[data-tabula-ai-pinned-prompt="${codeTpl.id}"]`).trigger('click')
        await wrapper.find('[data-tabula-ai-prompts-trigger]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-prompt-popover]').exists()).toBe(true)
        expect(wrapper.find(`[data-tabula-ai-template-form="${codeTpl.id}"]`).exists()).toBe(true)

        // 1st Escape: closes popover only
        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-prompt-popover]').exists()).toBe(false)
        expect(wrapper.find(`[data-tabula-ai-template-form="${codeTpl.id}"]`).exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)

        // 2nd Escape: closes param form only
        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find(`[data-tabula-ai-template-form="${codeTpl.id}"]`).exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)

        // 3rd Escape: closes assistant bar and restores focus to trigger
        await bar.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(false)
        expect(document.activeElement).toBe(queryTrigger.element)

        wrapper.unmount()
    })

    it('supports popover search, scope filters, Save/Edit/Delete flows, code-template protection, and XSS escaping', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__plXss=1</script>'
        const codeTpl = makeCodeTemplate({
            title: `Code ${xss}`,
            description: `Desc ${xss}`,
            category: 'Finance',
        })
        const storedTeamTpl = makeCodeTemplate({
            id: 'stored:team-1',
            title: 'Overdue Enterprise',
            description: 'Team shared prompt',
            category: 'Collections',
            template: 'Show overdue orders for {customer}',
            parameters: [
                { key: 'customer', label: 'Customer', type: 'string', required: true },
            ],
            source: 'stored',
            scope: 'team',
            is_pinned: false,
            can_edit: true,
            can_delete: true,
            owner_name: 'Alice',
        })

        const createdPersonal: AiPromptTemplateSchema = {
            id: 'stored:personal-1',
            title: 'VIP Orders',
            description: null,
            category: 'Sales',
            target: 'query',
            template: 'Show paid orders for {account}',
            merge_mode: null,
            parameters: [
                { key: 'account', label: 'Account', type: 'string', required: true },
            ],
            source: 'stored',
            scope: 'team',
            is_pinned: false,
            can_edit: true,
            can_delete: true,
            owner_name: 'Bob',
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET' && req.url.endsWith('/ai/prompts')) {
                const res: AiPromptLibraryListResponse = {
                    prompts: [codeTpl, storedTeamTpl],
                    can_save: true,
                    can_share: true,
                    max_saved_prompts: 25,
                    owned_count: 1,
                }
                return { status: 200, headers: {}, data: res }
            }
            if (req.method === 'POST' && req.url.endsWith('/ai/prompts')) {
                const res: AiPromptMutationResponse = { ok: true, prompt: createdPersonal }
                return { status: 201, headers: {}, data: res }
            }
            if (req.method === 'PATCH') {
                const res: AiPromptMutationResponse = {
                    ok: true,
                    prompt: { ...createdPersonal, title: 'VIP Orders Renamed' },
                }
                return { status: 200, headers: {}, data: res }
            }
            if (req.method === 'DELETE') {
                const res: AiPromptDeleteResponse = { ok: true, deleted_id: 'stored:personal-1' }
                return { status: 200, headers: {}, data: res }
            }
            return { status: 200, headers: {}, data: {} }
        })

        const payload = createLibraryEnabledPayload({ schema: { dir: 'rtl' } })
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
                ui: { aiPromptPopover: 'custom-popover-class' },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Save button hidden while prompt is empty, shown when typed
        expect(wrapper.find('[data-tabula-ai-save-prompt-trigger]').exists()).toBe(false)
        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Show paid orders for {account}')
        expect(wrapper.find('[data-tabula-ai-save-prompt-trigger]').exists()).toBe(true)

        // Save current prompt flow -> opens editor with synced parameter row
        await wrapper.find('[data-tabula-ai-save-prompt-trigger]').trigger('click')
        await flushPromises()

        const popover = wrapper.find('[data-tabula-ai-prompt-popover]')
        expect(popover.classes()).toContain('custom-popover-class')
        expect(wrapper.find('[data-tabula-ai-prompt-editor]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-prompt-editor-param="account"]').exists()).toBe(true)

        await wrapper.find('[data-tabula-ai-prompt-editor-title]').setValue('VIP Orders')
        await wrapper.find('[data-tabula-ai-prompt-editor-category]').setValue('Sales')
        await wrapper.find('[data-tabula-ai-prompt-editor-share]').setValue(true)
        await wrapper.find('[data-tabula-ai-prompt-editor]').trigger('submit')
        await flushPromises()

        expect(calls.some((c) => c.method === 'POST' && c.url.endsWith('/ai/prompts'))).toBe(true)
        expect(wrapper.find(`[data-tabula-ai-prompt-item="${createdPersonal.id}"]`).exists()).toBe(true)

        // Code-defined templates hide edit/delete controls and escape XSS
        expect(wrapper.find(`[data-tabula-ai-prompt-edit="${codeTpl.id}"]`).exists()).toBe(false)
        expect(wrapper.find(`[data-tabula-ai-prompt-delete="${codeTpl.id}"]`).exists()).toBe(false)
        const xssItem = wrapper.find(`[data-tabula-ai-prompt-item="${codeTpl.id}"]`)
        expect(xssItem.text()).toContain(xss)
        expect(xssItem.findAll('img')).toHaveLength(0)
        expect(xssItem.findAll('script')).toHaveLength(0)

        // Scope filter & search
        await wrapper.find('[data-tabula-ai-prompts-scope="team"]').trigger('click')
        expect(wrapper.find(`[data-tabula-ai-prompt-item="${codeTpl.id}"]`).exists()).toBe(false)
        expect(wrapper.find(`[data-tabula-ai-prompt-item="${storedTeamTpl.id}"]`).exists()).toBe(true)

        await wrapper.find('[data-tabula-ai-prompts-scope="all"]').trigger('click')
        await wrapper.find('[data-tabula-ai-prompts-search]').setValue('VIP Orders')
        expect(wrapper.find(`[data-tabula-ai-prompt-item="${storedTeamTpl.id}"]`).exists()).toBe(false)
        expect(wrapper.find(`[data-tabula-ai-prompt-item="${createdPersonal.id}"]`).exists()).toBe(true)

        // Edit & Delete confirmation flow
        await wrapper.find(`[data-tabula-ai-prompt-edit="${createdPersonal.id}"]`).trigger('click')
        await wrapper.find('[data-tabula-ai-prompt-editor-title]').setValue('VIP Orders Renamed')
        await wrapper.find('[data-tabula-ai-prompt-editor]').trigger('submit')
        await flushPromises()
        expect(wrapper.find(`[data-tabula-ai-prompt-item="${createdPersonal.id}"]`).text()).toContain(
            'VIP Orders Renamed',
        )

        await wrapper.find(`[data-tabula-ai-prompt-delete="${createdPersonal.id}"]`).trigger('click')
        await wrapper.find(`[data-tabula-ai-prompt-delete-cancel="${createdPersonal.id}"]`).trigger('click')
        expect(wrapper.find(`[data-tabula-ai-prompt-item="${createdPersonal.id}"]`).exists()).toBe(true)

        await wrapper.find(`[data-tabula-ai-prompt-delete="${createdPersonal.id}"]`).trigger('click')
        await wrapper.find(`[data-tabula-ai-prompt-delete-confirm="${createdPersonal.id}"]`).trigger('click')
        await flushPromises()
        expect(wrapper.find(`[data-tabula-ai-prompt-item="${createdPersonal.id}"]`).exists()).toBe(false)

        wrapper.unmount()
    })

    it('supports summarize-only Prompt Library tables and Command Palette ⌘K prompt shortcuts', async () => {
        const transport = createMockTransport()
        const paramSummaryTpl = makeCodeTemplate({
            id: 'code:regional_summary',
            title: 'Regional Revenue Summary',
            category: 'Finance',
            target: 'summarize',
            template: 'Summarize revenue for {region}',
            parameters: [
                {
                    key: 'region',
                    label: 'Region',
                    type: 'enum',
                    required: true,
                    default: 'na',
                    options: [
                        { value: 'na', label: 'North America' },
                        { value: 'emea', label: 'EMEA' },
                    ],
                },
            ],
            is_pinned: true,
        })
        const zeroParamSummaryTpl = makeCodeTemplate({
            id: 'code:quick_summary',
            title: 'Quick Executive Brief',
            target: 'summarize',
            template: 'Give a brief overview',
            parameters: [],
            scope: 'team',
            source: 'stored',
            is_pinned: false,
        })

        const summaryRes: AiSummaryResponse = {
            headline: 'North America revenue up 24%',
            bullets: ['Strong enterprise renewals'],
            anomalies: [],
            suggested_follow_ups: [],
            based_on_row_count: 10,
            included_row_sample: false,
            cached: false,
            generated_at: '2026-01-01T00:00:00Z',
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET' && req.url.endsWith('/ai/prompts')) {
                const res: AiPromptLibraryListResponse = {
                    prompts: [paramSummaryTpl, zeroParamSummaryTpl],
                    can_save: false,
                    can_share: false,
                    max_saved_prompts: 25,
                    owned_count: 0,
                }
                return { status: 200, headers: {}, data: res }
            }
            return { status: 200, headers: {}, data: summaryRes }
        })

        const summarizeOnlyPayload = createLibraryEnabledPayload({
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
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    prompt_library: {
                        enabled: true,
                        can_save: false,
                        can_share: false,
                        max_saved_prompts: 25,
                        code_prompt_count: 2,
                    },
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: summarizeOnlyPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-query-trigger]').exists()).toBe(false)
        const promptsToolbarBtn = wrapper.find('[data-tabula-ai-prompts-toolbar-trigger]')
        expect(promptsToolbarBtn.exists()).toBe(true)

        await promptsToolbarBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // No free-text query input when ai_query is disabled
        expect(wrapper.find('[data-tabula-ai-prompt-input]').exists()).toBe(false)
        await wrapper.find(`[data-tabula-ai-pinned-prompt="${paramSummaryTpl.id}"]`).trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-template-insert]').exists()).toBe(false)
        await wrapper.find('[data-tabula-ai-template-input="region"]').setValue('emea')
        await wrapper.find(`[data-tabula-ai-template-form="${paramSummaryTpl.id}"]`).trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        const summarizeCalls = calls.filter((c) => c.url.endsWith('/ai/summarize'))
        // Only the parameterized summarize call ran (autoRequest=false prevented duplicate summary call)
        expect(summarizeCalls).toHaveLength(1)
        expect(summarizeCalls[0]?.body).toMatchObject({
            template_id: paramSummaryTpl.id,
            template_params: { region: 'emea' },
        })
        expect(wrapper.find('[data-tabula-ai-summary-drawer]').text()).toContain(
            'North America revenue up 24%',
        )

        // Close summary drawer, test Command Palette ⌘K integration
        await wrapper.find('[data-tabula-ai-summary-close]').trigger('click')
        await wrapper.find('[data-tabula-ai-close]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const paletteParamItem = wrapper.find(
            `[data-tabula-command-item="ai-prompt:${paramSummaryTpl.id}"]`,
        )
        const paletteZeroItem = wrapper.find(
            `[data-tabula-command-item="ai-prompt:${zeroParamSummaryTpl.id}"]`,
        )
        expect(paletteParamItem.exists()).toBe(true)
        expect(paletteParamItem.text()).toContain('1 inputs')
        expect(paletteZeroItem.exists()).toBe(true)
        expect(paletteZeroItem.text()).toContain('Team')

        // Selecting 0-param summarize prompt in ⌘K opens summary drawer and runs summarize once
        await paletteZeroItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(calls.filter((c) => c.url.endsWith('/ai/summarize'))).toHaveLength(2)
        expect(calls.at(-1)?.body).toMatchObject({
            template_id: zeroParamSummaryTpl.id,
        })

        // Selecting parameterized prompt in ⌘K opens assistant bar directly to inline param form
        await wrapper.find('[data-tabula-ai-summary-close]').trigger('click')
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await flushPromises()
        await wrapper
            .find(`[data-tabula-command-item="ai-prompt:${paramSummaryTpl.id}"]`)
            .trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find(`[data-tabula-ai-template-form="${paramSummaryTpl.id}"]`).exists()).toBe(
            true,
        )

        wrapper.unmount()
    })

    it('runs 0-param query template from Command Palette ⌘K and presents human Apply proposal', async () => {
        const transport = createMockTransport()
        const zeroQueryTpl = makeCodeTemplate({
            id: 'code:unpaid_vip',
            title: 'Unpaid VIP Orders',
            target: 'query',
            template: 'Show unpaid VIP orders',
            parameters: [],
            is_pinned: false,
        })
        const proposal: AiQueryProposalResponse = {
            proposal_id: 'prop_0_param',
            schema_hash: 'mock-schema-hash',
            patch: { filters: { status: 'unpaid' } },
            validated_state: createLibraryEnabledPayload().state,
            applied_chips: [
                { type: 'filter', key: 'status', label: 'Status', value_label: 'Unpaid' },
            ],
            explanation: 'Filtered unpaid VIP orders.',
            confidence: 0.95,
            ambiguities: [],
            dropped_fields: [],
            cached: false,
        }

        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET' && req.url.endsWith('/ai/prompts')) {
                const res: AiPromptLibraryListResponse = {
                    prompts: [zeroQueryTpl],
                    can_save: false,
                    can_share: false,
                    max_saved_prompts: 25,
                    owned_count: 0,
                }
                return { status: 200, headers: {}, data: res }
            }
            return { status: 200, headers: {}, data: proposal }
        })

        const payload = createLibraryEnabledPayload()
        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false, httpClient: client } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const item = wrapper.find(`[data-tabula-command-item="ai-prompt:${zeroQueryTpl.id}"]`)
        expect(item.exists()).toBe(true)
        await item.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const queryCall = calls.find((c) => c.url.endsWith('/ai/query'))
        expect(queryCall?.body).toMatchObject({ template_id: zeroQueryTpl.id })
        expect(wrapper.find('[data-tabula-ai-assistant-bar]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-proposal]').text()).toContain(
            'Filtered unpaid VIP orders.',
        )
        expect(wrapper.find('[data-tabula-ai-apply]').exists()).toBe(true)
        // Does NOT auto-apply query mutations
        expect(transport.getCalls).toHaveLength(0)

        wrapper.unmount()
    })

    it('opens summary drawer immediately for loading and error alerts when running 0-param and parameterized summarize templates from TableAiAssistantBar', async () => {
        const transport = createMockTransport()
        const zeroSummaryTpl = makeCodeTemplate({
            id: 'code:quick_summary_bar',
            title: 'Quick Executive Brief',
            target: 'summarize',
            template: 'Summarize executive highlights',
            parameters: [],
            is_pinned: false,
        })
        const paramSummaryTpl = makeCodeTemplate({
            id: 'code:region_summary_bar',
            title: 'Regional Executive Brief',
            target: 'summarize',
            template: 'Summarize {region} performance',
            parameters: [
                {
                    key: 'region',
                    label: 'Region',
                    type: 'string',
                    required: true,
                    default: 'EMEA',
                },
            ],
            is_pinned: true,
        })

        let rejectPendingSummary!: (err: unknown) => void
        const { client, calls } = createStubHttpClient((req) => {
            if (req.method === 'GET' && req.url.endsWith('/ai/prompts')) {
                const res: AiPromptLibraryListResponse = {
                    prompts: [paramSummaryTpl, zeroSummaryTpl],
                    can_save: false,
                    can_share: false,
                    max_saved_prompts: 25,
                    owned_count: 0,
                }
                return { status: 200, headers: {}, data: res }
            }
            return new Promise<TableHttpResponse>((_resolve, reject) => {
                rejectPendingSummary = reject
            })
        })

        const summarizeOnlyPayload = createLibraryEnabledPayload({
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
                    max_prompt_length: 200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                    prompt_library: {
                        enabled: true,
                        can_save: false,
                        can_share: false,
                        max_saved_prompts: 25,
                        code_prompt_count: 2,
                    },
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: summarizeOnlyPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompts-toolbar-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. 0-param summarize template from popover opens drawer immediately in loading state
        await wrapper.find('[data-tabula-ai-prompts-trigger]').trigger('click')
        await flushPromises()
        await wrapper.find(`[data-tabula-ai-prompt-item="${zeroSummaryTpl.id}"]`).trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const loadingEl = wrapper.find('[data-tabula-ai-summary-loading]')
        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(true)
        expect(loadingEl.exists()).toBe(true)
        expect(loadingEl.attributes('role')).toBe('status')
        expect(loadingEl.attributes('aria-live')).toBe('polite')
        expect(calls.filter((c) => c.url.endsWith('/ai/summarize'))).toHaveLength(1)

        // When POST /ai/summarize fails (429), error alert and detail appear inside the open drawer
        rejectPendingSummary(
            new TableHttpError({
                message: 'Too many summary requests. Retry in 10s.',
                status: 429,
                code: 'ai_rate_limited',
                detail: 'Quota bucket: summarize',
            }),
        )
        await flushPromises()

        const summaryErrorEl = wrapper.find('[data-tabula-ai-summary-error]')
        expect(summaryErrorEl.exists()).toBe(true)
        expect(summaryErrorEl.attributes('role')).toBe('alert')
        expect(summaryErrorEl.text()).toContain('Too many summary requests. Retry in 10s.')
        expect(wrapper.find('[data-tabula-ai-summary-error-detail]').text()).toBe(
            'Quota bucket: summarize',
        )

        // Closing drawer restores focus to the Prompts trigger button
        await wrapper.find('[data-tabula-ai-summary-close]').trigger('click')
        await flushPromises()
        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-ai-prompts-trigger]').element,
        )

        // 2. Parameterized summarize template from TableAiPromptParamForm opens drawer immediately and shows 502 error alert
        await wrapper.find(`[data-tabula-ai-pinned-prompt="${paramSummaryTpl.id}"]`).trigger('click')
        await flushPromises()
        await wrapper.find(`[data-tabula-ai-template-form="${paramSummaryTpl.id}"]`).trigger('submit')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-summary-drawer]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-summary-loading]').exists()).toBe(true)
        expect(calls.filter((c) => c.url.endsWith('/ai/summarize'))).toHaveLength(2)

        rejectPendingSummary(
            new TableHttpError({
                message: 'Gemini (gemini-2.5-flash) upstream failure.',
                status: 502,
                code: 'ai_driver_error',
                detail: 'HTTP 502 Bad Gateway',
            }),
        )
        await flushPromises()

        const secondErrorEl = wrapper.find('[data-tabula-ai-summary-error]')
        expect(secondErrorEl.exists()).toBe(true)
        expect(secondErrorEl.attributes('role')).toBe('alert')
        expect(secondErrorEl.text()).toContain('Gemini (gemini-2.5-flash) upstream failure.')
        expect(wrapper.find('[data-tabula-ai-summary-error-detail]').text()).toBe(
            'HTTP 502 Bad Gateway',
        )

        wrapper.unmount()
    })
})
