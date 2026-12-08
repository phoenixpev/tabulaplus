import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, ref } from 'vue'
import AvatarCell from '../../resources/js/cells/AvatarCell.vue'
import CellCopyButton from '../../resources/js/cells/CellCopyButton.vue'
import EditableDateCell from '../../resources/js/cells/EditableDateCell.vue'
import EditableMoneyCell from '../../resources/js/cells/EditableMoneyCell.vue'
import EditableNumberCell from '../../resources/js/cells/EditableNumberCell.vue'
import EditableTextCell from '../../resources/js/cells/EditableTextCell.vue'
import MoneyCell from '../../resources/js/cells/MoneyCell.vue'
import TextCell from '../../resources/js/cells/TextCell.vue'
import { provideTabulaCellEnv } from '../../resources/js/cells/cellEnv'
import ActionFieldControl from '../../resources/js/components/ActionFieldControl.vue'
import TableClipboardMenu from '../../resources/js/components/TableClipboardMenu.vue'
import TableEmptyState from '../../resources/js/components/TableEmptyState.vue'
import { useOutsideDismiss } from '../../resources/js/composables/useOutsideDismiss'
import { useStatusPoller } from '../../resources/js/composables/useStatusPoller'
import { formatCellDisplayValue } from '../../resources/js/headless'
import { createColumnSchema, createTablePayload, createTableRow } from '../../resources/js/testing'
import { normalizeQueryStateForKey } from '../../resources/js/transports/tanstackQueryTransport'
import type { ActionFieldSchema, ColumnSchema } from '../../resources/js/types/schema'
import type { ComponentInteractionResponse } from '../../resources/js/types/wire'

function okResponse(): ComponentInteractionResponse {
    return {
        ok: true,
        status: 'success',
        refresh: 'row',
        meta: {},
    }
}

function mountCell(
    cellComponent: unknown,
    options: {
        value: unknown
        colKey?: string
        colLabel?: string
        componentProps?: Record<string, unknown>
        rowCells?: Record<string, unknown>
        rowComponentProps?: Record<string, Record<string, unknown>>
        allowedInteractions?: readonly string[]
        invoke?: (...args: unknown[]) => Promise<ComponentInteractionResponse>
    },
) {
    const invokeMock = vi.fn(async () => okResponse())
    const validateMock = vi.fn(async () => true)
    const column: ColumnSchema = createColumnSchema({
        key: options.colKey ?? 'field',
        label: options.colLabel ?? 'Field',
        component: {
            props: options.componentProps ?? {},
        },
    })
    const row = createTableRow({
        _key: 'row_1',
        cells: options.rowCells ?? { [column.key]: options.value },
        ...(options.rowComponentProps ? { _component_props: options.rowComponentProps } : {}),
    })

    const Host = defineComponent({
        setup() {
            provideTabulaCellEnv({
                searchTerm: computed(() => ''),
                highlightSearch: computed(() => false),
                locale: computed(() => 'en-US'),
                timezone: computed(() => 'UTC'),
                precognitionEnabled: computed(() => false),
                formatters: {},
                icons: {},
                validateCellInteraction: validateMock,
            })

            return () =>
                h(cellComponent as Parameters<typeof h>[0], {
                    value: options.value,
                    row,
                    column,
                    componentProps: options.componentProps ?? {},
                    allowedInteractions: options.allowedInteractions ?? [],
                    isBusy: false,
                    error: null,
                    invoke: options.invoke ?? invokeMock,
                    validate: validateMock,
                })
        },
    })

    const wrapper = mount(Host, { attachTo: document.body })
    return { wrapper, invokeMock, validateMock, column, row }
}

describe('Spec 08 consolidation parity checks', () => {
    const originalExecCommand = (document as unknown as { execCommand?: unknown }).execCommand
    const originalClipboard = navigator.clipboard

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        if (originalExecCommand === undefined) {
            delete (document as unknown as { execCommand?: unknown }).execCommand
        } else {
            (document as unknown as { execCommand?: unknown }).execCommand = originalExecCommand
        }
        Object.defineProperty(navigator, 'clipboard', {
            value: originalClipboard,
            configurable: true,
        })
    })

    it.each([
        {
            name: 'EditableTextCell',
            component: EditableTextCell,
            value: 'Alpha',
            draftValue: 'Beta',
            inputSelector: 'input',
            componentProps: {},
        },
        {
            name: 'EditableNumberCell',
            component: EditableNumberCell,
            value: 10,
            draftValue: '42',
            inputSelector: 'input',
            componentProps: {},
        },
        {
            name: 'EditableMoneyCell',
            component: EditableMoneyCell,
            value: 1000,
            draftValue: '25.50',
            inputSelector: 'input',
            componentProps: { currency: 'USD', in_cents: true },
        },
        {
            name: 'EditableDateCell',
            component: EditableDateCell,
            value: '2026-06-15',
            draftValue: '2026-07-01',
            inputSelector: 'input',
            componentProps: { with_time: false },
        },
    ])(
        'guards IME composition on $name across Enter, Escape, and blur before committing post-composition',
        async ({ component, value, draftValue, inputSelector, componentProps }) => {
            const { wrapper, invokeMock } = mountCell(component, {
                value,
                allowedInteractions: ['update'],
                componentProps,
            })

            await wrapper.find('[data-tabula-editable-trigger]').trigger('click')
            const input = wrapper.find(inputSelector)

            await input.setValue(draftValue)
            await input.trigger('compositionstart')
            await input.trigger('keydown.enter')
            await input.trigger('keydown.escape')
            await input.trigger('blur')
            await flushPromises()

            expect(invokeMock).not.toHaveBeenCalled()
            expect(wrapper.find(inputSelector).exists()).toBe(true)

            ;(input.element as HTMLInputElement).value = draftValue
            await input.trigger('compositionend')
            await input.trigger('keydown.enter')
            await flushPromises()

            expect(invokeMock).toHaveBeenCalledTimes(1)
            wrapper.unmount()
        },
    )

    it('skips unchanged-value commits across all 4 Editable*Cell components', async () => {
        const cases = [
            {
                component: EditableTextCell,
                value: 'Same',
                componentProps: {},
            },
            {
                component: EditableNumberCell,
                value: '12.5',
                componentProps: {},
            },
            {
                component: EditableMoneyCell,
                value: 1250,
                componentProps: { currency: 'USD', in_cents: true },
            },
            {
                component: EditableDateCell,
                value: '2026-06-15T14:30:00Z',
                componentProps: { with_time: true },
            },
        ]

        for (const item of cases) {
            const { wrapper, invokeMock } = mountCell(item.component, {
                value: item.value,
                allowedInteractions: ['update'],
                componentProps: item.componentProps,
            })
            await wrapper.find('[data-tabula-editable-trigger]').trigger('click')
            await wrapper.find('input').trigger('keydown.enter')
            await flushPromises()
            expect(invokeMock).not.toHaveBeenCalled()
            wrapper.unmount()
        }
    })

    it('falls back to document.execCommand("copy") and restores focus in CellCopyButton & copyable cells', async () => {
        vi.useFakeTimers()

        Object.defineProperty(navigator, 'clipboard', {
            value: {
                writeText: vi.fn(async () => {
                    throw new Error('Clipboard permission denied')
                }),
            },
            configurable: true,
        })
        const execCommandMock = vi.fn(() => true)
        ;(document as unknown as { execCommand: (cmd: string) => boolean }).execCommand = execCommandMock

        const btnWrap = mount(CellCopyButton, {
            props: {
                text: 'INV-9001',
                columnLabel: 'Invoice',
                mode: 'icon-label',
            },
            attachTo: document.body,
        })
        expect(btnWrap.text()).toContain('Copy')
        await btnWrap.find('button').trigger('click')
        await flushPromises()
        expect(btnWrap.text()).toContain('Copied')
        btnWrap.unmount()

        const { wrapper: textWrap } = mountCell(TextCell, {
            value: 'INV-9001',
            colLabel: 'Invoice',
            componentProps: { copyable: true },
        })
        const copyBtn = textWrap.find('button[aria-label="Copy Invoice"]')
        ;(copyBtn.element as HTMLButtonElement).focus()
        expect(document.activeElement).toBe(copyBtn.element)

        await copyBtn.trigger('click')
        await flushPromises()

        expect(execCommandMock).toHaveBeenCalledWith('copy')
        expect(textWrap.find('button[aria-label="Copied Invoice"]').exists()).toBe(true)
        expect(document.activeElement).toBe(copyBtn.element)

        vi.advanceTimersByTime(1500)
        await flushPromises()
        expect(textWrap.find('button[aria-label="Copy Invoice"]').exists()).toBe(true)
        textWrap.unmount()
    })

    it('enforces MoneyCell currency_column parity with EditableMoneyCell and formatCellDisplayValue', async () => {
        const schemaPayload = createTablePayload()
        const { wrapper: moneyWrap, row, column } = mountCell(MoneyCell, {
            value: 5000,
            colKey: 'amount',
            componentProps: { currency_column: 'currency_code', currency: 'USD', in_cents: true },
            rowCells: { amount: 5000, currency_code: 'EUR' },
        })

        const expectedFormatted = formatCellDisplayValue(
            row,
            {
                ...column,
                component: {
                    name: 'tabula:money',
                    props: { currency_column: 'currency_code', currency: 'USD', in_cents: true },
                    interactions: [],
                },
            },
            schemaPayload.schema,
        )
        expect(moneyWrap.text()).toBe(expectedFormatted)
        expect(moneyWrap.text()).toContain('50.00')
        expect(moneyWrap.text()).not.toContain('$')

        const { wrapper: editMoneyWrap } = mountCell(EditableMoneyCell, {
            value: 5000,
            colKey: 'amount',
            componentProps: { currency_column: 'currency_code', currency: 'USD', in_cents: true },
            rowCells: { amount: 5000, currency_code: 'EUR' },
        })
        expect(editMoneyWrap.text()).toBe(expectedFormatted)

        moneyWrap.unmount()
        editMoneyWrap.unmount()
    })

    it('renders AvatarCell photo/initials and delegates text/subtitle/copy to StackCell', () => {
        const { wrapper } = mountCell(AvatarCell, {
            value: 'Ada Lovelace',
            colLabel: 'Owner',
            componentProps: {
                subtitle: 'ada@example.test',
                copyable: true,
                size: 'sm',
                shape: 'rounded',
            },
        })

        expect(wrapper.find('span[aria-hidden="true"]').text()).toBe('AL')
        expect(wrapper.text()).toContain('Ada Lovelace')
        expect(wrapper.text()).toContain('ada@example.test')
        expect(wrapper.find('button[aria-label="Copy Owner"]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('keeps normalizeQueryStateForKey consistent with nested empty QueryBuilder rules', () => {
        const keyState = normalizeQueryStateForKey({
            page: 1,
            cursor: null,
            per_page: 15,
            sort: [],
            search: '',
            filters: {
                nested: {
                    combinator: 'and',
                    rules: [{ combinator: 'or', rules: [] }],
                },
                status: 'active',
            },
            tab: null,
            filter_presets: [],
            group_by: null,
            view: null,
            mode: 'table',
            now: '2026-06-15T00:00:00Z',
            timezone: 'UTC',
        })
        expect(keyState.filters).toEqual({ status: 'active' })
    })

    it('verifies useOutsideDismiss and useStatusPoller cleanup and stale-token cancellation', async () => {
        vi.useFakeTimers()

        const onDismiss = vi.fn()
        const DismissHost = defineComponent({
            setup() {
                const open = ref(true)
                const boxEl = ref<HTMLElement | null>(null)
                useOutsideDismiss(open, {
                    immediate: true,
                    isInside: (target) => target instanceof Node && (boxEl.value?.contains(target) ?? false),
                    onDismiss: (reason) => {
                        onDismiss(reason)
                        open.value = false
                    },
                })
                return () =>
                    h('div', { ref: boxEl, 'data-inside': 'true' }, 'box')
            },
        })

        const dismissWrap = mount(DismissHost, { attachTo: document.body })
        await dismissWrap.find('[data-inside]').trigger('click')
        expect(onDismiss).not.toHaveBeenCalled()

        document.body.dispatchEvent(new MouseEvent('click', { bubbles: true }))
        expect(onDismiss).toHaveBeenCalledWith('outside')
        dismissWrap.unmount()

        let polls = 0
        const PollerHost = defineComponent({
            setup(_, { expose }) {
                const poller = useStatusPoller<{ done: boolean }>({
                    fetchStatus: async () => {
                        polls++
                        return { done: polls >= 2 }
                    },
                    isTerminal: (result) => result.done,
                    onTerminal: () => {},
                })
                expose({ poller })
                return () => h('div')
            },
        })

        const pollerWrap = mount(PollerHost)
        const poller = (pollerWrap.vm as unknown as { poller: ReturnType<typeof useStatusPoller<{ done: boolean }>> }).poller

        poller.startPolling('/exports/status/1', 10) // clamped to >= 50ms
        expect(poller.isPolling.value).toBe(true)

        await vi.advanceTimersByTimeAsync(20)
        expect(polls).toBe(0)

        await vi.advanceTimersByTimeAsync(40)
        expect(polls).toBe(1)
        expect(poller.isPolling.value).toBe(true)

        await vi.advanceTimersByTimeAsync(60)
        expect(polls).toBe(2)
        expect(poller.isPolling.value).toBe(false)

        poller.startPolling('/exports/status/1', 50)
        pollerWrap.unmount()
        expect(poller.isPolling.value).toBe(false)
        await vi.advanceTimersByTimeAsync(100)
        expect(polls).toBe(2)
    })

    it('renders TableEmptyState, ActionFieldControl, and TableClipboardMenu shared primitives cleanly', async () => {
        const schemaPayload = createTablePayload()
        const onClear = vi.fn()
        const emptyWrap = mount(TableEmptyState, {
            props: {
                schema: schemaPayload.schema,
                hasActiveFilters: true,
                emptyState: schemaPayload.schema.empty_state,
                onClearFilters: onClear,
                showActions: true,
            },
        })
        expect(emptyWrap.text()).toContain(schemaPayload.schema.empty_state.filtered_heading)
        await emptyWrap.find('button').trigger('click')
        expect(onClear).toHaveBeenCalledTimes(1)
        emptyWrap.unmount()

        const field: ActionFieldSchema = {
            name: 'reason',
            label: 'Reason',
            type: 'text',
            placeholder: 'Enter reason',
        }
        const fieldWrap = mount(ActionFieldControl, {
            props: {
                field,
                values: { reason: 'ok' },
                controlId: 'qc-reason',
                variant: 'quick-create',
                error: 'Required',
            },
        })
        expect(fieldWrap.find('#qc-reason').exists()).toBe(true)
        expect(fieldWrap.find('#qc-reason').attributes('aria-invalid')).toBe('true')
        expect(fieldWrap.find('[role="alert"]').text()).toBe('Required')
        fieldWrap.unmount()

        const menuWrap = mount(TableClipboardMenu, {
            props: {
                open: true,
                schema: schemaPayload.schema,
                variant: 'bulk',
            },
        })
        await menuWrap.find('[data-tabula-bulk-copy-format="markdown"]').trigger('click')
        expect(menuWrap.emitted('select')?.[0]).toEqual(['markdown'])
        menuWrap.unmount()
    })
})
