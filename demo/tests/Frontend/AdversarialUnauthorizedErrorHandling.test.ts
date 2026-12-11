import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent } from 'vue'
import {
    TabulaPlugin,
    TableErrorBanner,
    useFormulaColumns,
    useServerTable,
    useTableAutomations,
} from '@tabula'
import { resolveHttpErrorMessage } from '@tabula/formatters'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '@tabula/testing'
import type { TableHttpClient } from '@tabula/types/transport'

const DEFAULT_UNAUTHORIZED = 'You do not have permission to perform this action.'

function make403(message: string, data?: unknown): TableHttpError {
    return new TableHttpError({
        message,
        status: 403,
        data: data ?? (message === 'Forbidden' ? {} : { message }),
    })
}

function mountComposable<T>(factory: () => T): { result: T; unmount: () => void } {
    let captured!: T
    const Wrapper = defineComponent({
        setup() {
            captured = factory()
            return () => null
        },
    })

    const wrapper = mount(Wrapper, {
        global: {
            plugins: [[TabulaPlugin, {}]],
        },
    })

    return {
        result: captured,
        unmount: () => wrapper.unmount(),
    }
}

describe('Adversarial HTTP 403 & permission error handling', () => {
    it('resolveHttpErrorMessage handles whitespace, mixed-case 403 status tokens, custom overrides, and non-403 fallbacks', () => {
        expect(resolveHttpErrorMessage(make403('  fOrBiDdEn ', {}))).toBe(DEFAULT_UNAUTHORIZED)
        expect(resolveHttpErrorMessage(make403('HTTP 403', {}))).toBe(DEFAULT_UNAUTHORIZED)
        expect(resolveHttpErrorMessage(make403('   \n\t  ', {}))).toBe(DEFAULT_UNAUTHORIZED)
        expect(
            resolveHttpErrorMessage(make403('Forbidden', {}), {
                i18n: {
                    'errors.unauthorized': 'Custom schema unauthorized copy.',
                },
            }),
        ).toBe('Custom schema unauthorized copy.')

        expect(
            resolveHttpErrorMessage(
                make403('Forbidden', {}),
                null,
                (key) => (key === 'errors.unauthorized' ? 'Plugin translated 403.' : key),
            ),
        ).toBe('Plugin translated 403.')

        expect(
            resolveHttpErrorMessage(
                make403('Sign in required: guests do not have permission to export data.'),
            ),
        ).toBe('Sign in required: guests do not have permission to export data.')

        expect(
            resolveHttpErrorMessage(
                new TableHttpError({ message: '', status: 500, data: {} }),
                null,
                undefined,
                'errors.generic',
            ),
        ).toBe('Something went wrong. Please try again.')
    })

    it('TableErrorBanner renders localized unauthorized fallback instead of raw Forbidden on empty-body HTTP 403', () => {
        const payload = createTablePayload()
        const wrapper = mount(TableErrorBanner, {
            props: {
                error: make403('Forbidden', {}),
                schema: payload.schema,
            },
            global: {
                plugins: [[TabulaPlugin, {}]],
            },
        })

        expect(wrapper.text()).toContain(DEFAULT_UNAUTHORIZED)
        expect(wrapper.text()).not.toContain('Forbidden')
        wrapper.unmount()
    })

    it('TableErrorBanner preserves meaningful server 403 error message verbatim', () => {
        const payload = createTablePayload()
        const serverMsg = 'Sign in required: guests do not have permission to view this table.'
        const wrapper = mount(TableErrorBanner, {
            props: {
                error: make403(serverMsg),
                schema: payload.schema,
            },
            global: {
                plugins: [[TabulaPlugin, {}]],
            },
        })

        expect(wrapper.text()).toContain(serverMsg)
        wrapper.unmount()
    })

    it('useTableActions lazy modal fetch surfaces DEFAULT_UNAUTHORIZED on empty 403 and preserves server 403 messages', async () => {
        let nextModalError = make403('Forbidden', {})
        const transport = createMockTransport({
            actionModalHandler: async () => {
                throw nextModalError
            },
        })

        const payload = createTablePayload({
            endpoints: {
                action_modal: '/tabula/test-table/action/{action}/modal',
            },
            schema: {
                header_actions: [
                    {
                        type: 'modal',
                        key: 'inspect_order',
                        label: 'Inspect Order',
                        icon: null,
                        variant: 'secondary',
                        confirm: null,
                        fields: [],
                        route: null,
                        frontend: null,
                        modal: {
                            component: 'tabula:table-modal',
                            lazy: true,
                        },
                    },
                ],
            },
        })

        const { result, unmount } = mountComposable(() => useServerTable(payload, { transport }))

        const action = result.schema.value.header_actions[0]!
        await result.triggerAction(action, 'table')
        expect(result.managedModal.value?.error).toBe(DEFAULT_UNAUTHORIZED)

        const guestMsg = 'Sign in required: guests do not have permission to preview this action.'
        nextModalError = make403(guestMsg)
        await result.triggerAction(action, 'table')
        expect(result.managedModal.value?.error).toBe(guestMsg)

        unmount()
    })

    it('useBatchCellEditing, useComponentInteractions, useChangeHistory, useFormulaColumns, and useTableAutomations never fall back to errors.generic on HTTP 403', async () => {
        let nextSetError = make403('Forbidden', {})
        let nextHttpError = make403('Forbidden', {})

        const transport = createMockTransport({
            setHandler: async () => {
                throw nextSetError
            },
        })

        const httpClient: TableHttpClient = {
            request: vi.fn(async () => {
                throw nextHttpError
            }),
        }

        const payload = createTablePayload({
            data: [
                createTableRow({
                    _key: 'rk_1',
                    _version: 'v1',
                    cells: { order_number: 'ORD-001', notes: 'Initial' },
                }),
            ],
            schema: {
                capabilities: {
                    batch_cell_editing: true,
                    change_history: true,
                    formula_columns_manage: true,
                    scheduled_reports: true,
                },
                columns: [
                    createColumnSchema({ key: 'order_number', label: 'Order #' }),
                    createColumnSchema({
                        key: 'notes',
                        label: 'Notes',
                        component: { name: 'EditableTextCell', props: {} },
                    }),
                ],
                formulas: {
                    max_columns: 10,
                    max_expression_length: 256,
                    allow_sql_sort: true,
                    referenceable_columns: [],
                    functions: [],
                    definitions: [],
                },
                change_history: {
                    enabled: true,
                    per_page: 25,
                    drawer_width: 'lg',
                    point_in_time_diff: true,
                    show_ip: false,
                    show_user_agent: false,
                    show_in_row_actions_menu: true,
                    show_in_context_menu: false,
                    can_revert_field: true,
                    can_restore_version: true,
                    require_revert_reason: false,
                    revert_reason_min_length: 0,
                    revert_uses_approval: false,
                    tracked_columns: [
                        { key: 'notes', label: 'Notes', revertible: true, redacted: false },
                    ],
                },
                scheduled_reports: {
                    presets: ['weekly'],
                    allow_custom_time: true,
                    allow_column_selection: true,
                    allow_team_recipients: true,
                    allow_run_now: true,
                    allowed_recipient_domains: [],
                    max_per_user: 10,
                    max_recipients: 10,
                    min_interval_minutes: 15,
                    formats: [{ key: 'csv', label: 'CSV' }],
                    channels: [{ key: 'mail', label: 'Email', target_mode: 'emails' }],
                    default_timezone: 'UTC',
                },
            },
            endpoints: {
                row_history: '/tabula/test-table/row/{rowKey}/history',
                row_history_snapshot: '/tabula/test-table/row/{rowKey}/history/snapshot',
                row_history_revert: '/tabula/test-table/row/{rowKey}/history/revert',
            },
        })

        const { result, unmount } = mountComposable(() => {
            const table = useServerTable(payload, { transport, httpClient })
            const formulas = useFormulaColumns(table)
            const automations = useTableAutomations({
                endpoints: () => payload.endpoints,
                schema: () => table.schema.value,
                transport,
            })

            return { table, formulas, automations }
        })

        // 1. Batch cell editing empty 403 -> DEFAULT_UNAUTHORIZED; server 403 preserved
        result.table.stageCellChange('rk_1', 'notes', 'Edited')
        await result.table.commitBatchChanges()
        expect(result.table.batchCommitError.value).toBe(DEFAULT_UNAUTHORIZED)

        const editGuestMsg = 'Sign in required: guests do not have permission to edit this field.'
        nextSetError = make403(editGuestMsg)
        await result.table.commitBatchChanges()
        expect(result.table.batchCommitError.value).toBe(editGuestMsg)

        // 2. Single component cell interaction 403
        nextSetError = make403('Forbidden', {})
        await expect(
            result.table.invokeCellInteraction('rk_1', 'notes', 'commit', { value: 'New' }),
        ).rejects.toThrow()
        expect(result.table.cellErrors.value['rk_1:notes']).toBe(DEFAULT_UNAUTHORIZED)

        // 3. Change history 403 (both loadForRow & revertField)
        nextHttpError = make403('Forbidden', {})
        await result.table.changeHistory.openDrawer('rk_1')
        expect(result.table.changeHistory.error.value).toBe(DEFAULT_UNAUTHORIZED)

        const historyDenyMsg = 'Audit ledger is sealed during quarter-end close.'
        nextHttpError = make403(historyDenyMsg)
        await result.table.changeHistory.loadForRow('rk_1', true)
        expect(result.table.changeHistory.error.value).toBe(historyDenyMsg)

        nextHttpError = make403('Forbidden', {})
        await expect(
            result.table.changeHistory.revertField({
                entryId: 'hist-1',
                field: 'notes',
            }),
        ).rejects.toThrow()
        expect(result.table.changeHistory.revertError.value).toBe(DEFAULT_UNAUTHORIZED)

        // 4. Formula columns saveFormula 403
        nextSetError = make403('Forbidden', {})
        await result.formulas.saveFormula({
            key: 'double_amount',
            label: 'Double',
            expression: 'amount_cents * 2',
            format: 'number',
        })
        expect(result.formulas.validationError.value).toBe(DEFAULT_UNAUTHORIZED)

        const formulaDenyMsg = 'You do not have permission to manage formula columns.'
        nextSetError = make403(formulaDenyMsg)
        await result.formulas.saveFormula({
            key: 'double_amount',
            label: 'Double',
            expression: 'amount_cents * 2',
            format: 'number',
        })
        expect(result.formulas.validationError.value).toBe(formulaDenyMsg)

        // 5. Table automations createSchedule 403
        nextSetError = make403('Forbidden', {})
        await result.automations.createSchedule({
            name: 'Weekly digest',
            state: payload.state,
            format: 'csv',
            cadence: { preset: 'weekly', hour: 9, minute: 0, day_of_week: 1 },
            timezone: 'UTC',
            channel: 'mail',
            recipients: ['ops@example.com'],
        })
        expect(result.automations.error.value).toBe(DEFAULT_UNAUTHORIZED)

        const scheduleDenyMsg = 'You do not have permission to manage scheduled reports.'
        nextSetError = make403(scheduleDenyMsg)
        await result.automations.createSchedule({
            name: 'Weekly digest',
            state: payload.state,
            format: 'csv',
            cadence: { preset: 'weekly', hour: 9, minute: 0, day_of_week: 1 },
            timezone: 'UTC',
            channel: 'mail',
            recipients: ['ops@example.com'],
        })
        expect(result.automations.error.value).toBe(scheduleDenyMsg)

        unmount()
    })

    it('useTableAi summarize, compound, action proposal, saved views, and prompt library surface 403 messages cleanly', async () => {
        let nextHttpError = make403('Forbidden', {})

        const transport = createMockTransport({
            aiProposeActionHandler: async () => {
                throw nextHttpError
            },
        })

        const httpClient: TableHttpClient = {
            request: vi.fn(async () => {
                throw nextHttpError
            }),
        }

        const payload = createTablePayload({
            schema: {
                capabilities: {
                    ai_query: true,
                    ai_summarize: true,
                    ai_compound_proposals: true,
                    ai_actions: true,
                    ai_saved_views: true,
                    ai_prompt_library: true,
                },
                ai: {
                    query: true,
                    summarize: true,
                    import_assist: false,
                    actions: true,
                    saved_views: true,
                    compound_proposals: true,
                    prompt_library: {
                        enabled: true,
                        can_save: true,
                        can_share: true,
                        max_saved_prompts: 10,
                        code_prompt_count: 0,
                    },
                    max_prompt_length: 500,
                    merge_mode: 'merge',
                    example_prompts: [],
                    allow_row_sample: false,
                },
            },
            endpoints: {
                ai_action_propose: '/tabula/test-table/ai/action/propose',
                ai_action_items: '/tabula/test-table/ai/action/items',
            },
        })

        const { result, unmount } = mountComposable(() =>
            useServerTable(payload, { transport, httpClient }),
        )

        // 1. Summarize 403
        nextHttpError = make403('Forbidden', {})
        await result.ai.requestAiSummary('Summarize orders')
        expect(result.ai.summaryError.value).toBe(DEFAULT_UNAUTHORIZED)

        const guestAiMsg = 'Sign in required: guests do not have permission to use the AI assistant.'
        nextHttpError = make403(guestAiMsg)
        await result.ai.requestAiSummary('Summarize orders')
        expect(result.ai.summaryError.value).toBe(guestAiMsg)

        // 2. Compound proposal 403
        nextHttpError = make403('Forbidden', {})
        await result.ai.submitAiCompound('Filter and format high value orders')
        expect(result.ai.compoundError.value).toBe(DEFAULT_UNAUTHORIZED)

        // 3. Action proposal 403
        nextHttpError = make403('Forbidden', {})
        await result.ai.proposeAiAction('Approve paid orders')
        expect(result.ai.actionProposalError.value).toBe(DEFAULT_UNAUTHORIZED)

        // 4. Saved view proposal 403
        nextHttpError = make403('Forbidden', {})
        await result.ai.submitAiSavedView('Create high-value pending view')
        expect(result.ai.savedViewError.value).toBe(DEFAULT_UNAUTHORIZED)

        const savedViewDenyMsg = 'You do not have permission to use AI saved views.'
        nextHttpError = make403(savedViewDenyMsg)
        await result.ai.submitAiSavedView('Create high-value pending view')
        expect(result.ai.savedViewError.value).toBe(savedViewDenyMsg)

        // 5. Prompt library load 403
        nextHttpError = make403('Forbidden', {})
        await result.ai.loadPromptLibrary(true)
        expect(result.ai.promptLibraryError.value).toBe(DEFAULT_UNAUTHORIZED)

        const promptDenyMsg = 'You do not have permission to view AI prompt templates.'
        nextHttpError = make403(promptDenyMsg)
        await result.ai.loadPromptLibrary(true)
        expect(result.ai.promptLibraryError.value).toBe(promptDenyMsg)

        unmount()
    })
})
