import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import { translate } from '../../resources/js/formatters'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type { AiQuickCreateProposalResponse } from '../../resources/js/types/wire'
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

function createQuickCreateAiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_qc',
            command_palette: true,
            capabilities: {
                ai_query: true,
                ai_quick_create: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                quick_create: true,
                max_prompt_length: 500,
                max_quick_create_snippet_length: 1200,
                merge_mode: 'merge',
                example_prompts: ['Unpaid orders'],
                quick_create_example_snippets: [
                    'Add a $2,500 software order for Acme Corp ops@acme.test, priority',
                ],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            quick_create:
                overrides?.schema?.quick_create !== undefined
                    ? overrides.schema.quick_create
                    : {
                          position: 'top',
                          trigger_label: 'Create Order',
                          fields: [
                              {
                                  name: 'order_number',
                                  label: 'Order Number',
                                  type: 'text',
                                  required: true,
                              },
                              {
                                  name: 'customer_name',
                                  label: 'Customer Name',
                                  type: 'text',
                                  required: true,
                              },
                              {
                                  name: 'customer_email',
                                  label: 'Customer Email',
                                  type: 'text',
                                  required: true,
                              },
                              {
                                  name: 'currency',
                                  label: 'Currency',
                                  type: 'select',
                                  default: 'USD',
                                  required: true,
                                  options: [
                                      { value: 'USD', label: 'USD' },
                                      { value: 'EUR', label: 'EUR' },
                                      { value: 'JPY', label: 'JPY' },
                                  ],
                              },
                              {
                                  name: 'amount_cents',
                                  label: 'Amount',
                                  type: 'number',
                                  required: true,
                                  money: {
                                      currency: null,
                                      currency_field: 'currency',
                                      in_minor_units: true,
                                  },
                              },
                              {
                                  name: 'category',
                                  label: 'Category',
                                  type: 'select',
                                  required: true,
                                  options: [
                                      { value: 'software', label: 'Software' },
                                      { value: 'hardware', label: 'Hardware' },
                                  ],
                              },
                              {
                                  name: 'sub_category',
                                  label: 'Sub-Category',
                                  type: 'select',
                                  options_map: {
                                      field: 'category',
                                      options: {
                                          software: [
                                              { value: 'saas', label: 'SaaS' },
                                              { value: 'license', label: 'License' },
                                          ],
                                          hardware: [{ value: 'laptop', label: 'Laptop' }],
                                      },
                                  },
                              },
                              {
                                  name: 'due_date',
                                  label: 'Due Date',
                                  type: 'date',
                              },
                              {
                                  name: 'is_priority',
                                  label: 'Priority Order',
                                  type: 'checkbox',
                                  default: false,
                              },
                              {
                                  name: 'escalation_note',
                                  label: 'Escalation Note',
                                  type: 'text',
                                  visible_when: {
                                      field: 'is_priority',
                                      operator: 'truthy',
                                      value: true,
                                  },
                              },
                          ],
                      },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'order_number', label: 'Order Number' }),
            createColumnSchema({ key: 'customer_name', label: 'Customer Name' }),
            createColumnSchema({ key: 'amount_cents', label: 'Amount' }),
        ],
        rows: overrides?.rows ?? [],
    })
}

describe('AI Quick-Create Pre-Fill (FEAT-20)', () => {
    const tempDirs: string[] = []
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
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('provides default i18n translations and default disabled flags on createTablePayload', () => {
        const payload = createTablePayload()
        expect(payload.schema.capabilities.ai_quick_create).toBe(false)
        expect(payload.endpoints.ai_quick_create).toBe('/tabula/test-table/ai/quick-create')
        expect(translate(payload.schema, undefined, 'ai.quick_create_trigger')).toBe('AI Fill')
        expect(translate(payload.schema, undefined, 'ai.quick_create_mode_label')).toBe(
            'Draft new row',
        )
        expect(translate(payload.schema, undefined, 'ai.query_mode_label')).toBe('Filter table')
        expect(
            translate(payload.schema, undefined, 'ai.quick_create_missing_summary', {
                count: 2,
            }),
        ).toBe('2 required field(s) still needed')
        expect(
            translate(payload.schema, undefined, 'ai.quick_create_ready_summary', {
                count: 5,
            }),
        ).toBe('Pre-filled 5 field(s) — ready to review and create')
    })

    it('enforces zero-overhead gating when disabled or unconfigured and splits TableAiQuickCreatePopover into an async chunk', async () => {
        const transport = createMockTransport()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: {},
        }))

        const disabledPayload = createQuickCreateAiPayload({
            schema: {
                capabilities: { ai_quick_create: false },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    quick_create: false,
                    max_prompt_length: 500,
                    max_quick_create_snippet_length: 2000,
                    merge_mode: 'merge',
                    example_prompts: [],
                    quick_create_example_snippets: [],
                    allow_row_sample: false,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: disabledPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-quick-create]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-quick-create-ai-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-quick-create-ai-panel]').exists()).toBe(false)

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-item="ai:quick-create"]').exists()).toBe(false)
        wrapper.unmount()

        // Gate 2: empty quick_create fields disables capability
        const { table: emptyFieldsTable } = createScopedTable(
            createQuickCreateAiPayload({
                schema: {
                    quick_create: { position: 'top', fields: [] },
                },
            }),
            { transport, httpClient: client, syncUrl: false },
        )
        expect(emptyFieldsTable.ai.canQuickCreatePrefill.value).toBe(false)
        expect(await emptyFieldsTable.ai.submitAiQuickCreate('Add order')).toBeNull()
        expect(calls).toHaveLength(0)

        // Vite bundle check: TableAiQuickCreatePopover.vue must NOT be in entry chunk
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-ai-qc-vite-'))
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

        expect(
            entryModules.some((id) => id.endsWith('/TableAiQuickCreatePopover.vue')),
        ).toBe(false)
        expect(
            asyncModules.some((id) => id.endsWith('/TableAiQuickCreatePopover.vue')),
        ).toBe(true)
    }, 30_000)

    it('filters untouched defaults out of existing_values, never auto-submits create_row, highlights fields, focuses missing required, supports edit clear, Undo, and explicit Create', async () => {
        const transport = createMockTransport()
        const proposal: AiQuickCreateProposalResponse = {
            proposal_id: 'aiqc_01',
            schema_hash: 'mock-schema-hash',
            merge_mode: 'fill_empty',
            values: {
                customer_name: 'Acme Corp',
                customer_email: 'ops@invalid',
                currency: 'USD',
                amount_cents: 250000,
                category: 'software',
                sub_category: 'saas',
                due_date: '2026-12-18',
                is_priority: true,
                escalation_note: 'VIP rush',
            },
            fields: {
                order_number: {
                    field: 'order_number',
                    label: 'Order Number',
                    status: 'missing_required',
                    value: null,
                    confidence: 0,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                customer_name: {
                    field: 'customer_name',
                    label: 'Customer Name',
                    status: 'filled',
                    value: 'Acme Corp',
                    confidence: 0.98,
                    source_excerpt: 'for Acme Corp',
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                customer_email: {
                    field: 'customer_email',
                    label: 'Customer Email',
                    status: 'needs_review',
                    value: 'ops@invalid',
                    confidence: 0.72,
                    source_excerpt: 'ops@invalid',
                    normalized_note: null,
                    warnings: ['Email domain looks incomplete.'],
                    validation_errors: ['Please enter a valid email address.'],
                },
                currency: {
                    field: 'currency',
                    label: 'Currency',
                    status: 'unchanged',
                    value: 'USD',
                    confidence: 1,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                amount_cents: {
                    field: 'amount_cents',
                    label: 'Amount',
                    status: 'filled',
                    value: 250000,
                    confidence: 0.96,
                    source_excerpt: '$2,500',
                    normalized_note: 'Converted $2,500 (USD) to 250000 minor units',
                    warnings: [],
                    validation_errors: [],
                },
                category: {
                    field: 'category',
                    label: 'Category',
                    status: 'filled',
                    value: 'software',
                    confidence: 0.94,
                    source_excerpt: 'software order',
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                sub_category: {
                    field: 'sub_category',
                    label: 'Sub-Category',
                    status: 'filled',
                    value: 'saas',
                    confidence: 0.91,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                due_date: {
                    field: 'due_date',
                    label: 'Due Date',
                    status: 'filled',
                    value: '2026-12-18',
                    confidence: 0.9,
                    source_excerpt: 'next Friday',
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                is_priority: {
                    field: 'is_priority',
                    label: 'Priority Order',
                    status: 'filled',
                    value: true,
                    confidence: 0.95,
                    source_excerpt: 'priority',
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                escalation_note: {
                    field: 'escalation_note',
                    label: 'Escalation Note',
                    status: 'filled',
                    value: 'VIP rush',
                    confidence: 0.88,
                    source_excerpt: 'priority',
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
            },
            validation_errors: {
                customer_email: ['Please enter a valid email address.'],
            },
            missing_required_fields: [
                {
                    field: 'order_number',
                    label: 'Order Number',
                    reason: 'Order Number is required.',
                },
            ],
            dropped_fields: ['internal_secret'],
            warnings: ['Verify shipping window before dispatch.'],
            explanation: 'Extracted 8 fields for Acme Corp ($2,500.00 USD).',
            confidence: 0.95,
            ready_to_create: false,
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createQuickCreateAiPayload()
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                ui: {
                    quickCreateAiPanel: 'custom-qc-ai-panel',
                    quickCreateAiBanner: 'custom-qc-ai-banner',
                },
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Popover is NOT mounted before trigger click
        expect(wrapper.find('[data-tabula-quick-create-ai-panel]').exists()).toBe(false)
        const trigger = wrapper.find('[data-tabula-quick-create-ai-trigger]')
        expect(trigger.exists()).toBe(true)
        expect(trigger.attributes('type')).toBe('button')
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const panel = wrapper.find('[data-tabula-quick-create-ai-panel]')
        expect(panel.exists()).toBe(true)
        expect(panel.classes()).toContain('custom-qc-ai-panel')
        expect(panel.find('form').exists()).toBe(false)
        // Fresh form only has untouched defaults (currency: 'USD', is_priority: false), so merge-mode toggle stays hidden
        expect(panel.find('[data-tabula-quick-create-ai-merge-mode]').exists()).toBe(false)

        const textarea = panel.find<HTMLTextAreaElement>('[data-tabula-quick-create-ai-input]')
        expect(textarea.attributes('maxlength')).toBe('1200')
        await textarea.setValue('  Add $2,500 software SaaS order for Acme Corp ops@invalid, priority  ')
        // Ctrl+Enter extracts without triggering outer form submit
        await textarea.trigger('keydown', { key: 'Enter', ctrlKey: true })
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/quick-create')
        expect(calls[0]?.body).toEqual({
            snippet: 'Add $2,500 software SaaS order for Acme Corp ops@invalid, priority',
            existing_values: {},
            merge_mode: 'fill_empty',
        })
        // Hard invariant: NEVER auto-submits create_row
        expect(transport.setCalls).toHaveLength(0)

        // Banner, custom class, highlights, normalized_note, dry-run validation error, and missing required tag
        const banner = wrapper.find('[data-tabula-quick-create-ai-banner]')
        expect(banner.exists()).toBe(true)
        expect(banner.classes()).toContain('custom-qc-ai-banner')
        expect(banner.text()).toContain('Extracted 8 fields for Acme Corp ($2,500.00 USD).')
        expect(banner.text()).toContain('95% confidence')
        expect(banner.text()).toContain('internal_secret')
        expect(banner.text()).toContain('Verify shipping window before dispatch.')

        expect(wrapper.find('[data-tabula-quick-create-ai-filled="amount_cents"]').exists()).toBe(
            true,
        )
        expect(wrapper.find('[data-tabula-quick-create-ai-badge="amount_cents"]').text()).toBe('AI')
        expect(wrapper.find('[data-tabula-quick-create-field="amount_cents"]').text()).toContain(
            'Converted $2,500 (USD) to 250000 minor units',
        )
        expect(
            wrapper.find('[data-tabula-quick-create-ai-needs-review="customer_email"]').exists(),
        ).toBe(true)
        expect(wrapper.find('[data-tabula-quick-create-field="customer_email"]').text()).toContain(
            'Please enter a valid email address.',
        )
        expect(wrapper.find('[data-tabula-quick-create-field="customer_email"]').text()).toContain(
            'Email domain looks incomplete.',
        )
        expect(
            wrapper.find('[data-tabula-quick-create-missing-required="order_number"]').exists(),
        ).toBe(true)

        // Dependent select & visibleWhen field populated properly
        const subCatSelect = wrapper.find<HTMLSelectElement>('#tabula-qc-orders_qc-sub_category')
        expect(subCatSelect.element.value).toBe('saas')
        const escalationInput = wrapper.find<HTMLInputElement>(
            '#tabula-qc-orders_qc-escalation_note',
        )
        expect(escalationInput.exists()).toBe(true)
        expect(escalationInput.element.value).toBe('VIP rush')

        // Smart focus moves to first missing_required control
        const orderNumberInput = wrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-order_number')
        expect(document.activeElement).toBe(orderNumberInput.element)

        // Editing customer_name clears only customer_name's AI highlight
        await wrapper.find('#tabula-qc-orders_qc-customer_name').setValue('Acme Corporation')
        await flushPromises()
        expect(wrapper.find('[data-tabula-quick-create-ai-filled="customer_name"]').exists()).toBe(
            false,
        )
        expect(wrapper.find('[data-tabula-quick-create-ai-badge="customer_name"]').exists()).toBe(
            false,
        )
        expect(wrapper.find('[data-tabula-quick-create-ai-filled="amount_cents"]').exists()).toBe(
            true,
        )

        // Undo restores original values + errors and clears banner/highlights
        await wrapper.find('[data-tabula-quick-create-ai-undo]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-quick-create-ai-banner]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-quick-create-ai-filled="amount_cents"]').exists()).toBe(
            false,
        )
        expect(
            wrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-customer_name').element.value,
        ).toBe('')
        expect(
            wrapper.find<HTMLSelectElement>('#tabula-qc-orders_qc-currency').element.value,
        ).toBe('USD')
        expect(
            wrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-is_priority').element.checked,
        ).toBe(false)
        expect(wrapper.find('#tabula-qc-orders_qc-escalation_note').exists()).toBe(false)

        // User enters order_number and opens AI Fill -> merge mode toggle appears and sends overwrite when selected
        await orderNumberInput.setValue('PO-999')
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const mergeSelect = wrapper.find<HTMLSelectElement>(
            '[data-tabula-quick-create-ai-merge-mode]',
        )
        expect(mergeSelect.exists()).toBe(true)
        await mergeSelect.setValue('overwrite')
        await wrapper.find('[data-tabula-quick-create-ai-submit]').trigger('click')
        await flushPromises()

        expect(calls[1]?.body).toEqual({
            snippet: 'Add $2,500 software SaaS order for Acme Corp ops@invalid, priority',
            existing_values: { order_number: 'PO-999' },
            merge_mode: 'overwrite',
        })

        // Fix email & order_number and explicitly submit <form data-tabula-quick-create>
        await orderNumberInput.setValue('PO-2026-1042')
        await wrapper.find('#tabula-qc-orders_qc-customer_email').setValue('ops@acme.test')

        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            message: 'Order created',
            refresh: 'row',
            row: createTableRow({
                _key: 'ord_1',
                cells: {
                    order_number: 'PO-2026-1042',
                    customer_name: 'Acme Corp',
                    amount_cents: 250000,
                },
            }),
            meta: {},
        })

        await wrapper.find('[data-tabula-quick-create]').trigger('submit')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toEqual({
            operation: 'create_row',
            values: {
                order_number: 'PO-2026-1042',
                customer_name: 'Acme Corp',
                customer_email: 'ops@acme.test',
                currency: 'USD',
                amount_cents: 250000,
                category: 'software',
                sub_category: 'saas',
                due_date: '2026-12-18',
                is_priority: true,
                escalation_note: 'VIP rush',
            },
        })
        expect(wrapper.find('[data-tabula-quick-create-ai-banner]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-row="ord_1"]').exists()).toBe(true)

        wrapper.unmount()
    })

    it('focuses first needs_review control when no missing required fields exist, and focuses Create button when ready_to_create', async () => {
        const transport = createMockTransport()
        let nextProposal: AiQuickCreateProposalResponse = {
            proposal_id: 'qc_review',
            schema_hash: 'h',
            merge_mode: 'fill_empty',
            values: {
                order_number: 'PO-10',
                customer_name: 'Acme',
                customer_email: 'bad-email',
                amount_cents: 1000,
                category: 'software',
            },
            fields: {
                order_number: {
                    field: 'order_number',
                    label: 'Order Number',
                    status: 'filled',
                    value: 'PO-10',
                    confidence: 0.9,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                customer_email: {
                    field: 'customer_email',
                    label: 'Customer Email',
                    status: 'needs_review',
                    value: 'bad-email',
                    confidence: 0.6,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: ['Verify email'],
                    validation_errors: ['Invalid email'],
                },
            },
            validation_errors: { customer_email: ['Invalid email'] },
            missing_required_fields: [],
            dropped_fields: [],
            warnings: [],
            explanation: 'Check email',
            confidence: 0.8,
            ready_to_create: false,
            cached: false,
        }

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: nextProposal,
        }))

        const wrapper = mount(DataTable, {
            props: {
                initial: createQuickCreateAiPayload(),
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-quick-create-ai-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-quick-create-ai-example]').trigger('click')
        await flushPromises()
        expect(document.activeElement).toBe(
            wrapper.find('#tabula-qc-orders_qc-customer_email').element,
        )

        // Now return a fully valid ready_to_create proposal -> focuses Create submit button
        nextProposal = {
            ...nextProposal,
            proposal_id: 'qc_ready',
            values: {
                order_number: 'PO-20',
                customer_name: 'Acme',
                customer_email: 'ops@acme.test',
                amount_cents: 1000,
                category: 'software',
            },
            fields: {
                order_number: {
                    field: 'order_number',
                    label: 'Order Number',
                    status: 'filled',
                    value: 'PO-20',
                    confidence: 0.99,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
            },
            validation_errors: {},
            ready_to_create: true,
        }

        await wrapper.find('[data-tabula-quick-create-ai-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-quick-create-ai-submit]').trigger('click')
        await flushPromises()

        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-quick-create] button[type="submit"]').element,
        )

        wrapper.unmount()
    })

    it('supports TableAiAssistantBar dual-mode and standalone ai_quick_create via Command Palette without auto-submitting', async () => {
        const transport = createMockTransport()
        const proposal: AiQuickCreateProposalResponse = {
            proposal_id: 'qc_bar_1',
            schema_hash: 'h',
            merge_mode: 'fill_empty',
            values: {
                order_number: 'PO-77',
                customer_name: 'Beta LLC',
                customer_email: 'beta@beta.test',
                amount_cents: 50000,
                category: 'hardware',
            },
            fields: {
                order_number: {
                    field: 'order_number',
                    label: 'Order Number',
                    status: 'filled',
                    value: 'PO-77',
                    confidence: 0.97,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                customer_name: {
                    field: 'customer_name',
                    label: 'Customer Name',
                    status: 'filled',
                    value: 'Beta LLC',
                    confidence: 0.95,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
            },
            validation_errors: {},
            missing_required_fields: [],
            dropped_fields: [],
            warnings: [],
            explanation: 'Pre-filled Beta LLC order.',
            confidence: 0.96,
            ready_to_create: true,
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        // Standalone mode: ai_query is false, ai_quick_create is true
        const standalonePayload = createQuickCreateAiPayload({
            schema: {
                capabilities: { ai_query: false, ai_quick_create: true },
                ai: {
                    query: false,
                    summarize: false,
                    import_assist: false,
                    quick_create: true,
                    max_prompt_length: 500,
                    max_quick_create_snippet_length: 1200,
                    merge_mode: 'merge',
                    example_prompts: [],
                    quick_create_example_snippets: ['Hardware order PO-77 for Beta LLC $500'],
                    allow_row_sample: false,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: standalonePayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-command-item="ai:query"]').exists()).toBe(false)
        const qcCommand = wrapper.find('[data-tabula-command-item="ai:quick-create"]')
        expect(qcCommand.exists()).toBe(true)
        await qcCommand.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        expect(bar.exists()).toBe(true)
        expect(bar.find('[data-tabula-ai-mode-query]').exists()).toBe(false)
        const qcTab = bar.find('[data-tabula-ai-mode-quick-create]')
        expect(qcTab.exists()).toBe(true)
        expect(qcTab.attributes('aria-selected')).toBe('true')

        await bar.find('[data-tabula-ai-example-prompt]').trigger('click')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/quick-create')
        expect(transport.setCalls).toHaveLength(0)
        expect(bar.find('[data-tabula-ai-quick-create-summary]').text()).toContain(
            'Pre-filled 2 field(s) — ready to review and create',
        )
        expect(wrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-order_number').element.value).toBe(
            'PO-77',
        )
        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-quick-create] button[type="submit"]').element,
        )

        // Clicking CTA focuses quick-create target again
        await bar.find('[data-tabula-ai-quick-create-review-cta]').trigger('click')
        await flushPromises()
        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-quick-create] button[type="submit"]').element,
        )

        wrapper.unmount()
    })

    it('aborts in-flight requests on Cancel and scope disposal, surfaces 422/429/503 errors, and prevents XSS and prototype pollution', async () => {
        const transport = createMockTransport()
        const signals: AbortSignal[] = []
        let nextReject: TableHttpError | null = null
        let usePending = true

        const { client } = createStubHttpClient((req) => {
            if (req.signal) {
                signals.push(req.signal)
            }
            if (usePending) {
                return createAbortablePromise<TableHttpResponse>(req.signal).promise
            }
            if (nextReject) {
                return Promise.reject(nextReject)
            }
            return Promise.resolve({ status: 200, headers: {}, data: {} })
        })

        // 1. Scope disposal abort check
        const { scope, table } = createScopedTable(createQuickCreateAiPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        const inFlight = table.ai.submitAiQuickCreate('Add order')
        expect(signals).toHaveLength(1)
        expect(signals[0]?.aborted).toBe(false)
        scope.stop()
        expect(signals[0]?.aborted).toBe(true)
        await inFlight

        // 2. Component Cancel + Error + XSS + Prototype pollution
        const wrapper = mount(DataTable, {
            props: {
                initial: createQuickCreateAiPayload({
                    schema: {
                        quick_create: {
                            position: 'top',
                            fields: [
                                { name: 'order_number', label: 'Order Number', type: 'text' },
                                { name: 'customer_name', label: 'Customer Name', type: 'text' },
                            ],
                        },
                    },
                }),
                transport,
                options: {
                    syncUrl: false,
                    httpClient: client,
                    initialQuickCreateValues: { order_number: 'KEEP-ME' },
                },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-quick-create-ai-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const textarea = wrapper.find('[data-tabula-quick-create-ai-input]')
        await textarea.setValue('Extract something')
        await wrapper.find('[data-tabula-quick-create-ai-submit]').trigger('click')
        await flushPromises()

        // Cancel button visible while loading and aborts request
        const cancelBtn = wrapper.find('[data-tabula-quick-create-ai-cancel]')
        expect(cancelBtn.exists()).toBe(true)
        await cancelBtn.trigger('click')
        await flushPromises()
        expect(signals[1]?.aborted).toBe(true)

        // 422 / 429 / 503 error alerts without mutating existing form values
        usePending = false
        for (const errSpec of [
            new TableHttpError({
                message: 'Could not extract any fields from snippet.',
                status: 422,
                code: 'ai_proposal_empty',
                detail: 'No matching fields',
            }),
            new TableHttpError({
                message: 'Too many AI requests.',
                status: 429,
                code: 'ai_rate_limited',
            }),
            new TableHttpError({
                message: 'AI driver unavailable.',
                status: 503,
                code: 'ai_driver_unavailable',
            }),
        ]) {
            nextReject = errSpec
            await wrapper.find('[data-tabula-quick-create-ai-submit]').trigger('click')
            await flushPromises()

            const errorEl = wrapper.find('[data-tabula-quick-create-ai-error]')
            expect(errorEl.exists()).toBe(true)
            expect(errorEl.attributes('role')).toBe('alert')
            expect(errorEl.text()).toContain(errSpec.message)
            expect(
                wrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-order_number').element.value,
            ).toBe('KEEP-ME')
        }

        // XSS & prototype-pollution check
        const xssString = '<img src=x onerror=alert(1)><script>window.__qcXss=1</script>'
        const xssPayload = JSON.parse(
            JSON.stringify({
                proposal_id: 'qc_xss',
                schema_hash: 'h',
                merge_mode: 'fill_empty',
                values: {
                    customer_name: xssString,
                    __proto__: { polluted: true },
                    constructor: 'evil',
                },
                fields: {
                    customer_name: {
                        field: 'customer_name',
                        label: 'Customer Name',
                        status: 'filled',
                        value: xssString,
                        confidence: 0.9,
                        source_excerpt: xssString,
                        normalized_note: xssString,
                        warnings: [xssString],
                        validation_errors: [],
                    },
                    __proto__: {
                        field: '__proto__',
                        label: 'Proto',
                        status: 'filled',
                        value: 'bad',
                        confidence: 1,
                        source_excerpt: null,
                        normalized_note: null,
                        warnings: [],
                        validation_errors: [],
                    },
                },
                validation_errors: {},
                missing_required_fields: [],
                dropped_fields: [],
                warnings: [xssString],
                explanation: xssString,
                confidence: 0.9,
                ready_to_create: true,
                cached: false,
            }),
        ) as AiQuickCreateProposalResponse

        const { client: xssClient } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: xssPayload,
        }))

        const xssWrapper = mount(DataTable, {
            props: {
                initial: createQuickCreateAiPayload(),
                transport,
                options: { syncUrl: false, httpClient: xssClient },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await xssWrapper.find('[data-tabula-quick-create-ai-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await xssWrapper.find('[data-tabula-quick-create-ai-input]').setValue('test xss')
        await xssWrapper.find('[data-tabula-quick-create-ai-submit]').trigger('click')
        await flushPromises()

        expect(({} as Record<string, unknown>)['polluted']).toBeUndefined()
        expect(
            xssWrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-customer_name').element.value,
        ).toBe(xssString)
        expect(xssWrapper.find('[data-tabula-quick-create-ai-banner]').text()).toContain(xssString)
        expect(xssWrapper.findAll('img')).toHaveLength(0)
        expect(xssWrapper.findAll('script')).toHaveLength(0)

        xssWrapper.unmount()
        wrapper.unmount()
    })

    it('switches dual-mode tabs in TableAiAssistantBar, restores Escape focus on popover, preserves draft on Dismiss, restores prior errors on Undo, and clears AI state on resetQuickCreate', async () => {
        const transport = createMockTransport()
        const qcProposal: AiQuickCreateProposalResponse = {
            proposal_id: 'qc_dual_1',
            schema_hash: 'h',
            merge_mode: 'fill_empty',
            values: {
                order_number: 'PO-555',
                customer_name: 'Gamma Inc',
                customer_email: 'gamma@gamma.test',
                amount_cents: 42000,
                category: 'software',
            },
            fields: {
                order_number: {
                    field: 'order_number',
                    label: 'Order Number',
                    status: 'filled',
                    value: 'PO-555',
                    confidence: 0.99,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
                customer_name: {
                    field: 'customer_name',
                    label: 'Customer Name',
                    status: 'filled',
                    value: 'Gamma Inc',
                    confidence: 0.94,
                    source_excerpt: null,
                    normalized_note: null,
                    warnings: [],
                    validation_errors: [],
                },
            },
            validation_errors: {},
            missing_required_fields: [],
            dropped_fields: [],
            warnings: [],
            explanation: 'Extracted Gamma Inc order.',
            confidence: 0.96,
            ready_to_create: true,
            cached: false,
        }

        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: qcProposal,
        }))

        const basePayload = createQuickCreateAiPayload()
        const bottomPayload = createQuickCreateAiPayload({
            schema: {
                quick_create: {
                    ...basePayload.schema.quick_create!,
                    position: 'bottom',
                },
                capabilities: {
                    precognition: true,
                    ai_query: true,
                    ai_quick_create: true,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: bottomPayload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. Escape on TableAiQuickCreatePopover restores focus to AI Fill trigger
        const qcTrigger = wrapper.find('[data-tabula-quick-create-ai-trigger]')
        await qcTrigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const qcPanel = wrapper.find('[data-tabula-quick-create-ai-panel]')
        expect(qcPanel.exists()).toBe(true)
        await qcPanel.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-quick-create-ai-panel]').exists()).toBe(false)
        expect(document.activeElement).toBe(qcTrigger.element)

        // 2. Trigger Precognition validation error prior to AI fill, then verify Undo restores both prior value & prior error
        const emailInput = wrapper.find('#tabula-qc-orders_qc-customer_email')
        await emailInput.setValue('bad@')
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Invalid',
                status: 422,
                code: 'validation_failed',
                errors: { 'values.customer_email': ['Prior precognition email error.'] },
            }),
        )
        await emailInput.trigger('blur')
        await flushPromises()
        expect(wrapper.find('[data-tabula-quick-create-field="customer_email"]').text()).toContain(
            'Prior precognition email error.',
        )

        // 3. Open TableAiAssistantBar in query mode, switch tablist to quick-create mode, and extract
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar = wrapper.find('[data-tabula-ai-assistant-bar]')
        const queryTab = bar.find('[data-tabula-ai-mode-query]')
        const qcTab = bar.find('[data-tabula-ai-mode-quick-create]')
        expect(queryTab.attributes('aria-selected')).toBe('true')
        expect(qcTab.attributes('aria-selected')).toBe('false')

        await qcTab.trigger('click')
        await flushPromises()
        expect(qcTab.attributes('aria-selected')).toBe('true')
        expect(queryTab.attributes('aria-selected')).toBe('false')
        expect(bar.find('[data-tabula-ai-prompt-input]').attributes('maxlength')).toBe('1200')

        await bar.find('[data-tabula-ai-prompt-input]').setValue('Gamma Inc order PO-555')
        await bar.find('form').trigger('submit')
        await flushPromises()

        expect(calls).toHaveLength(1)
        expect(calls[0]?.url).toBe('/tabula/test-table/ai/quick-create')
        expect(wrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-order_number').element.value).toBe(
            'PO-555',
        )

        // Undo restores prior value ('bad@') and prior precognition error
        await wrapper.find('[data-tabula-quick-create-ai-undo]').trigger('click')
        await flushPromises()
        expect(
            wrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-customer_email').element.value,
        ).toBe('bad@')
        expect(wrapper.find('[data-tabula-quick-create-field="customer_email"]').text()).toContain(
            'Prior precognition email error.',
        )

        // Re-extract via bar and click Dismiss on banner -> clears banner/highlights while preserving drafted values
        await bar.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-quick-create-ai-banner]').exists()).toBe(true)
        await wrapper.find('[data-tabula-quick-create-ai-dismiss]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-quick-create-ai-banner]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-quick-create-ai-filled="order_number"]').exists()).toBe(
            false,
        )
        expect(wrapper.find<HTMLInputElement>('#tabula-qc-orders_qc-order_number').element.value).toBe(
            'PO-555',
        )

        // Switch back to query tab preserves query prompt state
        await queryTab.trigger('click')
        await flushPromises()
        expect(queryTab.attributes('aria-selected')).toBe('true')
        expect(bar.find('[data-tabula-ai-prompt-input]').attributes('maxlength')).toBe('500')

        wrapper.unmount()

        // 4. resetQuickCreate() clears AI prefill state via onQuickCreateReset hook
        const { table } = createScopedTable(createQuickCreateAiPayload(), {
            transport,
            httpClient: client,
            syncUrl: false,
        })
        await table.ai.submitAiQuickCreate('Gamma Inc order PO-555')
        expect(table.ai.quickCreateProposal.value).not.toBeNull()
        expect(table.ai.canUndoQuickCreatePrefill.value).toBe(true)

        table.resetQuickCreate()
        expect(table.ai.quickCreateProposal.value).toBeNull()
        expect(table.ai.quickCreateFilledFields.value).toEqual({})
        expect(table.ai.canUndoQuickCreatePrefill.value).toBe(false)
    })
})
