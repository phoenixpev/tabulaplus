import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, ref } from 'vue'
import ActionButtonCell from '../../resources/js/cells/ActionButtonCell.vue'
import AvatarCell from '../../resources/js/cells/AvatarCell.vue'
import { provideTabulaCellEnv } from '../../resources/js/cells/cellEnv'
import CheckboxCell from '../../resources/js/cells/CheckboxCell.vue'
import CodeCell from '../../resources/js/cells/CodeCell.vue'
import EditableDateCell from '../../resources/js/cells/EditableDateCell.vue'
import EditableMoneyCell from '../../resources/js/cells/EditableMoneyCell.vue'
import EditableNumberCell from '../../resources/js/cells/EditableNumberCell.vue'
import EditableTextCell from '../../resources/js/cells/EditableTextCell.vue'
import LinkCell from '../../resources/js/cells/LinkCell.vue'
import MaskedTextCell from '../../resources/js/cells/MaskedTextCell.vue'
import ProgressCell from '../../resources/js/cells/ProgressCell.vue'
import SelectCell from '../../resources/js/cells/SelectCell.vue'
import StackCell from '../../resources/js/cells/StackCell.vue'
import StatusDotCell from '../../resources/js/cells/StatusDotCell.vue'
import TagListCell from '../../resources/js/cells/TagListCell.vue'
import ToggleCell from '../../resources/js/cells/ToggleCell.vue'
import TruncatedTextCell from '../../resources/js/cells/TruncatedTextCell.vue'
import { builtInCellComponents, resolveRegisteredCellComponent } from '../../resources/js/registry/componentRegistry'
import { sanitizeSafeUrl } from '../../resources/js/headless'
import { createColumnSchema, createTableRow } from '../../resources/js/testing'
import { TableHttpError } from '../../resources/js/transports/types'
import type { CellComponentProps, InvokeInteractionOptions } from '../../resources/js/types/components'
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

interface MountCellOptions {
    value: unknown
    componentProps?: Record<string, unknown>
    allowedInteractions?: readonly string[]
    isBusy?: boolean
    error?: string | null
    rowCells?: Record<string, unknown>
    rowKey?: string
    colKey?: string
    colLabel?: string
    locale?: string
    timezone?: string
    precognitionEnabled?: boolean
    invoke?: CellComponentProps['invoke']
    validate?: CellComponentProps['validate']
}

function mountCell(cellComponent: unknown, opts: MountCellOptions): {
    wrapper: VueWrapper
    invokeMock: ReturnType<typeof vi.fn>
    validateMock: ReturnType<typeof vi.fn>
} {
    const invokeMock = vi.fn(
        async (
            _interaction: string,
            _payload?: Record<string, unknown>,
            _options?: InvokeInteractionOptions,
        ) => okInteractionResponse(),
    )
    const validateMock = vi.fn(async () => true)

    const colSchema = createColumnSchema({
        key: opts.colKey ?? 'field',
        label: opts.colLabel ?? 'Field',
    })
    const row = createTableRow({
        _key: opts.rowKey ?? 'row_1',
        cells: opts.rowCells ?? { [colSchema.key]: opts.value },
    })

    const valueRef = ref(opts.value)
    const rowRef = ref(row)
    const componentPropsRef = ref(opts.componentProps ?? {})
    const allowedRef = ref([...(opts.allowedInteractions ?? [])])
    const busyRef = ref(opts.isBusy ?? false)
    const errorRef = ref<string | null>(opts.error ?? null)

    const Host = defineComponent({
        props: {
            hostValue: { type: null, default: undefined },
            hostRowKey: { type: String, default: undefined },
            hostComponentProps: { type: Object, default: undefined },
            hostAllowed: { type: Array, default: undefined },
            hostBusy: { type: Boolean, default: undefined },
            hostError: { type: String, default: undefined },
        },
        setup(hostProps) {
            provideTabulaCellEnv({
                searchTerm: computed(() => ''),
                highlightSearch: computed(() => false),
                locale: computed(() => opts.locale ?? 'en-US'),
                timezone: computed(() => opts.timezone ?? 'UTC'),
                precognitionEnabled: computed(() => opts.precognitionEnabled ?? false),
                formatters: {},
                icons: {},
                validateCellInteraction: validateMock,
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
                    hostProps.hostError !== undefined ? hostProps.hostError : errorRef.value

                return h(cellComponent as Parameters<typeof h>[0], {
                    value: resolvedValue,
                    row: resolvedRow,
                    column: colSchema,
                    componentProps: resolvedProps,
                    allowedInteractions: resolvedAllowed,
                    isBusy: resolvedBusy,
                    error: resolvedError,
                    invoke: opts.invoke ?? invokeMock,
                    validate: opts.validate ?? validateMock,
                })
            }
        },
    })

    const wrapper = mount(Host)
    return { wrapper, invokeMock, validateMock }
}

describe('componentRegistry & M2 built-in Vue cells', () => {
    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
        localStorage.clear()
        sessionStorage.clear()
    })

    it('registers all 25 unique built-in tabula:* cell keys in componentRegistry', () => {
        const expectedKeys = [
            'tabula:text',
            'tabula:truncated-text',
            'tabula:stack',
            'tabula:avatar',
            'tabula:code',
            'tabula:link',
            'tabula:number',
            'tabula:money',
            'tabula:progress',
            'tabula:date',
            'tabula:boolean',
            'tabula:badge',
            'tabula:status-dot',
            'tabula:tag-list',
            'tabula:editable-text',
            'tabula:editable-number',
            'tabula:editable-money',
            'tabula:editable-date',
            'tabula:toggle',
            'tabula:checkbox',
            'tabula:select',
            'tabula:action-button',
            'tabula:masked-text',
            'tabula:approval-status',
            'tabula:attachment',
        ]

        expect(Object.keys(builtInCellComponents).sort()).toEqual([...expectedKeys].sort())
        for (const key of expectedKeys) {
            expect(resolveRegisteredCellComponent(key)).toBe(builtInCellComponents[key])
        }
    })

    it('renders TruncatedTextCell with max_length, tooltip, Show more/less toggle, and clipboard copy', async () => {
        const writeText = vi.fn(async () => {})
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })

        const longValue = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'
        const { wrapper } = mountCell(TruncatedTextCell, {
            value: longValue,
            colLabel: 'Notes',
            componentProps: {
                max_length: 10,
                show_tooltip: true,
                expandable: true,
                copyable: true,
            },
        })

        expect(wrapper.text()).toContain('ABCDEFGHIJ…')
        const spanWithTitle = wrapper.find('[title]')
        expect(spanWithTitle.attributes('title')).toBe(longValue)

        const toggleBtn = wrapper.find('button[aria-expanded]')
        expect(toggleBtn.exists()).toBe(true)
        expect(toggleBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
        expect(toggleBtn.text()).toBe('Show more')

        await toggleBtn.trigger('click')
        expect(wrapper.text()).toContain(longValue)
        expect(toggleBtn.text()).toBe('Show less')

        const copyBtn = wrapper.find('button[aria-label="Copy Notes"]')
        expect(copyBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
        await copyBtn.trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledWith(longValue)
    })

    it('renders StackCell, AvatarCell (with lazy img & initials error fallback), and CodeCell (mask_tail)', async () => {
        const { wrapper: stackWrapper } = mountCell(StackCell, {
            value: 'Acme Corp',
            componentProps: { subtitle: 'acct_9821', subtitle_monospace: true },
        })
        expect(stackWrapper.text()).toContain('Acme Corp')
        expect(stackWrapper.text()).toContain('acct_9821')
        expect(stackWrapper.find('.font-mono').text()).toBe('acct_9821')

        const { wrapper: avatarWrapper } = mountCell(AvatarCell, {
            value: 'Jane Doe',
            componentProps: {
                image_url: 'https://example.test/broken.png',
                subtitle: 'jane@example.test',
                initials: 'JD',
            },
        })
        const img = avatarWrapper.find('img')
        expect(img.exists()).toBe(true)
        expect(img.attributes('loading')).toBe('lazy')
        await img.trigger('error')
        expect(avatarWrapper.find('img').exists()).toBe(false)
        expect(avatarWrapper.text()).toContain('JD')

        await avatarWrapper.setProps({
            hostComponentProps: {
                image_url: 'https://example.test/valid.png',
                subtitle: 'jane@example.test',
                initials: 'JD',
            },
        })
        expect(avatarWrapper.find('img').attributes('src')).toBe('https://example.test/valid.png')

        const writeText = vi.fn(async () => {})
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        })
        const { wrapper: codeWrapper } = mountCell(CodeCell, {
            value: 'sk_live_9876543210abcd',
            colLabel: 'API Key',
            componentProps: { mask_tail: 4, copyable: true },
        })
        expect(codeWrapper.find('code').text()).toBe('••••••••abcd')
        const copyBtn = codeWrapper.find('button[aria-label="Copy API Key"]')
        await copyBtn.trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledWith('sk_live_9876543210abcd')
    })

    it('renders LinkCell (external, Inertia Link, plain anchor), ProgressCell, StatusDotCell, and TagListCell', () => {
        const { wrapper: extLink } = mountCell(LinkCell, {
            value: 'Visit Docs',
            componentProps: { url: 'https://example.test', external: true },
        })
        const extAnchor = extLink.find('a')
        expect(extAnchor.attributes('target')).toBe('_blank')
        expect(extAnchor.attributes('rel')).toBe('noopener noreferrer')
        expect(extAnchor.attributes('data-tabula-stop-row-click')).toBeDefined()

        const { wrapper: inertiaLink } = mountCell(LinkCell, {
            value: 'Order #42',
            componentProps: { url: '/orders/42', inertia: true },
        })
        const inertiaAnchor = inertiaLink.find('a')
        expect(inertiaAnchor.exists()).toBe(true)
        expect(inertiaAnchor.attributes('href')).toBe('/orders/42')
        expect(inertiaAnchor.attributes('data-tabula-stop-row-click')).toBeDefined()

        const { wrapper: progress } = mountCell(ProgressCell, {
            value: 75,
            colLabel: 'Completion',
            componentProps: {
                min: 0,
                max: 100,
                thresholds: [
                    { min: 0, tone: 'danger' },
                    { min: 70, tone: 'success' },
                ],
            },
        })
        const bar = progress.find('[role="progressbar"]')
        expect(bar.attributes('aria-valuenow')).toBe('75')
        expect(bar.attributes('aria-valuemin')).toBe('0')
        expect(bar.attributes('aria-valuemax')).toBe('100')
        expect(bar.find('.bg-emerald-500').exists()).toBe(true)
        expect(progress.text()).toContain('75%')

        const { wrapper: statusDot } = mountCell(StatusDotCell, {
            value: 'syncing',
            componentProps: {
                colors: { syncing: 'info' },
                labels: { syncing: 'Syncing now' },
                pulse_values: ['syncing'],
            },
        })
        expect(statusDot.text()).toContain('Syncing now')
        expect(statusDot.find('.animate-ping').exists()).toBe(true)
        expect(statusDot.find('.motion-reduce\\:animate-none').exists()).toBe(true)

        const { wrapper: tagList } = mountCell(TagListCell, {
            value: [
                { value: 'vip', label: 'VIP', tone: 'success' },
                { value: 'fast', label: 'Express', tone: 'info' },
                { value: 'eu', label: 'EU VAT', tone: 'neutral' },
                { value: 'b2b', label: 'B2B', tone: 'warning' },
            ],
            componentProps: { max_visible: 2 },
        })
        expect(tagList.text()).toContain('VIP')
        expect(tagList.text()).toContain('Express')
        expect(tagList.text()).not.toContain('EU VAT')
        const overflow = tagList.find('[title]')
        expect(overflow.text()).toBe('+2')
        expect(overflow.attributes('title')).toBe('EU VAT, B2B')
    })

    it('handles EditableTextCell edit/Escape/Enter, Precognition blur, 422 stay-editing, and 409 exit-edit', async () => {
        let shouldReject = false
        let rejectWithConflict = false
        const invoke = vi.fn(async (_interaction: string, payload?: Record<string, unknown>) => {
            if (rejectWithConflict) {
                throw new TableHttpError({
                    message: 'Conflict',
                    status: 409,
                    code: 'version_conflict',
                    data: { message: 'Conflict', code: 'version_conflict' },
                })
            }
            if (shouldReject) {
                throw new TableHttpError({
                    message: 'Too short',
                    status: 422,
                    code: 'validation_failed',
                    errors: { 'payload.value': ['Too short'] },
                })
            }
            return okInteractionResponse({ meta: { value: payload?.['value'] } })
        })

        const { wrapper, validateMock } = mountCell(EditableTextCell, {
            value: 'Alpha',
            colKey: 'title',
            colLabel: 'Title',
            allowedInteractions: ['update'],
            precognitionEnabled: true,
            invoke,
        })

        const trigger = wrapper.find('button[aria-label="Edit Title"]')
        expect(trigger.attributes('data-tabula-stop-row-click')).toBeDefined()
        await trigger.trigger('click')

        const input = wrapper.find('input[type="text"]')
        expect(input.exists()).toBe(true)
        await input.setValue('Changed')
        await input.trigger('keydown.escape')
        expect(wrapper.find('input').exists()).toBe(false)
        expect(invoke).not.toHaveBeenCalled()

        await wrapper.find('button[aria-label="Edit Title"]').trigger('click')
        const input2 = wrapper.find('input[type="text"]')
        await input2.setValue('Be')
        await input2.trigger('blur')
        await flushPromises()
        expect(validateMock).toHaveBeenCalledWith('update', { value: 'Be' }, ['value'])

        shouldReject = true
        await input2.trigger('keydown.enter')
        await flushPromises()
        expect(invoke).toHaveBeenCalledWith(
            'update',
            { value: 'Be' },
            { optimisticValue: 'Be' },
        )
        expect(wrapper.find('input[type="text"]').exists()).toBe(true)

        shouldReject = false
        rejectWithConflict = true
        await input2.trigger('keydown.enter')
        await flushPromises()
        expect(wrapper.find('input[type="text"]').exists()).toBe(false)

        const { wrapper: multiWrapper } = mountCell(EditableTextCell, {
            value: 'Line 1',
            colLabel: 'Bio',
            allowedInteractions: ['update'],
            componentProps: { multiline: true },
        })
        await multiWrapper.find('button[aria-label="Edit Bio"]').trigger('click')
        expect(multiWrapper.find('textarea').exists()).toBe(true)
    })

    it('converts ISO-4217 USD (2), JPY (0), and KWD (3) correctly in EditableMoneyCell', async () => {
        // USD (exponent = 2): 1299 <-> "12.99", "45.5" -> 4550
        const { wrapper: usd, invokeMock: usdInvoke } = mountCell(EditableMoneyCell, {
            value: 1299,
            colLabel: 'Amount',
            allowedInteractions: ['update'],
            componentProps: { currency: 'USD', in_cents: true },
        })
        await usd.find('button[aria-label="Edit Amount"]').trigger('click')
        const usdInput = usd.find('input[type="number"]')
        expect((usdInput.element as HTMLInputElement).value).toBe('12.99')
        await usdInput.setValue('45.50')
        await usdInput.trigger('keydown.enter')
        await flushPromises()
        expect(usdInvoke).toHaveBeenCalledWith('update', { value: 4550 }, { optimisticValue: 4550 })

        // JPY (exponent = 0): 1500 <-> "1500", "2400" -> 2400
        const { wrapper: jpy, invokeMock: jpyInvoke } = mountCell(EditableMoneyCell, {
            value: 1500,
            colLabel: 'JPY Amount',
            allowedInteractions: ['update'],
            rowCells: { field: 1500, currency_code: 'JPY' },
            componentProps: { currency: 'USD', currency_column: 'currency_code', in_cents: true },
        })
        await jpy.find('button[aria-label="Edit JPY Amount"]').trigger('click')
        const jpyInput = jpy.find('input[type="number"]')
        expect((jpyInput.element as HTMLInputElement).value).toBe('1500')
        await jpyInput.setValue('2400')
        await jpyInput.trigger('keydown.enter')
        await flushPromises()
        expect(jpyInvoke).toHaveBeenCalledWith('update', { value: 2400 }, { optimisticValue: 2400 })

        // KWD (exponent = 3): 12345 <-> "12.345", "1.25" -> 1250
        const { wrapper: kwd, invokeMock: kwdInvoke } = mountCell(EditableMoneyCell, {
            value: 12345,
            colLabel: 'KWD Amount',
            allowedInteractions: ['update'],
            componentProps: { currency: 'KWD', in_cents: true },
        })
        await kwd.find('button[aria-label="Edit KWD Amount"]').trigger('click')
        const kwdInput = kwd.find('input[type="number"]')
        expect((kwdInput.element as HTMLInputElement).value).toBe('12.345')
        await kwdInput.setValue('1.25')
        await kwdInput.trigger('keydown.enter')
        await flushPromises()
        expect(kwdInvoke).toHaveBeenCalledWith('update', { value: 1250 }, { optimisticValue: 1250 })

        // in_cents: false passes raw decimal
        const { wrapper: decimalMoney, invokeMock: decimalInvoke } = mountCell(EditableMoneyCell, {
            value: 99.5,
            colLabel: 'Decimal',
            allowedInteractions: ['update'],
            componentProps: { currency: 'USD', in_cents: false },
        })
        await decimalMoney.find('button[aria-label="Edit Decimal"]').trigger('click')
        const decInput = decimalMoney.find('input[type="number"]')
        await decInput.setValue('105.25')
        await decInput.trigger('keydown.enter')
        await flushPromises()
        expect(decimalInvoke).toHaveBeenCalledWith(
            'update',
            { value: 105.25 },
            { optimisticValue: 105.25 },
        )
    })

    it('renders EditableNumberCell, EditableDateCell, ToggleCell, CheckboxCell, SelectCell, and ActionButtonCell', async () => {
        const { wrapper: numWrap, invokeMock: numInvoke } = mountCell(EditableNumberCell, {
            value: 10,
            colLabel: 'Qty',
            allowedInteractions: ['update'],
        })
        await numWrap.find('button[aria-label="Edit Qty"]').trigger('click')
        const numInput = numWrap.find('input[type="number"]')
        await numInput.setValue('25')
        await numInput.trigger('keydown.enter')
        await flushPromises()
        expect(numInvoke).toHaveBeenCalledWith('update', { value: 25 }, { optimisticValue: 25 })

        const { wrapper: dateWrap, invokeMock: dateInvoke } = mountCell(EditableDateCell, {
            value: '2026-06-15',
            colLabel: 'Due Date',
            allowedInteractions: ['update'],
            componentProps: { with_time: false, nullable: true },
        })
        await dateWrap.find('button[aria-label="Edit Due Date"]').trigger('click')
        const dateInput = dateWrap.find('input[type="date"]')
        expect((dateInput.element as HTMLInputElement).value).toBe('2026-06-15')
        await dateInput.setValue('2026-07-01')
        await dateInput.trigger('keydown.enter')
        await flushPromises()
        expect(dateInvoke).toHaveBeenCalledWith(
            'update',
            { value: '2026-07-01' },
            { optimisticValue: '2026-07-01' },
        )

        const { wrapper: dtWrap } = mountCell(EditableDateCell, {
            value: '2026-06-15T14:30:00Z',
            colLabel: 'Publish At',
            allowedInteractions: ['update'],
            componentProps: { with_time: true },
            timezone: 'UTC',
        })
        await dtWrap.find('button[aria-label="Edit Publish At"]').trigger('click')
        const dtInput = dtWrap.find('input[type="datetime-local"]')
        expect((dtInput.element as HTMLInputElement).value).toBe('2026-06-15T14:30')

        const { wrapper: toggleWrap, invokeMock: toggleInvoke } = mountCell(ToggleCell, {
            value: false,
            colLabel: 'Active',
            allowedInteractions: ['toggle'],
        })
        const switchBtn = toggleWrap.find('button[role="switch"]')
        expect(switchBtn.attributes('aria-checked')).toBe('false')
        expect(switchBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
        await switchBtn.trigger('click')
        expect(toggleInvoke).toHaveBeenCalledWith(
            'toggle',
            { value: true },
            { optimisticValue: true },
        )

        const { wrapper: cbWrap, invokeMock: cbInvoke } = mountCell(CheckboxCell, {
            value: false,
            colLabel: 'Verified',
            allowedInteractions: ['toggle'],
            componentProps: { label: 'Confirmed' },
        })
        const cbInput = cbWrap.find('input[type="checkbox"]')
        expect(cbInput.attributes('data-tabula-stop-row-click')).toBeDefined()
        await cbInput.setValue(true)
        expect(cbInvoke).toHaveBeenCalledWith('toggle', { value: true }, { optimisticValue: true })

        const { wrapper: selWrap, invokeMock: selInvoke } = mountCell(SelectCell, {
            value: 'open',
            colLabel: 'Stage',
            allowedInteractions: ['update'],
            componentProps: {
                nullable: true,
                options: [
                    { value: 'open', label: 'Open' },
                    { value: 'closed', label: 'Closed' },
                ],
            },
        })
        const selectEl = selWrap.find('select')
        expect(selectEl.attributes('data-tabula-stop-row-click')).toBeDefined()
        await selectEl.setValue('closed')
        expect(selInvoke).toHaveBeenCalledWith(
            'update',
            { value: 'closed' },
            { optimisticValue: 'closed' },
        )
        await selectEl.setValue('')
        expect(selInvoke).toHaveBeenCalledWith('update', { value: null }, { optimisticValue: null })

        const { wrapper: readonlySelWrap } = mountCell(SelectCell, {
            value: 'open',
            colLabel: 'Stage',
            allowedInteractions: [],
            componentProps: {
                labels: { open: 'Open Stage' },
                colors: { open: 'success' },
            },
        })
        expect(readonlySelWrap.find('select').exists()).toBe(false)
        expect(readonlySelWrap.text()).toContain('Open Stage')

        const { wrapper: actBtnWrap, invokeMock: actInvoke } = mountCell(ActionButtonCell, {
            value: null,
            colLabel: 'Invoice',
            allowedInteractions: ['trigger'],
            componentProps: { label: 'Send Invoice', variant: 'primary' },
        })
        const actBtn = actBtnWrap.find('button')
        expect(actBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
        await actBtn.trigger('click')
        expect(actInvoke).toHaveBeenCalledWith('trigger', {})

        const { wrapper: hiddenBtnWrap } = mountCell(ActionButtonCell, {
            value: null,
            colLabel: 'Invoice',
            allowedInteractions: ['trigger'],
            componentProps: { label: 'Send Invoice', hidden: true, fallback_text: 'Sent' },
        })
        expect(hiddenBtnWrap.find('button').exists()).toBe(false)
        expect(hiddenBtnWrap.text()).toBe('Sent')
    })

    it('enforces MaskedTextCell zero-leak invariant, auto-hide timer, row-key reset, and unmount cleanup', async () => {
        vi.useFakeTimers()

        const invoke = vi.fn(async () =>
            okInteractionResponse({
                refresh: 'none',
                meta: { revealed_value: '999-11-2222' },
            }),
        )

        const { wrapper } = mountCell(MaskedTextCell, {
            value: '•••-••-2222',
            colKey: 'ssn',
            colLabel: 'SSN',
            rowKey: 'emp_1',
            rowCells: { ssn: '•••-••-2222' },
            allowedInteractions: ['reveal'],
            componentProps: {
                revealable: true,
                auto_hide_seconds: 5,
            },
            invoke,
        })

        expect(wrapper.text()).toContain('•••-••-2222')
        const revealBtn = wrapper.find('button[aria-label="Reveal SSN"]')
        expect(revealBtn.attributes('data-tabula-stop-row-click')).toBeDefined()
        await revealBtn.trigger('click')
        await flushPromises()

        expect(invoke).toHaveBeenCalledWith('reveal', {})
        expect(wrapper.text()).toContain('999-11-2222')
        expect(localStorage.length).toBe(0)
        expect(sessionStorage.length).toBe(0)

        // Switching row key immediately clears ephemeral revealed secret
        await wrapper.setProps({ hostRowKey: 'emp_2' })
        expect(wrapper.text()).toContain('•••-••-2222')
        expect(wrapper.text()).not.toContain('999-11-2222')

        // Reveal again and let auto_hide_seconds timer elapse
        await wrapper.find('button[aria-label="Reveal SSN"]').trigger('click')
        await flushPromises()
        expect(wrapper.text()).toContain('999-11-2222')

        vi.advanceTimersByTime(5000)
        await flushPromises()
        expect(wrapper.text()).not.toContain('999-11-2222')
        expect(wrapper.text()).toContain('•••-••-2222')

        wrapper.unmount()
    })

    it('sanitizes unsafe URLs in sanitizeSafeUrl and renders non-clickable text in LinkCell for XSS schemes', () => {
        expect(sanitizeSafeUrl(null)).toBe('')
        expect(sanitizeSafeUrl(undefined)).toBe('')
        expect(sanitizeSafeUrl('   ')).toBe('')
        expect(sanitizeSafeUrl('/orders/42')).toBe('/orders/42')
        expect(sanitizeSafeUrl('./orders/42')).toBe('./orders/42')
        expect(sanitizeSafeUrl('../orders/42')).toBe('../orders/42')
        expect(sanitizeSafeUrl('?page=2')).toBe('?page=2')
        expect(sanitizeSafeUrl('#summary')).toBe('#summary')
        expect(sanitizeSafeUrl('orders/42')).toBe('orders/42')
        expect(sanitizeSafeUrl('orders/42:edit')).toBe('orders/42:edit')
        expect(sanitizeSafeUrl('orders?filter=status:open')).toBe('orders?filter=status:open')
        expect(sanitizeSafeUrl('http://example.test/path')).toBe('http://example.test/path')
        expect(sanitizeSafeUrl('  \u0000\thttps://example.test/ok\n\u007f  ')).toBe(
            'https://example.test/ok',
        )
        expect(sanitizeSafeUrl('mailto:team@example.test')).toBe('')
        expect(sanitizeSafeUrl('tel:+15551234567')).toBe('')
        expect(sanitizeSafeUrl('mailto:team@example.test', { allowMailtoTel: true })).toBe(
            'mailto:team@example.test',
        )
        expect(sanitizeSafeUrl('tel:+15551234567', { allowMailtoTel: true })).toBe(
            'tel:+15551234567',
        )

        for (const unsafeUrl of [
            'javascript:alert(1)',
            'JaVaScRiPt:alert(1)',
            'java\tscript:alert(1)',
            '\u0000javascript:alert(1)',
            'javascript://comment%0aalert(1)',
            'vbscript:msgbox(1)',
            'data:text/html,<script>alert(1)</script>',
            'blob:https://example.test/uuid',
            'file:///etc/passwd',
        ]) {
            expect(sanitizeSafeUrl(unsafeUrl)).toBe('')
            expect(sanitizeSafeUrl(unsafeUrl, { allowMailtoTel: true })).toBe('')

            const { wrapper } = mountCell(LinkCell, {
                value: 'Click me',
                componentProps: { url: unsafeUrl, external: true },
            })
            expect(wrapper.find('a').exists()).toBe(false)
            expect(wrapper.text()).toBe('Click me')
            wrapper.unmount()
        }

        const { wrapper: mailLink } = mountCell(LinkCell, {
            value: 'Email Support',
            componentProps: { url: 'mailto:support@example.test', inertia: false },
        })
        expect(mailLink.find('a').attributes('href')).toBe('mailto:support@example.test')
        mailLink.unmount()

        const { wrapper: telLink } = mountCell(LinkCell, {
            value: 'Call Support',
            componentProps: { url: 'tel:+15551234567', inertia: false },
        })
        expect(telLink.find('a').attributes('href')).toBe('tel:+15551234567')
        telLink.unmount()
    })

    it('guards MaskedTextCell against row-key changes, unmount races, and reveal permission revocation', async () => {
        vi.useFakeTimers()

        let resolveReveal!: (res: ComponentInteractionResponse) => void
        const invoke = vi.fn(
            () =>
                new Promise<ComponentInteractionResponse>((resolve) => {
                    resolveReveal = resolve
                }),
        )

        // 1) Row key changes while reveal is pending -> discards revealed value and starts no timer
        const { wrapper: raceWrap } = mountCell(MaskedTextCell, {
            value: '•••-••-2222',
            colKey: 'ssn',
            colLabel: 'SSN',
            rowKey: 'emp_1',
            allowedInteractions: ['reveal'],
            componentProps: { revealable: true, auto_hide_seconds: 5 },
            invoke,
        })
        await raceWrap.find('button[aria-label="Reveal SSN"]').trigger('click')
        await raceWrap.setProps({ hostRowKey: 'emp_2' })
        resolveReveal(okInteractionResponse({ refresh: 'none', meta: { revealed_value: '999-11-2222' } }))
        await flushPromises()

        expect(raceWrap.text()).toContain('•••-••-2222')
        expect(raceWrap.text()).not.toContain('999-11-2222')
        expect(vi.getTimerCount()).toBe(0)
        raceWrap.unmount()

        // 2) Unmount while reveal is pending -> starts no timer
        const { wrapper: unmountWrap } = mountCell(MaskedTextCell, {
            value: '•••-••-3333',
            colKey: 'ssn',
            colLabel: 'SSN',
            rowKey: 'emp_3',
            allowedInteractions: ['reveal'],
            componentProps: { revealable: true, auto_hide_seconds: 5 },
            invoke,
        })
        await unmountWrap.find('button[aria-label="Reveal SSN"]').trigger('click')
        unmountWrap.unmount()
        resolveReveal(okInteractionResponse({ refresh: 'none', meta: { revealed_value: '888-22-3333' } }))
        await flushPromises()
        expect(vi.getTimerCount()).toBe(0)

        // 3) Revoking 'reveal' permission clears active revealed value and aborts in-flight reveal
        const { wrapper: permWrap } = mountCell(MaskedTextCell, {
            value: '•••-••-4444',
            colKey: 'ssn',
            colLabel: 'SSN',
            rowKey: 'emp_4',
            allowedInteractions: ['reveal'],
            componentProps: { revealable: true, auto_hide_seconds: 10 },
            invoke,
        })
        await permWrap.find('button[aria-label="Reveal SSN"]').trigger('click')
        resolveReveal(okInteractionResponse({ refresh: 'none', meta: { revealed_value: '777-33-4444' } }))
        await flushPromises()
        expect(permWrap.text()).toContain('777-33-4444')
        expect(vi.getTimerCount()).toBe(1)

        await permWrap.setProps({ hostAllowed: [] })
        expect(permWrap.text()).not.toContain('777-33-4444')
        expect(permWrap.text()).toContain('•••-••-4444')
        expect(permWrap.find('button[aria-label="Reveal SSN"]').exists()).toBe(false)
        expect(vi.getTimerCount()).toBe(0)

        await permWrap.setProps({ hostAllowed: ['reveal'] })
        await permWrap.find('button[aria-label="Reveal SSN"]').trigger('click')
        await permWrap.setProps({ hostAllowed: [] })
        resolveReveal(okInteractionResponse({ refresh: 'none', meta: { revealed_value: '777-33-4444' } }))
        await flushPromises()
        expect(permWrap.text()).not.toContain('777-33-4444')
        expect(vi.getTimerCount()).toBe(0)

        permWrap.unmount()
    })
})
