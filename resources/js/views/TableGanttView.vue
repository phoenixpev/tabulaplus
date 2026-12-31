<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    nextTick,
    onMounted,
    onScopeDispose,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue'
import { handleRowSurfaceClick } from '../components/rowHelpers'
import {
    computeDateWindowRange,
    formatUtcIsoDate,
    isMinimalTheme,
    resolveHttpErrorMessage,
    shiftDateWindowRange,
    toIsoDateString,
    translate,
} from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type {
    DatePeriod,
    GanttSnapUnit,
    GanttViewModeProps,
    SemanticTone,
} from '../types/schema'
import type { TableRow } from '../types/wire'
import { DATE_PERIOD_OPTIONS, resolveDateWindowLabel } from '../utils/dateWindow'
import { resolveEffectiveDir } from '../utils/dom'
import {
    MS_PER_DAY,
    MS_PER_HOUR,
    buildDependencyEdges,
    buildGanttLanes,
    buildTimeScaleAxis,
    computeLaneCapacity,
    computeSnappedRange,
    resolveVirtualLaneWindow,
    shiftSnappedRangeBySteps,
    type GanttCapacityCell,
    type GanttDependencyEdge,
    type GanttLaneCapacitySummary,
    type GanttLaneLayout,
    type GanttTimeScaleAxis,
    type PlacedGanttBar,
    type SnappedRangeResult,
} from '../utils/ganttGeometry'
import { BADGE_TONE_CLASSES, TIMELINE_BAR_TONE_CLASSES } from '../utils/styles'
import { sanitizeSafeUrl } from '../utils/url'

const GANTT_BAR_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: 'bg-indigo-600 text-white dark:bg-indigo-700',
    info: 'bg-sky-700 text-white',
    success: 'bg-emerald-700 text-white',
    warning: 'bg-amber-800 text-white',
    danger: 'bg-rose-700 text-white',
    muted: 'bg-slate-600 text-white dark:bg-slate-700',
}

const props = defineProps<ViewModeComponentProps<TCells, GanttViewModeProps>>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
}>()

const plugin = useTabulaContext()
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const isMinimal = computed(() => isMinimalTheme(props.schema))

const rootEl = useTemplateRef<HTMLElement>('rootRef')
const scrollContainerEl = useTemplateRef<HTMLDivElement>('scrollContainerRef')
const timelineCanvasEl = useTemplateRef<HTMLDivElement>('timelineCanvasRef')

const collapsedOverrides = shallowRef<Record<string, boolean>>({})
const actionError = shallowRef<string | null>(null)
const liveAnnouncement = shallowRef('')
const scrollTop = shallowRef(0)
const viewportHeight = shallowRef(600)
const canvasWidthPx = shallowRef(1000)

interface ActiveDragState {
    bar: PlacedGanttBar<TCells>
    mode: 'move' | 'resize'
    edge: 'start' | 'end' | undefined
    pointerId: number
    startClientX: number
    startClientY: number
    currentClientX: number
    currentClientY: number
    activated: boolean
    targetLaneKey: string
    snapped: SnappedRangeResult
}

const activeDrag = shallowRef<ActiveDragState | null>(null)
let pendingDrag: ActiveDragState | null = null
let dragRafId: number | null = null
let suppressNextClick = false

const dispatchViewModeAction = computed(
    () => props.invokeViewModeAction ?? props.table.invokeViewModeAction,
)

const snapUnit = computed<GanttSnapUnit>(() => props.viewProps?.snap_unit ?? 'day')
const collapsibleResources = computed<boolean>(
    () => props.viewProps?.collapsible_resources !== false,
)
const defaultCollapsed = computed<boolean>(
    () => props.viewProps?.default_collapsed_resources === true,
)
const allowUnassignedReassign = computed<boolean>(
    () => props.viewProps?.allow_unassigned_reassign === true,
)
const showTodayLine = computed<boolean>(() => props.viewProps?.show_today_line !== false)
const hasDependencies = computed<boolean>(() => props.viewProps?.has_dependencies === true)
const capacityConfig = computed(() =>
    props.viewProps?.capacity?.enabled ? props.viewProps.capacity : null,
)

const allowedPeriods = computed<readonly { value: DatePeriod; i18nKey: string }[]>(() => {
    const allowed = props.viewProps?.allowed_periods
    if (!Array.isArray(allowed) || allowed.length === 0) {
        return DATE_PERIOD_OPTIONS
    }
    const allowedSet = new Set<DatePeriod>(allowed)
    const filtered = DATE_PERIOD_OPTIONS.filter((item) => allowedSet.has(item.value))
    return filtered.length > 0 ? filtered : DATE_PERIOD_OPTIONS
})

const activePeriod = computed<DatePeriod>(() => {
    const qPeriod = props.table.queryState.value.date_period
    if (qPeriod) {
        return qPeriod
    }
    const mPeriod = props.meta.date_window?.period
    if (mPeriod) {
        return mPeriod
    }
    const vDefault = props.viewProps?.default_period
    if (
        vDefault === 'day' ||
        vDefault === 'week' ||
        vDefault === 'month' ||
        vDefault === 'quarter'
    ) {
        return vDefault
    }
    return 'month'
})

function resolveAnchorIsoFromData(): string {
    const startCol = props.viewProps?.start_date_column
    if (startCol) {
        for (const row of props.rows) {
            const iso = toIsoDateString(row.cells[startCol])
            if (iso) {
                return iso
            }
        }
    }
    return toIsoDateString(props.table.queryState.value.now) ?? formatUtcIsoDate(new Date())
}

const windowRange = computed<{ start: string; end: string }>(() => {
    const qStart = toIsoDateString(props.table.queryState.value.date_start)
    const qEnd = toIsoDateString(props.table.queryState.value.date_end)
    if (qStart) {
        return {
            start: qStart,
            end: qEnd ?? computeDateWindowRange(activePeriod.value, qStart).end,
        }
    }
    if (props.meta.date_window?.start) {
        return {
            start: props.meta.date_window.start,
            end:
                props.meta.date_window.end ||
                computeDateWindowRange(activePeriod.value, props.meta.date_window.start).end,
        }
    }
    return computeDateWindowRange(activePeriod.value, resolveAnchorIsoFromData())
})

const windowTitle = computed<string>(() =>
    resolveDateWindowLabel({
        metaWindow: props.meta.date_window,
        queryDateStart: props.table.queryState.value.date_start,
        queryDateEnd: props.table.queryState.value.date_end,
        queryDatePeriod: props.table.queryState.value.date_period,
        queryNow: props.table.queryState.value.now,
        activePeriod: activePeriod.value,
        locale: props.schema.locale || 'en',
        fallbackAnchorIso: resolveAnchorIsoFromData(),
    }),
)

const axis = computed<GanttTimeScaleAxis>(() =>
    buildTimeScaleAxis({
        windowStartIso: windowRange.value.start,
        windowEndIso: windowRange.value.end,
        period: activePeriod.value,
        timezone: props.schema.timezone,
        locale: props.schema.locale || 'en',
        workingDays: props.viewProps?.working_days,
        todayIso: props.table.queryState.value.now,
    }),
)

const collapsedKeysSet = computed<Set<string>>(() => {
    const set = new Set<string>()
    const overrides = collapsedOverrides.value
    if (defaultCollapsed.value) {
        if (Array.isArray(props.viewProps?.resources)) {
            for (const res of props.viewProps.resources) {
                if (overrides[res.key] !== false) {
                    set.add(res.key)
                }
            }
        }
        for (const row of props.rows) {
            const rawGantt = row.meta?.['gantt'] as { resource_key?: string } | undefined
            const key =
                typeof rawGantt?.resource_key === 'string'
                    ? rawGantt.resource_key
                    : props.viewProps?.resource_column &&
                        row.cells[props.viewProps.resource_column] != null
                      ? String(row.cells[props.viewProps.resource_column])
                      : ''
            if (overrides[key] !== false) {
                set.add(key)
            }
        }
    }
    for (const [key, isCollapsed] of Object.entries(overrides)) {
        if (isCollapsed) {
            set.add(key)
        } else {
            set.delete(key)
        }
    }
    return set
})

const lanes = computed<GanttLaneLayout<TCells>[]>(() =>
    buildGanttLanes({
        rows: props.rows,
        axis: axis.value,
        viewProps: props.viewProps,
        columns: props.schema.columns,
        collapsedKeys: collapsedKeysSet.value,
        snapUnit: snapUnit.value,
    }),
)

const capacityByLane = computed<Map<string, GanttLaneCapacitySummary>>(() => {
    const cfg = capacityConfig.value
    if (!cfg) {
        return new Map()
    }
    const sourceLanes =
        collapsedKeysSet.value.size === 0
            ? lanes.value
            : buildGanttLanes({
                  rows: props.rows,
                  axis: axis.value,
                  viewProps: props.viewProps,
                  columns: props.schema.columns,
                  snapUnit: snapUnit.value,
              })
    return computeLaneCapacity(sourceLanes, axis.value, cfg, props.viewProps?.working_days)
})

const virtualWindow = computed(() =>
    resolveVirtualLaneWindow(lanes.value, scrollTop.value, viewportHeight.value, 4),
)

const visibleLanes = computed<readonly GanttLaneLayout<TCells>[]>(() =>
    lanes.value.slice(virtualWindow.value.startIndex, virtualWindow.value.endIndex),
)

const dependencyEdges = computed<readonly GanttDependencyEdge[]>(() => {
    if (!hasDependencies.value) {
        return []
    }
    return buildDependencyEdges(lanes.value, {
        containerWidthPx: canvasWidthPx.value,
        dir: props.schema.dir,
        ...(virtualWindow.value.virtualized
            ? {
                  visibleTopPx: scrollTop.value,
                  visibleBottomPx: scrollTop.value + viewportHeight.value,
              }
            : {}),
    })
})

const gridMinWidthClass = computed<string>(() => {
    const tickCount = axis.value.ticks.length
    if (tickCount >= 28) {
        return 'min-w-[64rem]'
    }
    if (tickCount >= 18) {
        return 'min-w-[54rem]'
    }
    return 'min-w-[40rem]'
})

const isCapped = computed<boolean>(() => {
    const meta = props.meta as { total_capped?: boolean | undefined }
    return meta.total_capped === true
})

function measureContainers(): void {
    const scrollEl = scrollContainerEl.value
    if (scrollEl) {
        viewportHeight.value = scrollEl.clientHeight > 0 ? scrollEl.clientHeight : 600
    }
    const canvasEl = timelineCanvasEl.value
    if (canvasEl) {
        canvasWidthPx.value = canvasEl.clientWidth > 0 ? canvasEl.clientWidth : 1000
    }
}

let resizeObserver: ResizeObserver | null = null

function attachResizeObserver(): void {
    resizeObserver?.disconnect()
    resizeObserver = null
    measureContainers()
    if (typeof ResizeObserver === 'undefined') {
        return
    }
    resizeObserver = new ResizeObserver(() => {
        measureContainers()
    })
    if (scrollContainerEl.value) {
        resizeObserver.observe(scrollContainerEl.value)
    }
    if (timelineCanvasEl.value) {
        resizeObserver.observe(timelineCanvasEl.value)
    }
}

onMounted(() => {
    attachResizeObserver()
})

watch(
    [scrollContainerEl, timelineCanvasEl],
    () => {
        attachResizeObserver()
    },
    { flush: 'post' },
)

onScopeDispose(() => {
    resizeObserver?.disconnect()
    resizeObserver = null
    cleanupDragListeners()
})

function onScroll(): void {
    if (scrollContainerEl.value) {
        scrollTop.value = scrollContainerEl.value.scrollTop
    }
}

function stepWindow(delta: -1 | 1): void {
    const hasWindowContext =
        Boolean(props.meta.date_window) || Boolean(props.table.queryState.value.date_start)
    if (hasWindowContext) {
        if (delta < 0) {
            props.table.previousDateWindow()
        } else {
            props.table.nextDateWindow()
        }
        return
    }
    const shifted = shiftDateWindowRange(activePeriod.value, windowRange.value.start, delta)
    props.table.setDateWindow(shifted.start, shifted.end, activePeriod.value)
}

function goToday(): void {
    props.table.goToTodayDateWindow(activePeriod.value)
}

function selectPeriod(period: DatePeriod): void {
    const hasWindowContext =
        Boolean(props.meta.date_window) || Boolean(props.table.queryState.value.date_start)
    props.table.setDatePeriod(
        period,
        hasWindowContext ? undefined : resolveAnchorIsoFromData(),
    )
}

function toggleLaneCollapsed(lane: GanttLaneLayout<TCells>): void {
    if (!collapsibleResources.value) {
        return
    }
    collapsedOverrides.value = {
        ...collapsedOverrides.value,
        [lane.key]: !lane.collapsed,
    }
}

function laneCanvasId(laneKey: string): string {
    const safeKey = laneKey.replace(/[^A-Za-z0-9_-]/g, '_') || 'unassigned'
    return `tabula-gantt-lane-${props.schema.name}-${safeKey}`
}

function isRowLocked(row: TableRow<TCells>): boolean {
    return props.table.isRowLockedByOther(row)
}

function formatBarAriaLabel(bar: PlacedGanttBar<TCells>, laneLabel: string): string {
    const base = translate(props.schema, plugin.t, 'gantt.bar_aria_label', {
        title: bar.title,
        resource: laneLabel,
        start: bar.startLabel,
        end: bar.endLabel,
    })
    const extras: string[] = []
    if (bar.isMilestone) {
        extras.push(translate(props.schema, plugin.t, 'gantt.milestone'))
    }
    if (bar.progress !== null) {
        extras.push(`${Math.round(bar.progress)}%`)
    }
    if (isRowLocked(bar.row)) {
        const lockName = bar.row._locked_by?.name ?? ''
        extras.push(translate(props.schema, plugin.t, 'gantt.locked_by', { name: lockName }))
    }
    return extras.length > 0 ? `${base}, ${extras.join(', ')}` : base
}

function getLaneOverloadBadge(laneKey: string): {
    status: 'warning' | 'danger'
    pct: number
    label: string
    className: string
} | null {
    const summary = capacityByLane.value.get(laneKey)
    if (!summary || (summary.status !== 'warning' && summary.status !== 'danger')) {
        return null
    }
    return {
        status: summary.status,
        pct: summary.peakPct,
        label: formatOverloadLabel(summary.status, summary.peakPct),
        className: BADGE_TONE_CLASSES[summary.status],
    }
}

function getLaneCapacityCells(laneKey: string): readonly GanttCapacityCell[] {
    return capacityByLane.value.get(laneKey)?.cells ?? []
}

function formatOverloadLabel(status: 'warning' | 'danger', pct: number): string {
    return translate(
        props.schema,
        plugin.t,
        status === 'danger' ? 'gantt.overload_danger' : 'gantt.overload_warning',
        { pct },
    )
}

function getBarLeftPct(bar: PlacedGanttBar<TCells>): number {
    const drag = activeDrag.value
    if (!drag || !drag.activated || drag.bar.rowKey !== bar.rowKey) {
        return bar.leftPct
    }
    const winStart = axis.value.windowStartMs
    const totalMs = axis.value.totalDurationMs
    const clampedStart = Math.max(winStart, Math.min(axis.value.windowEndMs, drag.snapped.startMs))
    const rawLeft = ((clampedStart - winStart) / totalMs) * 100
    if (bar.isMilestone) {
        return Math.max(0, Math.min(100, rawLeft))
    }
    const widthPct = getBarWidthPct(bar)
    return Math.max(0, Math.min(100 - widthPct, rawLeft))
}

function getBarWidthPct(bar: PlacedGanttBar<TCells>): number {
    if (bar.isMilestone) {
        return 0
    }
    const drag = activeDrag.value
    if (!drag || !drag.activated || drag.bar.rowKey !== bar.rowKey) {
        return bar.widthPct
    }
    const winStart = axis.value.windowStartMs
    const winEnd = axis.value.windowEndMs
    const totalMs = axis.value.totalDurationMs
    const effectiveEnd =
        drag.snapped.endMs > drag.snapped.startMs
            ? drag.snapped.endMs
            : drag.snapped.startMs + (snapUnit.value === 'hour' ? MS_PER_HOUR : MS_PER_DAY)
    const clampedStart = Math.max(winStart, Math.min(winEnd, drag.snapped.startMs))
    const clampedEnd = Math.max(clampedStart, Math.min(winEnd, effectiveEnd))
    const rawWidth = ((clampedEnd - clampedStart) / totalMs) * 100
    return Math.min(100, Math.max(1.5, rawWidth))
}

function resolveTargetLaneFromClientY(
    bar: PlacedGanttBar<TCells>,
    clientY: number,
    startClientY: number,
): string {
    if (!bar.canReassign) {
        return bar.laneKey
    }
    const eligibleLanes = lanes.value.filter(
        (lane) => !lane.collapsed && (lane.key !== '' || allowUnassignedReassign.value),
    )
    if (eligibleLanes.length === 0) {
        return bar.laneKey
    }

    const root = rootEl.value
    if (root) {
        const laneEls = root.querySelectorAll<HTMLElement>('[data-tabula-gantt-lane]')
        for (const el of laneEls) {
            const rect = el.getBoundingClientRect()
            if (rect.height > 0 && clientY >= rect.top && clientY <= rect.bottom) {
                const candidateKey = el.getAttribute('data-tabula-gantt-lane') ?? ''
                if (eligibleLanes.some((lane) => lane.key === candidateKey)) {
                    return candidateKey
                }
            }
        }
    }

    const dy = clientY - startClientY
    const targetY = bar.centerY + dy
    for (const lane of eligibleLanes) {
        if (targetY >= lane.topPx && targetY < lane.topPx + lane.heightPx) {
            return lane.key
        }
    }
    const first = eligibleLanes[0]!
    const last = eligibleLanes[eligibleLanes.length - 1]!
    return targetY < first.topPx ? first.key : last.key
}

function buildUpdatedDragState(
    base: ActiveDragState,
    clientX: number,
    clientY: number,
): ActiveDragState {
    const dxPx = clientX - base.startClientX
    const dyPx = clientY - base.startClientY
    const activated = base.activated || Math.hypot(dxPx, dyPx) >= 4
    const widthPx =
        timelineCanvasEl.value && timelineCanvasEl.value.clientWidth > 0
            ? timelineCanvasEl.value.clientWidth
            : canvasWidthPx.value

    const snapped = computeSnappedRange({
        action: base.mode === 'resize' ? 'resize' : 'reschedule',
        edge: base.edge,
        startMs: base.bar.startMs,
        endMs: base.bar.endMs,
        dxPx,
        gridWidthPx: widthPx,
        windowDurationMs: axis.value.totalDurationMs,
        snapUnit: snapUnit.value,
        dir: props.schema.dir,
        isMilestone: base.bar.isMilestone,
    })

    const targetLaneKey =
        activated && base.mode === 'move' && base.bar.canReassign
            ? resolveTargetLaneFromClientY(base.bar, clientY, base.startClientY)
            : base.bar.laneKey

    return {
        ...base,
        currentClientX: clientX,
        currentClientY: clientY,
        activated,
        targetLaneKey,
        snapped,
    }
}

function cleanupDragListeners(): void {
    if (dragRafId !== null && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(dragRafId)
        dragRafId = null
    }
    if (typeof window !== 'undefined') {
        window.removeEventListener('pointermove', onWindowPointerMove)
        window.removeEventListener('pointerup', onWindowPointerUp)
        window.removeEventListener('pointercancel', onWindowPointerCancel)
        window.removeEventListener('keydown', onWindowKeydown)
    }
}

function cancelActiveDrag(): void {
    pendingDrag = null
    activeDrag.value = null
    cleanupDragListeners()
}

function onWindowPointerMove(event: PointerEvent): void {
    if (!pendingDrag) {
        return
    }
    const wasActivated = pendingDrag.activated
    const next = buildUpdatedDragState(pendingDrag, event.clientX, event.clientY)
    pendingDrag = next
    if (next.activated) {
        suppressNextClick = true
    }

    if (!wasActivated && next.activated) {
        activeDrag.value = next
        return
    }

    if (typeof requestAnimationFrame === 'function') {
        if (dragRafId === null) {
            dragRafId = requestAnimationFrame(() => {
                dragRafId = null
                if (pendingDrag) {
                    activeDrag.value = pendingDrag
                }
            })
        }
    } else {
        activeDrag.value = next
    }
}

function onWindowPointerCancel(): void {
    cancelActiveDrag()
    suppressNextClick = false
}

function onWindowKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && pendingDrag) {
        event.preventDefault()
        cancelActiveDrag()
        suppressNextClick = false
    }
}

async function onWindowPointerUp(event: PointerEvent): Promise<void> {
    const base = pendingDrag
    if (!base) {
        return
    }
    cleanupDragListeners()
    pendingDrag = null

    if (!base.activated) {
        activeDrag.value = null
        return
    }

    const useEventCoords =
        event.clientX !== 0 ||
        event.clientY !== 0 ||
        (base.currentClientX === 0 && base.currentClientY === 0)
    const finalX = useEventCoords ? event.clientX : base.currentClientX
    const finalY = useEventCoords ? event.clientY : base.currentClientY

    const finalDrag = buildUpdatedDragState(base, finalX, finalY)
    activeDrag.value = null

    const { bar, mode, edge, snapped, targetLaneKey } = finalDrag
    const datesChanged = snapped.stepDelta !== 0
    const laneChanged = targetLaneKey !== bar.laneKey

    if (!datesChanged && !laneChanged) {
        return
    }

    if (mode === 'resize') {
        if (!bar.canResize || !datesChanged) {
            return
        }
        await commitGanttMutation(
            bar,
            'resize',
            {
                start_date: snapped.startDate,
                end_date: snapped.endDate,
                edge: edge ?? 'end',
            },
            snapped,
            bar.laneKey,
        )
        return
    }

    if (datesChanged && bar.canReschedule) {
        const payload: Record<string, unknown> = {
            start_date: snapped.startDate,
            end_date: snapped.endDate,
        }
        if (laneChanged && bar.canReassign) {
            payload['resource'] = targetLaneKey
        }
        await commitGanttMutation(
            bar,
            'reschedule',
            payload,
            snapped,
            laneChanged && bar.canReassign ? targetLaneKey : bar.laneKey,
        )
        return
    }

    if (laneChanged && bar.canReassign) {
        await commitGanttMutation(
            bar,
            'reassign',
            { resource: targetLaneKey },
            snapped,
            targetLaneKey,
        )
    }
}

function startBarDrag(
    bar: PlacedGanttBar<TCells>,
    mode: 'move' | 'resize',
    edge: 'start' | 'end' | undefined,
    event: PointerEvent,
): void {
    if (event.pointerType === 'mouse' && event.button !== 0) {
        return
    }
    if (isRowLocked(bar.row)) {
        return
    }
    if (mode === 'resize' && (!bar.canResize || bar.isMilestone)) {
        return
    }
    if (mode === 'move' && !bar.canReschedule && !bar.canReassign) {
        return
    }

    const targetEl = event.currentTarget as HTMLElement | null
    try {
        targetEl?.setPointerCapture?.(event.pointerId)
    } catch {
        // Synthetic pointer events in test DOMs may lack active pointer IDs.
    }

    suppressNextClick = false
    const initialSnapped = shiftSnappedRangeBySteps({
        action: mode === 'resize' ? 'resize' : 'reschedule',
        edge,
        startMs: bar.startMs,
        endMs: bar.endMs,
        stepDelta: 0,
        snapUnit: snapUnit.value,
        isMilestone: bar.isMilestone,
    })

    pendingDrag = {
        bar,
        mode,
        edge,
        pointerId: event.pointerId,
        startClientX: event.clientX,
        startClientY: event.clientY,
        currentClientX: event.clientX,
        currentClientY: event.clientY,
        activated: false,
        targetLaneKey: bar.laneKey,
        snapped: initialSnapped,
    }

    if (typeof window !== 'undefined') {
        window.addEventListener('pointermove', onWindowPointerMove)
        window.addEventListener('pointerup', onWindowPointerUp)
        window.addEventListener('pointercancel', onWindowPointerCancel)
        window.addEventListener('keydown', onWindowKeydown)
    }
}

function onBarPointerDown(bar: PlacedGanttBar<TCells>, event: PointerEvent): void {
    startBarDrag(bar, 'move', undefined, event)
}

function onHandlePointerDown(
    bar: PlacedGanttBar<TCells>,
    edge: 'start' | 'end',
    event: PointerEvent,
): void {
    event.stopPropagation()
    startBarDrag(bar, 'resize', edge, event)
}

async function commitGanttMutation(
    bar: PlacedGanttBar<TCells>,
    action: 'reschedule' | 'resize' | 'reassign',
    payload: Record<string, unknown>,
    nextDates: SnappedRangeResult,
    nextResourceKey: string,
): Promise<void> {
    actionError.value = null
    const startCol = props.viewProps.start_date_column
    const endCol = props.viewProps.end_date_column
    const resCol = props.viewProps.resource_column
    const targetLaneLabel =
        lanes.value.find((lane) => lane.key === nextResourceKey)?.label ??
        (nextResourceKey === ''
            ? translate(props.schema, plugin.t, 'gantt.unassigned')
            : nextResourceKey)
    const includesResourceChange = action === 'reassign' || 'resource' in payload

    try {
        await dispatchViewModeAction.value('gantt', bar.rowKey, action, payload, {
            optimisticPatch: (existingRow) => {
                const existingMeta = existingRow.meta as Record<string, unknown>
                const existingGantt = (existingMeta['gantt'] ?? {}) as Record<string, unknown>
                const nextCells: Record<string, unknown> = { ...existingRow.cells }
                if (action === 'reschedule' || action === 'resize') {
                    nextCells[startCol] = nextDates.startDate
                    if (endCol) {
                        nextCells[endCol] = nextDates.endDate
                    }
                }
                if (includesResourceChange && resCol) {
                    nextCells[resCol] = nextResourceKey === '' ? null : nextResourceKey
                }
                return {
                    ...existingRow,
                    cells: nextCells as TCells,
                    meta: {
                        ...existingMeta,
                        gantt: {
                            ...existingGantt,
                            ...(includesResourceChange
                                ? {
                                      resource_key: nextResourceKey,
                                      resource_label: targetLaneLabel,
                                  }
                                : {}),
                        },
                    },
                }
            },
        })

        if (action === 'reassign') {
            liveAnnouncement.value = translate(
                props.schema,
                plugin.t,
                'gantt.announced_reassigned',
                {
                    title: bar.title,
                    resource: targetLaneLabel,
                },
            )
        } else if (action === 'resize') {
            liveAnnouncement.value = translate(props.schema, plugin.t, 'gantt.announced_resized', {
                title: bar.title,
                start: nextDates.startDate,
                end: nextDates.endDate,
            })
        } else {
            liveAnnouncement.value = translate(props.schema, plugin.t, 'gantt.announced_moved', {
                title: bar.title,
                start: nextDates.startDate,
                end: nextDates.endDate,
            })
        }
    } catch (err) {
        const msg = resolveHttpErrorMessage(err, props.schema, plugin.t, 'errors.generic')
        actionError.value = msg
        liveAnnouncement.value = msg
    }
}

function onBarClick(bar: PlacedGanttBar<TCells>, event: MouseEvent): void {
    if (suppressNextClick) {
        suppressNextClick = false
        return
    }
    if (
        event.target instanceof Element &&
        event.target.closest('[data-tabula-gantt-resize]') !== null
    ) {
        return
    }
    handleRowSurfaceClick({
        row: bar.row,
        event,
        table: props.table,
        schema: props.schema,
        onRowClick: (clickedRow, clickedEvent) => emit('row-click', clickedRow, clickedEvent),
        openDetailOnClick: true,
        ignoreInteractiveTargets: false,
    })
}

function escapeCssAttrValue(value: string): string {
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
        return CSS.escape(value)
    }
    return value.replace(/["\\]/g, '\\$&')
}

async function restoreBarFocus(rowKey: string): Promise<void> {
    await nextTick()
    const root = rootEl.value
    if (!root) {
        return
    }
    const target = root.querySelector<HTMLElement>(
        `[data-tabula-gantt-bar="${escapeCssAttrValue(rowKey)}"]`,
    )
    if (!target) {
        return
    }
    const active = typeof document !== 'undefined' ? document.activeElement : null
    if (active !== target) {
        target.focus()
    }
}

async function runBarKeyMutation(
    bar: PlacedGanttBar<TCells>,
    action: 'reschedule' | 'resize' | 'reassign',
    payload: Record<string, unknown>,
    nextDates: SnappedRangeResult,
    nextResourceKey: string,
): Promise<void> {
    await commitGanttMutation(bar, action, payload, nextDates, nextResourceKey)
    await restoreBarFocus(bar.rowKey)
}

function focusAdjacentBar(currentRowKey: string, delta: -1 | 1): void {
    const root = rootEl.value
    if (!root) {
        return
    }
    const barEls = Array.from(root.querySelectorAll<HTMLElement>('[data-tabula-gantt-bar]'))
    const idx = barEls.findIndex((el) => el.getAttribute('data-tabula-gantt-bar') === currentRowKey)
    if (idx === -1) {
        return
    }
    const target = barEls[idx + delta]
    target?.focus()
}

async function onBarKeydown(bar: PlacedGanttBar<TCells>, event: KeyboardEvent): Promise<void> {
    if (event.key === 'Escape' && pendingDrag) {
        event.preventDefault()
        cancelActiveDrag()
        return
    }

    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault()
        const clickEvent = new MouseEvent('click', { bubbles: true, cancelable: true })
        handleRowSurfaceClick({
            row: bar.row,
            event: clickEvent,
            table: props.table,
            schema: props.schema,
            onRowClick: (clickedRow, clickedEvent) => emit('row-click', clickedRow, clickedEvent),
            openDetailOnClick: true,
            ignoreInteractiveTargets: false,
        })
        return
    }

    if ((event.key === 'ArrowUp' || event.key === 'ArrowDown') && !event.altKey) {
        event.preventDefault()
        focusAdjacentBar(bar.rowKey, event.key === 'ArrowUp' ? -1 : 1)
        return
    }

    if (isRowLocked(bar.row)) {
        return
    }

    if (event.altKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
        if (!bar.canReassign) {
            return
        }
        event.preventDefault()
        const eligibleLanes = lanes.value.filter(
            (lane) => !lane.collapsed && (lane.key !== '' || allowUnassignedReassign.value),
        )
        const currentIdx = eligibleLanes.findIndex((lane) => lane.key === bar.laneKey)
        const nextIdx = currentIdx + (event.key === 'ArrowUp' ? -1 : 1)
        const targetLane = eligibleLanes[nextIdx]
        if (!targetLane || targetLane.key === bar.laneKey) {
            return
        }
        const unchangedDates = shiftSnappedRangeBySteps({
            action: 'reschedule',
            startMs: bar.startMs,
            endMs: bar.endMs,
            stepDelta: 0,
            snapUnit: snapUnit.value,
            isMilestone: bar.isMilestone,
        })
        await runBarKeyMutation(
            bar,
            'reassign',
            { resource: targetLane.key },
            unchangedDates,
            targetLane.key,
        )
        return
    }

    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        const isRtl = props.schema.dir === 'rtl'
        const stepDelta =
            event.key === 'ArrowLeft' ? (isRtl ? 1 : -1) : isRtl ? -1 : 1

        if (event.altKey && event.shiftKey) {
            if (!bar.canResize || bar.isMilestone) {
                return
            }
            event.preventDefault()
            const snapped = shiftSnappedRangeBySteps({
                action: 'resize',
                edge: 'start',
                startMs: bar.startMs,
                endMs: bar.endMs,
                stepDelta,
                snapUnit: snapUnit.value,
                isMilestone: bar.isMilestone,
            })
            if (snapped.startMs !== bar.startMs) {
                await runBarKeyMutation(
                    bar,
                    'resize',
                    {
                        start_date: snapped.startDate,
                        end_date: snapped.endDate,
                        edge: 'start',
                    },
                    snapped,
                    bar.laneKey,
                )
            }
            return
        }

        if (event.shiftKey) {
            if (!bar.canResize || bar.isMilestone) {
                return
            }
            event.preventDefault()
            const snapped = shiftSnappedRangeBySteps({
                action: 'resize',
                edge: 'end',
                startMs: bar.startMs,
                endMs: bar.endMs,
                stepDelta,
                snapUnit: snapUnit.value,
                isMilestone: bar.isMilestone,
            })
            if (snapped.endMs !== bar.endMs) {
                await runBarKeyMutation(
                    bar,
                    'resize',
                    {
                        start_date: snapped.startDate,
                        end_date: snapped.endDate,
                        edge: 'end',
                    },
                    snapped,
                    bar.laneKey,
                )
            }
            return
        }

        if (!event.altKey && !event.ctrlKey && !event.metaKey) {
            if (!bar.canReschedule) {
                return
            }
            event.preventDefault()
            const snapped = shiftSnappedRangeBySteps({
                action: 'reschedule',
                startMs: bar.startMs,
                endMs: bar.endMs,
                stepDelta,
                snapUnit: snapUnit.value,
                isMilestone: bar.isMilestone,
            })
            await runBarKeyMutation(
                bar,
                'reschedule',
                {
                    start_date: snapped.startDate,
                    end_date: snapped.endDate,
                },
                snapped,
                bar.laneKey,
            )
        }
    }
}

const dragPreviewLabel = computed<string | null>(() => {
    const drag = activeDrag.value
    if (!drag || !drag.activated) {
        return null
    }
    const base = `${drag.snapped.startDate} → ${drag.snapped.endDate}`
    if (drag.targetLaneKey !== drag.bar.laneKey) {
        const laneLabel =
            lanes.value.find((l) => l.key === drag.targetLaneKey)?.label ??
            translate(props.schema, plugin.t, 'gantt.unassigned')
        return `${base} · ${laneLabel}`
    }
    return base
})

const arrowMarkerId = computed<string>(
    () => `tabula-gantt-arrow-${props.schema.name.replace(/[^A-Za-z0-9_-]/g, '_')}`,
)
</script>

<template>
    <div
        ref="rootRef"
        data-tabula-view="gantt"
        :dir="resolveEffectiveDir(schema.dir)"
        :class="isMinimal ? 'space-y-2 bg-transparent p-1' : 'space-y-3 bg-tabula-surface p-4 sm:p-5'"
    >
        <p class="sr-only" role="status" aria-live="polite" data-tabula-gantt-live>
            {{ liveAnnouncement }}
        </p>

        <div
            data-tabula-gantt-header
            data-tabula-no-print
            class="flex flex-wrap items-center justify-between gap-2"
        >
            <div class="flex items-center gap-1.5">
                <button
                    type="button"
                    data-tabula-gantt-prev
                    :aria-label="translate(schema, plugin.t, 'pagination.previous')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="stepWindow(-1)"
                >
                    <component :is="prevIcon" class="h-4 w-4 rtl:rotate-180" />
                </button>
                <button
                    type="button"
                    data-tabula-gantt-today
                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="goToday"
                >
                    {{ translate(schema, plugin.t, 'pagination.today') }}
                </button>
                <button
                    type="button"
                    data-tabula-gantt-next
                    :aria-label="translate(schema, plugin.t, 'pagination.next')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="stepWindow(1)"
                >
                    <component :is="nextIcon" class="h-4 w-4 rtl:rotate-180" />
                </button>
                <h3 data-tabula-gantt-title class="ms-2 text-sm font-semibold text-tabula-text">
                    {{ windowTitle }}
                </h3>
            </div>

            <div
                role="group"
                aria-label="Gantt zoom level"
                class="inline-flex rounded-md border border-tabula-border bg-tabula-surface-subtle p-0.5"
            >
                <button
                    v-for="item in allowedPeriods"
                    :key="item.value"
                    type="button"
                    :data-tabula-gantt-period="item.value"
                    :aria-pressed="activePeriod === item.value"
                    class="min-h-7 rounded px-2.5 text-xs font-medium transition-colors"
                    :class="
                        activePeriod === item.value
                            ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectPeriod(item.value)"
                >
                    {{ translate(schema, plugin.t, item.i18nKey) }}
                </button>
            </div>
        </div>

        <div
            v-if="isCapped"
            role="status"
            data-tabula-gantt-capped-notice
            class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-200"
        >
            {{ translate(schema, plugin.t, 'gantt.capped_notice', { count: rows.length }) }}
        </div>

        <div
            v-if="actionError"
            role="alert"
            data-tabula-gantt-error
            class="flex items-center justify-between gap-3 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-200"
        >
            <span>{{ actionError }}</span>
            <button
                type="button"
                data-tabula-gantt-error-dismiss
                :aria-label="translate(schema, plugin.t, 'gantt.dismiss_error')"
                class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded hover:bg-rose-100 dark:hover:bg-rose-900/40"
                @click="actionError = null"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div
            v-if="lanes.length === 0"
            data-tabula-gantt-empty
            class="rounded-tabula border border-tabula-border py-12 text-center text-xs text-tabula-muted"
        >
            {{ translate(schema, plugin.t, 'gantt.no_tasks') }}
        </div>

        <div
            v-else
            ref="scrollContainerRef"
            data-tabula-gantt-scroll
            class="relative max-h-[70vh] overflow-auto rounded-tabula border border-tabula-border bg-tabula-surface print:max-h-none print:overflow-visible"
            @scroll="onScroll"
        >
            <div
                v-if="dragPreviewLabel"
                class="pointer-events-none sticky top-2 z-50 flex h-0 items-start justify-end overflow-visible pe-3"
            >
                <div
                    data-tabula-gantt-preview
                    class="rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-[11px] font-semibold text-tabula-text shadow-md"
                >
                    {{ dragPreviewLabel }}
                </div>
            </div>

            <!-- Sticky Top Header -->
            <div class="sticky top-0 z-30 flex w-max min-w-full border-b border-tabula-border bg-tabula-surface-subtle">
                <div
                    class="sticky start-0 z-40 flex w-52 shrink-0 items-center border-e border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-start text-xs font-semibold text-tabula-text sm:w-60"
                >
                    <span>Resources</span>
                </div>
                <div class="relative flex-1" :class="gridMinWidthClass">
                    <div class="relative h-6 border-b border-tabula-border/70">
                        <div
                            v-for="grp in axis.groups"
                            :key="grp.key"
                            class="absolute inset-y-0 flex items-center truncate border-e border-tabula-border/60 px-2 text-[11px] font-semibold text-tabula-muted"
                            :style="{
                                insetInlineStart: `${grp.leftPct}%`,
                                width: `${grp.widthPct}%`,
                            }"
                        >
                            {{ grp.label }}
                        </div>
                    </div>
                    <div class="relative h-7">
                        <div
                            v-for="tick in axis.ticks"
                            :key="tick.key"
                            class="absolute inset-y-0 flex flex-col items-center justify-center border-e border-tabula-border/50 px-0.5 text-[10px] tabular-nums"
                            :class="[
                                tick.isToday
                                    ? 'bg-tabula-accent/10 font-bold text-tabula-accent dark:text-indigo-300'
                                    : tick.isNonWorking
                                      ? 'bg-tabula-surface-subtle text-tabula-muted'
                                      : 'text-tabula-muted',
                            ]"
                            :style="{
                                insetInlineStart: `${tick.leftPct}%`,
                                width: `${tick.widthPct}%`,
                            }"
                        >
                            <span class="truncate">{{ tick.label }}</span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Virtualized Body Grid -->
            <div class="relative flex w-max min-w-full" :style="{ minHeight: `${virtualWindow.totalHeightPx}px` }">
                <!-- Sticky Resource Label Column -->
                <div
                    class="sticky start-0 z-20 w-52 shrink-0 border-e border-tabula-border bg-tabula-surface sm:w-60"
                >
                    <div
                        v-if="virtualWindow.offsetTopPx > 0"
                        aria-hidden="true"
                        :style="{ height: `${virtualWindow.offsetTopPx}px` }"
                    />

                    <div
                        v-for="lane in visibleLanes"
                        :key="lane.key || '__unassigned'"
                        :data-tabula-gantt-lane="lane.key"
                        class="flex items-center justify-between gap-2 border-b border-tabula-border px-3 py-1.5 text-start transition-colors"
                        :class="[
                            activeDrag?.activated && activeDrag.targetLaneKey === lane.key
                                ? 'bg-tabula-accent/10'
                                : 'bg-tabula-surface',
                        ]"
                        :style="{ height: `${lane.heightPx}px` }"
                    >
                        <div class="flex min-w-0 flex-1 items-center gap-2">
                            <button
                                v-if="collapsibleResources"
                                type="button"
                                :data-tabula-gantt-lane-toggle="lane.key"
                                :aria-expanded="!lane.collapsed"
                                :aria-controls="laneCanvasId(lane.key)"
                                :aria-label="
                                    translate(
                                        schema,
                                        plugin.t,
                                        lane.collapsed ? 'gantt.expand_lane' : 'gantt.collapse_lane',
                                        { resource: lane.label },
                                    )
                                "
                                class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="toggleLaneCollapsed(lane)"
                            >
                                <component
                                    :is="chevronDownIcon"
                                    class="h-3.5 w-3.5 transition-transform"
                                    :class="lane.collapsed ? '-rotate-90 rtl:rotate-90' : ''"
                                />
                            </button>

                            <img
                                v-if="sanitizeSafeUrl(lane.avatar)"
                                :src="sanitizeSafeUrl(lane.avatar)"
                                :alt="lane.label"
                                class="h-6 w-6 shrink-0 rounded-full object-cover"
                            />

                            <div class="min-w-0 flex-1">
                                <div class="truncate text-xs font-medium text-tabula-text">
                                    {{ lane.label }}
                                </div>
                                <div
                                    v-if="lane.group || lane.collapsed"
                                    class="truncate text-[10px] text-tabula-muted"
                                >
                                    {{ lane.group ? lane.group : `${lane.taskCount} tasks` }}
                                </div>
                            </div>
                        </div>

                        <span
                            v-if="getLaneOverloadBadge(lane.key)"
                            :data-tabula-gantt-lane-capacity="lane.key"
                            :data-tabula-overload="getLaneOverloadBadge(lane.key)!.status"
                            :title="getLaneOverloadBadge(lane.key)!.label"
                            class="inline-flex shrink-0 items-center rounded-full px-1.5 py-0.5 text-[10px] font-semibold ring-1 ring-inset"
                            :class="getLaneOverloadBadge(lane.key)!.className"
                        >
                            {{ getLaneOverloadBadge(lane.key)!.pct }}%
                        </span>
                    </div>

                    <div
                        v-if="virtualWindow.offsetBottomPx > 0"
                        aria-hidden="true"
                        :style="{ height: `${virtualWindow.offsetBottomPx}px` }"
                    />
                </div>

                <!-- Timeline Canvas -->
                <div
                    ref="timelineCanvasRef"
                    data-tabula-gantt-canvas
                    class="relative isolate z-0 flex-1"
                    :class="gridMinWidthClass"
                    :style="{ height: `${virtualWindow.totalHeightPx}px` }"
                >
                    <!-- Vertical Tick Gridlines -->
                    <div class="pointer-events-none absolute inset-0">
                        <div
                            v-for="tick in axis.ticks"
                            :key="tick.key"
                            class="absolute inset-y-0 border-e border-tabula-border/40"
                            :class="tick.isNonWorking ? 'bg-tabula-surface-subtle/50' : ''"
                            :style="{
                                insetInlineStart: `${tick.leftPct}%`,
                                width: `${tick.widthPct}%`,
                            }"
                        />
                    </div>

                    <!-- Today Marker Line -->
                    <div
                        v-if="showTodayLine && axis.todayPct !== null"
                        data-tabula-gantt-today-line
                        aria-hidden="true"
                        class="pointer-events-none absolute inset-y-0 z-10 w-0.5 bg-tabula-accent/70"
                        :style="{ insetInlineStart: `${axis.todayPct}%` }"
                    />

                    <!-- Cycle-Safe SVG Dependency Connectors -->
                    <svg
                        v-if="hasDependencies && dependencyEdges.length > 0"
                        data-tabula-gantt-dependencies
                        aria-hidden="true"
                        class="pointer-events-none absolute inset-0 z-10 h-full w-full overflow-visible"
                        :viewBox="`0 0 ${canvasWidthPx} ${Math.max(1, virtualWindow.totalHeightPx)}`"
                        preserveAspectRatio="none"
                    >
                        <defs>
                            <marker
                                :id="arrowMarkerId"
                                viewBox="0 0 8 8"
                                refX="7"
                                refY="4"
                                markerWidth="6"
                                markerHeight="6"
                                orient="auto-start-reverse"
                            >
                                <path d="M 0 1 L 7 4 L 0 7 z" class="fill-tabula-muted/80" />
                            </marker>
                            <marker
                                :id="`${arrowMarkerId}-cyclic`"
                                viewBox="0 0 8 8"
                                refX="7"
                                refY="4"
                                markerWidth="6"
                                markerHeight="6"
                                orient="auto-start-reverse"
                            >
                                <path d="M 0 1 L 7 4 L 0 7 z" class="fill-tabula-danger" />
                            </marker>
                        </defs>
                        <path
                            v-for="edge in dependencyEdges"
                            :key="edge.id"
                            :data-tabula-gantt-edge="edge.id"
                            :data-tabula-cyclic="edge.isCyclic ? 'true' : undefined"
                            :d="edge.path"
                            fill="none"
                            stroke-width="1.5"
                            :stroke-dasharray="edge.isCyclic ? '4 3' : undefined"
                            :class="edge.isCyclic ? 'stroke-tabula-danger' : 'stroke-tabula-muted/70'"
                            :marker-end="
                                edge.isCyclic
                                    ? `url(#${arrowMarkerId}-cyclic)`
                                    : `url(#${arrowMarkerId})`
                            "
                        >
                            <title v-if="edge.isCyclic">Cyclic dependency</title>
                        </path>
                    </svg>

                    <!-- Virtualized Lane Track Bands -->
                    <div
                        v-if="virtualWindow.offsetTopPx > 0"
                        aria-hidden="true"
                        :style="{ height: `${virtualWindow.offsetTopPx}px` }"
                    />

                    <div
                        v-for="lane in visibleLanes"
                        :id="laneCanvasId(lane.key)"
                        :key="lane.key || '__unassigned'"
                        :data-tabula-gantt-lane-track="lane.key"
                        class="relative border-b border-tabula-border"
                        :class="
                            activeDrag?.activated && activeDrag.targetLaneKey === lane.key
                                ? 'bg-tabula-accent/5'
                                : ''
                        "
                        :style="{ height: `${lane.heightPx}px` }"
                    >
                        <template v-if="!lane.collapsed">
                            <!-- Bars and Milestones -->
                            <template v-for="bar in lane.bars" :key="bar.rowKey">
                                <!-- Milestone Diamond -->
                                <div
                                    v-if="bar.isMilestone"
                                    role="button"
                                    tabindex="0"
                                    aria-roledescription="Gantt task bar"
                                    :aria-disabled="isRowLocked(bar.row) ? 'true' : undefined"
                                    :aria-label="formatBarAriaLabel(bar, lane.label)"
                                    :data-tabula-gantt-bar="bar.rowKey"
                                    :data-tabula-gantt-milestone="bar.rowKey"
                                    :data-tabula-row="bar.rowKey"
                                    :title="`${bar.title} (${bar.startLabel})`"
                                    class="absolute z-20 flex h-6 w-6 -translate-x-1/2 scroll-mt-16 scroll-mb-4 scroll-ms-52 sm:scroll-ms-60 items-center justify-center focus-visible:outline-2 focus-visible:outline-tabula-accent rtl:translate-x-1/2"
                                    :class="
                                        isRowLocked(bar.row)
                                            ? 'cursor-not-allowed opacity-75'
                                            : bar.canReschedule || bar.canReassign
                                              ? 'cursor-grab active:cursor-grabbing'
                                              : 'cursor-pointer'
                                    "
                                    :style="{
                                        insetInlineStart: `${getBarLeftPct(bar)}%`,
                                        top: `${bar.topY - lane.topPx + 6}px`,
                                    }"
                                    @pointerdown="onBarPointerDown(bar, $event)"
                                    @click="onBarClick(bar, $event)"
                                    @keydown="onBarKeydown(bar, $event)"
                                >
                                    <span
                                        class="block h-3.5 w-3.5 rotate-45 rounded-2xs border border-tabula-surface shadow-xs"
                                        :class="TIMELINE_BAR_TONE_CLASSES[bar.tone]"
                                    />
                                </div>

                                <!-- Standard Task Bar -->
                                <div
                                    v-else
                                    role="button"
                                    tabindex="0"
                                    aria-roledescription="Gantt task bar"
                                    :aria-disabled="isRowLocked(bar.row) ? 'true' : undefined"
                                    :aria-label="formatBarAriaLabel(bar, lane.label)"
                                    :data-tabula-gantt-bar="bar.rowKey"
                                    :data-tabula-row="bar.rowKey"
                                    :title="
                                        bar.subtitle
                                            ? `${bar.title} · ${bar.subtitle} (${bar.startLabel} → ${bar.endLabel})`
                                            : `${bar.title} (${bar.startLabel} → ${bar.endLabel})`
                                    "
                                    class="group absolute z-20 flex h-7 scroll-mt-16 scroll-mb-4 scroll-ms-52 sm:scroll-ms-60 items-center overflow-hidden rounded-md px-2 text-[11px] font-medium shadow-2xs ring-1 ring-inset ring-black/10 select-none focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-tabula-accent dark:ring-white/25"
                                    :class="[
                                        GANTT_BAR_TONE_CLASSES[bar.tone],
                                        bar.clippedStart ? 'rounded-s-none border-s-2 border-dashed border-white/80' : '',
                                        bar.clippedEnd ? 'rounded-e-none border-e-2 border-dashed border-white/80' : '',
                                        isRowLocked(bar.row)
                                            ? 'cursor-not-allowed opacity-75'
                                            : bar.canReschedule || bar.canReassign
                                              ? 'cursor-grab active:cursor-grabbing'
                                              : 'cursor-pointer',
                                    ]"
                                    :style="{
                                        insetInlineStart: `${getBarLeftPct(bar)}%`,
                                        width: `${getBarWidthPct(bar)}%`,
                                        top: `${bar.topY - lane.topPx + 4}px`,
                                    }"
                                    @pointerdown="onBarPointerDown(bar, $event)"
                                    @click="onBarClick(bar, $event)"
                                    @keydown="onBarKeydown(bar, $event)"
                                >
                                    <!-- Progress Fill -->
                                    <span
                                        v-if="bar.progress !== null"
                                        :data-tabula-gantt-progress="bar.rowKey"
                                        aria-hidden="true"
                                        class="pointer-events-none absolute inset-y-0 start-0 bg-black/20"
                                        :style="{ width: `${bar.progress}%` }"
                                    />

                                    <!-- Logical-Start Resize Handle -->
                                    <span
                                        v-if="bar.canResize && !isRowLocked(bar.row)"
                                        data-tabula-gantt-resize="start"
                                        aria-hidden="true"
                                        class="absolute inset-y-0 start-0 z-10 w-1.5 cursor-ew-resize opacity-0 transition-opacity group-hover:bg-white/40 group-hover:opacity-100"
                                        @pointerdown="onHandlePointerDown(bar, 'start', $event)"
                                    />

                                    <span class="relative z-10 flex min-w-0 flex-1 items-center gap-1">
                                        <component
                                            :is="lockIcon"
                                            v-if="isRowLocked(bar.row)"
                                            class="h-3 w-3 shrink-0"
                                        />
                                        <span class="truncate">{{ bar.title }}</span>
                                    </span>

                                    <!-- Logical-End Resize Handle -->
                                    <span
                                        v-if="bar.canResize && !isRowLocked(bar.row)"
                                        data-tabula-gantt-resize="end"
                                        aria-hidden="true"
                                        class="absolute inset-y-0 end-0 z-10 w-1.5 cursor-ew-resize opacity-0 transition-opacity group-hover:bg-white/40 group-hover:opacity-100"
                                        @pointerdown="onHandlePointerDown(bar, 'end', $event)"
                                    />
                                </div>
                            </template>

                            <!-- Optional Capacity Heatmap Strip -->
                            <div
                                v-if="capacityConfig && getLaneCapacityCells(lane.key).length > 0"
                                class="pointer-events-none absolute inset-x-0 bottom-0 h-5 border-t border-tabula-border/50"
                            >
                                <div
                                    v-for="cell in getLaneCapacityCells(lane.key)"
                                    :key="cell.tickKey"
                                    :data-tabula-gantt-capacity-cell="`${lane.key}:${cell.tickKey}`"
                                    :data-tabula-overload="
                                        cell.status !== 'ok' ? cell.status : undefined
                                    "
                                    class="absolute inset-y-0 flex items-center justify-center border-e border-tabula-border/30 text-[9px] font-medium tabular-nums"
                                    :class="
                                        cell.status === 'danger'
                                            ? 'bg-rose-500/20 text-rose-800 dark:text-rose-200'
                                            : cell.status === 'warning'
                                              ? 'bg-amber-500/20 text-amber-800 dark:text-amber-200'
                                              : 'text-tabula-muted'
                                    "
                                    :style="{
                                        insetInlineStart: `${cell.leftPct}%`,
                                        width: `${cell.widthPct}%`,
                                    }"
                                >
                                    <span v-if="cell.allocated > 0">
                                        {{ Math.round(cell.allocated * 10) / 10
                                        }}{{ capacityConfig.unit }}
                                    </span>
                                </div>
                            </div>
                        </template>
                    </div>

                    <div
                        v-if="virtualWindow.offsetBottomPx > 0"
                        aria-hidden="true"
                        :style="{ height: `${virtualWindow.offsetBottomPx}px` }"
                    />
                </div>
            </div>
        </div>
    </div>
</template>
