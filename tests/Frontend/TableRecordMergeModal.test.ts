import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { type DOMWrapper, flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { resolveIcon } from '../../resources/js/icons'
import {
    createMergeAction,
    type MockMergePreviewCall,
    type MockMergePreviewHandler,
} from '@tabula/testing'
import { createMockTransport } from '../../resources/js/testing/createMockTransport'
import {
    createColumnSchema,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing/createTablePayload'
import { TableHttpError } from '../../resources/js/transports/types'
import type { UseTableMergeReturn } from '../../resources/js/types/components'
import type { ActionExecutionResponse, MergeRecordsPreviewResponse } from '../../resources/js/types/wire'
import tabula from '../../resources/js/vite-plugin.mjs'

const { mockRouter } = vi.hoisted(() => ({
    mockRouter: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

vi.mock('@inertiajs/vue3', async () => {
    const vueMod = await import('vue')
    return {
        router: mockRouter,
        Link: vueMod.defineComponent({
            name: 'InertiaLinkStub',
            props: {
                href: { type: String, required: true },
            },
            setup(props, { attrs, slots }) {
                return () =>
                    vueMod.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

async function settleModal(): Promise<void> {
    await vi.dynamicImportSettled()
    await flushPromises()
    await nextTick()
    await vi.dynamicImportSettled()
    await flushPromises()
}

function buildModalPreview(
    overrides: Partial<MergeRecordsPreviewResponse> = {},
): MergeRecordsPreviewResponse {
    return {
        ok: true,
        kind: 'record_merge',
        action: 'merge_records',
        merge_token: 'tb_mrg_modal_1',
        expires_at: '2026-12-09T20:30:00+00:00',
        recommended_master_key: 'tb1_c1',
        master_key: 'tb1_c1',
        duplicate_keys: ['tb1_c2'],
        records: [
            {
                _key: 'tb1_c1',
                _version: 'v1',
                display_label: 'Acme North',
                is_master: true,
                is_recommended_master: true,
                lock_holder: null,
            },
            {
                _key: 'tb1_c2',
                _version: 'v2',
                display_label: 'Acme Subsidiary',
                is_master: false,
                is_recommended_master: false,
                lock_holder: null,
            },
        ],
        fields: [
            {
                key: 'name',
                label: 'Account Name',
                strategy: 'pick',
                allow_custom_input: true,
                has_difference: true,
                values_by_row: {
                    tb1_c1: { raw: 'Acme North', display: 'Acme North', is_empty: false },
                    tb1_c2: { raw: 'Acme Subsidiary', display: 'Acme Subsidiary', is_empty: false },
                },
                resolved_value: 'Acme North',
                resolved_display: 'Acme North',
                selected_source: 'row',
                selected_row_key: 'tb1_c1',
                validation_errors: [],
            },
            {
                key: 'country',
                label: 'Country',
                strategy: 'pick',
                allow_custom_input: false,
                has_difference: false,
                values_by_row: {
                    tb1_c1: { raw: 'US', display: 'US', is_empty: false },
                    tb1_c2: { raw: 'US', display: 'US', is_empty: false },
                },
                resolved_value: 'US',
                resolved_display: 'US',
                selected_source: 'row',
                selected_row_key: 'tb1_c1',
                validation_errors: [],
            },
            {
                key: 'tags',
                label: 'Tags',
                strategy: 'concat_unique',
                allow_custom_input: false,
                has_difference: true,
                values_by_row: {
                    tb1_c1: { raw: ['vip'], display: 'vip', is_empty: false },
                    tb1_c2: { raw: ['priority'], display: 'priority', is_empty: false },
                },
                resolved_value: ['vip', 'priority'],
                resolved_display: 'vip, priority',
                selected_source: 'strategy',
                selected_row_key: null,
                validation_errors: [],
            },
        ],
        relation_impacts: [
            {
                relation: 'orders',
                label: 'Orders',
                count: 4,
                overlap_count: 0,
                description: null,
                counts_by_row: { tb1_c2: 4 },
            },
            {
                relation: 'lists',
                label: 'Lists',
                count: 3,
                overlap_count: 2,
                description: 'Overlapping pivot rows deduplicated',
                counts_by_row: { tb1_c2: 3 },
            },
        ],
        disposition: {
            mode: 'soft_delete',
            summary: '1 duplicate record(s) will be soft-deleted.',
        },
        conflicts: [],
        locks: [],
        requires_approval: false,
        approval_chain: null,
        danger_confirm: null,
        can_commit: true,
        ...overrides,
    }
}

describe('TableRecordMergeModal UI, lazy chunking & accessibility (FEAT-43)', () => {
    const tempDirs: string[] = []
    const mountedWrappers: Array<{ unmount: () => void }> = []

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
        mockRouter.get.mockReset()
        mockRouter.visit.mockReset()
    })

    afterEach(() => {
        while (mountedWrappers.length > 0) {
            mountedWrappers.pop()?.unmount()
        }
        while (tempDirs.length > 0) {
            const dir = tempDirs.pop()
            if (dir) {
                fs.rmSync(dir, { recursive: true, force: true })
            }
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it(
        'emits TableRecordMergeModal.vue in an async chunk so tables without MergeRecordsAction pay 0 KB upfront',
        { timeout: 30_000 },
        async () => {
            const gitMergeCamel = resolveIcon('gitMerge') as { name?: string }
            const gitMergeKebab = resolveIcon('git-merge') as { name?: string }
            expect(gitMergeCamel.name).toBe('TabulaIconGitMerge')
            expect(gitMergeKebab.name).toBe('TabulaIconGitMerge')

            const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-merge-vite-'))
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

            const entryChunk = chunks.find((chunk) => chunk.isEntry)
            const asyncChunks = chunks.filter((chunk) => !chunk.isEntry)

            expect(entryChunk).toBeDefined()
            expect(
                entryChunk?.moduleIds.some((id) => id.endsWith('/TableRecordMergeModal.vue')),
            ).toBe(false)
            expect(
                asyncChunks.some((chunk) =>
                    chunk.moduleIds.some((id) => id.endsWith('/TableRecordMergeModal.vue')),
                ),
            ).toBe(true)
        },
    )

    it('never mounts TableRecordMergeModal until a merge action opens, then renders matrix, impacts, differences toggle & custom inputs', async () => {
        vi.useFakeTimers()

        const mergeAction = createMergeAction()
        const transport = createMockTransport()
        transport.setMergePreviewHandler(async (call) =>
            buildModalPreview({
                merge_token: `tb_mrg_live_${transport.mergePreviewCalls.length}`,
                master_key: call.payload.master_key ?? 'tb1_c1',
                fields: buildModalPreview().fields.map((f) => {
                    if (f.key === 'name' && call.payload.field_choices?.['name']?.source === 'custom') {
                        const customVal = String(call.payload.field_choices['name'].value ?? '')
                        return {
                            ...f,
                            selected_source: 'custom' as const,
                            selected_row_key: null,
                            resolved_value: customVal,
                            resolved_display: customVal,
                        }
                    }
                    return f
                }),
            }),
        )

        const payload = createTablePayload({
            schema: {
                name: 'accounts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            columns: [
                createColumnSchema({ key: 'id', label: 'ID' }),
                createColumnSchema({ key: 'name', label: 'Account Name' }),
            ],
            rows: [
                createTableRow({ _key: 'tb1_c1', _version: 'v1', cells: { id: 1, name: 'Acme North' } }),
                createTableRow({ _key: 'tb1_c2', _version: 'v2', cells: { id: 2, name: 'Acme Subsidiary' } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)
        await settleModal()

        // Never mounted before opening
        expect(wrapper.find('[data-tabula-merge-modal]').exists()).toBe(false)
        expect(transport.mergePreviewCalls).toHaveLength(0)

        // Select two rows and click Merge Records in bulk bar
        await wrapper.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()

        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        const modal = wrapper.find('[data-tabula-merge-modal]')
        expect(modal.exists()).toBe(true)
        expect(modal.find('[data-tabula-merge-table]').exists()).toBe(true)

        // Master radio cards & badges
        const masterA = modal.find('[data-tabula-merge-master-option="tb1_c1"]')
        const masterB = modal.find('[data-tabula-merge-master-option="tb1_c2"]')
        expect(masterA.attributes('aria-checked')).toBe('true')
        expect(masterA.text()).toContain('Master')
        expect(masterA.text()).toContain('Recommended')
        expect(masterB.attributes('aria-checked')).toBe('false')

        // Differences toggle filters unchanged `country` row
        expect(modal.find('[data-tabula-merge-field="country"]').exists()).toBe(true)
        await modal.find('[data-tabula-merge-diff-toggle]').setValue(true)
        await nextTick()
        expect(modal.find('[data-tabula-merge-field="country"]').exists()).toBe(false)
        expect(modal.find('[data-tabula-merge-field="name"]').exists()).toBe(true)
        expect(modal.find('[data-tabula-merge-field="tags"]').exists()).toBe(true)

        // Live impact panel renders relation counts & pivot deduplication badge
        const impactPanel = modal.find('[data-tabula-merge-impact]')
        expect(impactPanel.text()).toContain('Orders:')
        expect(impactPanel.text()).toContain('+4')
        expect(impactPanel.text()).toContain('2 duplicate(s) deduplicated')
        expect(impactPanel.text()).toContain('1 duplicate record(s) will be soft-deleted.')

        // Custom value toggle & input updates field choice and debounces preview
        await modal.find('[data-tabula-merge-custom-toggle="name"]').trigger('click')
        await nextTick()
        const customInput = modal.find('[data-tabula-merge-custom-input="name"]')
        expect(customInput.exists()).toBe(true)
        await customInput.setValue('Acme Global LLC')
        await vi.advanceTimersByTimeAsync(250)
        await settleModal()

        expect(transport.mergePreviewCalls).toHaveLength(2)
        expect(modal.text()).toContain('Acme Global LLC')
    })

    it('enforces locks, blockers, dangerConfirm, approval handoff note, 409 refresh, a11y navigation, and XSS escaping', async () => {
        const mergeAction = createMergeAction({
            merge_config: {
                has_danger_confirm: true,
                danger_confirm_phrase: 'MERGE-ACME',
                has_approval_gate: true,
            },
        })
        const transport = createMockTransport()

        // Preview #1: foreign lock + blocker conflict
        transport.enqueueMergePreviewResponse(
            buildModalPreview({
                merge_token: 'tb_mrg_locked',
                records: [
                    {
                        _key: 'tb1_c1',
                        _version: 'v1',
                        display_label: '<img src=x onerror=alert(1)> Master',
                        is_master: true,
                        is_recommended_master: true,
                        lock_holder: null,
                    },
                    {
                        _key: 'tb1_c2',
                        _version: 'v2',
                        display_label: 'Duplicate Two',
                        is_master: false,
                        is_recommended_master: false,
                        lock_holder: {
                            user_id: 42,
                            name: 'Jane Editor',
                            expires_at: '2026-12-09T20:10:00Z',
                        },
                    },
                ],
                fields: [
                    {
                        key: 'name',
                        label: 'Account Name',
                        strategy: 'pick',
                        allow_custom_input: false,
                        has_difference: true,
                        values_by_row: {
                            tb1_c1: {
                                raw: '<script>evil()</script>',
                                display: '<script>evil()</script>',
                                is_empty: false,
                            },
                            tb1_c2: { raw: 'Safe Co', display: 'Safe Co', is_empty: false },
                        },
                        resolved_value: '<script>evil()</script>',
                        resolved_display: '<script>evil()</script>',
                        selected_source: 'row',
                        selected_row_key: 'tb1_c1',
                        validation_errors: [],
                    },
                ],
                locks: [
                    {
                        row_key: 'tb1_c2',
                        display_label: 'Duplicate Two',
                        locked_by: {
                            user_id: 42,
                            name: 'Jane Editor',
                            expires_at: '2026-12-09T20:10:00Z',
                        },
                    },
                ],
                conflicts: [
                    {
                        code: 'has_one_conflict',
                        severity: 'blocker',
                        message: 'Both records own a primary profile <img src=x onerror=alert(2)>',
                        field: null,
                        row_keys: ['tb1_c1', 'tb1_c2'],
                    },
                ],
                can_commit: false,
            }),
        )

        const payload = createTablePayload({
            schema: {
                name: 'accounts',
                dir: 'ltr',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [
                createTableRow({ _key: 'tb1_c1', _version: 'v1', cells: { id: 1, name: 'A' } }),
                createTableRow({ _key: 'tb1_c2', _version: 'v2', cells: { id: 2, name: 'B' } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)
        await settleModal()

        await wrapper.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        const modal = wrapper.find('[data-tabula-merge-modal]')
        const dialog = modal.find('[role="dialog"]')
        expect(dialog.attributes('aria-modal')).toBe('true')
        expect(dialog.attributes('aria-labelledby')).toBe('tabula-merge-title')
        expect(modal.find('[role="status"][aria-live="polite"]').exists()).toBe(true)
        expect(modal.find('[aria-live="assertive"]').exists()).toBe(true)

        // XSS: zero injected DOM nodes, content rendered as escaped text
        expect(modal.element.querySelectorAll('img, script').length).toBe(0)
        expect(modal.text()).toContain('<img src=x onerror=alert(1)>')
        expect(modal.text()).toContain('<script>evil()</script>')
        expect(modal.text()).toContain('Both records own a primary profile <img src=x onerror=alert(2)>')

        // Blocker & lock alerts keep commit disabled
        const alerts = modal.findAll('[role="alert"]')
        expect(alerts.length).toBeGreaterThanOrEqual(2)
        expect(modal.find('[data-tabula-merge-commit]').attributes('disabled')).toBeDefined()

        // Preview #2: unblocked, requires_approval + danger_confirm
        transport.enqueueMergePreviewResponse(
            buildModalPreview({
                merge_token: 'tb_mrg_ready_approval',
                requires_approval: true,
                approval_chain: { key: 'finance_merge', stages_count: 2, maker_checker: true },
                danger_confirm: {
                    phrase: 'MERGE-ACME',
                    title: 'Irreversible Merge',
                    message: 'Please type MERGE-ACME before continuing.',
                },
                locks: [],
                conflicts: [],
                can_commit: true,
            }),
        )

        // Trigger refresh manually via composable or wait for radiogroup keyboard nav check
        // Wait: preview doesn't have refresh button while preview != null and conflictState == null,
        // so simulate triggering a field choice or calling refreshPreviewNow directly isn't needed if we enqueue 409 first? No, can't commit while can_commit=false! Let's switch master via radiogroup ArrowRight!
        vi.useFakeTimers()
        const masterOneBtn = modal.find('[data-tabula-merge-master-option="tb1_c1"]')
        ;(masterOneBtn.element as HTMLElement).focus()
        await masterOneBtn.trigger('keydown', { key: 'ArrowRight' })
        await vi.advanceTimersByTimeAsync(250)
        vi.useRealTimers()
        await settleModal()

        // Now Preview #2 is active with requires_approval + dangerConfirm
        expect(modal.find('[data-tabula-merge-approval-notice]').exists()).toBe(true)
        expect(modal.find('[data-tabula-merge-approval-notice]').text()).toContain('finance_merge')
        const commitBtn = modal.find('[data-tabula-merge-commit]')
        expect(commitBtn.text()).toContain('Submit Merge for Approval')
        expect(commitBtn.attributes('disabled')).toBeDefined()

        // Enter wrong then exact danger confirm phrase & approval note
        await modal.find('[data-tabula-merge-confirm-input]').setValue('NOPE')
        expect(commitBtn.attributes('disabled')).toBeDefined()
        await modal.find('[data-tabula-merge-confirm-input]').setValue('MERGE-ACME')
        const noteEl = modal.find('[data-tabula-merge-approval-note]')
        await noteEl.setValue('Customer requested account consolidation')
        await nextTick()
        expect((noteEl.element as HTMLTextAreaElement).value).toBe(
            'Customer requested account consolidation',
        )
        expect(commitBtn.attributes('disabled')).toBeUndefined()

        // Commit returns 409 Conflict -> Refresh Preview banner appears
        transport.enqueueActionResponse(
            new TableHttpError({
                status: 409,
                code: 'merge_token_expired',
                message: 'Your merge preview expired. Refresh the preview to continue.',
            }),
        )
        await commitBtn.trigger('click')
        await flushPromises()
        await nextTick()

        expect(modal.find('[data-tabula-merge-refresh-preview]').exists()).toBe(true)
        expect(commitBtn.attributes('disabled')).toBeDefined()

        // Click Refresh Preview -> fetches Preview #3
        transport.enqueueMergePreviewResponse(
            buildModalPreview({
                merge_token: 'tb_mrg_refreshed_3',
                requires_approval: true,
                approval_chain: { key: 'finance_merge', stages_count: 2, maker_checker: true },
                danger_confirm: {
                    phrase: 'MERGE-ACME',
                    title: 'Irreversible Merge',
                    message: 'Please type MERGE-ACME before continuing.',
                },
                can_commit: true,
            }),
        )
        await modal.find('[data-tabula-merge-refresh-preview]').trigger('click')
        await flushPromises()
        await nextTick()
        expect(modal.find('[data-tabula-merge-refresh-preview]').exists()).toBe(false)

        // Keyboard radiogroup ArrowRight selects duplicate column cell inside field row
        transport.enqueueMergePreviewResponse(
            buildModalPreview({
                merge_token: 'tb_mrg_refreshed_4',
                requires_approval: true,
                approval_chain: { key: 'finance_merge', stages_count: 2, maker_checker: true },
                danger_confirm: {
                    phrase: 'MERGE-ACME',
                    title: 'Irreversible Merge',
                    message: 'Please type MERGE-ACME before continuing.',
                },
                can_commit: true,
            }),
        )
        vi.useFakeTimers()
        const firstCell = modal.find('[data-tabula-merge-cell="name:tb1_c1"]')
        ;(firstCell.element as HTMLElement).focus()
        await firstCell.trigger('keydown', { key: 'ArrowRight' })
        await vi.advanceTimersByTimeAsync(250)
        vi.useRealTimers()
        await settleModal()
        const secondCell = modal.find('[data-tabula-merge-cell="name:tb1_c2"]')
        expect(secondCell.attributes('aria-checked')).toBe('true')

        // Commit in-flight: Escape must NOT close modal while isCommitting === true
        let resolveCommit!: (value: ActionExecutionResponse) => void
        transport.setActionHandler(
            () =>
                new Promise<ActionExecutionResponse>((resolve) => {
                    resolveCommit = resolve
                }),
        )
        await commitBtn.trigger('click')
        await nextTick()

        expect(modal.find('[data-tabula-merge-close]').attributes('disabled')).toBeDefined()
        await modal.trigger('keydown', { key: 'Escape' })
        await nextTick()
        expect(wrapper.find('[data-tabula-merge-modal]').exists()).toBe(true)

        resolveCommit({
            ok: true,
            status: 'info',
            message: 'Merge submitted for approval.',
            refresh: 'table',
            clear_selection: true,
            redirect: null,
            download: null,
            undo: null,
            row: null,
            meta: {
                merge: {
                    approval_status: 'pending',
                    approval_request_id: 'req_1',
                    chain_key: 'finance_merge',
                },
            },
        })
        await flushPromises()
        await nextTick()

        expect(wrapper.find('[data-tabula-merge-modal]').exists()).toBe(false)
        const firstFailedCall = transport.actionCalls[0]
        if (firstFailedCall?.payload.scope === 'bulk') {
            expect(firstFailedCall.payload.input).toMatchObject({
                approval_note: 'Customer requested account consolidation',
                confirm_phrase: 'MERGE-ACME',
            })
        }
        const submittedCall = transport.actionCalls[transport.actionCalls.length - 1]
        if (submittedCall?.payload.scope === 'bulk') {
            expect(submittedCall.payload.input).toMatchObject({
                approval_note: 'Customer requested account consolidation',
                confirm_phrase: 'MERGE-ACME',
            })
        } else {
            throw new Error('Expected bulk commit action payload.')
        }
    })

    it('closes on Escape when idle, supports RTL ArrowLeft radiogroup navigation, and honors #record-merge-modal slot override', async () => {
        const mergeAction = createMergeAction()
        const transport = createMockTransport()
        transport.enqueueMergePreviewResponse(buildModalPreview())

        const payload = createTablePayload({
            schema: {
                name: 'accounts',
                dir: 'rtl',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [
                createTableRow({ _key: 'tb1_c1', cells: { id: 1, name: 'A' } }),
                createTableRow({ _key: 'tb1_c2', cells: { id: 2, name: 'B' } }),
            ],
        })

        // 1. RTL + Escape dismiss when idle
        const rtlWrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        mountedWrappers.push(rtlWrapper)
        await settleModal()

        await rtlWrapper.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
        await rtlWrapper.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await rtlWrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        const rtlModal = rtlWrapper.find('[data-tabula-merge-modal]')
        expect(rtlModal.find('[role="dialog"]').attributes('dir')).toBe('rtl')

        // In RTL, ArrowLeft advances toward the next radio option in visual order
        const firstRtlCell = rtlModal.find('[data-tabula-merge-cell="name:tb1_c1"]')
        ;(firstRtlCell.element as HTMLElement).focus()
        await firstRtlCell.trigger('keydown', { key: 'ArrowLeft' })
        await flushPromises()
        expect(rtlModal.find('[data-tabula-merge-cell="name:tb1_c2"]').attributes('aria-checked')).toBe('true')

        await rtlModal.trigger('keydown', { key: 'Escape' })
        await nextTick()
        expect(rtlWrapper.find('[data-tabula-merge-modal]').exists()).toBe(false)

        // 2. Scoped slot #record-merge-modal override
        transport.enqueueMergePreviewResponse(buildModalPreview())
        const slotWrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            slots: {
                'record-merge-modal': (slotProps: {
                    merge: UseTableMergeReturn
                    close: () => void
                }) =>
                    h('div', { 'data-custom-merge-slot': 'true' }, [
                        h('span', slotProps.merge.preview.value?.master_key ?? 'none'),
                        h(
                            'button',
                            {
                                type: 'button',
                                'data-custom-merge-close': 'true',
                                onClick: slotProps.close,
                            },
                            'Close Custom',
                        ),
                    ]),
            },
            attachTo: document.body,
        })
        mountedWrappers.push(slotWrapper)
        await settleModal()

        await slotWrapper.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
        await slotWrapper.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await slotWrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        expect(slotWrapper.find('[data-tabula-merge-modal]').exists()).toBe(false)
        const customSlot = slotWrapper.find('[data-custom-merge-slot="true"]')
        expect(customSlot.exists()).toBe(true)
        expect(customSlot.text()).toContain('tb1_c1')

        await customSlot.find('[data-custom-merge-close="true"]').trigger('click')
        await nextTick()
        expect(slotWrapper.find('[data-custom-merge-slot="true"]').exists()).toBe(false)
    })

    it('preserves custom input mode when pressing ArrowLeft, ArrowRight, Home, or End inside custom value input', async () => {
        const mergeAction = createMergeAction()
        const previewCalls: MockMergePreviewCall[] = []
        const previewHandler: MockMergePreviewHandler = async (call) => {
            previewCalls.push(call)
            return buildModalPreview({
                merge_token: `tb_mrg_key_test_${previewCalls.length}`,
            })
        }
        const transport = createMockTransport()
        transport.setMergePreviewHandler(previewHandler)

        const payload = createTablePayload({
            schema: {
                name: 'accounts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [
                createTableRow({ _key: 'tb1_c1', _version: 'v1', cells: { id: 1, name: 'Acme North' } }),
                createTableRow({ _key: 'tb1_c2', _version: 'v2', cells: { id: 2, name: 'Acme Subsidiary' } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)
        await settleModal()

        await wrapper.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        const modal = wrapper.find('[data-tabula-merge-modal]')
        const customToggle = modal.find('[data-tabula-merge-custom-toggle="name"]')
        await customToggle.trigger('click')
        await nextTick()

        expect(customToggle.attributes('aria-checked')).toBe('true')
        expect(modal.find('[data-tabula-merge-cell="name:tb1_c1"]').attributes('aria-checked')).toBe('false')

        const customInput = modal.find('[data-tabula-merge-custom-input="name"]')
        expect(customInput.exists()).toBe(true)
        ;(customInput.element as HTMLInputElement).focus()

        for (const key of ['ArrowLeft', 'ArrowRight', 'Home', 'End']) {
            await customInput.trigger('keydown', { key })
            await nextTick()
            expect(customToggle.attributes('aria-checked')).toBe('true')
            expect(modal.find('[data-tabula-merge-cell="name:tb1_c1"]').attributes('aria-checked')).toBe('false')
            expect(document.activeElement).toBe(customInput.element)
        }
    })

    it('preserves native table row semantics with descriptive radio labels and exposes Refresh Preview on re-preview failure', async () => {
        vi.useFakeTimers()

        const mergeAction = createMergeAction()
        const transport = createMockTransport()
        transport.enqueueMergePreviewResponse(buildModalPreview({ merge_token: 'tb_mrg_initial_1' }))
        transport.enqueueMergePreviewResponse(
            new TableHttpError({
                status: 500,
                message: 'Preview recalculation failed',
            }),
        )
        transport.enqueueMergePreviewResponse(buildModalPreview({ merge_token: 'tb_mrg_retried_2' }))

        const payload = createTablePayload({
            schema: {
                name: 'accounts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [
                createTableRow({ _key: 'tb1_c1', _version: 'v1', cells: { id: 1, name: 'Acme North' } }),
                createTableRow({ _key: 'tb1_c2', _version: 'v2', cells: { id: 2, name: 'Acme Subsidiary' } }),
            ],
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)
        await settleModal()

        await wrapper.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        const modal = wrapper.find('[data-tabula-merge-modal]')
        const mergeTable = modal.find('[data-tabula-merge-table]')
        expect(mergeTable.exists()).toBe(true)

        // Native table row hierarchy must never be overridden with role="radiogroup"
        const tableRows = mergeTable.findAll('tr')
        expect(tableRows.length).toBeGreaterThanOrEqual(2)
        for (const tr of tableRows) {
            expect(tr.attributes('role')).toBeUndefined()
            expect(tr.attributes('aria-label')).toBeUndefined()
        }

        // Master and cell radio buttons have descriptive aria-label text
        const masterOne = modal.find('[data-tabula-merge-master-option="tb1_c1"]')
        expect(masterOne.attributes('aria-label')).toContain('Surviving (Master) Record: Acme North')
        const cellTwo = modal.find('[data-tabula-merge-cell="name:tb1_c2"]')
        expect(cellTwo.attributes('aria-label')).toContain('Account Name: Acme Subsidiary')
        expect(modal.find('[data-tabula-merge-strategy-option="tags"]').attributes('aria-label')).toContain('Tags:')
        expect(modal.find('[data-tabula-merge-custom-toggle="name"]').attributes('aria-label')).toContain('Account Name:')

        // Trigger a field change whose debounced re-preview fails while preview !== null
        await cellTwo.trigger('click')
        await vi.advanceTimersByTimeAsync(250)
        await settleModal()

        expect(modal.text()).toContain('Preview recalculation failed')
        expect(modal.find('[data-tabula-merge-commit]').attributes('disabled')).toBeDefined()
        const retryBtn = modal.find('[data-tabula-merge-refresh-preview]')
        expect(retryBtn.exists()).toBe(true)

        // Clicking Refresh Preview retries and restores commit readiness
        await retryBtn.trigger('click')
        await settleModal()
        expect(modal.find('[data-tabula-merge-refresh-preview]').exists()).toBe(false)
        expect(modal.find('[data-tabula-merge-commit]').attributes('disabled')).toBeUndefined()
    })

    it('owns every role="radio" button via aria-owns in labeled sr-only role="radiogroup" containers across differencesOnly and control toggles', async () => {
        const mergeAction = createMergeAction()
        const transport = createMockTransport()
        const richPreview = buildModalPreview({
            fields: [
                ...buildModalPreview().fields,
                {
                    key: 'score',
                    label: 'Score',
                    strategy: 'max',
                    allow_custom_input: true,
                    has_difference: true,
                    values_by_row: {
                        tb1_c1: { raw: 10, display: '10', is_empty: false },
                        tb1_c2: { raw: 25, display: '25', is_empty: false },
                    },
                    resolved_value: 25,
                    resolved_display: '25',
                    selected_source: 'strategy',
                    selected_row_key: null,
                    validation_errors: [],
                },
            ],
        })
        transport.setMergePreviewHandler(async () => richPreview)

        const payload = createTablePayload({
            schema: {
                name: 'accounts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [
                createTableRow({ _key: 'tb1_c1', _version: 'v1', cells: { id: 1, name: 'Acme North' } }),
                createTableRow({ _key: 'tb1_c2', _version: 'v2', cells: { id: 2, name: 'Acme Subsidiary' } }),
            ],
        })

        function assertRadiogroupOwnership(modal: DOMWrapper<Element>): void {
            const radios = modal.findAll('[role="radio"]')
            expect(radios.length).toBeGreaterThan(0)

            const radioIds = new Set<string>()
            for (const radio of radios) {
                const id = radio.attributes('id') ?? ''
                expect(id.length).toBeGreaterThan(0)
                expect(/\s/.test(id)).toBe(false)
                expect(radioIds.has(id)).toBe(false)
                radioIds.add(id)
            }

            const srOnly = modal.find('[data-tabula-merge-table] + .sr-only')
            expect(srOnly.exists()).toBe(true)

            for (const tr of modal.findAll('[data-tabula-merge-table] tr')) {
                expect(tr.attributes('role')).toBeUndefined()
            }

            const groups = modal.findAll('[role="radiogroup"]')
            expect(groups.length).toBeGreaterThan(0)
            expect(srOnly.findAll('[role="radiogroup"]').length).toBe(groups.length)

            const ownerCounts = new Map<string, number>()
            for (const group of groups) {
                const label = (group.attributes('aria-label') ?? '').trim()
                expect(label.length).toBeGreaterThan(0)

                const ownsAttr = (group.attributes('aria-owns') ?? '').trim()
                expect(ownsAttr.length).toBeGreaterThan(0)
                const ownedIds = ownsAttr.split(/\s+/)
                expect(new Set(ownedIds).size).toBe(ownedIds.length)

                for (const ownedId of ownedIds) {
                    expect(radioIds.has(ownedId)).toBe(true)
                    ownerCounts.set(ownedId, (ownerCounts.get(ownedId) ?? 0) + 1)
                }
            }

            for (const id of radioIds) {
                expect(ownerCounts.get(id)).toBe(1)
            }

            const masterGroup = groups.find(
                (group) => group.attributes('aria-label') === 'Surviving (Master) Record',
            )
            expect(masterGroup).toBeDefined()
            const expectedMasterIds = modal
                .findAll('[data-tabula-merge-master-option]')
                .map((el) => el.attributes('id') ?? '')
            expect((masterGroup?.attributes('aria-owns') ?? '').split(/\s+/)).toEqual(expectedMasterIds)

            for (const row of modal.findAll('tr[data-tabula-merge-field]')) {
                const fieldLabel = row.find('th span').text().trim()
                const fieldGroup = groups.find(
                    (group) => group.attributes('aria-label') === fieldLabel,
                )
                expect(fieldGroup).toBeDefined()
                const expectedFieldIds = row
                    .findAll('[role="radio"]')
                    .map((el) => el.attributes('id') ?? '')
                expect((fieldGroup?.attributes('aria-owns') ?? '').split(/\s+/)).toEqual(expectedFieldIds)
            }
        }

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)
        await settleModal()

        await wrapper.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        const modal = wrapper.find('[data-tabula-merge-modal]')
        assertRadiogroupOwnership(modal)

        // Verify optional strategy/custom toggle membership matches rendered controls per field
        const nameGroup = modal.find('[role="radiogroup"][aria-label="Account Name"]')
        expect(nameGroup.attributes('aria-owns')?.split(/\s+/)).toEqual([
            modal.find('[data-tabula-merge-cell="name:tb1_c1"]').attributes('id'),
            modal.find('[data-tabula-merge-cell="name:tb1_c2"]').attributes('id'),
            modal.find('[data-tabula-merge-custom-toggle="name"]').attributes('id'),
        ])
        const countryGroup = modal.find('[role="radiogroup"][aria-label="Country"]')
        expect(countryGroup.attributes('aria-owns')?.split(/\s+/)).toEqual([
            modal.find('[data-tabula-merge-cell="country:tb1_c1"]').attributes('id'),
            modal.find('[data-tabula-merge-cell="country:tb1_c2"]').attributes('id'),
        ])
        const tagsGroup = modal.find('[role="radiogroup"][aria-label="Tags"]')
        expect(tagsGroup.attributes('aria-owns')?.split(/\s+/)).toEqual([
            modal.find('[data-tabula-merge-cell="tags:tb1_c1"]').attributes('id'),
            modal.find('[data-tabula-merge-cell="tags:tb1_c2"]').attributes('id'),
            modal.find('[data-tabula-merge-strategy-option="tags"]').attributes('id'),
        ])
        const scoreGroup = modal.find('[role="radiogroup"][aria-label="Score"]')
        expect(scoreGroup.attributes('aria-owns')?.split(/\s+/)).toEqual([
            modal.find('[data-tabula-merge-cell="score:tb1_c1"]').attributes('id'),
            modal.find('[data-tabula-merge-cell="score:tb1_c2"]').attributes('id'),
            modal.find('[data-tabula-merge-strategy-option="score"]').attributes('id'),
            modal.find('[data-tabula-merge-custom-toggle="score"]').attributes('id'),
        ])

        const initialTagsStrategyId = modal.find('[data-tabula-merge-strategy-option="tags"]').attributes('id')
        const initialScoreCustomId = modal.find('[data-tabula-merge-custom-toggle="score"]').attributes('id')

        // Toggle differences-only ON: hidden Country radiogroup disappears with zero dangling IDs & stable IDs
        await modal.find('[data-tabula-merge-diff-toggle]').setValue(true)
        await nextTick()
        expect(modal.find('[data-tabula-merge-field="country"]').exists()).toBe(false)
        expect(modal.find('[role="radiogroup"][aria-label="Country"]').exists()).toBe(false)
        expect(modal.find('[data-tabula-merge-strategy-option="tags"]').attributes('id')).toBe(initialTagsStrategyId)
        expect(modal.find('[data-tabula-merge-custom-toggle="score"]').attributes('id')).toBe(initialScoreCustomId)
        assertRadiogroupOwnership(modal)

        // Activate custom-input and strategy controls while differences-only is enabled
        await modal.find('[data-tabula-merge-custom-toggle="name"]').trigger('click')
        await nextTick()
        expect(modal.find('[data-tabula-merge-custom-input="name"]').exists()).toBe(true)
        await modal.find('[data-tabula-merge-strategy-option="score"]').trigger('click')
        await nextTick()
        assertRadiogroupOwnership(modal)

        // Toggle differences-only OFF: Country radiogroup returns and ownership remains exact
        await modal.find('[data-tabula-merge-diff-toggle]').setValue(false)
        await nextTick()
        expect(modal.find('[role="radiogroup"][aria-label="Country"]').exists()).toBe(true)
        assertRadiogroupOwnership(modal)

        // Two concurrent DataTables inside one Vue app use distinct useId()-scoped radio IDs
        const transportA = createMockTransport()
        transportA.setMergePreviewHandler(async () => richPreview)
        const transportB = createMockTransport()
        transportB.setMergePreviewHandler(async () => richPreview)

        const payloadB = createTablePayload({
            schema: {
                name: 'accounts_secondary',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [
                createTableRow({ _key: 'tb1_c1', _version: 'v1', cells: { id: 1, name: 'Acme North' } }),
                createTableRow({ _key: 'tb1_c2', _version: 'v2', cells: { id: 2, name: 'Acme Subsidiary' } }),
            ],
        })

        const dualWrapper = mount(
            defineComponent({
                setup() {
                    return () =>
                        h('div', [
                            h('div', { 'data-dual-table': 'a' }, [
                                h(DataTable, {
                                    initial: payload,
                                    transport: transportA,
                                    options: { syncUrl: false },
                                }),
                            ]),
                            h('div', { 'data-dual-table': 'b' }, [
                                h(DataTable, {
                                    initial: payloadB,
                                    transport: transportB,
                                    options: { syncUrl: false },
                                }),
                            ]),
                        ])
                },
            }),
            { attachTo: document.body },
        )
        mountedWrappers.push(dualWrapper)
        await settleModal()

        for (const hostSelector of ['[data-dual-table="a"]', '[data-dual-table="b"]']) {
            const host = dualWrapper.find(hostSelector)
            await host.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
            await host.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
            await nextTick()
            await host.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        }
        await settleModal()

        const modalA = dualWrapper.find('[data-dual-table="a"] [data-tabula-merge-modal]')
        const modalB = dualWrapper.find('[data-dual-table="b"] [data-tabula-merge-modal]')
        assertRadiogroupOwnership(modalA)
        assertRadiogroupOwnership(modalB)

        const idsA = new Set(modalA.findAll('[role="radio"]').map((el) => el.attributes('id') ?? ''))
        const idsB = modalB.findAll('[role="radio"]').map((el) => el.attributes('id') ?? '')
        expect(idsB.length).toBeGreaterThan(0)
        for (const idB of idsB) {
            expect(idsA.has(idB)).toBe(false)
        }
    })

    it('handles special-char field keys, duplicate labels, roving tabindex across strategy/custom, empty differences/records, and re-preview field replacement', async () => {
        const mergeAction = createMergeAction({
            merge_config: {
                differences_only_default: true,
            },
        })
        const transport = createMockTransport()

        // Preview #1: differences_only_default=true & all fields identical -> displayedFields=[] (only master radiogroup)
        transport.enqueueMergePreviewResponse(
            buildModalPreview({
                merge_token: 'tb_mrg_nodiff_1',
                fields: [
                    {
                        key: 'country',
                        label: 'Country',
                        strategy: 'pick',
                        allow_custom_input: false,
                        has_difference: false,
                        values_by_row: {
                            tb1_c1: { raw: 'US', display: 'US', is_empty: false },
                            tb1_c2: { raw: 'US', display: 'US', is_empty: false },
                        },
                        resolved_value: 'US',
                        resolved_display: 'US',
                        selected_source: 'row',
                        selected_row_key: 'tb1_c1',
                        validation_errors: [],
                    },
                ],
            }),
        )

        const payload = createTablePayload({
            schema: {
                name: 'accounts',
                capabilities: { row_selection: true, record_merge: true },
                selection: { enabled: true },
                bulk_actions: [mergeAction],
            },
            rows: [
                createTableRow({ _key: 'tb1_c1', _version: 'v1', cells: { id: 1, name: 'Acme North' } }),
                createTableRow({ _key: 'tb1_c2', _version: 'v2', cells: { id: 2, name: 'Acme Subsidiary' } }),
            ],
        })

        function assertStrictDomRadiogroupInvariants(modal: DOMWrapper<Element>): void {
            const radios = modal.findAll('[role="radio"]')
            const radioSet = new Set<string>()
            for (const radio of radios) {
                const id = radio.attributes('id') ?? ''
                expect(id.length).toBeGreaterThan(0)
                expect(/\s/.test(id)).toBe(false)
                expect(radioSet.has(id)).toBe(false)
                expect(document.getElementById(id)).toBe(radio.element)
                radioSet.add(id)
            }

            const groups = modal.findAll('[role="radiogroup"]')
            const ownedCounts = new Map<string, number>()

            for (const group of groups) {
                expect((group.attributes('aria-label') ?? '').trim().length).toBeGreaterThan(0)
                const ownsAttr = (group.attributes('aria-owns') ?? '').trim()
                expect(ownsAttr.length).toBeGreaterThan(0)
                const ownedIds = ownsAttr.split(/\s+/)
                expect(new Set(ownedIds).size).toBe(ownedIds.length)

                let tabStopCount = 0
                for (const ownedId of ownedIds) {
                    const target = document.getElementById(ownedId)
                    expect(target).not.toBeNull()
                    expect(target?.getAttribute('role')).toBe('radio')
                    expect(radioSet.has(ownedId)).toBe(true)
                    if (target?.getAttribute('tabindex') === '0') {
                        tabStopCount++
                    } else {
                        expect(target?.getAttribute('tabindex')).toBe('-1')
                    }
                    ownedCounts.set(ownedId, (ownedCounts.get(ownedId) ?? 0) + 1)
                }
                expect(tabStopCount).toBe(1)
            }

            for (const id of radioSet) {
                expect(ownedCounts.get(id)).toBe(1)
            }

            // Every rendered field row matches exactly one radiogroup with exact radio ID list (even with duplicate labels)
            const fieldGroups = groups.filter(
                (group) => group.attributes('aria-label') !== 'Surviving (Master) Record',
            )
            const fieldRows = modal.findAll('tr[data-tabula-merge-field]')
            expect(fieldGroups).toHaveLength(fieldRows.length)
            fieldRows.forEach((row, idx) => {
                const expectedIds = row.findAll('[role="radio"]').map((el) => el.attributes('id') ?? '')
                const actualIds = (fieldGroups[idx]?.attributes('aria-owns') ?? '').split(/\s+/)
                expect(actualIds).toEqual(expectedIds)
            })
        }

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
            attachTo: document.body,
        })
        mountedWrappers.push(wrapper)
        await settleModal()

        await wrapper.find('[data-tabula-row="tb1_c1"] [data-tabula-select-cell] input').setValue(true)
        await wrapper.find('[data-tabula-row="tb1_c2"] [data-tabula-select-cell] input').setValue(true)
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        const modal = wrapper.find('[data-tabula-merge-modal]')
        // Only master radiogroup renders when all fields are hidden by differences_only_default
        expect(modal.findAll('[role="radiogroup"]')).toHaveLength(1)
        expect(modal.findAll('tr[data-tabula-merge-field]')).toHaveLength(0)
        assertStrictDomRadiogroupInvariants(modal)

        // Preview #2: special-char field keys (`tags->tier`, `meta.code`, `custom field`) + duplicate label `Status`
        transport.enqueueMergePreviewResponse(
            buildModalPreview({
                merge_token: 'tb_mrg_special_2',
                fields: [
                    {
                        key: 'tags->tier',
                        label: 'Status',
                        strategy: 'pick',
                        allow_custom_input: false,
                        has_difference: true,
                        values_by_row: {
                            tb1_c1: { raw: 'gold', display: 'Gold', is_empty: false },
                            tb1_c2: { raw: 'silver', display: 'Silver', is_empty: false },
                        },
                        resolved_value: 'gold',
                        resolved_display: 'Gold',
                        selected_source: 'row',
                        selected_row_key: 'tb1_c1',
                        validation_errors: [],
                    },
                    {
                        key: 'custom field.score',
                        label: 'Status',
                        strategy: 'max',
                        allow_custom_input: true,
                        has_difference: true,
                        values_by_row: {
                            tb1_c1: { raw: 10, display: '10', is_empty: false },
                            tb1_c2: { raw: 42, display: '42', is_empty: false },
                        },
                        resolved_value: 42,
                        resolved_display: '42',
                        selected_source: 'strategy',
                        selected_row_key: null,
                        validation_errors: [],
                    },
                ],
            }),
        )

        vi.useFakeTimers()
        const masterOne = modal.find('[data-tabula-merge-master-option="tb1_c1"]')
        ;(masterOne.element as HTMLElement).focus()
        await masterOne.trigger('keydown', { key: 'ArrowRight' })
        await vi.advanceTimersByTimeAsync(250)
        vi.useRealTimers()
        await settleModal()

        expect(modal.findAll('[role="radiogroup"]')).toHaveLength(3)
        assertStrictDomRadiogroupInvariants(modal)

        // End/Home keyboard navigation reaches strategy/custom controls and updates roving tabindex
        transport.setMergePreviewHandler(async () =>
            buildModalPreview({
                merge_token: 'tb_mrg_special_3',
                fields: [
                    {
                        key: 'tags->tier',
                        label: 'Status',
                        strategy: 'pick',
                        allow_custom_input: false,
                        has_difference: true,
                        values_by_row: {
                            tb1_c1: { raw: 'gold', display: 'Gold', is_empty: false },
                            tb1_c2: { raw: 'silver', display: 'Silver', is_empty: false },
                        },
                        resolved_value: 'gold',
                        resolved_display: 'Gold',
                        selected_source: 'row',
                        selected_row_key: 'tb1_c1',
                        validation_errors: [],
                    },
                    {
                        key: 'custom field.score',
                        label: 'Status',
                        strategy: 'max',
                        allow_custom_input: true,
                        has_difference: true,
                        values_by_row: {
                            tb1_c1: { raw: 10, display: '10', is_empty: false },
                            tb1_c2: { raw: 42, display: '42', is_empty: false },
                        },
                        resolved_value: 42,
                        resolved_display: '42',
                        selected_source: 'strategy',
                        selected_row_key: null,
                        validation_errors: [],
                    },
                ],
            }),
        )

        const scoreCell0 = modal.find('[data-tabula-merge-cell="custom field.score:tb1_c1"]')
        ;(scoreCell0.element as HTMLElement).focus()
        const endEvent = new KeyboardEvent('keydown', { key: 'End', bubbles: true, cancelable: true })
        scoreCell0.element.dispatchEvent(endEvent)
        await flushPromises()
        await nextTick()
        expect(endEvent.defaultPrevented).toBe(true)
        expect(modal.find('[data-tabula-merge-custom-toggle="custom field.score"]').attributes('aria-checked')).toBe('true')
        expect(modal.find('[data-tabula-merge-custom-toggle="custom field.score"]').attributes('tabindex')).toBe('0')
        expect(modal.find('[data-tabula-merge-custom-input="custom field.score"]').exists()).toBe(true)
        assertStrictDomRadiogroupInvariants(modal)

        const customToggle = modal.find('[data-tabula-merge-custom-toggle="custom field.score"]')
        ;(customToggle.element as HTMLElement).focus()
        const homeEvent = new KeyboardEvent('keydown', { key: 'Home', bubbles: true, cancelable: true })
        customToggle.element.dispatchEvent(homeEvent)
        await flushPromises()
        await nextTick()
        expect(homeEvent.defaultPrevented).toBe(true)
        expect(scoreCell0.attributes('aria-checked')).toBe('true')
        expect(scoreCell0.attributes('tabindex')).toBe('0')
        assertStrictDomRadiogroupInvariants(modal)

        // Pressing ArrowRight from scoreCell1 advances to strategy radio and updates roving tabindex
        const scoreCell1 = modal.find('[data-tabula-merge-cell="custom field.score:tb1_c2"]')
        ;(scoreCell1.element as HTMLElement).focus()
        scoreCell1.element.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true }),
        )
        await flushPromises()
        await nextTick()
        const strategyToggle = modal.find('[data-tabula-merge-strategy-option="custom field.score"]')
        expect(strategyToggle.attributes('aria-checked')).toBe('true')
        expect(strategyToggle.attributes('tabindex')).toBe('0')
        assertStrictDomRadiogroupInvariants(modal)

        // Preview #3: malformed/empty records=[] omits master radiogroup while preserving valid strategy/custom radiogroup
        transport.setMergePreviewHandler(async () =>
            buildModalPreview({
                merge_token: 'tb_mrg_empty_records',
                records: [],
                fields: [
                    {
                        key: 'solo',
                        label: 'Solo Metric',
                        strategy: 'max',
                        allow_custom_input: true,
                        has_difference: true,
                        values_by_row: {},
                        resolved_value: null,
                        resolved_display: '',
                        selected_source: 'strategy',
                        selected_row_key: null,
                        validation_errors: [],
                    },
                ],
            }),
        )
        await wrapper.find('[data-tabula-merge-modal] [data-tabula-merge-close]').trigger('click')
        await nextTick()
        await wrapper.find('[data-tabula-bulk-bar] [data-tabula-action="merge_records"]').trigger('click')
        await settleModal()

        const reopenedModal = wrapper.find('[data-tabula-merge-modal]')
        const reopenedGroups = reopenedModal.findAll('[role="radiogroup"]')
        expect(reopenedGroups).toHaveLength(1)
        expect(reopenedGroups[0]?.attributes('aria-label')).toBe('Solo Metric')
        assertStrictDomRadiogroupInvariants(reopenedModal)
    })
})
