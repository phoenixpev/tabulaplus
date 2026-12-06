import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, nextTick, ref, shallowRef } from 'vue'
import { provideTabulaCellEnv } from '../../resources/js/cells/cellEnv'
import SelectCell from '../../resources/js/cells/SelectCell.vue'
import { createColumnSchema, createTableRow } from '../../resources/js/testing'
import type {
    CellComponentProps,
    DirtyCellChange,
    InvokeInteractionOptions,
} from '../../resources/js/types/components'
import type { ComponentInteractionResponse } from '../../resources/js/types/wire'

function okInteractionResponse(
    overrides: Partial<ComponentInteractionResponse> = {},
): ComponentInteractionResponse {
    return {
        ok: true,
        status: 'success',
        refresh: 'row',
        meta: {},
        ...overrides,
    }
}

interface MountSelectCellOptions {
    value: unknown
    componentProps?: Record<string, unknown> | undefined
    allowedInteractions?: readonly string[] | undefined
    isBusy?: boolean | undefined
    error?: string | null | undefined
    rowKey?: string | undefined
    colKey?: string | undefined
    colLabel?: string | undefined
    batchEditMode?: boolean | undefined
    attachToBody?: boolean | undefined
    invoke?: CellComponentProps['invoke'] | undefined
}

function mountSelectCell(opts: MountSelectCellOptions): {
    wrapper: VueWrapper
    invokeMock: ReturnType<typeof vi.fn>
    stageCellChangeMock: ReturnType<typeof vi.fn>
    isBatchEditMode: ReturnType<typeof shallowRef<boolean>>
    dirtyCells: ReturnType<typeof shallowRef<ReadonlyMap<string, DirtyCellChange>>>
} {
    const invokeMock = vi.fn(
        async (
            _interaction: string,
            _payload?: Record<string, unknown>,
            _options?: InvokeInteractionOptions,
        ) => okInteractionResponse(),
    )

    const colSchema = createColumnSchema({
        key: opts.colKey ?? 'tags',
        label: opts.colLabel ?? 'Tags',
    })
    const row = createTableRow({
        _key: opts.rowKey ?? 'row_1',
        cells: { [colSchema.key]: opts.value },
    })

    const valueRef = ref(opts.value)
    const rowRef = ref(row)
    const componentPropsRef = ref(opts.componentProps ?? {})
    const allowedRef = ref([...(opts.allowedInteractions ?? [])])
    const busyRef = ref(opts.isBusy ?? false)
    const errorRef = ref<string | null>(opts.error ?? null)

    const isBatchEditMode = shallowRef(opts.batchEditMode ?? false)
    const dirtyCells = shallowRef<ReadonlyMap<string, DirtyCellChange>>(new Map())
    const stageCellChangeMock = vi.fn(
        (
            rowKey: string,
            columnKey: string,
            value: unknown,
            stageOptions?: {
                interaction?: string | undefined
                payload?: Record<string, unknown> | undefined
                version?: string | null | undefined
            },
        ) => {
            const next = new Map(dirtyCells.value)
            next.set(`${rowKey}:${columnKey}`, {
                rowKey,
                column: columnKey,
                interaction: stageOptions?.interaction ?? 'update',
                value,
                originalValue: opts.value,
                payload: stageOptions?.payload ?? { value },
                version: stageOptions?.version ?? null,
            })
            dirtyCells.value = next
        },
    )

    const Host = defineComponent({
        props: {
            hostValue: { type: null, default: undefined },
            hostRowKey: { type: String, default: undefined },
            hostComponentProps: { type: Object, default: undefined },
            hostAllowed: { type: Array, default: undefined },
            hostBusy: { type: Boolean, default: undefined },
            hostError: { type: null, default: undefined },
        },
        setup(hostProps) {
            provideTabulaCellEnv({
                searchTerm: computed(() => ''),
                highlightSearch: computed(() => false),
                locale: computed(() => 'en-US'),
                timezone: computed(() => 'UTC'),
                precognitionEnabled: computed(() => false),
                formatters: {},
                icons: {},
                isBatchEditMode,
                dirtyCells,
                stageCellChange: stageCellChangeMock,
            })

            return () => {
                const resolvedValue =
                    hostProps.hostValue !== undefined ? hostProps.hostValue : valueRef.value
                const resolvedRow =
                    hostProps.hostRowKey !== undefined
                        ? { ...rowRef.value, _key: hostProps.hostRowKey }
                        : rowRef.value
                const resolvedProps =
                    (hostProps.hostComponentProps as Record<string, unknown> | undefined) ??
                    componentPropsRef.value
                const resolvedAllowed =
                    (hostProps.hostAllowed as string[] | undefined) ?? allowedRef.value
                const resolvedBusy = hostProps.hostBusy ?? busyRef.value
                const resolvedError =
                    hostProps.hostError !== undefined
                        ? (hostProps.hostError as string | null)
                        : errorRef.value

                return h(SelectCell as Parameters<typeof h>[0], {
                    value: resolvedValue,
                    row: resolvedRow,
                    column: colSchema,
                    componentProps: resolvedProps,
                    allowedInteractions: resolvedAllowed,
                    isBusy: resolvedBusy,
                    error: resolvedError,
                    invoke: opts.invoke ?? invokeMock,
                })
            }
        },
    })

    const wrapper = mount(Host, opts.attachToBody ? { attachTo: document.body } : undefined)
    return { wrapper, invokeMock, stageCellChangeMock, isBatchEditMode, dirtyCells }
}

const DEFAULT_OPTIONS = [
    { value: 'vip', label: 'VIP', tone: 'success' },
    { value: 'fast', label: 'Express', tone: 'info' },
    { value: 'eu', label: 'EU VAT', tone: 'warning' },
    { value: '0', label: 'Tier Zero', tone: 'neutral' },
] as const

describe('SelectCell multiple mode', () => {
    afterEach(() => {
        vi.restoreAllMocks()
        document.body.innerHTML = ''
    })

    it('renders read-only placeholder when empty and semantic tone pills when populated', () => {
        const { wrapper: emptyDefault } = mountSelectCell({
            value: [],
            allowedInteractions: [],
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })
        expect(emptyDefault.text()).toBe('—')
        expect(emptyDefault.find('[data-tabula-editable-trigger]').exists()).toBe(false)
        expect(emptyDefault.find('[role="listbox"]').exists()).toBe(false)
        emptyDefault.unmount()

        const { wrapper: emptyCustom } = mountSelectCell({
            value: null,
            allowedInteractions: [],
            componentProps: {
                multiple: true,
                placeholder: 'No tags',
                options: DEFAULT_OPTIONS,
            },
        })
        expect(emptyCustom.text()).toBe('No tags')
        emptyCustom.unmount()

        const { wrapper: populated } = mountSelectCell({
            value: ['vip', 'fast', 'vip', '', null, 0],
            allowedInteractions: [],
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
                labels: { fast: 'Priority Express' },
                colors: { fast: 'danger' },
            },
        })
        expect(populated.find('[data-tabula-editable-trigger]').exists()).toBe(false)
        expect(populated.find('[role="listbox"]').exists()).toBe(false)
        const pills = populated.findAll('span.rounded-full')
        expect(pills).toHaveLength(3)
        expect(pills[0]?.text()).toBe('VIP')
        expect(pills[0]?.classes()).toContain('bg-emerald-50')
        expect(pills[1]?.text()).toBe('Priority Express')
        expect(pills[1]?.classes()).toContain('bg-rose-50')
        expect(pills[2]?.text()).toBe('Tier Zero')
        populated.unmount()
    })

    it('renders editable trigger with target size, selection count aria-label, and accessible button options without nested checkboxes', async () => {
        const { wrapper } = mountSelectCell({
            value: ['vip', '0'],
            colLabel: 'Customer Tags',
            allowedInteractions: ['update'],
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })

        const trigger = wrapper.find('[data-tabula-editable-trigger]')
        expect(trigger.exists()).toBe(true)
        expect(trigger.classes()).toContain('min-h-6')
        expect(trigger.classes()).toContain('min-w-6')
        expect(trigger.attributes('data-tabula-stop-row-click')).toBeDefined()
        expect(trigger.attributes('aria-haspopup')).toBe('listbox')
        expect(trigger.attributes('aria-expanded')).toBe('false')
        expect(trigger.attributes('aria-label')).toBe('Customer Tags (2 selected)')
        expect(trigger.attributes('aria-controls')).toBeUndefined()
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)

        await trigger.trigger('click')
        expect(trigger.attributes('aria-expanded')).toBe('true')

        const listbox = wrapper.find('[role="listbox"]')
        expect(listbox.exists()).toBe(true)
        expect(listbox.attributes('aria-multiselectable')).toBe('true')
        expect(listbox.attributes('data-tabula-stop-row-click')).toBeDefined()
        expect(trigger.attributes('aria-controls')).toBe(listbox.attributes('id'))
        expect(listbox.findAll('input[type="checkbox"]')).toHaveLength(0)

        const options = listbox.findAll('[role="option"]')
        expect(options).toHaveLength(4)
        for (const option of options) {
            expect(option.element.tagName).toBe('BUTTON')
            expect(option.attributes('type')).toBe('button')
            expect(option.find('[aria-hidden="true"]').exists()).toBe(true)
        }
        expect(options[0]?.attributes('aria-selected')).toBe('true')
        expect(options[0]?.find('[aria-hidden="true"] svg').exists()).toBe(true)
        expect(options[1]?.attributes('aria-selected')).toBe('false')
        expect(options[1]?.find('[aria-hidden="true"] svg').exists()).toBe(false)
        expect(options[2]?.attributes('aria-selected')).toBe('false')
        expect(options[2]?.find('[aria-hidden="true"] svg').exists()).toBe(false)
        expect(options[3]?.attributes('aria-selected')).toBe('true')
        expect(options[3]?.find('[aria-hidden="true"] svg').exists()).toBe(true)
        wrapper.unmount()
    })

    it('renders empty-state message outside role="listbox" and omits aria-controls when options are empty', async () => {
        const { wrapper } = mountSelectCell({
            value: [],
            allowedInteractions: ['update'],
            attachToBody: true,
            componentProps: {
                multiple: true,
                placeholder: 'No tags available',
                options: [],
            },
        })

        const trigger = wrapper.find('[data-tabula-editable-trigger]')
        expect(trigger.attributes('aria-label')).toBe('Tags (0 selected)')
        expect(trigger.attributes('aria-controls')).toBeUndefined()

        await trigger.trigger('click')
        expect(trigger.attributes('aria-expanded')).toBe('true')
        expect(trigger.attributes('aria-controls')).toBeUndefined()
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)
        expect(wrapper.find('p').text()).toBe('No tags available')

        await trigger.trigger('click')
        expect(trigger.attributes('aria-expanded')).toBe('false')

        ;(trigger.element as HTMLElement).focus()
        await trigger.trigger('keydown', { key: 'ArrowDown' })
        await nextTick()
        expect(trigger.attributes('aria-expanded')).toBe('true')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('toggles option buttons to invoke update with optimisticValue and keeps popover open', async () => {
        const { wrapper, invokeMock } = mountSelectCell({
            value: ['vip'],
            allowedInteractions: ['update'],
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })

        await wrapper.find('[data-tabula-editable-trigger]').trigger('click')
        const options = wrapper.findAll('[role="listbox"] [role="option"]')

        await options[1]!.trigger('click')
        await flushPromises()

        expect(invokeMock).toHaveBeenCalledWith(
            'update',
            { value: ['vip', 'fast'] },
            { optimisticValue: ['vip', 'fast'] },
        )
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)

        // Simulate host updating props.value after first commit, then unselecting 'vip'
        await wrapper.setProps({ hostValue: ['vip', 'fast'] })
        const updatedOptions = wrapper.findAll('[role="listbox"] [role="option"]')
        expect(updatedOptions[1]?.attributes('aria-selected')).toBe('true')
        await updatedOptions[0]!.trigger('click')
        await flushPromises()

        expect(invokeMock).toHaveBeenLastCalledWith(
            'update',
            { value: ['fast'] },
            { optimisticValue: ['fast'] },
        )
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)
        wrapper.unmount()
    })

    it('supports quick-remove × button without opening popover and restores focus to trigger', async () => {
        const { wrapper, invokeMock } = mountSelectCell({
            value: ['vip', 'fast'],
            allowedInteractions: ['update'],
            attachToBody: true,
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })

        const trigger = wrapper.find('[data-tabula-editable-trigger]')
        const removeVip = wrapper.find('button[aria-label="Remove VIP"]')
        expect(removeVip.exists()).toBe(true)
        expect(removeVip.attributes('data-tabula-stop-row-click')).toBeDefined()
        expect(removeVip.text()).toBe('×')
        expect(trigger.element.contains(removeVip.element)).toBe(false)
        expect(removeVip.element.contains(trigger.element)).toBe(false)

        ;(removeVip.element as HTMLElement).focus()
        await removeVip.trigger('click')
        await flushPromises()
        await nextTick()

        expect(invokeMock).toHaveBeenCalledWith(
            'update',
            { value: ['fast'] },
            { optimisticValue: ['fast'] },
        )
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)
        wrapper.unmount()
    })

    it('renders editable empty placeholder, default_tone fallback, and cleans up document listeners on unmount', async () => {
        const { wrapper: emptyEditable } = mountSelectCell({
            value: [],
            allowedInteractions: ['update'],
            componentProps: {
                multiple: true,
                placeholder: 'Choose tags…',
                options: DEFAULT_OPTIONS,
            },
        })
        const emptyTrigger = emptyEditable.find('[data-tabula-editable-trigger]')
        expect(emptyTrigger.text()).toContain('Choose tags…')
        expect(emptyTrigger.attributes('aria-label')).toBe('Tags (0 selected)')
        emptyEditable.unmount()

        const { wrapper: fallbackTone } = mountSelectCell({
            value: ['custom_tag'],
            allowedInteractions: [],
            componentProps: {
                multiple: true,
                default_tone: 'info',
                options: DEFAULT_OPTIONS,
            },
        })
        const pill = fallbackTone.find('span.rounded-full')
        expect(pill.text()).toBe('custom_tag')
        expect(pill.classes()).toContain('bg-sky-50')
        fallbackTone.unmount()

        const removeSpy = vi.spyOn(document, 'removeEventListener')
        const { wrapper: unmountOpen } = mountSelectCell({
            value: ['vip'],
            allowedInteractions: ['update'],
            attachToBody: true,
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })
        await unmountOpen.find('[data-tabula-editable-trigger]').trigger('click')
        expect(unmountOpen.find('[role="listbox"]').exists()).toBe(true)
        unmountOpen.unmount()
        expect(removeSpy).toHaveBeenCalledWith('click', expect.any(Function), true)
        expect(removeSpy).toHaveBeenCalledWith('keydown', expect.any(Function))
        expect(removeSpy).toHaveBeenCalledWith('focusin', expect.any(Function), true)
    })

    it('closes on Escape (restoring focus to trigger), outside click, row change, and permission loss while staying open on inside click', async () => {
        const { wrapper } = mountSelectCell({
            value: ['vip'],
            allowedInteractions: ['update'],
            attachToBody: true,
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })

        const trigger = wrapper.find('[data-tabula-editable-trigger]')
        await trigger.trigger('click')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)

        // Clicking inside listbox keeps it open
        await wrapper.find('[role="listbox"]').trigger('click')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)

        // Escape inside listbox option closes and restores focus to trigger
        const firstOption = wrapper.find('[role="listbox"] [role="option"]')
        ;(firstOption.element as HTMLElement).focus()
        await firstOption.trigger('keydown', { key: 'Escape' })
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        // Clicking outside closes listbox
        await trigger.trigger('click')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)
        document.body.click()
        await nextTick()
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)

        // Document Escape closes listbox and restores focus
        await trigger.trigger('click')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
        await nextTick()
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        // Row key change closes listbox
        await trigger.trigger('click')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)
        await wrapper.setProps({ hostRowKey: 'row_2' })
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)

        // Losing update permission closes listbox
        await trigger.trigger('click')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)
        await wrapper.setProps({ hostAllowed: [] })
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('supports ArrowDown, ArrowUp, Home, and End keyboard navigation from trigger and across options', async () => {
        const { wrapper } = mountSelectCell({
            value: ['vip'],
            allowedInteractions: ['update'],
            attachToBody: true,
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })

        const trigger = wrapper.find('[data-tabula-editable-trigger]')
        ;(trigger.element as HTMLElement).focus()

        // ArrowDown on closed trigger opens and focuses first option
        await trigger.trigger('keydown', { key: 'ArrowDown' })
        await nextTick()
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)

        const options = wrapper.findAll('[role="listbox"] [role="option"]')
        expect(document.activeElement).toBe(options[0]?.element)

        // ArrowDown moves forward and wraps from last to first
        await options[0]!.trigger('keydown', { key: 'ArrowDown' })
        expect(document.activeElement).toBe(options[1]?.element)

        await options[1]!.trigger('keydown', { key: 'ArrowUp' })
        expect(document.activeElement).toBe(options[0]?.element)

        await options[0]!.trigger('keydown', { key: 'ArrowUp' })
        expect(document.activeElement).toBe(options[3]?.element)

        await options[3]!.trigger('keydown', { key: 'ArrowDown' })
        expect(document.activeElement).toBe(options[0]?.element)

        // End and Home jump to last and first options
        await options[0]!.trigger('keydown', { key: 'End' })
        expect(document.activeElement).toBe(options[3]?.element)

        await options[3]!.trigger('keydown', { key: 'Home' })
        expect(document.activeElement).toBe(options[0]?.element)

        // Escape closes and returns focus to trigger
        await options[0]!.trigger('keydown', { key: 'Escape' })
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        // ArrowUp on closed trigger opens and focuses last option
        await trigger.trigger('keydown', { key: 'ArrowUp' })
        await nextTick()
        const reopenedOptions = wrapper.findAll('[role="listbox"] [role="option"]')
        expect(document.activeElement).toBe(reopenedOptions[3]?.element)

        // ArrowDown/ArrowUp on busy trigger does not open closed popover
        await reopenedOptions[3]!.trigger('keydown', { key: 'Escape' })
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)
        await wrapper.setProps({ hostBusy: true })
        await trigger.trigger('keydown', { key: 'ArrowDown' })
        await nextTick()
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('dismisses popover when focus leaves selectRootEl while staying open on internal focus or null relatedTarget', async () => {
        const outsideBtn = document.createElement('button')
        outsideBtn.type = 'button'
        outsideBtn.textContent = 'Outside'
        document.body.appendChild(outsideBtn)

        const { wrapper } = mountSelectCell({
            value: ['vip'],
            allowedInteractions: ['update'],
            attachToBody: true,
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })

        const trigger = wrapper.find('[data-tabula-editable-trigger]')
        await trigger.trigger('click')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)

        const options = wrapper.findAll('[role="listbox"] [role="option"]')
        ;(options[0]!.element as HTMLElement).focus()

        // Moving focus within selectRootEl keeps popover open
        await options[0]!.trigger('focusout', { relatedTarget: options[1]!.element })
        ;(options[1]!.element as HTMLElement).focus()
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)

        // Null relatedTarget (e.g. transient disabled button) keeps popover open
        await options[1]!.trigger('focusout', { relatedTarget: null })
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)

        // focusout with external relatedTarget dismisses popover
        await options[1]!.trigger('focusout', { relatedTarget: outsideBtn })
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)

        // Document focusin outside selectRootEl dismisses popover
        await trigger.trigger('click')
        expect(wrapper.find('[role="listbox"]').exists()).toBe(true)
        outsideBtn.focus()
        outsideBtn.dispatchEvent(new FocusEvent('focusin', { bubbles: true }))
        await nextTick()
        expect(wrapper.find('[role="listbox"]').exists()).toBe(false)

        wrapper.unmount()
        outsideBtn.remove()
    })

    it('stages changes in Batch Edit Mode without calling invoke, restores trigger focus on pill removal, and discards cleanly', async () => {
        const { wrapper, invokeMock, stageCellChangeMock, dirtyCells } = mountSelectCell({
            value: ['vip'],
            rowKey: 'b1',
            colKey: 'tags',
            allowedInteractions: ['update'],
            batchEditMode: true,
            attachToBody: true,
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })

        expect(wrapper.find('[data-tabula-cell-dirty="true"]').exists()).toBe(false)
        const trigger = wrapper.find('[data-tabula-editable-trigger]')
        expect(trigger.attributes('aria-label')).toBe('Tags (1 selected)')

        await trigger.trigger('click')
        const options = wrapper.findAll('[role="listbox"] [role="option"]')
        await options[1]!.trigger('click')
        await nextTick()

        expect(invokeMock).not.toHaveBeenCalled()
        expect(stageCellChangeMock).toHaveBeenCalledWith(
            'b1',
            'tags',
            ['vip', 'fast'],
            {
                interaction: 'update',
                payload: { value: ['vip', 'fast'] },
            },
        )
        expect(wrapper.find('[data-tabula-cell-dirty="true"]').exists()).toBe(true)
        expect(trigger.attributes('aria-label')).toBe('Tags (2 selected)')
        expect(wrapper.find('button[aria-label="Remove VIP"]').exists()).toBe(true)
        expect(wrapper.find('button[aria-label="Remove Express"]').exists()).toBe(true)

        // Quick-remove in batch mode updates staged list and restores focus to trigger
        const removeVipBtn = wrapper.find('button[aria-label="Remove VIP"]')
        ;(removeVipBtn.element as HTMLElement).focus()
        await removeVipBtn.trigger('click')
        await nextTick()
        await nextTick()

        expect(invokeMock).not.toHaveBeenCalled()
        expect(stageCellChangeMock).toHaveBeenLastCalledWith(
            'b1',
            'tags',
            ['fast'],
            {
                interaction: 'update',
                payload: { value: ['fast'] },
            },
        )
        expect(document.activeElement).toBe(trigger.element)
        expect(trigger.attributes('aria-label')).toBe('Tags (1 selected)')
        expect(wrapper.find('button[aria-label="Remove VIP"]').exists()).toBe(false)
        expect(wrapper.find('button[aria-label="Remove Express"]').exists()).toBe(true)
        expect(
            wrapper.findAll('[role="listbox"] [role="option"]')[0]?.attributes('aria-selected'),
        ).toBe('false')
        expect(
            wrapper.findAll('[role="listbox"] [role="option"]')[1]?.attributes('aria-selected'),
        ).toBe('true')

        // Discarding batch edits restores original pills and clears dirty ring
        dirtyCells.value = new Map()
        await nextTick()
        expect(wrapper.find('[data-tabula-cell-dirty="true"]').exists()).toBe(false)
        expect(wrapper.find('button[aria-label="Remove VIP"]').exists()).toBe(true)
        expect(wrapper.find('button[aria-label="Remove Express"]').exists()).toBe(false)
        wrapper.unmount()
    })

    it('keeps aria-selected accurate when invoke is cancelled or fails and disables options when busy', async () => {
        const invokeMock = vi
            .fn()
            .mockResolvedValueOnce(okInteractionResponse({ ok: false, meta: { cancelled: true } }))
            .mockRejectedValueOnce(new Error('Server error'))

        const { wrapper } = mountSelectCell({
            value: ['vip'],
            allowedInteractions: ['update'],
            invoke: invokeMock,
            componentProps: {
                multiple: true,
                options: DEFAULT_OPTIONS,
            },
        })

        await wrapper.find('[data-tabula-editable-trigger]').trigger('click')
        const fastOption = wrapper.findAll('[role="listbox"] [role="option"]')[1]!

        await fastOption.trigger('click')
        await flushPromises()
        expect(fastOption.attributes('aria-selected')).toBe('false')

        await fastOption.trigger('click')
        await flushPromises()
        expect(fastOption.attributes('aria-selected')).toBe('false')

        await wrapper.setProps({ hostError: 'Please pick valid tags.', hostBusy: true })
        const trigger = wrapper.find('[data-tabula-editable-trigger]')
        expect(trigger.attributes('aria-invalid')).toBe('true')
        expect(trigger.attributes('disabled')).toBeDefined()
        for (const option of wrapper.findAll('[role="listbox"] [role="option"]')) {
            expect(option.attributes('disabled')).toBeDefined()
        }
        expect(wrapper.find('[role="alert"]').text()).toBe('Please pick valid tags.')
        wrapper.unmount()
    })

    it('preserves single-select native <select> when multiple is omitted or false', async () => {
        const { wrapper: omittedWrap, invokeMock } = mountSelectCell({
            value: 'vip',
            allowedInteractions: ['update'],
            componentProps: {
                nullable: true,
                options: DEFAULT_OPTIONS,
            },
        })
        expect(omittedWrap.find('select').exists()).toBe(true)
        expect(omittedWrap.find('[role="listbox"]').exists()).toBe(false)
        await omittedWrap.find('select').setValue('fast')
        expect(invokeMock).toHaveBeenCalledWith(
            'update',
            { value: 'fast' },
            { optimisticValue: 'fast' },
        )
        omittedWrap.unmount()

        const { wrapper: falseWrap } = mountSelectCell({
            value: 'vip',
            allowedInteractions: ['update'],
            componentProps: {
                multiple: false,
                options: DEFAULT_OPTIONS,
            },
        })
        expect(falseWrap.find('select').exists()).toBe(true)
        falseWrap.unmount()
    })
})
