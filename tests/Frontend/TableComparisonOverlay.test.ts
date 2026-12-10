import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import vue from '@vitejs/plugin-vue'
import { build } from 'vite'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, h, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import TableComparisonControl from '../../resources/js/components/TableComparisonControl.vue'
import TableComparisonSparkline from '../../resources/js/components/TableComparisonSparkline.vue'
import TableVarianceBadge from '../../resources/js/components/TableVarianceBadge.vue'
import { useServerTable } from '../../resources/js/index'
import {
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import tabula from '../../resources/js/vite-plugin.mjs'
import type {
    ComparisonMeta,
    ComparisonMetricPayload,
    ExportRequestPayload,
    MultiCurrencyComparisonPayload,
    SetOperationPayload,
    TableInitialPayload,
    TableQueryState,
} from '../../resources/js/index'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function makeActiveMeta(overrides: Partial<ComparisonMeta> = {}): ComparisonMeta {
    return {
        active: true,
        mode: 'mom',
        inactive_reason: null,
        source: 'date_filter',
        current_start: '2026-03-01',
        current_end: '2026-03-31',
        current_label: 'Mar 2026',
        compare_start: '2026-02-01',
        compare_end: '2026-02-28',
        compare_label: 'Feb 2026',
        span_days: 31,
        ...overrides,
    }
}

function makeComparisonPayload(
    options: {
        active?: boolean
        mode?: ComparisonMeta['mode']
        dir?: 'ltr' | 'rtl'
        compareGroups?: boolean
        rowComparison?: boolean
        inactiveReason?: ComparisonMeta['inactive_reason']
        multiCurrency?: boolean
        allowedModes?: ('previous_period' | 'mom' | 'qoq' | 'yoy' | 'custom')[]
        allowCustomRange?: boolean
        maxWindowDays?: number
    } = {},
): TableInitialPayload {
    const mode = options.mode ?? (options.active ? 'mom' : 'off')
    const isActive = options.active === true && mode !== 'off'
    const metaComparison: ComparisonMeta | undefined =
        mode === 'off'
            ? undefined
            : isActive
              ? makeActiveMeta({ mode })
              : {
                    active: false,
                    mode,
                    inactive_reason: options.inactiveReason ?? 'no_active_date_range',
                    source: null,
                }

    const singleMetric: ComparisonMetricPayload = {
        current: 112500,
        prior: 100000,
        delta: 12500,
        delta_percent: 12.5,
        direction: 'up',
        sentiment: 'positive',
        status: 'ok',
        sparkline: {
            buckets: 4,
            values: [20000, 25000, 30000, 37500],
            labels: ['W1', 'W2', 'W3', 'W4'],
            min: 20000,
            max: 37500,
            trend: 'up',
        },
    }

    const multiCurrencySummary: MultiCurrencyComparisonPayload = {
        by_currency: {
            USD: {
                current: 60000,
                prior: 50000,
                delta: 10000,
                delta_percent: 20.0,
                direction: 'up',
                sentiment: 'positive',
                status: 'ok',
            },
            EUR: {
                current: 38000,
                prior: 40000,
                delta: -2000,
                delta_percent: -5.0,
                direction: 'down',
                sentiment: 'negative',
                status: 'ok',
            },
        },
        sparkline_omitted_reason: 'multi_currency',
    }

    return createTablePayload({
        schema: {
            name: 'orders',
            locale: 'en-US',
            dir: options.dir ?? 'ltr',
            preference_driver: 'session',
            capabilities: {
                period_comparison: true,
                saved_views: true,
                shareable_snapshots: true,
                exports: true,
            },
            exports: {
                formats: [{ key: 'csv', label: 'CSV' }],
                allow_column_selection: true,
                allow_scope_selection: true,
            },
            period_comparison: {
                enabled: true,
                allowed_modes: options.allowedModes ?? [
                    'previous_period',
                    'mom',
                    'qoq',
                    'yoy',
                    'custom',
                ],
                default_mode: 'off',
                allow_custom_range: options.allowCustomRange ?? true,
                max_window_days: options.maxWindowDays ?? 366,
                compare_groups: options.compareGroups ?? false,
                row_comparison_enabled: options.rowComparison ?? false,
            },
            group_by_options: options.compareGroups ? [{ key: 'status', label: 'Status' }] : [],
        },
        columns: [
            createColumnSchema({ key: 'name', label: 'Customer', sortable: true }),
            createColumnSchema({
                key: 'revenue',
                label: 'Revenue',
                align: 'right',
                component: {
                    name: 'tabula:money',
                    props: { currency: 'USD', currency_column: 'currency', in_cents: true },
                },
                comparison: {
                    enabled: true,
                    polarity: 'higher_is_better',
                    format: 'delta_and_percent',
                    zero_baseline: 'na',
                    sparkline: true,
                },
            }),
            createColumnSchema({
                key: 'ssn',
                label: 'SSN',
                component: { name: 'tabula:masked-text', props: {} },
            }),
        ],
        rows: [
            createTableRow({
                _key: '1',
                cells: { name: 'Acme Corp', revenue: 50000, currency: 'EUR', ssn: '***-**-1234' },
                ...(isActive && options.rowComparison
                    ? {
                          _cell_meta: {
                              revenue: {
                                  comparison: {
                                      current: 50000,
                                      prior: 40000,
                                      delta: 10000,
                                      delta_percent: 25.0,
                                      direction: 'up',
                                      sentiment: 'positive',
                                      status: 'ok',
                                      sparkline: {
                                          buckets: 3,
                                          values: [10000, 15000, 25000],
                                          min: 10000,
                                          max: 25000,
                                          trend: 'up',
                                      },
                                  },
                              },
                              ssn: {
                                  comparison: {
                                      current: 1,
                                      prior: 2,
                                      delta: -1,
                                      delta_percent: -50,
                                      direction: 'down',
                                      sentiment: 'negative',
                                      status: 'ok',
                                  },
                              },
                          },
                      }
                    : {}),
            }),
        ],
        summaries: {
            revenue: [
                {
                    key: 'sum',
                    label: 'Total',
                    value: options.multiCurrency ? { USD: 60000, EUR: 38000 } : 112500,
                    scope: 'filtered',
                    comparison: isActive
                        ? options.multiCurrency
                            ? multiCurrencySummary
                            : singleMetric
                        : null,
                },
            ],
        },
        groups: options.compareGroups
            ? [
                  {
                      key: 'paid',
                      label: 'Paid',
                      count: 12,
                      summaries: {
                          revenue: [
                              {
                                  key: 'sum',
                                  label: 'Subtotal',
                                  value: 112500,
                                  scope: 'filtered',
                                  comparison: isActive ? singleMetric : null,
                              },
                          ],
                      },
                      comparison: isActive
                          ? {
                                count: {
                                    current: 12,
                                    prior: 10,
                                    delta: 2,
                                    delta_percent: 20.0,
                                    direction: 'up',
                                    sentiment: 'positive',
                                    status: 'ok',
                                },
                            }
                          : null,
                  },
              ]
            : [],
        meta: {
            mode: 'offset',
            comparison: metaComparison,
        },
        state: {
            ...(mode !== 'off' ? { compare: mode } : {}),
            ...(options.compareGroups ? { group_by: 'status' } : {}),
        },
    })
}

describe('FEAT-41 Period Comparison Overlay UI & Composable', () => {
    const activeScopes: EffectScope[] = []
    const tempDirs: string[] = []

    function trackScope<T>(fn: () => T): T {
        const scope = effectScope()
        activeScopes.push(scope)
        return scope.run(fn)!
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

    it('renders zero comparison UI and skips async chunks when period comparison is disabled or off', async () => {
        const disabledPayload = createTablePayload({
            summaries: {
                name: [
                    {
                        key: 'count',
                        label: 'Count',
                        value: 2,
                        scope: 'filtered',
                    },
                ],
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: disabledPayload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-comparison-trigger]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-variance-badge]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-comparison-sparkline]').exists()).toBe(false)
        wrapper.unmount()

        // Enabled table in 'off' mode: toolbar trigger present, no clear button or grid badges
        const offPayload = makeComparisonPayload({ active: false, mode: 'off' })
        const offWrapper = mount(DataTable, {
            props: {
                initial: offPayload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(offWrapper.find('[data-tabula-comparison-trigger]').exists()).toBe(true)
        expect(offWrapper.find('[data-tabula-comparison-clear]').exists()).toBe(false)
        expect(offWrapper.find('[data-tabula-variance-badge]').exists()).toBe(false)
        expect(offWrapper.find('[data-tabula-comparison-sparkline]').exists()).toBe(false)
        offWrapper.unmount()
    })

    it('integrates comparison state into useServerTable, SavedViews, Snapshots, Exports, and resetAll', async () => {
        const seenSets: SetOperationPayload[] = []
        const seenExports: ExportRequestPayload[] = []
        const seenQueries: TableQueryState[] = []

        const savedViews: TableInitialPayload['dynamic']['views'] = []

        const transport = createMockTransport({
            async getHandler({ state }) {
                seenQueries.push(state)
                const next = makeComparisonPayload({
                    active: state.compare !== undefined && state.compare !== 'off',
                    mode: state.compare ?? 'off',
                })
                return {
                    ...next,
                    schema: null,
                    dynamic: {
                        ...next.dynamic,
                        views: [...savedViews],
                    },
                    state,
                }
            },
            async setHandler({ payload }) {
                seenSets.push(payload)
                if (payload.operation === 'save_view') {
                    const view = {
                        id: 'view_mom',
                        name: payload.name,
                        group: null,
                        is_preset: false,
                        is_shared: false,
                        is_locked: false,
                        is_pinned: false,
                        is_default: false,
                        can_edit: true,
                        state: payload.state,
                    }
                    savedViews.push(view)
                    return {
                        ok: true,
                        view,
                    }
                }
                if (payload.operation === 'create_snapshot') {
                    return { ok: true, snapshot_id: 'snap_1', url: 'https://example.test/s/1' }
                }
                return { ok: true }
            },
            async exportHandler({ payload }) {
                seenExports.push(payload)
                return { mode: 'sync', filename: 'orders.csv' }
            },
        })

        const payload = makeComparisonPayload({ active: false, mode: 'off' })
        const table = trackScope(() =>
            useServerTable(payload, { transport, syncUrl: false }),
        )

        expect(table.canComparePeriods.value).toBe(true)
        expect(table.comparisonMode.value).toBe('off')
        expect(table.isComparisonActive.value).toBe(false)

        // Rejected invalid mode & inverted custom range
        table.setComparisonMode('custom', { start: '2026-02-10', end: '2026-02-01' })
        expect(table.queryState.value.compare).toBeUndefined()

        // Valid custom range
        table.setComparisonMode('custom', { start: '2026-01-01', end: '2026-01-31' })
        await flushPromises()
        expect(table.comparisonMode.value).toBe('custom')
        expect(table.queryState.value.compare_start).toBe('2026-01-01')
        expect(table.queryState.value.compare_end).toBe('2026-01-31')
        expect(table.isComparisonActive.value).toBe(true)
        expect(seenQueries.at(-1)?.compare).toBe('custom')

        // Saved view captures custom comparison range
        const saved = await table.saveView({ name: 'Q1 Comparison' })
        expect(saved?.state.compare).toBe('custom')
        expect(saved?.state.compare_start).toBe('2026-01-01')
        expect(saved?.state.compare_end).toBe('2026-01-31')

        // Shareable snapshot preserves custom comparison state
        await table.createShareableSnapshot({ copy: false })
        const snapshotSet = seenSets.find((item) => item.operation === 'create_snapshot')
        expect(snapshotSet?.operation === 'create_snapshot' && snapshotSet.state).toMatchObject({
            compare: 'custom',
            compare_start: '2026-01-01',
            compare_end: '2026-01-31',
        })

        // Export carries non-paginated comparison query fields
        await table.startExport({ format: 'csv', scope: 'filtered' })
        expect(seenExports[0]?.query).toMatchObject({
            compare: 'custom',
            compare_start: '2026-01-01',
            compare_end: '2026-01-31',
        })

        // Switching to MoM strips stale custom range dates
        table.setComparisonMode('mom')
        await flushPromises()
        expect(table.queryState.value.compare).toBe('mom')
        expect(Object.hasOwn(table.queryState.value, 'compare_start')).toBe(false)

        // Applying saved view restores custom comparison range
        table.applyView('view_mom')
        await flushPromises()
        expect(table.queryState.value.compare).toBe('custom')
        expect(table.queryState.value.compare_start).toBe('2026-01-01')

        // clearComparison deletes keys cleanly when default_mode is 'off'
        table.clearComparison()
        await flushPromises()
        expect(table.comparisonMode.value).toBe('off')
        expect(Object.hasOwn(table.queryState.value, 'compare')).toBe(false)

        // resetAll restores non-off default_mode or clears off default
        table.setComparisonMode('yoy')
        await flushPromises()
        table.resetAll()
        await flushPromises()
        expect(table.comparisonMode.value).toBe('off')

        // Non-off default_mode emits explicit compare='off' on clearComparison & restores default on resetAll
        const defaultMomPayload = makeComparisonPayload({ active: true, mode: 'mom' })
        defaultMomPayload.schema.period_comparison!.default_mode = 'mom'
        defaultMomPayload.state.compare = 'mom'
        const momTable = trackScope(() =>
            useServerTable(defaultMomPayload, { transport, syncUrl: false }),
        )
        expect(momTable.comparisonMode.value).toBe('mom')
        momTable.clearComparison()
        await flushPromises()
        expect(momTable.queryState.value.compare).toBe('off')
        expect(momTable.comparisonMode.value).toBe('off')
        momTable.resetAll()
        await flushPromises()
        expect(momTable.queryState.value.compare).toBe('mom')
        expect(momTable.comparisonMode.value).toBe('mom')
    })

    it('supports keyboard navigation, custom date validation, inactive hints, and aria-live announcements in TableComparisonControl', async () => {
        const transport = createMockTransport({
            async getHandler({ state }) {
                const next = makeComparisonPayload({
                    active: state.compare !== undefined && state.compare !== 'off',
                    mode: state.compare ?? 'off',
                })
                return { ...next, schema: null, state }
            },
        })

        const payload = makeComparisonPayload({
            active: false,
            mode: 'off',
            allowedModes: ['previous_period', 'mom', 'custom'],
            maxWindowDays: 31,
        })
        const table = trackScope(() =>
            useServerTable(payload, { transport, syncUrl: false }),
        )

        const wrapper = mount(TableComparisonControl, {
            props: { table },
            attachTo: document.body,
        })
        await flushPromises()

        const trigger = wrapper.find('[data-tabula-comparison-trigger]')
        expect(trigger.attributes('aria-haspopup')).toBe('menu')
        expect(trigger.attributes('aria-expanded')).toBe('false')
        expect(trigger.text()).toContain('Compare')

        // Open menu via ArrowDown keyboard nav and verify focus moves to first menuitem
        await trigger.trigger('keydown', { key: 'ArrowDown' })
        await flushPromises()
        expect(trigger.attributes('aria-expanded')).toBe('true')
        const menu = wrapper.find('[data-tabula-comparison-menu]')
        expect(menu.attributes('role')).toBe('menu')

        // Restricted to allowed_modes + off (yoy & qoq excluded) and uses WAI-ARIA menuitemradio
        const offOption = wrapper.find('[data-tabula-comparison-mode="off"]')
        const prevOption = wrapper.find('[data-tabula-comparison-mode="previous_period"]')
        const momOption = wrapper.find('[data-tabula-comparison-mode="mom"]')
        const customOption = wrapper.find('[data-tabula-comparison-mode="custom"]')
        expect(offOption.exists()).toBe(true)
        expect(offOption.attributes('role')).toBe('menuitemradio')
        expect(offOption.attributes('aria-checked')).toBe('true')
        expect(prevOption.exists()).toBe(true)
        expect(prevOption.attributes('role')).toBe('menuitemradio')
        expect(prevOption.attributes('aria-checked')).toBe('false')
        expect(momOption.exists()).toBe(true)
        expect(momOption.attributes('role')).toBe('menuitemradio')
        expect(momOption.attributes('aria-checked')).toBe('false')
        expect(customOption.exists()).toBe(true)
        expect(customOption.attributes('role')).toBe('menuitemradio')
        expect(wrapper.find('[role="menuitem"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-comparison-mode="yoy"]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-comparison-mode="qoq"]').exists()).toBe(false)

        expect((document.activeElement as HTMLElement)?.getAttribute('data-tabula-comparison-mode')).toBe('off')

        // ArrowDown navigates menuitemradio items; Escape closes and returns focus to trigger
        await menu.trigger('keydown', { key: 'ArrowDown' })
        await menu.trigger('keydown', { key: 'ArrowDown' })
        expect((document.activeElement as HTMLElement)?.getAttribute('data-tabula-comparison-mode')).toBe('mom')

        await menu.trigger('keydown', { key: 'Escape' })
        await flushPromises()
        expect(wrapper.find('[data-tabula-comparison-menu]').exists()).toBe(false)
        expect(document.activeElement).toBe(trigger.element)

        // Select MoM via menu click -> pill updates & aria-live announces transition
        await trigger.trigger('click')
        await wrapper.find('[data-tabula-comparison-mode="mom"]').trigger('click')
        await flushPromises()

        expect(trigger.text()).toContain('vs. Feb 2026 (MoM)')
        expect(wrapper.find('[data-tabula-comparison-announcement]').text()).toBe(
            'Comparing Mar 2026 against Feb 2026.',
        )
        expect(wrapper.find('[data-tabula-comparison-clear]').exists()).toBe(true)

        // Reopen and verify aria-checked moved to 'mom'
        await trigger.trigger('click')
        expect(wrapper.find('[data-tabula-comparison-mode="off"]').attributes('aria-checked')).toBe('false')
        expect(wrapper.find('[data-tabula-comparison-mode="mom"]').attributes('aria-checked')).toBe('true')
        await wrapper.find('[data-tabula-comparison-menu]').trigger('keydown', { key: 'Escape' })
        await flushPromises()

        // Custom range validation rejects inverted dates & > max_window_days
        await trigger.trigger('click')
        await wrapper.find('[data-tabula-comparison-mode="custom"]').trigger('click')
        await flushPromises()

        await wrapper.find('[data-tabula-comparison-custom-start]').setValue('2026-02-15')
        await wrapper.find('[data-tabula-comparison-custom-end]').setValue('2026-02-01')
        await wrapper.find('[data-tabula-comparison-custom-apply]').trigger('click')
        await flushPromises()

        expect(wrapper.find('[data-tabula-comparison-custom-error]').exists()).toBe(true)
        expect(table.comparisonMode.value).toBe('mom')

        await wrapper.find('[data-tabula-comparison-custom-start]').setValue('2026-01-01')
        await wrapper.find('[data-tabula-comparison-custom-end]').setValue('2026-03-01')
        await wrapper.find('[data-tabula-comparison-custom-apply]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-comparison-custom-error]').text()).toContain('31')

        await wrapper.find('[data-tabula-comparison-custom-start]').setValue('2026-01-01')
        await wrapper.find('[data-tabula-comparison-custom-end]').setValue('2026-01-31')
        await wrapper.find('[data-tabula-comparison-custom-apply]').trigger('click')
        await flushPromises()
        expect(table.comparisonMode.value).toBe('custom')

        // 1-click clear button clears comparison
        await wrapper.find('[data-tabula-comparison-clear]').trigger('click')
        await flushPromises()
        expect(table.comparisonMode.value).toBe('off')
        wrapper.unmount()

        // Inactive hint appears when active=false with no_active_date_range or open_ended_date_range
        for (const reason of ['no_active_date_range', 'open_ended_date_range'] as const) {
            const inactiveTable = trackScope(() =>
                useServerTable(
                    makeComparisonPayload({
                        active: false,
                        mode: 'mom',
                        inactiveReason: reason,
                    }),
                    { transport, syncUrl: false },
                ),
            )
            const inactiveWrapper = mount(TableComparisonControl, {
                props: { table: inactiveTable },
            })
            await flushPromises()
            expect(inactiveWrapper.find('[data-tabula-comparison-hint]').text()).toContain(
                'Select a start and end date',
            )
            inactiveWrapper.unmount()
        }

        // allowCustomRange=false hides custom menu item even if 'custom' appears in allowed_modes
        const noCustomTable = trackScope(() =>
            useServerTable(
                makeComparisonPayload({
                    active: false,
                    mode: 'off',
                    allowedModes: ['mom', 'custom'],
                    allowCustomRange: false,
                }),
                { transport, syncUrl: false },
            ),
        )
        const noCustomWrapper = mount(TableComparisonControl, {
            props: { table: noCustomTable },
        })
        await noCustomWrapper.find('[data-tabula-comparison-trigger]').trigger('click')
        expect(noCustomWrapper.find('[data-tabula-comparison-mode="mom"]').exists()).toBe(true)
        expect(noCustomWrapper.find('[data-tabula-comparison-mode="custom"]').exists()).toBe(false)
        noCustomWrapper.unmount()
    })

    it('renders footer, group, cell badges, multi-currency stacks, zero-baseline labels, RTL isolation, and XSS-safe output', async () => {
        const activePayload = makeComparisonPayload({
            active: true,
            mode: 'mom',
            compareGroups: true,
            rowComparison: true,
            dir: 'rtl',
        })
        activePayload.meta.comparison!.compare_label = '<script>alert(1)</script>'

        let receivedSlotMeta: ComparisonMeta | null = null
        const captureSlotMeta = (cmp: ComparisonMeta | null | undefined): void => {
            receivedSlotMeta = cmp ?? null
        }

        const wrapper = mount(DataTable, {
            props: {
                initial: activePayload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // Footer variance badge & sparkline
        const footerCell = wrapper.find('[data-tabula-summary-cell="revenue"]')
        const footerBadge = footerCell.find('[data-tabula-variance-badge="footer"]')
        expect(footerBadge.exists()).toBe(true)
        expect(footerBadge.attributes('data-tabula-variance-sentiment')).toBe('positive')
        expect(footerBadge.attributes('data-tabula-variance-direction')).toBe('up')
        expect(footerBadge.text()).toContain('↑')
        expect(footerBadge.text()).toContain('+$125.00')
        expect(footerBadge.text()).toContain('(+12.5%)')
        expect(footerBadge.find('[dir="ltr"].tabular-nums').exists()).toBe(true)
        expect(footerCell.find('[data-tabula-variance-prior]').text()).toContain('Prior: $1,000.00')

        const footerSparkline = footerCell.find('[data-tabula-comparison-sparkline] svg')
        expect(footerSparkline.exists()).toBe(true)
        expect(footerSparkline.attributes('dir')).toBe('ltr')
        expect(footerSparkline.attributes('role')).toBe('img')
        expect(footerSparkline.attributes('viewBox')).toBe('0 0 64 18')
        expect(footerCell.find('[data-tabula-comparison-sparkline] .sr-only').text()).toContain(
            '4-period trend: up',
        )

        // XSS safety: script tag rendered as escaped text, no injected <script> nodes
        expect(wrapper.element.querySelectorAll('script').length).toBe(0)
        expect(wrapper.find('[data-tabula-comparison-trigger]').text()).toContain('<script>alert(1)</script>')

        // Group header count & subtotal variance badges
        const groupHeader = wrapper.find('[data-tabula-group-header="paid"]')
        const groupBadges = groupHeader.findAll('[data-tabula-variance-badge="group"]')
        expect(groupBadges.length).toBe(2)

        // Entity row cell comparison honors row's currency (EUR) & blocks MaskedTextCell
        const revenueCell = wrapper.find('[data-tabula-row="1"] [data-tabula-cell="revenue"]')
        expect(revenueCell.find('[data-tabula-variance-badge="cell"]').text()).toContain('+€100.00')
        expect(revenueCell.find('[data-tabula-comparison-sparkline]').exists()).toBe(true)

        const maskedCell = wrapper.find('[data-tabula-row="1"] [data-tabula-cell="ssn"]')
        expect(maskedCell.find('[data-tabula-variance-badge]').exists()).toBe(false)

        // Custom summary-{col} slot receives comparison meta even on columns without items?
        // Wait: tfoot renders when hasSummaries is true; test summaries[name] receiving comparison!
        wrapper.unmount()

        // Test custom slot #summary-revenue receiving :comparison meta
        const customSlotWrapper = mount(DataTable, {
            props: {
                initial: activePayload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
            slots: {
                'summary-revenue': (slotProps: {
                    comparison?: ComparisonMeta | null | undefined
                }) => {
                    captureSlotMeta(slotProps.comparison)
                    return h('div', { 'data-custom-summary-cmp': 'true' }, slotProps.comparison?.mode ?? '')
                },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(customSlotWrapper.find('[data-custom-summary-cmp="true"]').text()).toBe('mom')
        expect(receivedSlotMeta).toMatchObject({ active: true, mode: 'mom' })
        customSlotWrapper.unmount()

        // Multi-currency summary renders stacked badges and omits sparklines
        const multiPayload = makeComparisonPayload({ active: true, multiCurrency: true })
        const multiWrapper = mount(DataTable, {
            props: {
                initial: multiPayload,
                transport: createMockTransport(),
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        const multiFooter = multiWrapper.find('[data-tabula-summary-cell="revenue"]')
        const multiBadges = multiFooter.findAll('[data-tabula-variance-badge]')
        expect(multiBadges).toHaveLength(2)
        expect(multiFooter.text()).toContain('USD')
        expect(multiFooter.text()).toContain('+$100.00')
        expect(multiFooter.text()).toContain('EUR')
        expect(multiFooter.text()).toContain('-€20.00')
        expect(multiFooter.find('[data-tabula-comparison-sparkline]').exists()).toBe(false)
        multiWrapper.unmount()

        // Zero-baseline / format variants on standalone TableVarianceBadge
        const schema = activePayload.schema
        const cases: Array<{ metric: ComparisonMetricPayload; expected: string }> = [
            {
                metric: {
                    current: null,
                    prior: 0,
                    delta: null,
                    delta_percent: null,
                    direction: 'none',
                    sentiment: 'neutral',
                    status: 'zero_baseline',
                },
                expected: 'N/A',
            },
            {
                metric: {
                    current: 500,
                    prior: 0,
                    delta: 500,
                    delta_percent: null,
                    direction: 'up',
                    sentiment: 'positive',
                    status: 'new',
                },
                expected: 'New',
            },
            {
                metric: {
                    current: 50000,
                    prior: 0,
                    delta: 50000,
                    delta_percent: 999.9,
                    direction: 'up',
                    sentiment: 'positive',
                    status: 'capped',
                },
                expected: '>+999.9%',
            },
            {
                metric: {
                    current: null,
                    prior: null,
                    delta: null,
                    delta_percent: null,
                    direction: 'none',
                    sentiment: 'neutral',
                    status: 'currency_mismatch',
                },
                expected: 'Mixed FX',
            },
        ]

        for (const testCase of cases) {
            const badgeWrapper = mount(TableVarianceBadge, {
                props: {
                    comparison: testCase.metric,
                    schema,
                    variant: 'footer',
                },
            })
            expect(badgeWrapper.text()).toContain(testCase.expected)
            badgeWrapper.unmount()
        }

        // Percent-only, delta-only, and lower-is-better polarity variants
        const pctOnly = mount(TableVarianceBadge, {
            props: {
                comparison: {
                    current: 900,
                    prior: 1000,
                    delta: -100,
                    delta_percent: -10,
                    direction: 'down',
                    sentiment: 'negative',
                    status: 'ok',
                    format: 'percent_only',
                },
                schema,
            },
        })
        expect(pctOnly.text()).toContain('-10.0%')
        expect(pctOnly.text()).not.toContain('-$1.00')
        pctOnly.unmount()

        const deltaOnly = mount(TableVarianceBadge, {
            props: {
                comparison: {
                    current: 900,
                    prior: 1000,
                    delta: -100,
                    delta_percent: -10,
                    direction: 'down',
                    sentiment: 'positive',
                    status: 'ok',
                    polarity: 'lower_is_better',
                    format: 'delta_only',
                },
                column: activePayload.schema.columns[1],
                schema,
            },
        })
        const deltaBadge = deltaOnly.find('[data-tabula-variance-badge]')
        expect(deltaBadge.attributes('data-tabula-variance-sentiment')).toBe('positive')
        expect(deltaBadge.attributes('data-tabula-variance-direction')).toBe('down')
        expect(deltaBadge.classes()).toContain('bg-emerald-50')
        expect(deltaBadge.text()).toContain('↓')
        expect(deltaBadge.text()).toContain('-$1.00')
        expect(deltaBadge.text()).not.toContain('-10.0%')
        deltaOnly.unmount()

        // Empty sparkline safely renders nothing
        const emptySpark = mount(TableComparisonSparkline, {
            props: {
                sparkline: {
                    buckets: 3,
                    values: [null, null, null],
                    min: null,
                    max: null,
                    trend: 'none',
                },
                schema,
            },
        })
        expect(emptySpark.find('[data-tabula-comparison-sparkline]').exists()).toBe(false)
        emptySpark.unmount()
    })

    it('isolates comparison control, variance badge, and sparkline in separate async Vite chunks (0 KB entry bundle overhead)', async () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const packageRoot = path.resolve(currentDir, '../..')
        const projectRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'tabula-comparison-chunk-'))
        tempDirs.push(projectRoot)

        const vendorPkgParent = path.join(projectRoot, 'vendor', 'resurgencebird')
        fs.mkdirSync(vendorPkgParent, { recursive: true })
        fs.symlinkSync(packageRoot, path.join(vendorPkgParent, 'tabulaplus'), 'dir')
        fs.symlinkSync(
            path.join(packageRoot, 'node_modules'),
            path.join(projectRoot, 'node_modules'),
            'dir',
        )

        const entryPath = path.join(projectRoot, 'entry.ts')
        fs.writeFileSync(entryPath, `import { DataTable } from '@tabula'\nexport { DataTable }\n`, 'utf8')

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
        const outputs = rawOutputs.flatMap((item) => ('output' in item ? item.output : []))
        const chunks = outputs.filter(
            (chunk): chunk is Extract<(typeof outputs)[number], { type: 'chunk' }> =>
                chunk.type === 'chunk',
        )

        const entryChunk = chunks.find((chunk) => chunk.isEntry)
        expect(entryChunk).toBeDefined()
        expect(
            entryChunk?.moduleIds.some(
                (id) =>
                    id.endsWith('/TableComparisonControl.vue') ||
                    id.endsWith('/TableVarianceBadge.vue') ||
                    id.endsWith('/TableComparisonSparkline.vue') ||
                    id.endsWith('/comparisonSparkline.ts'),
            ),
        ).toBe(false)

        const asyncChunks = chunks.filter((chunk) => !chunk.isEntry)
        for (const suffix of [
            '/TableComparisonControl.vue',
            '/TableVarianceBadge.vue',
            '/TableComparisonSparkline.vue',
        ]) {
            expect(
                asyncChunks.some((chunk) =>
                    chunk.moduleIds.some((id) => id.endsWith(suffix)),
                ),
            ).toBe(true)
        }
    })
})
