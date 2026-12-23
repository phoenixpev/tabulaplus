import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, defineComponent, h, ref, shallowRef, type PropType } from 'vue'
import MoneyCell from '../../resources/js/cells/MoneyCell.vue'
import { provideTabulaCellEnv } from '../../resources/js/cells/cellEnv'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableCurrencyControl from '../../resources/js/components/TableCurrencyControl.vue'
import TableToolbar from '../../resources/js/components/TableToolbar.vue'
import { formatSummaryItem, getCurrencyExponent } from '../../resources/js/formatters'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { UseServerTableReturn } from '../../resources/js/types/components'
import type { ColumnSchema, TableFxSchema, TableSchema } from '../../resources/js/types/schema'
import type { CellFxMeta, TableFxMeta, TableRow } from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue')
    return {
        router: {
            get: vi.fn(),
            reload: vi.fn(),
            prefetch: vi.fn(),
            visit: vi.fn(),
        },
        Link: vue.defineComponent({
            name: 'InertiaLinkStub',
            props: { href: { type: String, required: true } },
            setup(props, { attrs, slots }) {
                return () => vue.h('a', { ...attrs, href: props.href }, slots['default']?.())
            },
        }),
    }
})

function makeFxSchema(overrides?: Partial<TableFxSchema>): TableFxSchema {
    return {
        enabled: true,
        default_currency: 'USD',
        allowed_currencies: ['USD', 'EUR', 'GBP', 'JPY'],
        allow_native: true,
        allow_user_toggle: true,
        rate_mode: 'spot',
        fallback_behavior: 'omit_unconvertible',
        show_native_subtitle: true,
        ...(overrides ?? {}),
    }
}

function makeFxMeta(overrides?: Partial<TableFxMeta>): TableFxMeta {
    return {
        active: true,
        reporting_currency: 'USD',
        rate_mode: 'spot',
        fallback_behavior: 'omit_unconvertible',
        rates_used: [
            {
                from: 'EUR',
                to: 'USD',
                rate: '1.08450000',
                source: 'ecb',
                as_of: '2026-12-23T12:00:00Z',
                stale: false,
            },
        ],
        missing_rates: [],
        unconvertible_count: 0,
        stale: false,
        ...(overrides ?? {}),
    }
}

function mountMoneyCellWithFx(params: {
    value: number | string | null
    nativeCurrency: string
    inCents?: boolean
    fx?: CellFxMeta | null
    showNativeSubtitle?: boolean
    locale?: string
}) {
    const row: TableRow = createTableRow({
        _key: 'inv-1',
        cells: {
            amount: params.value,
            currency: params.nativeCurrency,
        },
        _cell_meta:
            params.fx !== undefined && params.fx !== null
                ? { amount: { fx: params.fx } }
                : {},
    })
    const originalRawValue = row.cells['amount']

    const column: ColumnSchema = createColumnSchema({
        key: 'amount',
        label: 'Amount',
        component: {
            name: 'tabula:money',
            props: {
                currency_column: 'currency',
                in_cents: params.inCents ?? true,
            },
            interactions: [],
        },
    })

    const schemaPayload = createTablePayload({
        schema: {
            name: 'fx_cell_test',
            locale: params.locale ?? 'en-US',
            timezone: 'UTC',
            capabilities: { fx_normalization: true },
        },
    })
    schemaPayload.schema.fx = makeFxSchema({
        show_native_subtitle: params.showNativeSubtitle ?? true,
    })
    const schema = ref<TableSchema>(schemaPayload.schema)

    const Host = defineComponent({
        name: 'MoneyCellTestHost',
        props: {
            row: { type: Object as PropType<TableRow>, required: true },
            column: { type: Object as PropType<ColumnSchema>, required: true },
        },
        setup(hostProps) {
            provideTabulaCellEnv({
                searchTerm: computed(() => ''),
                highlightSearch: computed(() => false),
                locale: computed(() => params.locale ?? 'en-US'),
                timezone: computed(() => 'UTC'),
                precognitionEnabled: computed(() => false),
                formatters: {},
                icons: {},
                ui: computed(() => ({})),
                schema: computed(() => schema.value),
                validateCellInteraction: vi.fn(),
                isBatchEditMode: computed(() => false),
                dirtyCells: computed(() => new Map()),
                stageCellChange: vi.fn(),
                revertCellChange: vi.fn(),
                breakGlass: {
                    pendingRequest: ref(null),
                    revealedValues: ref(new Map()),
                } as never,
                openAttachmentDrawer: vi.fn(),
                uploadAttachments: vi.fn(),
                uploadingAttachmentKeys: computed(() => new Set()),
                attachmentErrors: computed(() => ({})),
                isRowLockedByOther: () => false,
            })

            return () =>
                h(MoneyCell, {
                    value: hostProps.row.cells['amount'] as number | string | null,
                    row: hostProps.row,
                    column: hostProps.column,
                    componentProps: {
                        currency_column: 'currency',
                        in_cents: params.inCents ?? true,
                    },
                    allowedInteractions: [],
                    isBusy: false,
                    error: null,
                    invoke: vi.fn(),
                    invokeInteraction: vi.fn(),
                    onAction: vi.fn(),
                })
        },
    })

    const wrapper = mount(Host, { props: { row, column } })
    return { wrapper, row, originalRawValue }
}

function makeCurrencyControlTableStub(params: {
    fx?: TableFxSchema | null
    fxMeta?: TableFxMeta | null
    currency?: string | null
    canToggle?: boolean
}) {
    const currencyRef = shallowRef<string | null>(params.currency ?? 'USD')
    const setCurrency = vi.fn((next: string | null) => {
        currencyRef.value = next
    })
    const payload = createTablePayload({
        schema: {
            name: 'fx_ctrl_test',
            locale: 'en-US',
            timezone: 'UTC',
            capabilities: { fx_normalization: params.fx !== null },
        },
    })
    payload.schema.fx = params.fx === undefined ? makeFxSchema() : params.fx
    payload.meta.fx = params.fxMeta ?? null

    const table = {
        schema: ref(payload.schema),
        meta: ref(payload.meta),
        queryState: ref({ ...payload.state, currency: currencyRef.value }),
        currency: computed(() => currencyRef.value),
        fxMeta: computed(() => params.fxMeta ?? null),
        canToggleCurrency: computed(
            () => params.canToggle ?? params.fx?.allow_user_toggle ?? true,
        ),
        setCurrency,
        registerActiveOverlay: vi.fn(),
    } as unknown as UseServerTableReturn

    return { table, setCurrency, currencyRef }
}

describe('Multi-Currency FX Normalization (F7)', () => {
    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    describe('ISO-4217 minor unit parity', () => {
        it('returns UYI === 0 matching PHP Iso4217::exponent()', () => {
            expect(getCurrencyExponent('UYI')).toBe(0)
            expect(getCurrencyExponent('uyi')).toBe(0)
            expect(getCurrencyExponent('JPY')).toBe(0)
            expect(getCurrencyExponent('KWD')).toBe(3)
            expect(getCurrencyExponent('CLF')).toBe(4)
            expect(getCurrencyExponent('USD')).toBe(2)
        })
    })

    describe('MoneyCell FX display & mutation integrity', () => {
        it('renders converted primary value, native subtitle, and tooltip without mutating row.cells', async () => {
            const { wrapper, row, originalRawValue } = mountMoneyCellWithFx({
                value: 10000, // 100.00 EUR native
                nativeCurrency: 'EUR',
                fx: {
                    converted: 10845, // $108.45 USD
                    currency: 'USD',
                    in_cents: true,
                    native_amount: 10000,
                    native_currency: 'EUR',
                    rate: '1.08450000',
                    source: 'ecb',
                    as_of: '2026-12-23T12:00:00Z',
                    stale: false,
                    unconvertible: false,
                },
            })

            expect(wrapper.find('[data-tabula-fx-primary]').text()).toBe('$108.45')
            expect(wrapper.find('[data-tabula-fx-native]').text()).toBe('€100.00')
            expect(wrapper.find('[data-tabula-fx-cell]').attributes('title')).toBeUndefined()
            expect(wrapper.find('[data-tabula-fx-tooltip]').exists()).toBe(false)

            const infoTrigger = wrapper.find('[data-tabula-fx-info]')
            expect(infoTrigger.exists()).toBe(true)
            expect(infoTrigger.attributes('aria-expanded')).toBe('false')
            await infoTrigger.trigger('focus')
            expect(infoTrigger.attributes('aria-expanded')).toBe('true')

            const tooltipEl = wrapper.find('[data-tabula-fx-tooltip][role="tooltip"]')
            expect(tooltipEl.exists()).toBe(true)
            expect(infoTrigger.attributes('aria-describedby')).toBe(tooltipEl.attributes('id'))
            const tooltip = tooltipEl.text()
            expect(tooltip).toContain('Native: €100.00')
            expect(tooltip).toContain('1 EUR = 1.08450000 USD')
            expect(tooltip).toContain('Source: ecb')

            await infoTrigger.trigger('keydown', { key: 'Escape' })
            expect(wrapper.find('[data-tabula-fx-tooltip]').exists()).toBe(false)
            expect(infoTrigger.attributes('aria-expanded')).toBe('false')

            // Stay dismissed on mouseenter until pointer/focus leaves (WCAG 1.4.13)
            const fxCell = wrapper.find('[data-tabula-fx-cell]')
            await fxCell.trigger('mouseenter')
            expect(wrapper.find('[data-tabula-fx-tooltip]').exists()).toBe(false)
            await fxCell.trigger('mouseleave')

            await fxCell.trigger('mouseenter')
            expect(wrapper.find('[data-tabula-fx-tooltip][role="tooltip"]').exists()).toBe(true)
            await fxCell.trigger('mouseleave')
            expect(wrapper.find('[data-tabula-fx-tooltip]').exists()).toBe(false)

            expect(wrapper.find('[data-tabula-fx-stale]').exists()).toBe(false)
            expect(wrapper.find('[data-tabula-fx-unconvertible]').exists()).toBe(false)

            // Raw native value in row.cells MUST stay untouched
            expect(row.cells['amount']).toBe(originalRawValue)
            expect(row.cells['currency']).toBe('EUR')
        })

        it('omits redundant native subtitle for same-currency or when show_native_subtitle=false', () => {
            const same = mountMoneyCellWithFx({
                value: 5000,
                nativeCurrency: 'USD',
                fx: {
                    converted: 5000,
                    currency: 'USD',
                    in_cents: true,
                    native_amount: 5000,
                    native_currency: 'USD',
                    rate: '1',
                    source: 'identity',
                    as_of: null,
                    stale: false,
                    unconvertible: false,
                },
            })
            expect(same.wrapper.find('[data-tabula-fx-primary]').text()).toBe('$50.00')
            expect(same.wrapper.find('[data-tabula-fx-native]').exists()).toBe(false)

            const hidden = mountMoneyCellWithFx({
                value: 10000,
                nativeCurrency: 'EUR',
                showNativeSubtitle: false,
                fx: {
                    converted: 10845,
                    currency: 'USD',
                    in_cents: true,
                    native_amount: 10000,
                    native_currency: 'EUR',
                    rate: '1.0845',
                    source: 'ecb',
                    as_of: null,
                    stale: false,
                    unconvertible: false,
                },
            })
            expect(hidden.wrapper.find('[data-tabula-fx-native]').exists()).toBe(false)
        })

        it('renders stale and unconvertible badges cleanly and keeps null cells empty', async () => {
            const stale = mountMoneyCellWithFx({
                value: 10000,
                nativeCurrency: 'EUR',
                fx: {
                    converted: 10845,
                    currency: 'USD',
                    in_cents: true,
                    native_amount: 10000,
                    native_currency: 'EUR',
                    rate: '1.0845',
                    source: 'cache',
                    as_of: '2026-12-22T00:00:00Z',
                    stale: true,
                    unconvertible: false,
                },
            })
            const staleTrigger = stale.wrapper.find('[data-tabula-fx-stale]')
            expect(staleTrigger.exists()).toBe(true)
            expect(stale.wrapper.find('[data-tabula-fx-cell]').attributes('title')).toBeUndefined()
            await staleTrigger.trigger('focus')
            const staleTooltip = stale.wrapper.find('[data-tabula-fx-tooltip][role="tooltip"]')
            expect(staleTooltip.exists()).toBe(true)
            expect(staleTrigger.attributes('aria-describedby')).toBe(staleTooltip.attributes('id'))
            expect(staleTooltip.text()).toContain('Using cached FX rates')
            await staleTrigger.trigger('keydown', { key: 'Escape' })
            expect(stale.wrapper.find('[data-tabula-fx-tooltip]').exists()).toBe(false)

            const unconvertible = mountMoneyCellWithFx({
                value: 1000,
                nativeCurrency: 'XYZ',
                fx: {
                    converted: null,
                    currency: 'USD',
                    in_cents: true,
                    native_amount: 1000,
                    native_currency: 'XYZ',
                    rate: null,
                    source: null,
                    as_of: null,
                    stale: false,
                    unconvertible: true,
                },
            })
            const unconvTrigger = unconvertible.wrapper.find('[data-tabula-fx-unconvertible]')
            expect(unconvTrigger.exists()).toBe(true)
            expect(unconvertible.wrapper.find('[data-tabula-fx-primary]').text()).toContain('10.00')
            expect(
                unconvertible.wrapper.find('[data-tabula-fx-cell]').attributes('title'),
            ).toBeUndefined()
            await unconvTrigger.trigger('click')
            const unconvTooltip = unconvertible.wrapper.find(
                '[data-tabula-fx-tooltip][role="tooltip"]',
            )
            expect(unconvTooltip.exists()).toBe(true)
            expect(unconvTrigger.attributes('aria-describedby')).toBe(
                unconvTooltip.attributes('id'),
            )
            expect(unconvTooltip.text()).toContain('Exchange rate unavailable (XYZ → USD)')
            await unconvTrigger.trigger('keydown', { key: 'Escape' })
            expect(unconvertible.wrapper.find('[data-tabula-fx-tooltip]').exists()).toBe(false)
            expect(unconvertible.row.cells['amount']).toBe(1000)

            const nullCell = mountMoneyCellWithFx({
                value: null,
                nativeCurrency: 'EUR',
                fx: null,
            })
            expect(nullCell.wrapper.find('[data-tabula-fx-unconvertible]').exists()).toBe(false)
            expect(nullCell.wrapper.text()).toBe('—')
        })
    })

    describe('formatSummaryItem with item.currency', () => {
        it('honors item.currency over column currency and respects UYI=0 & segregated maps', () => {
            const schema = createTablePayload({ schema: { name: 'sum_fx', locale: 'en-US' } }).schema
            const eurCol = createColumnSchema({
                key: 'total',
                label: 'Total',
                component: {
                    name: 'tabula:money',
                    props: { currency: 'EUR', in_cents: true },
                    interactions: [],
                },
            })

            expect(
                formatSummaryItem(
                    { key: 'sum', label: 'Sum', scope: 'filtered', value: 12500, currency: 'USD' },
                    eurCol,
                    schema,
                ),
            ).toBe('$125.00')

            expect(
                formatSummaryItem(
                    { key: 'sum', label: 'Sum', scope: 'filtered', value: 1500, currency: 'UYI' },
                    eurCol,
                    schema,
                ),
            ).toMatch(/1,500/)

            expect(
                formatSummaryItem(
                    { key: 'sum', label: 'Sum', scope: 'filtered', value: { USD: 10000, EUR: 5000 } },
                    eurCol,
                    schema,
                ),
            ).toBe('$100.00 · €50.00')
        })
    })

    describe('TableCurrencyControl', () => {
        it('supports toggle selection, displays stale/unconvertible metadata and rate lines', async () => {
            const { table, setCurrency } = makeCurrencyControlTableStub({
                fx: makeFxSchema(),
                currency: 'USD',
                fxMeta: makeFxMeta({
                    stale: true,
                    unconvertible_count: 2,
                    missing_rates: ['XYZ->USD'],
                }),
            })

            const wrapper = mount(TableCurrencyControl, { props: { table } })
            const trigger = wrapper.find('[data-tabula-currency-trigger]')
            expect(trigger.exists()).toBe(true)
            expect(trigger.text()).toContain('USD')
            expect(wrapper.find('[data-tabula-currency-warning-dot]').exists()).toBe(true)

            await trigger.trigger('click')
            await flushPromises()

            expect(wrapper.find('[data-tabula-currency-option="USD"]').attributes('aria-checked')).toBe('true')
            expect(wrapper.find('[data-tabula-currency-stale]').text()).toContain('Using cached FX rates')
            expect(wrapper.find('[data-tabula-currency-unconvertible]').text()).toContain(
                '2 value(s) could not be converted to USD',
            )
            expect(wrapper.find('[data-tabula-currency-unconvertible]').text()).toContain('XYZ->USD')
            expect(wrapper.find('[data-tabula-currency-details]').text()).toContain(
                '1 EUR = 1.08450000 USD',
            )

            await wrapper.find('[data-tabula-currency-option="EUR"]').trigger('click')
            expect(setCurrency).toHaveBeenCalledWith('EUR')
            expect(wrapper.emitted('update:currency')?.[0]).toEqual(['EUR'])
        })

        it('renders read-only badge when allow_user_toggle is false without FX details, and hides when disabled', () => {
            const readonlyStub = makeCurrencyControlTableStub({
                fx: makeFxSchema({ allow_user_toggle: false }),
                fxMeta: null,
                currency: 'USD',
                canToggle: false,
            })
            const readonlyWrapper = mount(TableCurrencyControl, {
                props: { table: readonlyStub.table },
            })
            expect(readonlyWrapper.find('[data-tabula-currency-readonly]').exists()).toBe(true)
            expect(readonlyWrapper.find('[data-tabula-currency-readonly]').text()).toContain('USD')
            expect(readonlyWrapper.find('[data-tabula-currency-trigger]').exists()).toBe(false)

            const disabledStub = makeCurrencyControlTableStub({ fx: null })
            const disabledWrapper = mount(TableCurrencyControl, {
                props: { table: disabledStub.table },
            })
            expect(disabledWrapper.find('[data-tabula-currency-root]').exists()).toBe(false)
        })
    })

    describe('TableToolbar FX mounting & DataTableContent FX notice banner', () => {
        it('mounts TableCurrencyControl in TableToolbar only when fx_normalization capability and schema.fx are enabled', async () => {
            const transport = createMockTransport()
            const enabledPayload = createTablePayload({
                schema: {
                    name: 'toolbar_fx_on',
                    capabilities: { fx_normalization: true },
                },
            })
            enabledPayload.schema.fx = makeFxSchema()
            const enabledWrapper = mount(DataTable, {
                props: { initial: enabledPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(enabledWrapper.find('[data-tabula-currency-trigger]').exists()).toBe(true)

            const disabledPayload = createTablePayload({
                schema: {
                    name: 'toolbar_fx_off',
                    capabilities: { fx_normalization: false },
                },
            })
            disabledPayload.schema.fx = null
            const disabledWrapper = mount(DataTable, {
                props: { initial: disabledPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(disabledWrapper.find('[data-tabula-currency-trigger]').exists()).toBe(false)
            expect(disabledWrapper.find('[data-tabula-currency-readonly]').exists()).toBe(false)
            expect(disabledWrapper.findComponent(TableToolbar).exists()).toBe(true)
        })

        it('renders DataTableContent FX notice banner for stale/unconvertible rates and switches to Native', async () => {
            const transport = createMockTransport()
            const payload = createTablePayload({
                schema: {
                    name: 'fx_notice_table',
                    locale: 'en-US',
                    capabilities: { fx_normalization: true },
                },
                columns: [
                    createColumnSchema({
                        key: 'amount',
                        label: 'Amount',
                        component: {
                            name: 'tabula:money',
                            props: { currency_column: 'currency', in_cents: true },
                            interactions: [],
                        },
                    }),
                ],
                rows: [
                    createTableRow({
                        _key: 'r1',
                        cells: { amount: 10000, currency: 'EUR' },
                    }),
                ],
            })
            payload.schema.fx = makeFxSchema()
            payload.state.currency = 'USD'
            payload.meta.fx = makeFxMeta({
                stale: true,
                unconvertible_count: 1,
                missing_rates: ['ABC->USD'],
            })

            const wrapper = mount(DataTable, {
                props: { initial: payload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const notice = wrapper.find('[data-tabula-fx-notice]')
            expect(notice.exists()).toBe(true)
            expect(notice.attributes('role')).toBe('status')
            expect(notice.find('[data-tabula-fx-stale]').text()).toContain('Using cached FX rates')
            expect(notice.find('[data-tabula-fx-unconvertible]').text()).toContain(
                '1 value(s) could not be converted to USD',
            )
            expect(notice.text()).toContain('ABC->USD')

            const switchNative = notice.find('[data-tabula-fx-switch-native]')
            expect(switchNative.exists()).toBe(true)
            await switchNative.trigger('click')
            await flushPromises()

            expect(transport.getCalls).toHaveLength(1)
            expect(transport.getCalls[0]?.state.currency).toBe('native')
        })

        it('hides DataTableContent FX notice when rates are fresh and omits switch button when read-only', async () => {
            const transport = createMockTransport()
            const freshPayload = createTablePayload({
                schema: {
                    name: 'fx_fresh',
                    capabilities: { fx_normalization: true },
                },
            })
            freshPayload.schema.fx = makeFxSchema()
            freshPayload.meta.fx = makeFxMeta({ stale: false, unconvertible_count: 0 })
            const freshWrapper = mount(DataTable, {
                props: { initial: freshPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(freshWrapper.find('[data-tabula-fx-notice]').exists()).toBe(false)

            const readonlyPayload = createTablePayload({
                schema: {
                    name: 'fx_notice_readonly',
                    capabilities: { fx_normalization: true },
                },
            })
            readonlyPayload.schema.fx = makeFxSchema({ allow_user_toggle: false })
            readonlyPayload.meta.fx = makeFxMeta({ stale: true, unconvertible_count: 0 })
            const readonlyWrapper = mount(DataTable, {
                props: { initial: readonlyPayload, transport, options: { syncUrl: false } },
            })
            await vi.dynamicImportSettled()
            await flushPromises()
            expect(readonlyWrapper.find('[data-tabula-fx-notice]').exists()).toBe(true)
            expect(readonlyWrapper.find('[data-tabula-fx-switch-native]').exists()).toBe(false)
        })
    })
})
