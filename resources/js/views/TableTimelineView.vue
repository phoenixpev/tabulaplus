<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import {
    ACTION_VARIANT_CLASSES,
    buildRowCellProps,
    isInteractiveRowClickTarget,
    navigateToRowUrl,
} from '../components/rowHelpers'
import {
    compareRowsChronologically,
    computeDateWindowRange,
    formatDateWindowLabel,
    formatUtcIsoDate,
    getCachedDateFormatter,
    isMinimalTheme,
    parseRowTimestamp,
    shiftDateWindowRange,
    toIsoDateString,
    translate,
} from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type { ActionSchema, ColumnSchema, DatePeriod, SemanticTone } from '../types/schema'
import type { TableRow } from '../types/wire'

interface TimelineViewProps {
    date_column?: string | undefined
    start_date_column?: string | undefined
    end_date_column?: string | undefined
    title_column?: string | undefined
    subtitle_column?: string | undefined
    tone_column?: string | undefined
    group_bucket?: 'day' | 'month' | undefined
    orientation?: 'vertical' | 'horizontal' | undefined
    default_mode?: DatePeriod | undefined
}

const DOT_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: 'bg-slate-400',
    info: 'bg-sky-500',
    success: 'bg-emerald-500',
    warning: 'bg-amber-500',
    danger: 'bg-rose-500',
    muted: 'bg-slate-300',
}

const BAR_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: 'bg-tabula-accent',
    info: 'bg-sky-500',
    success: 'bg-emerald-500',
    warning: 'bg-amber-500',
    danger: 'bg-rose-500',
    muted: 'bg-slate-400',
}

const props = defineProps<ViewModeComponentProps<TCells, TimelineViewProps>>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
}>()

const plugin = useTabulaContext()
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const isMinimal = computed(() => isMinimalTheme(props.schema))

function findCol(key: string | undefined): ColumnSchema | null {
    if (!key) {
        return null
    }
    return props.schema.columns.find((col) => col.key === key) ?? null
}

const dateColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.date_column ?? props.viewProps?.start_date_column)
    if (explicit) {
        return explicit
    }
    return (
        props.schema.columns.find(
            (col) =>
                col.component.name === 'tabula:date' ||
                col.component.name === 'tabula:editable-date',
        ) ?? null
    )
})

const startDateColumn = computed<ColumnSchema | null>(
    () => findCol(props.viewProps?.start_date_column) ?? dateColumn.value,
)

const endDateColumn = computed<ColumnSchema | null>(() =>
    findCol(props.viewProps?.end_date_column),
)

const isHorizontal = computed<boolean>(() => {
    if (props.viewProps?.orientation === 'horizontal') {
        return startDateColumn.value !== null && endDateColumn.value !== null
    }
    if (props.viewProps?.orientation === 'vertical') {
        return false
    }
    return startDateColumn.value !== null && endDateColumn.value !== null
})

const titleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.title_column)
    if (explicit) {
        return explicit
    }
    return (
        props.schema.columns.find((col) => col.key !== dateColumn.value?.key && col.mobile_primary) ??
        props.schema.columns.find((col) => col.key !== dateColumn.value?.key) ??
        props.schema.columns[0] ??
        null
    )
})

const subtitleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.subtitle_column)
    if (explicit) {
        return explicit
    }
    return (
        props.schema.columns.find(
            (col) => col.key !== dateColumn.value?.key && col.key !== titleColumn.value?.key,
        ) ?? null
    )
})

const sortedRows = computed<readonly TableRow<TCells>[]>(() =>
    compareRowsChronologically(
        props.rows,
        startDateColumn.value?.key ?? dateColumn.value?.key,
        endDateColumn.value?.key,
    ),
)

function parseTimestamp(raw: unknown): number | null {
    return parseRowTimestamp(raw)
}

function resolveAnchorIsoFromData(): string {
    const colKey = startDateColumn.value?.key ?? dateColumn.value?.key
    if (colKey) {
        for (const row of sortedRows.value) {
            const iso = toIsoDateString(row.cells[colKey])
            if (iso) {
                return iso
            }
        }
    }
    return toIsoDateString(props.table.queryState.value.now) ?? formatUtcIsoDate(new Date())
}

const activeDatePeriod = computed<DatePeriod>(() => {
    const statePeriod = props.table.queryState.value.date_period
    if (statePeriod) {
        return statePeriod
    }
    const metaPeriod = props.meta.date_window?.period
    if (metaPeriod) {
        return metaPeriod
    }
    const viewDefault = props.viewProps?.default_mode
    if (
        viewDefault === 'day' ||
        viewDefault === 'week' ||
        viewDefault === 'month' ||
        viewDefault === 'quarter'
    ) {
        return viewDefault
    }
    return 'month'
})

const timelinePeriodLabel = computed<string>(() => {
    const period = activeDatePeriod.value
    const win = props.meta.date_window
    const qStart = toIsoDateString(props.table.queryState.value.date_start)
    const qEnd = toIsoDateString(props.table.queryState.value.date_end)

    if (
        win &&
        win.label &&
        (!qStart || qStart === win.start) &&
        (!props.table.queryState.value.date_period ||
            props.table.queryState.value.date_period === win.period)
    ) {
        return win.label
    }

    if (qStart) {
        const range = qEnd ? { start: qStart, end: qEnd } : computeDateWindowRange(period, qStart)
        return formatDateWindowLabel(
            range.start,
            range.end,
            period,
            props.schema.locale || 'en',
        )
    }

    if (win?.start) {
        return formatDateWindowLabel(win.start, win.end, period, props.schema.locale || 'en')
    }

    const fallbackRange = computeDateWindowRange(period, resolveAnchorIsoFromData())
    return formatDateWindowLabel(
        fallbackRange.start,
        fallbackRange.end,
        period,
        props.schema.locale || 'en',
    )
})

const DATE_PERIOD_OPTIONS: ReadonlyArray<{ value: DatePeriod; i18nKey: string }> = [
    { value: 'month', i18nKey: 'pagination.period_month' },
    { value: 'week', i18nKey: 'pagination.period_week' },
    { value: 'day', i18nKey: 'pagination.period_day' },
    { value: 'quarter', i18nKey: 'pagination.period_quarter' },
]

function stepTimelineWindow(delta: -1 | 1): void {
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
    const period = activeDatePeriod.value
    const baseRange = computeDateWindowRange(period, resolveAnchorIsoFromData())
    const shifted = shiftDateWindowRange(period, baseRange.start, delta)
    props.table.setDateWindow(shifted.start, shifted.end, period)
}

function goTimelineToday(): void {
    props.table.goToTodayDateWindow(activeDatePeriod.value)
}

function selectTimelinePeriod(period: DatePeriod): void {
    const hasWindowContext =
        Boolean(props.meta.date_window) || Boolean(props.table.queryState.value.date_start)
    props.table.setDatePeriod(
        period,
        hasWindowContext ? undefined : resolveAnchorIsoFromData(),
    )
}

interface VerticalBucket {
    key: string
    label: string
    rows: TableRow<TCells>[]
}

const verticalBuckets = computed<readonly VerticalBucket[]>(() => {
    const colKey = dateColumn.value?.key
    if (!colKey) {
        if (sortedRows.value.length === 0) {
            return []
        }
        return [{ key: 'all', label: 'Activity', rows: [...sortedRows.value] }]
    }

    const map = new Map<string, VerticalBucket>()
    const bucketMode = props.viewProps?.group_bucket ?? 'day'
    const locale = props.schema.locale || 'en'
    const timezone = props.schema.timezone || 'UTC'
    const isMonth = bucketMode === 'month'
    const fmtKey = `${locale}|tl:${isMonth ? 'm' : 'd'}|${timezone}`
    let formatter: Intl.DateTimeFormat | null = null

    for (const row of sortedRows.value) {
        const ms = parseTimestamp(row.cells[colKey])
        if (ms === null) {
            const existing = map.get('undated')
            if (existing) {
                existing.rows.push(row)
            } else {
                map.set('undated', { key: 'undated', label: 'Undated', rows: [row] })
            }
            continue
        }

        const date = new Date(ms)
        const y = date.getUTCFullYear()
        const m = String(date.getUTCMonth() + 1).padStart(2, '0')
        const key = isMonth
            ? `${y}-${m}`
            : `${y}-${m}-${String(date.getUTCDate()).padStart(2, '0')}`

        const existing = map.get(key)
        if (existing) {
            existing.rows.push(row)
        } else {
            formatter ??= getCachedDateFormatter(
                locale,
                () =>
                    isMonth
                        ? { month: 'long', year: 'numeric', timeZone: timezone }
                        : { month: 'short', day: 'numeric', year: 'numeric', timeZone: timezone },
                fmtKey,
            )
            map.set(key, { key, label: formatter.format(date), rows: [row] })
        }
    }
    return Array.from(map.values())
})

interface GanttBarItem {
    row: TableRow<TCells>
    startPct: number
    widthPct: number
    startLabel: string
    endLabel: string
}

const horizontalBars = computed<readonly GanttBarItem[]>(() => {
    if (!startDateColumn.value || !endDateColumn.value) {
        return []
    }
    const startKey = startDateColumn.value.key
    const endKey = endDateColumn.value.key
    const rawItems: Array<{ row: TableRow<TCells>; start: number; end: number }> = []
    let minMs = Number.POSITIVE_INFINITY
    let maxMs = Number.NEGATIVE_INFINITY

    for (const row of sortedRows.value) {
        const s = parseTimestamp(row.cells[startKey])
        const e = parseTimestamp(row.cells[endKey]) ?? s
        if (s === null || e === null) {
            continue
        }
        const start = Math.min(s, e)
        const end = Math.max(s, e)
        minMs = Math.min(minMs, start)
        maxMs = Math.max(maxMs, end)
        rawItems.push({ row, start, end })
    }

    const totalSpan = Math.max(1, maxMs - minMs)
    return rawItems.map(({ row, start, end }) => {
        const startPct = ((start - minMs) / totalSpan) * 100
        const widthPct = Math.max(4, ((end - start) / totalSpan) * 100)
        return {
            row,
            startPct: Math.min(96, Math.max(0, startPct)),
            widthPct: Math.min(100 - Math.min(96, Math.max(0, startPct)), widthPct),
            startLabel: String(row.cells[startKey] ?? ''),
            endLabel: String(row.cells[endKey] ?? ''),
        }
    })
})

function resolveTone(row: TableRow<TCells>): SemanticTone {
    const toneCol = props.viewProps?.tone_column
    const raw = toneCol ? row.cells[toneCol] : row._tone
    if (
        raw === 'neutral' ||
        raw === 'info' ||
        raw === 'success' ||
        raw === 'warning' ||
        raw === 'danger' ||
        raw === 'muted'
    ) {
        return raw
    }
    return 'neutral'
}

function buildCellProps(row: TableRow<TCells>, col: ColumnSchema) {
    return buildRowCellProps(props.table, row, col)
}

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    const allowed = row._actions
    const visible: ActionSchema[] = []
    for (const item of props.schema.row_actions) {
        if (item.type === 'group') {
            visible.push(
                ...item.actions.filter(
                    (child) => allowed === undefined || allowed.includes(child.key),
                ),
            )
            continue
        }
        if (allowed === undefined || allowed.includes(item.key)) {
            visible.push(item)
        }
    }
    return visible
}

function onRowClick(row: TableRow<TCells>, event: MouseEvent): void {
    if (isInteractiveRowClickTarget(event.target)) {
        return
    }
    props.table.setFocusedRow(row._key)
    emit('row-click', row, event)
    if (!event.defaultPrevented && row._url) {
        navigateToRowUrl(row, props.schema.transport)
    }
}
</script>

<template>
    <div
        data-tabula-view="timeline"
        :data-tabula-timeline-mode="isHorizontal ? 'horizontal' : 'vertical'"
        :class="isMinimal ? 'space-y-2 bg-transparent p-1' : 'space-y-3 bg-tabula-surface p-4 sm:p-5'"
    >
        <div
            v-if="table.isDatePaginated.value"
            data-tabula-timeline-header
            class="flex flex-wrap items-center justify-between gap-2"
        >
            <div class="flex items-center gap-1.5">
                <button
                    type="button"
                    data-tabula-timeline-prev
                    :aria-label="translate(props.schema, plugin.t, 'pagination.previous')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="stepTimelineWindow(-1)"
                >
                    <component :is="prevIcon" class="h-4 w-4 rtl:rotate-180" />
                </button>
                <button
                    type="button"
                    data-tabula-timeline-today
                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="goTimelineToday"
                >
                    {{ translate(props.schema, plugin.t, 'pagination.today') }}
                </button>
                <button
                    type="button"
                    data-tabula-timeline-next
                    :aria-label="translate(props.schema, plugin.t, 'pagination.next')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="stepTimelineWindow(1)"
                >
                    <component :is="nextIcon" class="h-4 w-4 rtl:rotate-180" />
                </button>
                <h3 data-tabula-timeline-title class="ms-2 text-sm font-semibold text-tabula-text">
                    {{ timelinePeriodLabel }}
                </h3>
            </div>

            <div
                role="group"
                aria-label="Timeline date period"
                class="inline-flex rounded-md border border-tabula-border bg-tabula-surface-subtle p-0.5"
            >
                <button
                    v-for="item in DATE_PERIOD_OPTIONS"
                    :key="item.value"
                    type="button"
                    :data-tabula-timeline-period="item.value"
                    :aria-pressed="activeDatePeriod === item.value"
                    class="min-h-7 rounded px-2.5 text-xs font-medium transition-colors"
                    :class="
                        activeDatePeriod === item.value
                            ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectTimelinePeriod(item.value)"
                >
                    {{ translate(props.schema, plugin.t, item.i18nKey) }}
                </button>
            </div>
        </div>

        <div v-if="rows.length === 0" class="py-10 text-center text-xs text-tabula-muted">
            {{
                table.hasActiveFilters.value
                    ? schema.empty_state.filtered_heading
                    : schema.empty_state.heading
            }}
        </div>

        <div v-else-if="isHorizontal" class="space-y-3 overflow-x-auto">
            <div
                v-for="item in horizontalBars"
                :key="item.row._key"
                :data-tabula-row="item.row._key"
                class="flex flex-col gap-2 rounded-md border border-tabula-border p-3 sm:flex-row sm:items-center"
                @click="onRowClick(item.row, $event)"
            >
                <div class="w-full shrink-0 text-start sm:w-52">
                    <div v-if="titleColumn" class="text-xs font-semibold text-tabula-text">
                        <component
                            :is="resolveCellComponent(titleColumn)"
                            v-bind="buildCellProps(item.row, titleColumn)"
                        />
                    </div>
                    <p class="mt-0.5 text-[11px] text-tabula-muted">
                        {{ item.startLabel }} → {{ item.endLabel }}
                    </p>
                </div>

                <div class="relative h-6 flex-1 rounded-full bg-tabula-surface-subtle">
                    <div
                        :data-tabula-timeline-bar="item.row._key"
                        :title="`${item.startLabel} → ${item.endLabel}`"
                        class="absolute inset-y-1 rounded-full transition-all"
                        :class="BAR_TONE_CLASSES[resolveTone(item.row)]"
                        :style="{
                            insetInlineStart: `${item.startPct}%`,
                            width: `${item.widthPct}%`,
                        }"
                    />
                </div>
            </div>
        </div>

        <div v-else class="space-y-6">
            <section
                v-for="bucket in verticalBuckets"
                :key="bucket.key"
                :data-tabula-timeline-bucket="bucket.key"
                class="space-y-3"
            >
                <h3 class="border-b border-tabula-border pb-1 text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ bucket.label }}
                </h3>

                <ol class="relative ms-2.5 space-y-4 border-s border-tabula-border ps-5">
                    <li
                        v-for="row in bucket.rows"
                        :key="row._key"
                        :data-tabula-row="row._key"
                        class="relative rounded-md border border-tabula-border bg-tabula-surface p-3 text-start shadow-2xs transition-colors hover:bg-tabula-surface-subtle/60"
                        :class="row._url ? 'cursor-pointer' : ''"
                        @click="onRowClick(row, $event)"
                    >
                        <span
                            aria-hidden="true"
                            class="absolute -start-[1.65rem] top-4 h-3 w-3 rounded-full ring-4 ring-tabula-surface"
                            :class="DOT_TONE_CLASSES[resolveTone(row)]"
                        />

                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0 flex-1">
                                <div v-if="titleColumn" class="font-medium text-tabula-text">
                                    <component
                                        :is="resolveCellComponent(titleColumn)"
                                        v-bind="buildCellProps(row, titleColumn)"
                                    />
                                </div>
                                <div v-if="subtitleColumn" class="mt-0.5 text-xs text-tabula-muted">
                                    <component
                                        :is="resolveCellComponent(subtitleColumn)"
                                        v-bind="buildCellProps(row, subtitleColumn)"
                                    />
                                </div>
                            </div>

                            <div class="ms-auto flex flex-wrap items-center gap-2">
                                <div v-if="dateColumn" class="text-xs text-tabula-muted">
                                    <component
                                        :is="resolveCellComponent(dateColumn)"
                                        v-bind="buildCellProps(row, dateColumn)"
                                    />
                                </div>
                                <button
                                    v-for="action in getVisibleRowActions(row)"
                                    :key="action.key"
                                    type="button"
                                    data-tabula-stop-row-click
                                    :data-tabula-action="action.key"
                                    class="inline-flex min-h-7 items-center rounded border px-2 py-0.5 text-xs font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    :class="ACTION_VARIANT_CLASSES[action.variant]"
                                    @click.stop="triggerRowAction(action, row)"
                                >
                                    {{ row._action_meta?.[action.key]?.label ?? action.label }}
                                </button>
                            </div>
                        </div>
                    </li>
                </ol>
            </section>
        </div>
    </div>
</template>
