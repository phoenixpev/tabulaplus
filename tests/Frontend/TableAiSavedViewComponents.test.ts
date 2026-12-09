import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    TableHttpError,
    createColumnSchema,
    createFilterSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type {
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../../resources/js/types/transport'
import type {
    AiSavedViewProposalResponse,
    SavedViewSchema,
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

function createSavedViewUiPayload(overrides?: Parameters<typeof createTablePayload>[0]) {
    return createTablePayload({
        ...overrides,
        schema: {
            name: 'orders_ai_views',
            preference_driver: overrides?.schema?.preference_driver ?? 'database',
            command_palette: true,
            capabilities: {
                saved_views: true,
                shared_views: true,
                keyboard_navigation: true,
                ai_query: true,
                ai_saved_views: true,
                ...(overrides?.schema?.capabilities ?? {}),
            },
            ai: {
                query: true,
                summarize: false,
                import_assist: false,
                saved_views: true,
                max_prompt_length: 160,
                merge_mode: 'merge',
                example_prompts: [],
                allow_row_sample: false,
                ...(overrides?.schema?.ai ?? {}),
            },
            ...(overrides?.schema ?? {}),
        },
        columns: overrides?.columns ?? [
            createColumnSchema({ key: 'order_number', label: 'Order #', pinnable: true, sortable: true }),
            createColumnSchema({ key: 'customer', label: 'Customer', sortable: true }),
            createColumnSchema({ key: 'amount', label: 'Amount', sortable: true }),
            createColumnSchema({ key: 'status', label: 'Status', pinnable: true, sortable: true }),
        ],
        filters: overrides?.filters ?? [
            createFilterSchema({
                key: 'status',
                label: 'Status',
                type: 'select',
                options: [
                    { value: 'pending', label: 'Pending' },
                    { value: 'paid', label: 'Paid' },
                ],
            }),
        ],
        rows: overrides?.rows ?? [
            createTableRow({
                _key: '1',
                cells: { order_number: 'ORD-1', customer: 'Acme', amount: 12000, status: 'pending' },
            }),
        ],
    })
}

function createSampleProposal(
    overrides: Partial<AiSavedViewProposalResponse> = {},
): AiSavedViewProposalResponse {
    return {
        proposal_id: 'aisv_01COMP0001',
        schema_hash: 'mock-schema-hash',
        operation: 'create',
        target_view_id: null,
        converted_from_update: false,
        blocked_target: null,
        duplicate_source_view_id: null,
        name: 'Q4 High-Value',
        group: 'Finance',
        is_shared: false,
        is_default: false,
        is_pinned: false,
        is_locked: false,
        state_patch: {
            filters: { status: 'pending' },
            sort: [{ column: 'amount', direction: 'desc' }],
        },
        ui_patch: {
            columns: {
                visible: ['order_number', 'customer', 'amount'],
            },
        },
        proposed_state: {
            filters: { status: 'pending' },
            search: '',
            sort: [{ column: 'amount', direction: 'desc' }],
            per_page: 15,
            tab: null,
            filter_presets: [],
            group_by: null,
            mode: 'table',
            columns: {
                visible: ['order_number', 'customer', 'amount'],
            },
        },
        applied_chips: [
            { type: 'filter', key: 'status', label: 'Status', value_label: 'Pending' },
            { type: 'sort', key: 'amount', label: 'Sort', value_label: 'Amount desc' },
        ],
        column_chips: [
            {
                type: 'columns_visible',
                key: 'columns.visible',
                label: 'Visible columns',
                value_label: 'Order #, Customer, Amount',
            },
        ],
        permissions: {
            can_share: true,
            can_lock: true,
        },
        quota: {
            used: 3,
            max: 25,
            remaining: 22,
        },
        explanation: 'Creates Q4 High-Value view in Finance.',
        confidence: 0.93,
        ambiguities: [],
        dropped_fields: [],
        warnings: [],
        cached: false,
        ...overrides,
    }
}

describe('AI Saved View Vue Components & Lazy Chunking (FEAT-17)', () => {
    const tempDirs: string[] = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        localStorage.clear()
    })

    afterEach(() => {
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
    })

    it('renders zero AI saved-view triggers and never mounts preview when ai_saved_views is disabled', async () => {
        const transport = createMockTransport()
        const payload = createSavedViewUiPayload({
            schema: {
                capabilities: {
                    saved_views: true,
                    ai_query: true,
                    ai_saved_views: false,
                },
                ai: {
                    query: true,
                    summarize: false,
                    import_assist: false,
                    saved_views: false,
                    max_prompt_length: 160,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-saved-view-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-saved-view-modal]').exists()).toBe(false)

        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-query-to-view]').exists()).toBe(false)

        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(wrapper.find('[data-tabula-command-item="ai:saved_view"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('emits TableAiSavedViewPreview.vue in a separate async chunk (0 KB initial bundle impact)', async () => {
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-aisv-vite-'))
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

        expect(entryModules.some((id) => id.endsWith('/TableAiSavedViewPreview.vue'))).toBe(false)
        expect(asyncModules.some((id) => id.endsWith('/TableAiSavedViewPreview.vue'))).toBe(true)
    }, 30_000)

    it('supports opening from TableViewsBar, editing metadata/chips, share/lock gating, confirm -> save_view, and Escape focus restore', async () => {
        const transport = createMockTransport()
        const persistedView: SavedViewSchema = {
            id: 'view_saved_1',
            name: 'User Renamed Q4 View',
            group: 'Executive',
            is_preset: false,
            is_shared: true,
            is_locked: false,
            is_pinned: false,
            is_default: true,
            can_edit: true,
            state: {
                filters: { status: 'pending' },
                columns: { visible: ['order_number', 'customer', 'amount'] },
            },
        }
        transport.setSetHandler(() => ({ ok: true, view: persistedView }))

        const proposal = createSampleProposal()
        const { client, calls } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: proposal,
        }))

        const payload = createSavedViewUiPayload({
            dynamic: {
                views: [
                    {
                        id: 'v_existing',
                        name: 'Existing Ops',
                        group: 'Operations',
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: {},
                    },
                ],
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const trigger = wrapper.find('[data-tabula-ai-saved-view-trigger]')
        expect(trigger.exists()).toBe(true)
        ;(trigger.element as HTMLElement).focus()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-ai-saved-view-modal]')
        expect(modal.exists()).toBe(true)
        expect(modal.attributes('role')).toBe('dialog')
        expect(modal.attributes('aria-modal')).toBe('true')
        expect(modal.element.contains(document.activeElement)).toBe(true)

        // Escape dismisses modal and restores focus to trigger
        await modal.trigger('keydown.escape')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-saved-view-modal]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        // Re-open, submit prompt, inspect proposal preview
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const promptInput = wrapper.find('[data-tabula-ai-saved-view-prompt]')
        expect(promptInput.attributes('maxlength')).toBe('160')
        await promptInput.setValue('Save high value pending orders in Finance')
        await wrapper.find('[data-tabula-ai-saved-view-submit]').trigger('click')
        await flushPromises()

        expect(calls).toHaveLength(1)
        const preview = wrapper.find('[data-tabula-ai-saved-view-preview]')
        expect(preview.exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-saved-view-converted-banner]').exists()).toBe(false)
        expect(preview.text()).toContain('3 / 25')

        // Existing group names appear in datalist
        const datalistOptions = wrapper
            .findAll('datalist option')
            .map((opt) => opt.attributes('value'))
        expect(datalistOptions).toContain('Operations')

        // Share & lock checkboxes are present; lock disabled until share is checked
        const sharedBox = wrapper.find<HTMLInputElement>('[data-tabula-ai-saved-view-shared]')
        const lockedBox = wrapper.find<HTMLInputElement>('[data-tabula-ai-saved-view-locked]')
        expect(sharedBox.exists()).toBe(true)
        expect(lockedBox.exists()).toBe(true)
        expect(lockedBox.element.disabled).toBe(true)

        await sharedBox.setValue(true)
        await flushPromises()
        expect(lockedBox.element.disabled).toBe(false)

        // Edit name, group, default, and toggle off sort chip
        await wrapper.find('[data-tabula-ai-saved-view-name]').setValue('User Renamed Q4 View')
        await wrapper.find('[data-tabula-ai-saved-view-group]').setValue('Executive')
        await wrapper.find<HTMLInputElement>('[data-tabula-ai-saved-view-default]').setValue(true)

        expect(wrapper.find('[data-tabula-ai-saved-view-state-chips]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-ai-saved-view-column-chips]').exists()).toBe(true)
        const sortChip = wrapper.find('[data-tabula-ai-saved-view-chip="sort:amount"]')
        expect(sortChip.attributes('aria-pressed')).toBe('true')
        await sortChip.trigger('click')
        expect(sortChip.attributes('aria-pressed')).toBe('false')

        // Refine focuses prompt input without closing
        await wrapper.find('[data-tabula-ai-saved-view-refine]').trigger('click')
        expect(document.activeElement).toBe(promptInput.element)

        // Confirm saves edited metadata and reverted state via POST /set
        await wrapper.find('[data-tabula-ai-saved-view-confirm]').trigger('click')
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'save_view',
            name: 'User Renamed Q4 View',
            group: 'Executive',
            is_default: true,
            is_shared: true,
            is_locked: false,
            state: {
                filters: { status: 'pending' },
                sort: [],
                columns: { visible: ['order_number', 'customer', 'amount'] },
            },
        })
        expect(wrapper.find('[data-tabula-ai-saved-view-modal]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('renders converted-to-copy banner, hides Share/Lock when disallowed, opens from AssistantBar and CommandPalette, and escapes XSS', async () => {
        const transport = createMockTransport()
        const xss = '<img src=x onerror=alert(1)><script>window.__xss=1</script>'
        const convertedProposal = createSampleProposal({
            operation: 'create',
            target_view_id: null,
            converted_from_update: true,
            blocked_target: {
                view_id: 'preset:vip',
                name: `VIP ${xss}`,
                reason: 'preset',
            },
            duplicate_source_view_id: 'preset:vip',
            name: `Copy ${xss}`,
            group: `Group ${xss}`,
            explanation: `Explanation ${xss}`,
            warnings: [`Warning ${xss}`],
            ambiguities: [`Ambiguity ${xss}`],
            dropped_fields: ['secret_col'],
            permissions: { can_share: false, can_lock: false },
        })

        const { client } = createStubHttpClient(() => ({
            status: 200,
            headers: {},
            data: convertedProposal,
        }))

        const payload = createSavedViewUiPayload()
        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. Open via TableAiAssistantBar button pre-seeding prompt
        await wrapper.find('[data-tabula-ai-query-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-ai-prompt-input]').setValue('Add EUR filter to VIP')
        const toViewBtn = wrapper.find('[data-tabula-ai-query-to-view]')
        expect(toViewBtn.exists()).toBe(true)
        await toViewBtn.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const promptInput = wrapper.find<HTMLTextAreaElement | HTMLInputElement>(
            '[data-tabula-ai-saved-view-prompt]',
        )
        expect(promptInput.element.value).toBe('Add EUR filter to VIP')

        await wrapper.find('[data-tabula-ai-saved-view-submit]').trigger('click')
        await flushPromises()

        const banner = wrapper.find('[data-tabula-ai-saved-view-converted-banner]')
        expect(banner.exists()).toBe(true)
        expect(banner.text()).toContain(xss)
        expect(wrapper.find('[data-tabula-ai-saved-view-warnings]').text()).toContain('secret_col')
        expect(wrapper.find('[data-tabula-ai-saved-view-warnings]').text()).toContain(xss)

        // Share & Lock checkboxes hidden when permissions.can_share / can_lock are false
        expect(wrapper.find('[data-tabula-ai-saved-view-shared]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-ai-saved-view-locked]').exists()).toBe(false)

        // Primary confirm button shows Save as Personal Copy
        expect(wrapper.find('[data-tabula-ai-saved-view-confirm]').text()).toBe(
            'Save as Personal Copy',
        )

        // XSS safety: zero injected img or script elements
        const modal = wrapper.find('[data-tabula-ai-saved-view-modal]')
        expect(modal.text()).toContain(xss)
        expect(modal.findAll('img')).toHaveLength(0)
        expect(modal.findAll('script')).toHaveLength(0)

        // Cancel discards proposal and closes modal
        await wrapper.find('[data-tabula-ai-saved-view-cancel]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-ai-saved-view-modal]').exists()).toBe(false)

        // 2. Open via TableCommandPalette ai:saved_view item
        await wrapper.find('[data-tabula-command-palette-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const cmdItem = wrapper.find('[data-tabula-command-item="ai:saved_view"]')
        expect(cmdItem.exists()).toBe(true)
        await cmdItem.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-ai-saved-view-modal]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('renders error alert, supports #ai-saved-view slot override, and applies ui.aiSavedViewModal class', async () => {
        const transport = createMockTransport()
        const { client } = createStubHttpClient(() =>
            Promise.reject(
                new TableHttpError({
                    message: 'Quota exceeded for this table.',
                    status: 422,
                    code: 'ai_view_quota_exceeded',
                    detail: 'used=25 max=25',
                }),
            ),
        )

        const payload = createSavedViewUiPayload()

        // Custom #ai-saved-view slot override
        const slotted = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
            },
            slots: {
                'ai-saved-view': ({ ai, open, close }) =>
                    h(
                        'div',
                        { 'data-custom-ai-saved-view': String(open), onClick: close },
                        String(ai.canSavedViews.value),
                    ),
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(slotted.find('[data-custom-ai-saved-view="false"]').text()).toBe('true')
        await slotted.find('[data-tabula-ai-saved-view-trigger]').trigger('click')
        expect(slotted.find('[data-custom-ai-saved-view="true"]').exists()).toBe(true)
        slotted.unmount()

        // ui.aiSavedViewModal class & error banner
        const styled = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: { syncUrl: false, httpClient: client },
                ui: { aiSavedViewModal: 'custom-ai-saved-view-modal' },
            },
            attachTo: document.body,
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await styled.find('[data-tabula-ai-saved-view-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = styled.find('[data-tabula-ai-saved-view-modal]')
        expect(modal.classes()).toContain('custom-ai-saved-view-modal')

        await styled.find('[data-tabula-ai-saved-view-prompt]').setValue('New view')
        await styled.find('[data-tabula-ai-saved-view-submit]').trigger('click')
        await flushPromises()

        const errorEl = styled.find('[data-tabula-ai-saved-view-error]')
        expect(errorEl.exists()).toBe(true)
        expect(errorEl.attributes('role')).toBe('alert')
        expect(errorEl.text()).toContain('Quota exceeded for this table.')
        expect(errorEl.text()).toContain('used=25 max=25')

        styled.unmount()
    })
})
