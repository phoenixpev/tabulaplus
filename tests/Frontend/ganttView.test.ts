import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, type EffectScope } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { GanttViewModeProps } from '../../resources/js/types/schema'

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

function buildGanttPayload(options: {
    viewProps?: Partial<GanttViewModeProps>
    rows?: ReturnType<typeof createTableRow>[]
    dir?: 'ltr' | 'rtl'
    totalCapped?: boolean
    lockConfig?: { ttl_seconds: number; heartbeat_seconds: number; block_other_editors: boolean } | null
    datePeriod?: 'day' | 'week' | 'month' | 'quarter'
} = {}) {
    const ganttProps: GanttViewModeProps = {
        date_paginated: true,
        start_date_column: 'starts_at',
        end_date_column: 'ends_at',
        title_column: 'title',
        subtitle_column: 'code',
        tone_column: 'tone',
        progress_column: 'progress',
        resource_column: 'assignee_id',
        unassigned_label: 'Unassigned',
        allow_unassigned_reassign: true,
        collapsible_resources: true,
        default_collapsed_resources: false,
        resources: [
            {
                key: '42',
                label: 'Ada Lovelace',
                capacity: 8,
                avatar: 'javascript:alert(1)',
                group: 'Engineering',
            },
            {
                key: '43',
                label: 'Grace Hopper',
                capacity: 8,
                avatar: 'https://example.test/grace.png',
                group: 'Architecture',
            },
        ],
        default_period: 'month',
        allowed_periods: ['day', 'week', 'month', 'quarter'],
        snap_unit: 'day',
        working_days: [1, 2, 3, 4, 5],
        show_today_line: true,
        has_dependencies: true,
        capacity: {
            enabled: true,
            effort_column: 'effort',
            unit: 'h',
            default_capacity: 8,
            per: 'day',
            warning_threshold: 0.85,
            danger_threshold: 1.0,
        },
        can_reschedule: true,
        can_resize: true,
        can_reassign: true,
        ...options.viewProps,
    }

    const defaultRows = options.rows ?? [
        createTableRow({
            _key: 'tb1_task_1',
            _version: 'v1',
            cells: {
                title: 'Database Migration',
                code: 'CORE-1',
                starts_at: '2026-06-03',
                ends_at: '2026-06-06',
                progress: 65,
                effort: 24,
                tone: 'info',
            },
            meta: {
                gantt: {
                    resource_key: '42',
                    resource_label: 'Ada Lovelace',
                    is_milestone: false,
                    progress: 65,
                    effort: 24,
                    depends_on: [],
                    can_reschedule: true,
                    can_resize: true,
                    can_reassign: true,
                },
            },
        }),
        createTableRow({
            _key: 'tb1_task_2',
            _version: 'v1',
            cells: {
                title: 'API Cutover',
                code: 'CORE-2',
                starts_at: '2026-06-04',
                ends_at: '2026-06-06',
                progress: 20,
                effort: 16,
                tone: 'warning',
            },
            meta: {
                gantt: {
                    resource_key: '42',
                    resource_label: 'Ada Lovelace',
                    is_milestone: false,
                    progress: 20,
                    effort: 16,
                    depends_on: ['tb1_task_1'],
                    can_reschedule: true,
                    can_resize: true,
                    can_reassign: true,
                },
            },
        }),
        createTableRow({
            _key: 'tb1_milestone_1',
            _version: 'v1',
            cells: {
                title: 'Prod Launch',
                code: 'REL-1',
                starts_at: '2026-06-15',
                ends_at: '2026-06-15',
                progress: null,
                effort: null,
                tone: 'success',
            },
            meta: {
                gantt: {
                    resource_key: '43',
                    resource_label: 'Grace Hopper',
                    is_milestone: true,
                    progress: null,
                    effort: null,
                    depends_on: ['tb1_task_2'],
                    can_reschedule: true,
                    can_resize: false,
                    can_reassign: true,
                },
            },
        }),
    ]

    return createTablePayload({
        schema: {
            name: 'roadmap_gantt',
            dir: options.dir ?? 'ltr',
            lock_config: options.lockConfig ?? null,
            capabilities: { component_interactions: true, row_expanding: true },
            row_component: {
                name: 'tabula:row-detail',
                props: {},
                interactions: [],
                presentation: 'slide_over',
            },
            view_modes: [
                {
                    key: 'table',
                    label: 'Table',
                    icon: 'columns',
                    component: 'tabula:view-table',
                    default: false,
                    props: {},
                },
                {
                    key: 'gantt',
                    label: 'Gantt',
                    icon: 'gantt',
                    component: 'tabula:view-gantt',
                    default: true,
                    date_paginated: true,
                    props: ganttProps as unknown as Record<string, unknown>,
                },
            ],
        },
        columns: [
            createColumnSchema({ key: 'title', label: 'Task' }),
            createColumnSchema({ key: 'code', label: 'Code' }),
            createColumnSchema({ key: 'starts_at', label: 'Starts' }),
            createColumnSchema({ key: 'ends_at', label: 'Ends' }),
        ],
        rows: defaultRows,
        meta: {
            mode: 'offset',
            current_page: 1,
            per_page: 50,
            total: defaultRows.length,
            total_capped: options.totalCapped ?? false,
            last_page: 1,
            date_window: {
                period: options.datePeriod ?? 'month',
                date_column: 'starts_at',
                start: '2026-06-01',
                end: '2026-06-30',
                prev_start: '2026-05-01',
                prev_end: '2026-05-31',
                next_start: '2026-07-01',
                next_end: '2026-07-31',
                label: 'June 2026',
            },
        },
        state: {
            mode: 'gantt',
            now: '2026-06-10',
            date_start: '2026-06-01',
            date_end: '2026-06-30',
            date_period: options.datePeriod ?? 'month',
        },
    })
}

describe('FEAT-07: TableGanttView, invokeViewModeAction & bundle isolation', () => {
    const activeScopes: EffectScope[] = []

    function createScopedTable(...args: Parameters<typeof useServerTable>) {
        const scope = effectScope()
        activeScopes.push(scope)
        let table: ReturnType<typeof useServerTable> | undefined
        scope.run(() => {
            table = useServerTable(...args)
        })
        if (!table) {
            throw new Error('Failed to create scoped table.')
        }
        return { scope, table }
    }

    beforeEach(() => {
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.restoreAllMocks()
    })

    it('exposes invokeViewModeAction on useServerTable, handles optimistic patch/rollback, busy IDs, undo tokens, and 409 version_conflict', async () => {
        const transport = createMockTransport()
        const payload = buildGanttPayload()
        const { table } = createScopedTable(payload, { transport, syncUrl: false })

        expect(table.isDatePaginated.value).toBe(true)

        // Check default_period fallback when queryState/meta date_period are unset
        const defaultPeriodPayload = buildGanttPayload({
            viewProps: { default_period: 'quarter' },
        })
        defaultPeriodPayload.state.date_period = undefined
        defaultPeriodPayload.meta.date_window = null
        const { table: quarterTable } = createScopedTable(defaultPeriodPayload, {
            transport,
            syncUrl: false,
        })
        expect(quarterTable.isDatePaginated.value).toBe(true)
        quarterTable.goToTodayDateWindow()
        expect(quarterTable.queryState.value.date_period).toBe('quarter')

        // 1. Optimistic patch + busyCells + Idempotency-Key + undo toast
        let busyDuringCall = false
        let optimisticTitle = ''
        transport.setSetHandler(() => {
            busyDuringCall = table.busyCells.value.has('tb1_task_1:view:gantt')
            optimisticTitle = String(table.rows.value[0]?.cells['starts_at'] ?? '')
            return {
                ok: true,
                status: 'success',
                refresh: 'row',
                row: createTableRow({
                    ...payload.data[0]!,
                    _version: 'v2',
                    cells: { ...payload.data[0]!.cells, starts_at: '2026-06-05', ends_at: '2026-06-08' },
                }),
                undo: {
                    token: 'undo_gantt_1',
                    label: 'Undo reschedule',
                    expires_at: new Date(Date.now() + 30_000).toISOString(),
                },
                meta: {},
            }
        })

        const res = await table.invokeViewModeAction(
            'gantt',
            'tb1_task_1',
            'reschedule',
            { start_date: '2026-06-05', end_date: '2026-06-08' },
            {
                optimisticPatch: (r) => ({
                    ...r,
                    cells: { ...r.cells, starts_at: '2026-06-05', ends_at: '2026-06-08' },
                }),
            },
        )

        expect(busyDuringCall).toBe(true)
        expect(optimisticTitle).toBe('2026-06-05')
        expect(res.ok).toBe(true)
        expect(table.rows.value[0]?._version).toBe('v2')
        expect(table.busyCells.value.has('tb1_task_1:view:gantt')).toBe(false)
        expect(table.undoToasts.value[0]?.token).toBe('undo_gantt_1')
        expect(transport.setCalls[0]?.payload).toEqual({
            operation: 'view_mode_action',
            mode: 'gantt',
            action: 'reschedule',
            row_key: 'tb1_task_1',
            payload: { start_date: '2026-06-05', end_date: '2026-06-08' },
            version: 'v1',
        })
        expect(transport.setCalls[0]?.options?.idempotencyKey).toBeTruthy()

        // 2. 409 version_conflict rolls back optimistic edit and patches fresh server row
        const serverRow = createTableRow({
            ...payload.data[0]!,
            _version: 'v99',
            cells: { ...payload.data[0]!.cells, starts_at: '2026-06-12', ends_at: '2026-06-14' },
        })
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Schedule modified elsewhere.',
                status: 409,
                code: 'version_conflict',
                data: { message: 'Schedule modified elsewhere.', code: 'version_conflict', row: serverRow },
            }),
        )

        await expect(
            table.invokeViewModeAction(
                'gantt',
                'tb1_task_1',
                'reschedule',
                { start_date: '2026-06-09', end_date: '2026-06-12' },
                {
                    optimisticPatch: (r) => ({
                        ...r,
                        cells: { ...r.cells, starts_at: '2026-06-09', ends_at: '2026-06-12' },
                    }),
                },
            ),
        ).rejects.toThrow()

        expect(table.rows.value[0]?._version).toBe('v99')
        expect(table.rows.value[0]?.cells['starts_at']).toBe('2026-06-12')
        expect(table.cellErrors.value['tb1_task_1:view:gantt']).toBe('Schedule modified elsewhere.')
    })

    it('renders lanes, sanitized avatars, progress bars, milestones, today line, capacity overload badges, SVG dependencies, and capped notice', async () => {
        const transport = createMockTransport()
        const payload = buildGanttPayload({ totalCapped: true })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const view = wrapper.find('[data-tabula-view="gantt"]')
        expect(view.exists()).toBe(true)
        expect(view.find('[data-tabula-gantt-title]').text()).toBe('June 2026')
        expect(view.find('[data-tabula-gantt-capped-notice]').exists()).toBe(true)
        expect(view.find('[data-tabula-gantt-today-line]').exists()).toBe(true)

        // Avatar XSS sanitization: Ada's javascript: avatar omitted, Grace's https avatar kept
        const imgs = view.findAll('img')
        expect(imgs).toHaveLength(1)
        expect(imgs[0]?.attributes('src')).toBe('https://example.test/grace.png')

        // Progress bar, high-contrast WCAG bar tone classes & milestone
        const task1Bar = view.find('[data-tabula-gantt-bar="tb1_task_1"]')
        expect(task1Bar.classes()).toContain('bg-sky-700')
        expect(task1Bar.classes()).toContain('text-white')
        const task2Bar = view.find('[data-tabula-gantt-bar="tb1_task_2"]')
        expect(task2Bar.classes()).toContain('bg-amber-800')
        expect(task2Bar.classes()).toContain('text-white')
        const progressEl = view.find('[data-tabula-gantt-progress="tb1_task_1"]')
        expect(progressEl.attributes('style')).toContain('width: 65%')
        const milestone1 = view.find('[data-tabula-gantt-milestone="tb1_milestone_1"]')
        expect(milestone1.exists()).toBe(true)

        // Stacking context isolation, full-overflow sticky header/body width & WCAG 2.4.11 scroll-margin
        const canvasEl = view.find('[data-tabula-gantt-canvas]').element as HTMLElement
        expect(canvasEl.classList.contains('isolate')).toBe(true)
        expect(canvasEl.classList.contains('z-0')).toBe(true)

        const bodyWrapper = canvasEl.parentElement as HTMLElement
        expect(bodyWrapper.classList.contains('w-max')).toBe(true)
        expect(bodyWrapper.classList.contains('min-w-full')).toBe(true)

        const resourceColumn = canvasEl.previousElementSibling as HTMLElement
        expect(resourceColumn.classList.contains('sticky')).toBe(true)
        expect(resourceColumn.classList.contains('start-0')).toBe(true)
        expect(resourceColumn.classList.contains('z-20')).toBe(true)

        const stickyHeader = bodyWrapper.previousElementSibling as HTMLElement
        expect(stickyHeader.classList.contains('sticky')).toBe(true)
        expect(stickyHeader.classList.contains('top-0')).toBe(true)
        expect(stickyHeader.classList.contains('z-30')).toBe(true)
        expect(stickyHeader.classList.contains('w-max')).toBe(true)
        expect(stickyHeader.classList.contains('min-w-full')).toBe(true)

        const cornerCell = stickyHeader.firstElementChild as HTMLElement
        expect(cornerCell.classList.contains('sticky')).toBe(true)
        expect(cornerCell.classList.contains('start-0')).toBe(true)
        expect(cornerCell.classList.contains('z-40')).toBe(true)

        for (const barEl of [task1Bar, milestone1]) {
            expect(barEl.classes()).toContain('scroll-ms-52')
            expect(barEl.classes()).toContain('sm:scroll-ms-60')
            expect(barEl.classes()).toContain('scroll-mt-16')
            expect(barEl.classes()).toContain('scroll-mb-4')
        }

        // Capacity overload badge & cell: Ada has 24/3=8h + 16/2=8h = 16h on Jun 4 & Jun 5 (200% danger)
        const adaBadge = view.find('[data-tabula-gantt-lane-capacity="42"]')
        expect(adaBadge.attributes('data-tabula-overload')).toBe('danger')
        expect(adaBadge.text()).toContain('200%')
        expect(
            view.find('[data-tabula-gantt-capacity-cell="42:2026-06-04"]').attributes(
                'data-tabula-overload',
            ),
        ).toBe('danger')

        // SVG dependencies
        expect(view.find('[data-tabula-gantt-dependencies]').exists()).toBe(true)
        expect(view.find('[data-tabula-gantt-edge="tb1_task_1->tb1_task_2"]').exists()).toBe(true)
        expect(view.find('[data-tabula-gantt-edge="tb1_task_2->tb1_milestone_1"]').exists()).toBe(true)

        // Collapse lane hides bars & updates aria-expanded
        const toggle42 = view.find('[data-tabula-gantt-lane-toggle="42"]')
        expect(toggle42.attributes('aria-expanded')).toBe('true')
        await toggle42.trigger('click')
        expect(toggle42.attributes('aria-expanded')).toBe('false')
        expect(view.find('[data-tabula-gantt-bar="tb1_task_1"]').exists()).toBe(false)

        // Period switcher & navigation
        await view.find('[data-tabula-gantt-period="week"]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.at(-1)?.state.date_period).toBe('week')

        await view.find('[data-tabula-gantt-next]').trigger('click')
        await flushPromises()
        expect(transport.getCalls.length).toBeGreaterThanOrEqual(2)

        wrapper.unmount()
    })

    it('supports pointer drag move, resize, cross-lane reassign, Escape cancel, sub-4px click, and error rollback', async () => {
        const transport = createMockTransport()
        const payload = buildGanttPayload()

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        // 1. Escape cancels drag with zero network requests
        const bar1 = wrapper.find('[data-tabula-gantt-bar="tb1_task_1"]')
        await bar1.trigger('pointerdown', { pointerId: 1, button: 0, clientX: 100, clientY: 20 })
        window.dispatchEvent(new PointerEvent('pointermove', { pointerId: 1, clientX: 200, clientY: 20 }))
        await nextTick()
        const previewPill = wrapper.find('[data-tabula-gantt-preview]')
        expect(previewPill.exists()).toBe(true)
        expect(previewPill.classes()).not.toContain('float-end')
        expect(previewPill.element.parentElement?.className).toContain('h-0')
        expect(previewPill.element.parentElement?.classList.contains('z-50')).toBe(true)

        window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
        await nextTick()
        expect(wrapper.find('[data-tabula-gantt-preview]').exists()).toBe(false)
        expect(transport.setCalls).toHaveLength(0)

        // 2. Pointer drag > 4px moves bar (+3 days: 100px / 1000px * 30d = 3d)
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'row',
            row: createTableRow({
                ...payload.data[0]!,
                _version: 'v2',
                cells: { ...payload.data[0]!.cells, starts_at: '2026-06-06', ends_at: '2026-06-09' },
            }),
            meta: {},
        })
        await bar1.trigger('pointerdown', { pointerId: 2, button: 0, clientX: 100, clientY: 20 })
        window.dispatchEvent(new PointerEvent('pointermove', { pointerId: 2, clientX: 200, clientY: 20 }))
        window.dispatchEvent(new PointerEvent('pointerup', { pointerId: 2, clientX: 200, clientY: 20 }))
        await flushPromises()

        expect(transport.setCalls).toHaveLength(1)
        expect(transport.setCalls[0]?.payload).toMatchObject({
            operation: 'view_mode_action',
            mode: 'gantt',
            action: 'reschedule',
            row_key: 'tb1_task_1',
            payload: { start_date: '2026-06-06', end_date: '2026-06-09' },
        })
        expect(wrapper.find('[data-tabula-gantt-live]').text()).toContain('Database Migration')

        // 3. Resize end handle (+2 days ~ 67px)
        transport.enqueueSetResponse({
            ok: true,
            status: 'success',
            refresh: 'none',
            meta: {},
        })
        const endHandle = wrapper.find('[data-tabula-gantt-bar="tb1_task_1"] [data-tabula-gantt-resize="end"]')
        await endHandle.trigger('pointerdown', { pointerId: 3, button: 0, clientX: 300, clientY: 20 })
        window.dispatchEvent(new PointerEvent('pointermove', { pointerId: 3, clientX: 367, clientY: 20 }))
        window.dispatchEvent(new PointerEvent('pointerup', { pointerId: 3, clientX: 367, clientY: 20 }))
        await flushPromises()

        expect(transport.setCalls[1]?.payload).toMatchObject({
            operation: 'view_mode_action',
            mode: 'gantt',
            action: 'resize',
            row_key: 'tb1_task_1',
            payload: { start_date: '2026-06-06', end_date: '2026-06-11', edge: 'end' },
        })

        // 4. Error (403) rolls back optimistic edit and shows dismissible alert banner
        transport.enqueueSetResponse(
            new TableHttpError({
                message: 'Forbidden reschedule',
                status: 403,
                code: 'forbidden',
            }),
        )
        await wrapper
            .find('[data-tabula-gantt-bar="tb1_task_1"]')
            .trigger('pointerdown', { pointerId: 4, button: 0, clientX: 100, clientY: 20 })
        window.dispatchEvent(new PointerEvent('pointermove', { pointerId: 4, clientX: 200, clientY: 20 }))
        window.dispatchEvent(new PointerEvent('pointerup', { pointerId: 4, clientX: 200, clientY: 20 }))
        await flushPromises()

        const errBanner = wrapper.find('[data-tabula-gantt-error]')
        expect(errBanner.exists()).toBe(true)
        expect(errBanner.text()).toContain('Forbidden reschedule')
        expect(wrapper.find('[data-tabula-gantt-bar="tb1_task_1"]').attributes('title')).toContain(
            '2026-06-06',
        )

        await wrapper.find('[data-tabula-gantt-error-dismiss]').trigger('click')
        expect(wrapper.find('[data-tabula-gantt-error]').exists()).toBe(false)

        // 5. Cross-lane drag (reschedule with resource AND vertical-only reassign)
        transport.enqueueSetResponse({ ok: true, status: 'success', refresh: 'none', meta: {} })
        const bar1Now = wrapper.find('[data-tabula-gantt-bar="tb1_task_1"]')
        await bar1Now.trigger('pointerdown', { pointerId: 5, button: 0, clientX: 100, clientY: 20 })
        window.dispatchEvent(new PointerEvent('pointermove', { pointerId: 5, clientX: 134, clientY: 135 }))
        window.dispatchEvent(new PointerEvent('pointerup', { pointerId: 5, clientX: 134, clientY: 135 }))
        await flushPromises()

        expect(transport.setCalls[3]?.payload).toMatchObject({
            operation: 'view_mode_action',
            mode: 'gantt',
            action: 'reschedule',
            row_key: 'tb1_task_1',
            payload: { resource: '43' },
        })

        // 6. Sub-4px click triggers row-click / detail drawer without mutation
        transport.enqueueRowDetailsResponse({
            row_key: 'tb1_task_1',
            heading: 'Database Migration',
            sections: [],
            actions: [],
        })
        const callsBeforeClick = transport.setCalls.length
        const clickedBar = wrapper.find('[data-tabula-gantt-bar="tb1_task_1"]')
        await clickedBar.trigger('pointerdown', { pointerId: 6, button: 0, clientX: 100, clientY: 20 })
        window.dispatchEvent(new PointerEvent('pointermove', { pointerId: 6, clientX: 101, clientY: 21 }))
        window.dispatchEvent(new PointerEvent('pointerup', { pointerId: 6, clientX: 101, clientY: 21 }))
        await clickedBar.trigger('click')
        await flushPromises()
        expect(transport.setCalls).toHaveLength(callsBeforeClick)
        expect(wrapper.emitted('row-click')).toHaveLength(1)

        wrapper.unmount()
    })

    it('renders cyclic dependency indicator, enforces read-only embed permissions, and opens detail drawer on Enter', async () => {
        const transport = createMockTransport()
        transport.enqueueRowDetailsResponse({
            row_key: 'cyc_a',
            heading: 'Cycle A',
            sections: [],
            actions: [],
        })

        const cyclicRows = [
            createTableRow({
                _key: 'cyc_a',
                cells: { title: 'Cycle A', starts_at: '2026-06-02', ends_at: '2026-06-04' },
                meta: {
                    gantt: {
                        resource_key: '42',
                        resource_label: 'Ada Lovelace',
                        is_milestone: false,
                        progress: null,
                        effort: null,
                        depends_on: ['cyc_b'],
                        can_reschedule: false,
                        can_resize: false,
                        can_reassign: false,
                    },
                },
            }),
            createTableRow({
                _key: 'cyc_b',
                cells: { title: 'Cycle B', starts_at: '2026-06-05', ends_at: '2026-06-07' },
                meta: {
                    gantt: {
                        resource_key: '42',
                        resource_label: 'Ada Lovelace',
                        is_milestone: false,
                        progress: null,
                        effort: null,
                        depends_on: ['cyc_a'],
                        can_reschedule: false,
                        can_resize: false,
                        can_reassign: false,
                    },
                },
            }),
        ]

        const payload = buildGanttPayload({
            viewProps: {
                can_reschedule: false,
                can_resize: false,
                can_reassign: false,
                capacity: null,
            },
            rows: cyclicRows,
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const cycEdge = wrapper.find('[data-tabula-gantt-edge="cyc_a->cyc_b"]')
        expect(cycEdge.exists()).toBe(true)
        expect(cycEdge.attributes('data-tabula-cyclic')).toBe('true')
        expect(cycEdge.text()).toContain('Cyclic dependency')

        // Read-only permissions hide resize handles and block keyboard mutations
        expect(wrapper.findAll('[data-tabula-gantt-resize]')).toHaveLength(0)
        const barA = wrapper.find('[data-tabula-gantt-bar="cyc_a"]')
        await barA.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(transport.setCalls).toHaveLength(0)

        // Pressing Enter emits row-click and loads row details drawer
        await barA.trigger('keydown', { key: 'Enter' })
        await flushPromises()
        expect(wrapper.emitted('row-click')).toHaveLength(1)
        expect(transport.rowDetailsCalls).toHaveLength(1)

        wrapper.unmount()
    })

    it('supports keyboard move/resize/reassign, focus traversal, RTL mirroring, and locked bar guards', async () => {
        const transport = createMockTransport()
        const payload = buildGanttPayload({
            lockConfig: { ttl_seconds: 60, heartbeat_seconds: 20, block_other_editors: true },
        })
        // Lock task 2 by another editor
        payload.data[1]!._locked_by = {
            user_id: 99,
            name: 'Alan Turing',
            expires_at: '2026-06-10T12:00:00Z',
        }

        const wrapper = mount(DataTable, {
            attachTo: document.body,
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const bar1 = wrapper.find('[data-tabula-gantt-bar="tb1_task_1"]')
        ;(bar1.element as HTMLElement).focus()
        expect(document.activeElement).toBe(bar1.element)

        const lockedBar = wrapper.find('[data-tabula-gantt-bar="tb1_task_2"]')
        expect(lockedBar.attributes('aria-disabled')).toBe('true')
        expect(lockedBar.attributes('aria-label')).toContain('Locked by Alan Turing')

        // Locked bar ignores keyboard mutations
        await lockedBar.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(transport.setCalls).toHaveLength(0)

        // ArrowRight moves forward +1 day
        transport.enqueueSetResponse({ ok: true, status: 'success', refresh: 'none', meta: {} })
        await bar1.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        expect(transport.setCalls[0]?.payload).toMatchObject({
            action: 'reschedule',
            payload: { start_date: '2026-06-04', end_date: '2026-06-07' },
        })

        // Shift+ArrowRight resizes end +1 day
        transport.enqueueSetResponse({ ok: true, status: 'success', refresh: 'none', meta: {} })
        await bar1.trigger('keydown', { key: 'ArrowRight', shiftKey: true })
        await flushPromises()
        expect(transport.setCalls[1]?.payload).toMatchObject({
            action: 'resize',
            payload: { start_date: '2026-06-04', end_date: '2026-06-08', edge: 'end' },
        })

        // Alt+Shift+ArrowLeft resizes start -1 day
        transport.enqueueSetResponse({ ok: true, status: 'success', refresh: 'none', meta: {} })
        await bar1.trigger('keydown', { key: 'ArrowLeft', altKey: true, shiftKey: true })
        await flushPromises()
        expect(transport.setCalls[2]?.payload).toMatchObject({
            action: 'resize',
            payload: { start_date: '2026-06-03', end_date: '2026-06-08', edge: 'start' },
        })

        // Alt+ArrowDown reassigns to Grace Hopper (lane 43) and restores focus onto moved bar
        transport.enqueueSetResponse({ ok: true, status: 'success', refresh: 'none', meta: {} })
        await bar1.trigger('keydown', { key: 'ArrowDown', altKey: true })
        await flushPromises()
        await nextTick()
        expect(transport.setCalls[3]?.payload).toMatchObject({
            action: 'reassign',
            payload: { resource: '43' },
        })
        const movedBar = wrapper.find('[data-tabula-gantt-lane-track="43"] [data-tabula-gantt-bar="tb1_task_1"]')
        expect(movedBar.exists()).toBe(true)
        expect(document.activeElement).toBe(movedBar.element)

        // Continuous keyboard navigation works immediately on the moved bar and preserves focus
        transport.enqueueSetResponse({ ok: true, status: 'success', refresh: 'none', meta: {} })
        await movedBar.trigger('keydown', { key: 'ArrowRight' })
        await flushPromises()
        await nextTick()
        expect(transport.setCalls[4]?.payload).toMatchObject({
            action: 'reschedule',
            payload: { start_date: '2026-06-04', end_date: '2026-06-09' },
        })
        expect(document.activeElement).toBe(
            wrapper.find('[data-tabula-gantt-lane-track="43"] [data-tabula-gantt-bar="tb1_task_1"]').element,
        )

        wrapper.unmount()

        // RTL layout & keyboard mirroring: ArrowLeft moves forward (+1 day)
        const rtlTransport = createMockTransport()
        rtlTransport.enqueueSetResponse({ ok: true, status: 'success', refresh: 'none', meta: {} })
        const rtlPayload = buildGanttPayload({ dir: 'rtl' })
        const rtlWrapper = mount(DataTable, {
            props: { initial: rtlPayload, transport: rtlTransport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const rtlView = rtlWrapper.find('[data-tabula-view="gantt"]')
        expect(rtlView.attributes('dir')).toBe('rtl')

        await rtlWrapper.find('[data-tabula-gantt-bar="tb1_task_1"]').trigger('keydown', { key: 'ArrowLeft' })
        await flushPromises()
        expect(rtlTransport.setCalls[0]?.payload).toMatchObject({
            action: 'reschedule',
            payload: { start_date: '2026-06-04', end_date: '2026-06-07' },
        })
        rtlWrapper.unmount()
    })

    it('virtualizes 150 resource lanes and updates visible slice on scroll', async () => {
        const transport = createMockTransport()
        const resources = Array.from({ length: 150 }, (_, i) => ({
            key: String(i + 1),
            label: `Engineer ${i + 1}`,
        }))
        const rows = [
            createTableRow({
                _key: 'r1',
                cells: { title: 'Task 1', starts_at: '2026-06-03', ends_at: '2026-06-05' },
                meta: { gantt: { resource_key: '1', resource_label: 'Engineer 1', is_milestone: false, progress: null, effort: null, depends_on: [], can_reschedule: false, can_resize: false, can_reassign: false } },
            }),
            createTableRow({
                _key: 'r140',
                cells: { title: 'Task 140', starts_at: '2026-06-10', ends_at: '2026-06-12' },
                meta: { gantt: { resource_key: '140', resource_label: 'Engineer 140', is_milestone: false, progress: null, effort: null, depends_on: [], can_reschedule: false, can_resize: false, can_reassign: false } },
            }),
        ]

        const payload = buildGanttPayload({
            viewProps: { resources, allow_unassigned_reassign: false, capacity: null },
            rows,
        })

        const wrapper = mount(DataTable, {
            props: { initial: payload, transport, options: { syncUrl: false } },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        const initialLanes = wrapper.findAll('[data-tabula-gantt-lane]')
        expect(initialLanes.length).toBeGreaterThan(0)
        expect(initialLanes.length).toBeLessThan(30)
        expect(wrapper.find('[data-tabula-gantt-lane="1"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-gantt-lane="140"]').exists()).toBe(false)

        // Scroll down near lane 140 (each lane ~52px => 139 * 52 = 7228px)
        const scrollContainer = wrapper.find('[data-tabula-gantt-scroll]')
        Object.defineProperty(scrollContainer.element, 'scrollTop', {
            value: 7100,
            writable: true,
        })
        await scrollContainer.trigger('scroll')
        await nextTick()

        expect(wrapper.find('[data-tabula-gantt-lane="140"]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-gantt-lane="1"]').exists()).toBe(false)

        wrapper.unmount()
    })

    it('keeps @tabula/headless and initial DataTable chunk free of TableGanttView and ganttGeometry', () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const jsDir = path.resolve(currentDir, '../../resources/js')
        const headlessSource = fs.readFileSync(path.join(jsDir, 'headless.ts'), 'utf8')
        const indexSource = fs.readFileSync(path.join(jsDir, 'index.ts'), 'utf8')
        const registrySource = fs.readFileSync(
            path.join(jsDir, 'registry/viewModeRegistry.ts'),
            'utf8',
        )

        expect(headlessSource).not.toContain('TableGanttView')
        expect(headlessSource).not.toContain('ganttGeometry')
        expect(indexSource).toContain("import('./views/TableGanttView.vue')")
        expect(indexSource).not.toContain('ganttGeometry')
        expect(registrySource).toContain("'tabula:view-gantt': defineAsyncComponent")
    })
})
