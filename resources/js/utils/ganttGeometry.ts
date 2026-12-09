import {
    formatUtcIsoDate,
    getCachedDateFormatter,
    parseRowTimestamp,
    parseUtcIsoDate,
    toIsoDateString,
} from '../formatters'
import type {
    ColumnSchema,
    DatePeriod,
    GanttCapacityConfigSchema,
    GanttSnapUnit,
    GanttViewModeProps,
    SemanticTone,
} from '../types/schema'
import type { GanttRowMeta, TableRow } from '../types/wire'
import { isSemanticTone } from './styles'
import { resolveTitleColumn } from './viewColumns'

export const MS_PER_HOUR = 3_600_000
export const MS_PER_DAY = 86_400_000

const DEFAULT_WORKING_DAYS: readonly number[] = [1, 2, 3, 4, 5]
const ALL_WEEK_DAYS: readonly number[] = [1, 2, 3, 4, 5, 6, 7]

export interface GanttTimeScaleGroup {
    key: string
    label: string
    spanTicks: number
    startMs: number
    endMs: number
    leftPct: number
    widthPct: number
}

export interface GanttTimeScaleTick {
    key: string
    label: string
    subLabel?: string | undefined
    startMs: number
    endMs: number
    leftPct: number
    widthPct: number
    isNonWorking: boolean
    isToday: boolean
    isoDate: string
    calendarDays: number
    workingDaysCount: number
}

export interface GanttTimeScaleAxis {
    period: DatePeriod
    windowStartIso: string
    windowEndIso: string
    windowStartMs: number
    windowEndMs: number
    totalDurationMs: number
    groups: readonly GanttTimeScaleGroup[]
    ticks: readonly GanttTimeScaleTick[]
    todayPct: number | null
}

export interface BuildTimeScaleAxisOptions {
    windowStartIso: string
    windowEndIso: string
    period: DatePeriod
    timezone?: string | undefined
    locale?: string | undefined
    workingDays?: readonly number[] | null | undefined
    todayIso?: string | null | undefined
}

export interface PlacedGanttBar<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    row: TableRow<TCells>
    rowKey: string
    laneKey: string
    trackIndex: number
    startMs: number
    endMs: number
    effectiveEndMs: number
    leftPct: number
    widthPct: number
    clippedStart: boolean
    clippedEnd: boolean
    isMilestone: boolean
    progress: number | null
    effort: number | null
    dependsOn: readonly string[]
    tone: SemanticTone
    title: string
    subtitle: string | null
    startLabel: string
    endLabel: string
    canReschedule: boolean
    canResize: boolean
    canReassign: boolean
    topY: number
    centerY: number
}

export interface GanttLaneLayout<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    key: string
    label: string
    capacity: number | null
    tone: SemanticTone | null
    avatar: string | null
    group: string | null
    isUnassigned: boolean
    collapsed: boolean
    trackCount: number
    taskCount: number
    topPx: number
    heightPx: number
    bars: readonly PlacedGanttBar<TCells>[]
}

export interface BuildGanttLanesOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    rows: readonly TableRow<TCells>[]
    axis: GanttTimeScaleAxis
    viewProps: GanttViewModeProps
    columns?: readonly ColumnSchema[] | undefined
    collapsedKeys?: ReadonlySet<string> | undefined
    snapUnit?: GanttSnapUnit | undefined
    lanePaddingPx?: number | undefined
    trackHeightPx?: number | undefined
    collapsedLaneHeightPx?: number | undefined
    minLaneHeightPx?: number | undefined
    capacityStripHeightPx?: number | undefined
}

export interface GanttDependencyEdge {
    id: string
    predKey: string
    succKey: string
    isCyclic: boolean
    path: string
    predX: number
    predY: number
    succX: number
    succY: number
}

export interface BuildDependencyEdgesOptions {
    containerWidthPx: number
    dir?: 'ltr' | 'rtl' | undefined
    visibleTopPx?: number | undefined
    visibleBottomPx?: number | undefined
}

export type GanttCapacityStatus = 'ok' | 'warning' | 'danger'

export interface GanttCapacityCell {
    tickKey: string
    leftPct: number
    widthPct: number
    allocated: number
    capacity: number
    ratio: number
    pct: number
    status: GanttCapacityStatus
}

export interface GanttLaneCapacitySummary {
    laneKey: string
    cells: readonly GanttCapacityCell[]
    peakRatio: number
    peakPct: number
    status: GanttCapacityStatus
}

export interface SnapRangeInput {
    action: 'reschedule' | 'resize'
    edge?: 'start' | 'end' | undefined
    startMs: number
    endMs: number
    dxPx: number
    gridWidthPx: number
    windowDurationMs: number
    snapUnit: GanttSnapUnit
    dir?: 'ltr' | 'rtl' | undefined
    isMilestone?: boolean | undefined
}

export interface ShiftRangeStepsInput {
    action: 'reschedule' | 'resize'
    edge?: 'start' | 'end' | undefined
    startMs: number
    endMs: number
    stepDelta: number
    snapUnit: GanttSnapUnit
    isMilestone?: boolean | undefined
}

export interface SnappedRangeResult {
    startMs: number
    endMs: number
    startDate: string
    endDate: string
    stepDelta: number
}

export interface VirtualLaneWindow {
    virtualized: boolean
    startIndex: number
    endIndex: number
    offsetTopPx: number
    offsetBottomPx: number
    totalHeightPx: number
}

function normalizeWorkingDaysSet(workingDays?: readonly number[] | null): Set<number> {
    if (workingDays === null) {
        return new Set(ALL_WEEK_DAYS)
    }
    if (workingDays === undefined) {
        return new Set(DEFAULT_WORKING_DAYS)
    }
    return new Set(workingDays)
}

function isoWeekdayFromUtcMs(ms: number): number {
    const day = new Date(ms).getUTCDay()
    return day === 0 ? 7 : day
}

function startOfUtcDayMs(ms: number): number {
    const d = new Date(ms)
    return Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate())
}

function getUtcIsoWeek(date: Date): { year: number; week: number } {
    const d = new Date(Date.UTC(date.getUTCFullYear(), date.getUTCMonth(), date.getUTCDate()))
    const dayNum = d.getUTCDay() || 7
    d.setUTCDate(d.getUTCDate() + 4 - dayNum)
    const yearStart = new Date(Date.UTC(d.getUTCFullYear(), 0, 1))
    const week = Math.ceil(((d.getTime() - yearStart.getTime()) / MS_PER_DAY + 1) / 7)
    return { year: d.getUTCFullYear(), week }
}

function shiftUtcCalendarDays(ms: number, days: number): number {
    const d = new Date(ms)
    const dayStart = Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate())
    const timeOfDay = ms - dayStart
    return Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate() + days) + timeOfDay
}

function formatAxisDate(ms: number, snapUnit: GanttSnapUnit): string {
    const date = new Date(ms)
    if (snapUnit === 'hour') {
        return date.toISOString().replace(/\.\d{3}Z$/, 'Z')
    }
    return formatUtcIsoDate(date)
}

/**
 * Builds the 2-tier time-scale header (groups + leaf ticks) and UTC epoch bounds for a Gantt window.
 */
export function buildTimeScaleAxis(options: BuildTimeScaleAxisOptions): GanttTimeScaleAxis {
    const locale = options.locale || 'en'
    const workingDaysSet = normalizeWorkingDaysSet(options.workingDays)

    const startDate = parseUtcIsoDate(options.windowStartIso)
    const endDate = parseUtcIsoDate(options.windowEndIso)
    const windowStartIso = formatUtcIsoDate(startDate)
    const windowEndIso = formatUtcIsoDate(endDate)

    const windowStartMs = startDate.getTime()
    const windowEndMs = Math.max(windowStartMs + MS_PER_DAY, endDate.getTime() + MS_PER_DAY)
    const totalDurationMs = windowEndMs - windowStartMs

    const todayDayIso = toIsoDateString(options.todayIso)
    let todayPct: number | null = null
    if (todayDayIso) {
        if (options.period === 'day' && options.todayIso && options.todayIso.includes('T')) {
            const exactMs = parseRowTimestamp(options.todayIso)
            if (exactMs !== null && exactMs >= windowStartMs && exactMs <= windowEndMs) {
                todayPct = ((exactMs - windowStartMs) / totalDurationMs) * 100
            }
        } else {
            const todayStartMs = parseUtcIsoDate(todayDayIso).getTime()
            if (todayStartMs >= windowStartMs && todayStartMs < windowEndMs) {
                const centerMs = todayStartMs + MS_PER_DAY / 2
                todayPct = ((centerMs - windowStartMs) / totalDurationMs) * 100
            }
        }
    }

    const ticks: GanttTimeScaleTick[] = []
    const groups: GanttTimeScaleGroup[] = []

    if (options.period === 'day') {
        const isNonWorking = !workingDaysSet.has(isoWeekdayFromUtcMs(windowStartMs))
        const dayTitle = getCachedDateFormatter(
            locale,
            () => ({
                weekday: 'short',
                month: 'short',
                day: 'numeric',
                year: 'numeric',
                timeZone: 'UTC',
            }),
            `${locale}|gantt:dayGroup|UTC`,
        ).format(startDate)

        for (let hour = 0; hour < 24; hour++) {
            const tickStartMs = windowStartMs + hour * MS_PER_HOUR
            const tickEndMs = tickStartMs + MS_PER_HOUR
            const hourStr = String(hour).padStart(2, '0')
            ticks.push({
                key: `${windowStartIso}T${hourStr}`,
                label: `${hourStr}:00`,
                startMs: tickStartMs,
                endMs: tickEndMs,
                leftPct: (hour / 24) * 100,
                widthPct: 100 / 24,
                isNonWorking,
                isToday: todayDayIso === windowStartIso,
                isoDate: windowStartIso,
                calendarDays: 1 / 24,
                workingDaysCount: isNonWorking ? 0 : 1 / 24,
            })
        }

        groups.push({
            key: windowStartIso,
            label: dayTitle,
            spanTicks: 24,
            startMs: windowStartMs,
            endMs: windowEndMs,
            leftPct: 0,
            widthPct: 100,
        })

        return {
            period: options.period,
            windowStartIso,
            windowEndIso,
            windowStartMs,
            windowEndMs,
            totalDurationMs,
            groups,
            ticks,
            todayPct,
        }
    }

    if (options.period === 'quarter') {
        const shortDayFmt = getCachedDateFormatter(
            locale,
            () => ({ month: 'short', day: 'numeric', timeZone: 'UTC' }),
            `${locale}|gantt:md|UTC`,
        )
        const monthYearFmt = getCachedDateFormatter(
            locale,
            () => ({ month: 'long', year: 'numeric', timeZone: 'UTC' }),
            `${locale}|gantt:my|UTC`,
        )

        let cursorMs = windowStartMs
        let safety = 0
        while (cursorMs < windowEndMs && safety < 60) {
            safety++
            const bucketEndMs = Math.min(windowEndMs, shiftUtcCalendarDays(cursorMs, 7))
            const bucketDays = Math.max(1, Math.round((bucketEndMs - cursorMs) / MS_PER_DAY))
            let workingCount = 0
            for (let d = 0; d < bucketDays; d++) {
                const dayMs = shiftUtcCalendarDays(cursorMs, d)
                if (workingDaysSet.has(isoWeekdayFromUtcMs(dayMs))) {
                    workingCount++
                }
            }
            const bucketStartIso = formatUtcIsoDate(new Date(cursorMs))
            const bucketEndIso = formatUtcIsoDate(new Date(bucketEndMs - MS_PER_DAY))
            const isoWeek = getUtcIsoWeek(new Date(cursorMs))
            const todayMs = todayDayIso ? parseUtcIsoDate(todayDayIso).getTime() : null

            ticks.push({
                key: `${bucketStartIso}..${bucketEndIso}`,
                label: shortDayFmt.format(new Date(cursorMs)),
                subLabel: `W${isoWeek.week}`,
                startMs: cursorMs,
                endMs: bucketEndMs,
                leftPct: ((cursorMs - windowStartMs) / totalDurationMs) * 100,
                widthPct: ((bucketEndMs - cursorMs) / totalDurationMs) * 100,
                isNonWorking: workingCount === 0,
                isToday: todayMs !== null && todayMs >= cursorMs && todayMs < bucketEndMs,
                isoDate: bucketStartIso,
                calendarDays: bucketDays,
                workingDaysCount: workingCount,
            })

            cursorMs = bucketEndMs
        }

        let monthCursor = new Date(Date.UTC(startDate.getUTCFullYear(), startDate.getUTCMonth(), 1))
        let monthSafety = 0
        while (monthCursor.getTime() < windowEndMs && monthSafety < 24) {
            monthSafety++
            const monthStartMs = monthCursor.getTime()
            const nextMonth = new Date(
                Date.UTC(monthCursor.getUTCFullYear(), monthCursor.getUTCMonth() + 1, 1),
            )
            const monthEndMs = nextMonth.getTime()
            const clampedStart = Math.max(windowStartMs, monthStartMs)
            const clampedEnd = Math.min(windowEndMs, monthEndMs)
            if (clampedEnd > clampedStart) {
                const key = `${monthCursor.getUTCFullYear()}-${String(monthCursor.getUTCMonth() + 1).padStart(2, '0')}`
                const spanTicks = ticks.filter(
                    (t) => t.startMs < clampedEnd && t.endMs > clampedStart,
                ).length
                groups.push({
                    key,
                    label: monthYearFmt.format(monthCursor),
                    spanTicks,
                    startMs: clampedStart,
                    endMs: clampedEnd,
                    leftPct: ((clampedStart - windowStartMs) / totalDurationMs) * 100,
                    widthPct: ((clampedEnd - clampedStart) / totalDurationMs) * 100,
                })
            }
            monthCursor = nextMonth
        }

        return {
            period: options.period,
            windowStartIso,
            windowEndIso,
            windowStartMs,
            windowEndMs,
            totalDurationMs,
            groups,
            ticks,
            todayPct,
        }
    }

    // 'week' or 'month'
    const weekdayShortFmt = getCachedDateFormatter(
        locale,
        () => ({ weekday: 'short', timeZone: 'UTC' }),
        `${locale}|gantt:wd|UTC`,
    )
    const monthYearFmt = getCachedDateFormatter(
        locale,
        () => ({ month: 'long', year: 'numeric', timeZone: 'UTC' }),
        `${locale}|gantt:my|UTC`,
    )

    const startYear = startDate.getUTCFullYear()
    const startMonth = startDate.getUTCMonth()
    const startDay = startDate.getUTCDate()

    let dayOffset = 0
    while (dayOffset < 400) {
        const dayDate = new Date(Date.UTC(startYear, startMonth, startDay + dayOffset))
        const dayStartMs = dayDate.getTime()
        if (dayStartMs >= windowEndMs) {
            break
        }
        const dayEndMs = dayStartMs + MS_PER_DAY
        const isoDate = formatUtcIsoDate(dayDate)
        const isNonWorking = !workingDaysSet.has(isoWeekdayFromUtcMs(dayStartMs))
        const weekdayLabel = weekdayShortFmt.format(dayDate)
        const dayNum = String(dayDate.getUTCDate())

        ticks.push({
            key: isoDate,
            label: options.period === 'week' ? `${weekdayLabel} ${dayNum}` : dayNum,
            subLabel: weekdayLabel,
            startMs: dayStartMs,
            endMs: dayEndMs,
            leftPct: ((dayStartMs - windowStartMs) / totalDurationMs) * 100,
            widthPct: ((dayEndMs - dayStartMs) / totalDurationMs) * 100,
            isNonWorking,
            isToday: todayDayIso === isoDate,
            isoDate,
            calendarDays: 1,
            workingDaysCount: isNonWorking ? 0 : 1,
        })

        let groupKey: string
        let groupLabel: string
        if (options.period === 'week') {
            groupKey = `${dayDate.getUTCFullYear()}-${String(dayDate.getUTCMonth() + 1).padStart(2, '0')}`
            groupLabel = monthYearFmt.format(dayDate)
        } else {
            const isoWeek = getUtcIsoWeek(dayDate)
            groupKey = `${isoWeek.year}-W${String(isoWeek.week).padStart(2, '0')}`
            groupLabel = `W${isoWeek.week}`
        }

        const lastGroup = groups[groups.length - 1]
        if (lastGroup && lastGroup.key === groupKey) {
            lastGroup.spanTicks += 1
            lastGroup.endMs = dayEndMs
            lastGroup.widthPct = ((dayEndMs - lastGroup.startMs) / totalDurationMs) * 100
        } else {
            groups.push({
                key: groupKey,
                label: groupLabel,
                spanTicks: 1,
                startMs: dayStartMs,
                endMs: dayEndMs,
                leftPct: ((dayStartMs - windowStartMs) / totalDurationMs) * 100,
                widthPct: ((dayEndMs - dayStartMs) / totalDurationMs) * 100,
            })
        }

        dayOffset++
    }

    return {
        period: options.period,
        windowStartIso,
        windowEndIso,
        windowStartMs,
        windowEndMs,
        totalDurationMs,
        groups,
        ticks,
        todayPct,
    }
}

function resolveGanttRowMeta(row: TableRow): Partial<GanttRowMeta> {
    const raw = row.meta?.['gantt']
    if (raw !== null && typeof raw === 'object' && !Array.isArray(raw)) {
        return raw as Partial<GanttRowMeta>
    }
    return {}
}

function resolveRowResourceKey<TCells extends Record<string, unknown>>(
    row: TableRow<TCells>,
    ganttMeta: Partial<GanttRowMeta>,
    resourceColumn?: string | null,
): string {
    if (typeof ganttMeta.resource_key === 'string') {
        return ganttMeta.resource_key
    }
    if (resourceColumn) {
        const val = row.cells[resourceColumn]
        if (val !== null && val !== undefined) {
            return String(val)
        }
    }
    return ''
}

function resolveRowTone<TCells extends Record<string, unknown>>(
    row: TableRow<TCells>,
    toneColumn?: string | null,
): SemanticTone {
    if (toneColumn) {
        const cellTone = row.cells[toneColumn]
        if (isSemanticTone(cellTone)) {
            return cellTone
        }
    }
    if (isSemanticTone(row._tone)) {
        return row._tone
    }
    return 'neutral'
}

function resolveRowProgress<TCells extends Record<string, unknown>>(
    row: TableRow<TCells>,
    ganttMeta: Partial<GanttRowMeta>,
    progressColumn?: string | null,
): number | null {
    const raw =
        typeof ganttMeta.progress === 'number'
            ? ganttMeta.progress
            : progressColumn
              ? row.cells[progressColumn]
              : null
    if (raw === null || raw === undefined || raw === '') {
        return null
    }
    const num = typeof raw === 'number' ? raw : Number(raw)
    if (!Number.isFinite(num)) {
        return null
    }
    return Math.max(0, Math.min(100, num))
}

function resolveRowEffort<TCells extends Record<string, unknown>>(
    row: TableRow<TCells>,
    ganttMeta: Partial<GanttRowMeta>,
    effortColumn?: string | null,
): number | null {
    const raw =
        typeof ganttMeta.effort === 'number'
            ? ganttMeta.effort
            : effortColumn
              ? row.cells[effortColumn]
              : null
    if (raw === null || raw === undefined || raw === '') {
        return null
    }
    const num = typeof raw === 'number' ? raw : Number(raw)
    return Number.isFinite(num) ? num : null
}

/**
 * Groups rows into resource lanes, sorts bars deterministically, packs overlapping sub-tracks greedily,
 * and computes horizontal percentages + cumulative vertical lane coordinates.
 */
export function buildGanttLanes<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: BuildGanttLanesOptions<TCells>): GanttLaneLayout<TCells>[] {
    const { rows, axis, viewProps } = options
    const snapUnit = options.snapUnit ?? viewProps.snap_unit ?? 'day'
    const lanePaddingPx = options.lanePaddingPx ?? 8
    const trackHeightPx = options.trackHeightPx ?? 36
    const collapsedLaneHeightPx = options.collapsedLaneHeightPx ?? 40
    const minLaneHeightPx = options.minLaneHeightPx ?? 44
    const capacityStripHeightPx =
        options.capacityStripHeightPx ?? (viewProps.capacity?.enabled ? 20 : 0)

    const unassignedLabel = viewProps.unassigned_label || 'Unassigned'
    const startCol = viewProps.start_date_column
    const endCol = viewProps.end_date_column ?? null
    const titleCol = viewProps.title_column
        ? viewProps.title_column
        : options.columns
          ? resolveTitleColumn(options.columns, {
                excludedKeys: [
                    startCol,
                    endCol,
                    viewProps.resource_column,
                    viewProps.progress_column,
                ],
            })?.key ?? null
          : null

    interface LaneAccumulator {
        key: string
        label: string
        capacity: number | null
        tone: SemanticTone | null
        avatar: string | null
        group: string | null
        isUnassigned: boolean
        rawBars: Array<{
            row: TableRow<TCells>
            ganttMeta: Partial<GanttRowMeta>
            startMs: number
            endMs: number
            effectiveEndMs: number
            isMilestone: boolean
        }>
    }

    const laneMap = new Map<string, LaneAccumulator>()

    if (Array.isArray(viewProps.resources)) {
        for (const spec of viewProps.resources) {
            if (!laneMap.has(spec.key)) {
                laneMap.set(spec.key, {
                    key: spec.key,
                    label: spec.label,
                    capacity: spec.capacity ?? null,
                    tone: spec.tone ?? null,
                    avatar: spec.avatar ?? null,
                    group: spec.group ?? null,
                    isUnassigned: spec.key === '',
                    rawBars: [],
                })
            }
        }
    }

    const unassignedAccumulator: LaneAccumulator = {
        key: '',
        label: unassignedLabel,
        capacity: null,
        tone: null,
        avatar: null,
        group: null,
        isUnassigned: true,
        rawBars: [],
    }
    let hasUnassignedRows = false

    for (const row of rows) {
        const ganttMeta = resolveGanttRowMeta(row)
        const startMs = parseRowTimestamp(row.cells[startCol])
        if (startMs === null) {
            continue
        }

        const isMilestone = Boolean(ganttMeta.is_milestone)
        const rawEnd = endCol ? row.cells[endCol] : null
        const parsedEnd =
            rawEnd !== null && rawEnd !== undefined && rawEnd !== ''
                ? parseRowTimestamp(rawEnd)
                : null

        const endMs = isMilestone
            ? startMs
            : parsedEnd !== null
              ? Math.max(startMs, parsedEnd)
              : startMs
        const effectiveEndMs = isMilestone
            ? startMs
            : endMs > startMs
              ? endMs
              : startMs + (snapUnit === 'hour' ? MS_PER_HOUR : MS_PER_DAY)

        const isVisible = isMilestone
            ? startMs >= axis.windowStartMs && startMs < axis.windowEndMs
            : effectiveEndMs > axis.windowStartMs && startMs < axis.windowEndMs
        if (!isVisible) {
            continue
        }

        const resKey = resolveRowResourceKey(row, ganttMeta, viewProps.resource_column)
        const resLabel =
            typeof ganttMeta.resource_label === 'string' && ganttMeta.resource_label !== ''
                ? ganttMeta.resource_label
                : resKey === ''
                  ? unassignedLabel
                  : resKey

        let bucket: LaneAccumulator
        if (resKey === '') {
            hasUnassignedRows = true
            bucket = laneMap.get('') ?? unassignedAccumulator
        } else {
            const existing = laneMap.get(resKey)
            if (existing) {
                bucket = existing
            } else {
                bucket = {
                    key: resKey,
                    label: resLabel,
                    capacity: null,
                    tone: null,
                    avatar: null,
                    group: null,
                    isUnassigned: false,
                    rawBars: [],
                }
                laneMap.set(resKey, bucket)
            }
        }

        bucket.rawBars.push({
            row,
            ganttMeta,
            startMs,
            endMs,
            effectiveEndMs,
            isMilestone,
        })
    }

    if (!laneMap.has('') && (hasUnassignedRows || viewProps.allow_unassigned_reassign)) {
        laneMap.set('', unassignedAccumulator)
    }

    const result: GanttLaneLayout<TCells>[] = []
    let currentTopPx = 0
    const effortColumn = viewProps.capacity?.effort_column ?? null

    for (const lane of laneMap.values()) {
        const collapsed = options.collapsedKeys?.has(lane.key) ?? false
        const taskCount = lane.rawBars.length

        if (collapsed) {
            result.push({
                key: lane.key,
                label: lane.label,
                capacity: lane.capacity,
                tone: lane.tone,
                avatar: lane.avatar,
                group: lane.group,
                isUnassigned: lane.isUnassigned,
                collapsed: true,
                trackCount: 0,
                taskCount,
                topPx: currentTopPx,
                heightPx: collapsedLaneHeightPx,
                bars: [],
            })
            currentTopPx += collapsedLaneHeightPx
            continue
        }

        const sorted = [...lane.rawBars].sort((a, b) => {
            if (a.startMs !== b.startMs) {
                return a.startMs - b.startMs
            }
            const durA = a.effectiveEndMs - a.startMs
            const durB = b.effectiveEndMs - b.startMs
            if (durA !== durB) {
                return durB - durA
            }
            return a.row._key < b.row._key ? -1 : a.row._key > b.row._key ? 1 : 0
        })

        const trackEnds: number[] = []
        const assigned: Array<{
            entry: (typeof sorted)[number]
            trackIndex: number
        }> = []

        for (const entry of sorted) {
            let chosenTrack = -1
            for (let t = 0; t < trackEnds.length; t++) {
                const trackEnd = trackEnds[t]
                if (trackEnd !== undefined && entry.startMs >= trackEnd) {
                    chosenTrack = t
                    break
                }
            }
            if (chosenTrack === -1) {
                chosenTrack = trackEnds.length
                trackEnds.push(0)
            }
            trackEnds[chosenTrack] = entry.isMilestone
                ? entry.startMs + 1
                : entry.effectiveEndMs
            assigned.push({ entry, trackIndex: chosenTrack })
        }

        const trackCount = Math.max(1, trackEnds.length)
        const heightPx = Math.max(
            minLaneHeightPx,
            lanePaddingPx * 2 + trackCount * trackHeightPx + capacityStripHeightPx,
        )

        const placedBars: PlacedGanttBar<TCells>[] = assigned.map(({ entry, trackIndex }) => {
            const { row, ganttMeta, startMs, endMs, effectiveEndMs, isMilestone } = entry
            const clippedStart = startMs < axis.windowStartMs
            const clippedEnd = !isMilestone && effectiveEndMs > axis.windowEndMs

            const clampedStart = Math.max(axis.windowStartMs, Math.min(axis.windowEndMs, startMs))
            const clampedEnd = isMilestone
                ? clampedStart
                : Math.max(clampedStart, Math.min(axis.windowEndMs, effectiveEndMs))

            const rawLeftPct = ((clampedStart - axis.windowStartMs) / axis.totalDurationMs) * 100
            let leftPct: number
            let widthPct: number

            if (isMilestone) {
                leftPct = Math.max(0, Math.min(100, rawLeftPct))
                widthPct = 0
            } else {
                const rawWidthPct =
                    ((clampedEnd - clampedStart) / axis.totalDurationMs) * 100
                const minWidth = Math.min(100, Math.max(1.5, rawWidthPct))
                leftPct = Math.max(0, Math.min(100 - minWidth, rawLeftPct))
                widthPct = Math.min(100 - leftPct, minWidth)
            }

            const titleRaw = titleCol ? row.cells[titleCol] : null
            const title =
                titleRaw !== null && titleRaw !== undefined && String(titleRaw) !== ''
                    ? String(titleRaw)
                    : row._key
            const subRaw = viewProps.subtitle_column
                ? row.cells[viewProps.subtitle_column]
                : null
            const subtitle =
                subRaw !== null && subRaw !== undefined && String(subRaw) !== ''
                    ? String(subRaw)
                    : null

            const dependsOn = Array.isArray(ganttMeta.depends_on)
                ? ganttMeta.depends_on.filter(
                      (dep): dep is string => typeof dep === 'string' && dep !== '',
                  )
                : []

            const canReschedule =
                viewProps.can_reschedule !== false &&
                (ganttMeta.can_reschedule ?? viewProps.can_reschedule === true)
            const canResize =
                !isMilestone &&
                viewProps.can_resize !== false &&
                (ganttMeta.can_resize ?? viewProps.can_resize === true)
            const canReassign =
                viewProps.can_reassign !== false &&
                (ganttMeta.can_reassign ?? viewProps.can_reassign === true)

            const topY = currentTopPx + lanePaddingPx + trackIndex * trackHeightPx
            const centerY = topY + trackHeightPx / 2

            return {
                row,
                rowKey: row._key,
                laneKey: lane.key,
                trackIndex,
                startMs,
                endMs,
                effectiveEndMs,
                leftPct,
                widthPct,
                clippedStart,
                clippedEnd,
                isMilestone,
                progress: resolveRowProgress(row, ganttMeta, viewProps.progress_column),
                effort: resolveRowEffort(row, ganttMeta, effortColumn),
                dependsOn,
                tone: resolveRowTone(row, viewProps.tone_column),
                title,
                subtitle,
                startLabel: formatAxisDate(startMs, snapUnit),
                endLabel: formatAxisDate(endMs, snapUnit),
                canReschedule,
                canResize,
                canReassign,
                topY,
                centerY,
            }
        })

        result.push({
            key: lane.key,
            label: lane.label,
            capacity: lane.capacity,
            tone: lane.tone,
            avatar: lane.avatar,
            group: lane.group,
            isUnassigned: lane.isUnassigned,
            collapsed: false,
            trackCount: trackEnds.length,
            taskCount,
            topPx: currentTopPx,
            heightPx,
            bars: placedBars,
        })
        currentTopPx += heightPx
    }

    return result
}

function detectCyclicEdgesIterative(
    nodes: readonly string[],
    adjacency: ReadonlyMap<string, readonly string[]>,
): Set<string> {
    const cyclicEdgeIds = new Set<string>()
    let nextIndex = 0
    const indexMap = new Map<string, number>()
    const lowLinkMap = new Map<string, number>()
    const onStack = new Set<string>()
    const tarjanStack: string[] = []
    const sccIdByNode = new Map<string, number>()
    const sccMembers: string[][] = []

    interface Frame {
        node: string
        neighbors: readonly string[]
        cursor: number
    }

    for (const startNode of nodes) {
        if (indexMap.has(startNode)) {
            continue
        }

        const callStack: Frame[] = [
            { node: startNode, neighbors: adjacency.get(startNode) ?? [], cursor: 0 },
        ]
        indexMap.set(startNode, nextIndex)
        lowLinkMap.set(startNode, nextIndex)
        nextIndex++
        tarjanStack.push(startNode)
        onStack.add(startNode)

        while (callStack.length > 0) {
            const frame = callStack[callStack.length - 1]
            if (!frame) {
                break
            }

            if (frame.cursor < frame.neighbors.length) {
                const neighbor = frame.neighbors[frame.cursor]
                frame.cursor++
                if (neighbor === undefined) {
                    continue
                }

                if (!indexMap.has(neighbor)) {
                    indexMap.set(neighbor, nextIndex)
                    lowLinkMap.set(neighbor, nextIndex)
                    nextIndex++
                    tarjanStack.push(neighbor)
                    onStack.add(neighbor)
                    callStack.push({
                        node: neighbor,
                        neighbors: adjacency.get(neighbor) ?? [],
                        cursor: 0,
                    })
                } else if (onStack.has(neighbor)) {
                    const currentLow = lowLinkMap.get(frame.node) ?? 0
                    const neighborIdx = indexMap.get(neighbor) ?? 0
                    lowLinkMap.set(frame.node, Math.min(currentLow, neighborIdx))
                }
                continue
            }

            callStack.pop()
            const parentFrame = callStack[callStack.length - 1]
            if (parentFrame) {
                const parentLow = lowLinkMap.get(parentFrame.node) ?? 0
                const childLow = lowLinkMap.get(frame.node) ?? 0
                lowLinkMap.set(parentFrame.node, Math.min(parentLow, childLow))
            }

            if ((lowLinkMap.get(frame.node) ?? -1) === (indexMap.get(frame.node) ?? -2)) {
                const component: string[] = []
                const sccId = sccMembers.length
                while (tarjanStack.length > 0) {
                    const member = tarjanStack.pop()
                    if (member === undefined) {
                        break
                    }
                    onStack.delete(member)
                    sccIdByNode.set(member, sccId)
                    component.push(member)
                    if (member === frame.node) {
                        break
                    }
                }
                sccMembers.push(component)
            }
        }
    }

    for (const [u, neighbors] of adjacency.entries()) {
        const uScc = sccIdByNode.get(u)
        if (uScc === undefined || (sccMembers[uScc]?.length ?? 0) < 2) {
            continue
        }
        for (const v of neighbors) {
            if (sccIdByNode.get(v) === uScc) {
                cyclicEdgeIds.add(`${u}->${v}`)
            }
        }
    }

    return cyclicEdgeIds
}

function buildRoundedOrthogonalPath(
    rawPoints: ReadonlyArray<{ x: number; y: number }>,
    radius = 4,
): string {
    const points: Array<{ x: number; y: number }> = []
    for (const pt of rawPoints) {
        const prev = points[points.length - 1]
        if (prev && Math.abs(prev.x - pt.x) < 0.05 && Math.abs(prev.y - pt.y) < 0.05) {
            continue
        }
        points.push(pt)
    }

    if (points.length === 0) {
        return ''
    }
    const first = points[0]!
    if (points.length === 1) {
        return `M ${first.x.toFixed(1)} ${first.y.toFixed(1)}`
    }

    const parts: string[] = [`M ${first.x.toFixed(1)} ${first.y.toFixed(1)}`]

    for (let i = 1; i < points.length - 1; i++) {
        const prev = points[i - 1]!
        const curr = points[i]!
        const next = points[i + 1]!

        const dxIn = curr.x - prev.x
        const dyIn = curr.y - prev.y
        const lenIn = Math.hypot(dxIn, dyIn)

        const dxOut = next.x - curr.x
        const dyOut = next.y - curr.y
        const lenOut = Math.hypot(dxOut, dyOut)

        if (lenIn < 0.5 || lenOut < 0.5) {
            parts.push(`L ${curr.x.toFixed(1)} ${curr.y.toFixed(1)}`)
            continue
        }

        const r = Math.min(radius, lenIn / 2, lenOut / 2)
        const inX = curr.x - (dxIn / lenIn) * r
        const inY = curr.y - (dyIn / lenIn) * r
        const outX = curr.x + (dxOut / lenOut) * r
        const outY = curr.y + (dyOut / lenOut) * r

        parts.push(`L ${inX.toFixed(1)} ${inY.toFixed(1)}`)
        parts.push(
            `Q ${curr.x.toFixed(1)} ${curr.y.toFixed(1)} ${outX.toFixed(1)} ${outY.toFixed(1)}`,
        )
    }

    const last = points[points.length - 1]!
    parts.push(`L ${last.x.toFixed(1)} ${last.y.toFixed(1)}`)
    return parts.join(' ')
}

/**
 * Builds deduplicated, cycle-safe orthogonal SVG dependency connectors for visible bars.
 */
export function buildDependencyEdges<TCells extends Record<string, unknown>>(
    lanes: readonly GanttLaneLayout<TCells>[],
    options: BuildDependencyEdgesOptions,
): GanttDependencyEdge[] {
    const barsByKey = new Map<string, PlacedGanttBar<TCells>>()
    for (const lane of lanes) {
        if (lane.collapsed) {
            continue
        }
        for (const bar of lane.bars) {
            barsByKey.set(bar.rowKey, bar)
        }
    }

    if (barsByKey.size === 0) {
        return []
    }

    const seenEdgeIds = new Set<string>()
    const edgePairs: Array<{ id: string; predKey: string; succKey: string }> = []
    const adjacency = new Map<string, string[]>()

    for (const succBar of barsByKey.values()) {
        for (const predKey of succBar.dependsOn) {
            if (predKey === succBar.rowKey || !barsByKey.has(predKey)) {
                continue
            }
            const id = `${predKey}->${succBar.rowKey}`
            if (seenEdgeIds.has(id)) {
                continue
            }
            seenEdgeIds.add(id)
            edgePairs.push({ id, predKey, succKey: succBar.rowKey })
            const list = adjacency.get(predKey)
            if (list) {
                list.push(succBar.rowKey)
            } else {
                adjacency.set(predKey, [succBar.rowKey])
            }
        }
    }

    if (edgePairs.length === 0) {
        return []
    }

    const cyclicEdges = detectCyclicEdgesIterative(Array.from(barsByKey.keys()), adjacency)
    const dir = options.dir ?? 'ltr'
    const width = Math.max(100, options.containerWidthPx)
    const sign = dir === 'rtl' ? -1 : 1
    const hasViewportFilter =
        options.visibleTopPx !== undefined && options.visibleBottomPx !== undefined
    const visTop = (options.visibleTopPx ?? 0) - 80
    const visBottom = (options.visibleBottomPx ?? Number.POSITIVE_INFINITY) + 80

    const toVisualX = (pct: number): number =>
        dir === 'rtl' ? width - (pct / 100) * width : (pct / 100) * width

    const edges: GanttDependencyEdge[] = []

    for (const pair of edgePairs) {
        const pred = barsByKey.get(pair.predKey)
        const succ = barsByKey.get(pair.succKey)
        if (!pred || !succ) {
            continue
        }

        if (hasViewportFilter) {
            const minY = Math.min(pred.centerY, succ.centerY)
            const maxY = Math.max(pred.centerY, succ.centerY)
            if (maxY < visTop || minY > visBottom) {
                continue
            }
        }

        const predX = toVisualX(pred.isMilestone ? pred.leftPct : pred.leftPct + pred.widthPct)
        const succX = toVisualX(succ.leftPct)
        const predY = pred.centerY
        const succY = succ.centerY

        let waypoints: Array<{ x: number; y: number }>
        if (sign * (succX - predX) >= 12) {
            const midX = (predX + succX) / 2
            waypoints = [
                { x: predX, y: predY },
                { x: midX, y: predY },
                { x: midX, y: succY },
                { x: succX, y: succY },
            ]
        } else {
            const exitX = predX + sign * 10
            const entryX = succX - sign * 12
            const midY = Math.abs(succY - predY) >= 8 ? (predY + succY) / 2 : predY + 18
            waypoints = [
                { x: predX, y: predY },
                { x: exitX, y: predY },
                { x: exitX, y: midY },
                { x: entryX, y: midY },
                { x: entryX, y: succY },
                { x: succX, y: succY },
            ]
        }

        edges.push({
            id: pair.id,
            predKey: pair.predKey,
            succKey: pair.succKey,
            isCyclic: cyclicEdges.has(pair.id),
            path: buildRoundedOrthogonalPath(waypoints, 4),
            predX,
            predY,
            succX,
            succY,
        })
    }

    return edges
}

function classifyUtilizationStatus(
    allocated: number,
    ratio: number,
    config: GanttCapacityConfigSchema,
): GanttCapacityStatus {
    if (allocated <= 0) {
        return 'ok'
    }
    if (ratio > config.danger_threshold) {
        return 'danger'
    }
    if (ratio >= config.warning_threshold) {
        return 'warning'
    }
    return 'ok'
}

/**
 * Aggregates per-cell and per-lane workload utilization against resource capacities and overload thresholds.
 */
export function computeLaneCapacity<TCells extends Record<string, unknown>>(
    lanes: readonly GanttLaneLayout<TCells>[],
    axis: GanttTimeScaleAxis,
    capacityConfig: GanttCapacityConfigSchema,
    workingDays?: readonly number[] | null,
): Map<string, GanttLaneCapacitySummary> {
    const result = new Map<string, GanttLaneCapacitySummary>()
    if (!capacityConfig.enabled) {
        return result
    }

    const workingDaysSet = normalizeWorkingDaysSet(workingDays)
    const workingDaysPerWeek = Math.max(1, workingDaysSet.size)

    for (const lane of lanes) {
        const laneCap = lane.capacity ?? capacityConfig.default_capacity
        if (laneCap === null || !Number.isFinite(laneCap) || laneCap <= 0) {
            continue
        }

        const dailyRate =
            capacityConfig.per === 'week' ? laneCap / workingDaysPerWeek : laneCap
        const dailyAllocated = new Map<string, number>()

        for (const bar of lane.bars) {
            if (bar.effort === null || !Number.isFinite(bar.effort) || bar.effort <= 0) {
                continue
            }

            const firstDayMs = startOfUtcDayMs(bar.startMs)
            const lastMomentMs = Math.max(bar.startMs, bar.effectiveEndMs - 1)
            const lastDayMs = startOfUtcDayMs(lastMomentMs)

            const allDays: string[] = []
            const workDays: string[] = []
            let cursorMs = firstDayMs
            let guard = 0
            while (cursorMs <= lastDayMs && guard < 1096) {
                guard++
                const iso = formatUtcIsoDate(new Date(cursorMs))
                allDays.push(iso)
                if (workingDaysSet.has(isoWeekdayFromUtcMs(cursorMs))) {
                    workDays.push(iso)
                }
                cursorMs = shiftUtcCalendarDays(cursorMs, 1)
            }

            const targetDays = workDays.length > 0 ? workDays : allDays
            const perDayEffort = bar.effort / Math.max(1, targetDays.length)
            for (const dayIso of targetDays) {
                dailyAllocated.set(dayIso, (dailyAllocated.get(dayIso) ?? 0) + perDayEffort)
            }
        }

        let peakRatio = 0
        let laneStatus: GanttCapacityStatus = 'ok'

        const cells: GanttCapacityCell[] = axis.ticks.map((tick) => {
            let allocated = 0
            let tickCapacity = 0

            if (axis.period === 'day') {
                allocated = (dailyAllocated.get(tick.isoDate) ?? 0) / 24
                tickCapacity = dailyRate / 24
            } else if (axis.period === 'quarter') {
                let dCursor = tick.startMs
                let qGuard = 0
                while (dCursor < tick.endMs && qGuard < 14) {
                    qGuard++
                    const iso = formatUtcIsoDate(new Date(dCursor))
                    allocated += dailyAllocated.get(iso) ?? 0
                    dCursor = shiftUtcCalendarDays(dCursor, 1)
                }
                const effectiveDays =
                    tick.workingDaysCount > 0 ? tick.workingDaysCount : tick.calendarDays
                tickCapacity = dailyRate * effectiveDays
            } else {
                allocated = dailyAllocated.get(tick.isoDate) ?? 0
                const effectiveDays =
                    tick.workingDaysCount > 0 ? tick.workingDaysCount : tick.calendarDays
                tickCapacity = dailyRate * effectiveDays
            }

            const ratio = tickCapacity > 0 && allocated > 0 ? allocated / tickCapacity : 0
            const pct = Math.round(ratio * 100)
            const status = classifyUtilizationStatus(allocated, ratio, capacityConfig)

            if (ratio > peakRatio) {
                peakRatio = ratio
            }
            if (status === 'danger') {
                laneStatus = 'danger'
            } else if (status === 'warning' && laneStatus !== 'danger') {
                laneStatus = 'warning'
            }

            return {
                tickKey: tick.key,
                leftPct: tick.leftPct,
                widthPct: tick.widthPct,
                allocated,
                capacity: tickCapacity,
                ratio,
                pct,
                status,
            }
        })

        result.set(lane.key, {
            laneKey: lane.key,
            cells,
            peakRatio,
            peakPct: Math.round(peakRatio * 100),
            status: laneStatus,
        })
    }

    return result
}

/**
 * Shifts a bar's `[startMs, endMs]` range by an explicit discrete step count using UTC calendar days
 * (DST-safe) or hours while preserving `end >= start`.
 */
export function shiftSnappedRangeBySteps(input: ShiftRangeStepsInput): SnappedRangeResult {
    const stepDelta = input.stepDelta === 0 ? 0 : input.stepDelta
    const shiftMs = (ms: number, steps: number): number =>
        input.snapUnit === 'hour' ? ms + steps * MS_PER_HOUR : shiftUtcCalendarDays(ms, steps)

    let nextStartMs = input.startMs
    let nextEndMs = input.endMs

    if (input.action === 'reschedule') {
        nextStartMs = shiftMs(input.startMs, stepDelta)
        nextEndMs = shiftMs(input.endMs, stepDelta)
    } else if (input.edge === 'start') {
        if (input.isMilestone) {
            nextStartMs = shiftMs(input.startMs, stepDelta)
            nextEndMs = nextStartMs
        } else {
            const maxStart = input.endMs > input.startMs ? shiftMs(input.endMs, -1) : input.endMs
            nextStartMs = Math.min(shiftMs(input.startMs, stepDelta), maxStart)
            nextEndMs = input.endMs
        }
    } else {
        if (input.isMilestone) {
            nextStartMs = input.startMs
            nextEndMs = input.startMs
        } else {
            const minEnd = input.endMs > input.startMs ? shiftMs(input.startMs, 1) : input.startMs
            nextStartMs = input.startMs
            nextEndMs = Math.max(shiftMs(input.endMs, stepDelta), minEnd)
        }
    }

    return {
        startMs: nextStartMs,
        endMs: nextEndMs,
        startDate: formatAxisDate(nextStartMs, input.snapUnit),
        endDate: formatAxisDate(nextEndMs, input.snapUnit),
        stepDelta,
    }
}

/**
 * Maps a horizontal pointer pixel delta (`dxPx`) over `gridWidthPx` to discrete snapped start/end dates,
 * mirroring direction when `dir === 'rtl'` and enforcing `end >= start`.
 */
export function computeSnappedRange(input: SnapRangeInput): SnappedRangeResult {
    const stepMs = input.snapUnit === 'hour' ? MS_PER_HOUR : MS_PER_DAY
    const effectiveDx = input.dir === 'rtl' ? -input.dxPx : input.dxPx
    const safeWidth = Math.max(1, input.gridWidthPx)
    const rawDeltaMs = (effectiveDx / safeWidth) * input.windowDurationMs
    const roundedSteps = Math.round(rawDeltaMs / stepMs)
    const stepDelta = roundedSteps === 0 ? 0 : roundedSteps

    return shiftSnappedRangeBySteps({
        action: input.action,
        edge: input.edge,
        startMs: input.startMs,
        endMs: input.endMs,
        stepDelta,
        snapUnit: input.snapUnit,
        isMilestone: input.isMilestone,
    })
}

/**
 * Computes the virtualized vertical slice `[startIndex, endIndex)` with a 4-lane overscan buffer
 * when lane count > 30 or total sub-track count > 80.
 */
export function resolveVirtualLaneWindow<TCells extends Record<string, unknown>>(
    lanes: readonly GanttLaneLayout<TCells>[],
    scrollTopPx: number,
    viewportHeightPx: number,
    overscan = 4,
): VirtualLaneWindow {
    const lastLane = lanes[lanes.length - 1]
    const totalHeightPx = lastLane ? lastLane.topPx + lastLane.heightPx : 0

    let totalTracks = 0
    for (const lane of lanes) {
        totalTracks += Math.max(1, lane.trackCount)
    }

    if (lanes.length <= 30 && totalTracks <= 80) {
        return {
            virtualized: false,
            startIndex: 0,
            endIndex: lanes.length,
            offsetTopPx: 0,
            offsetBottomPx: 0,
            totalHeightPx,
        }
    }

    const safeScrollTop = Math.max(0, scrollTopPx)
    const safeViewport = Math.max(100, viewportHeightPx)
    const viewBottom = safeScrollTop + safeViewport

    // Binary search for the first lane whose bottom extends past safeScrollTop
    let lo = 0
    let hi = lanes.length - 1
    let firstVisible = 0
    while (lo <= hi) {
        const mid = (lo + hi) >> 1
        const lane = lanes[mid]!
        if (lane.topPx + lane.heightPx > safeScrollTop) {
            firstVisible = mid
            hi = mid - 1
        } else {
            lo = mid + 1
        }
    }

    let lastVisible = firstVisible
    while (lastVisible < lanes.length - 1) {
        const nextLane = lanes[lastVisible + 1]!
        if (nextLane.topPx >= viewBottom) {
            break
        }
        lastVisible++
    }

    const startIndex = Math.max(0, firstVisible - overscan)
    const endIndex = Math.min(lanes.length, lastVisible + 1 + overscan)
    const offsetTopPx = lanes[startIndex]?.topPx ?? 0
    const lastRendered = lanes[endIndex - 1]
    const renderedEndPx = lastRendered ? lastRendered.topPx + lastRendered.heightPx : totalHeightPx
    const offsetBottomPx = Math.max(0, totalHeightPx - renderedEndPx)

    return {
        virtualized: true,
        startIndex,
        endIndex,
        offsetTopPx,
        offsetBottomPx,
        totalHeightPx,
    }
}
