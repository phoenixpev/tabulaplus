<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef, watch } from 'vue'
import { handleRowSurfaceClick } from '../components/rowHelpers'
import {
    compareRowsChronologically,
    computeDateWindowRange,
    formatUtcIsoDate,
    isMinimalTheme,
    resolveHttpErrorMessage,
    toIsoDateString,
    translate,
} from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type { ColumnSchema } from '../types/schema'
import type { TableRow } from '../types/wire'
import {
    buildCalendarVisibleDays,
    buildWeekdayHeaders,
    resolveCalendarPeriodTitle,
    stepCalendarAnchor,
    type CalendarDayCell,
} from '../utils/dateWindow'
import { isSemanticTone, PILL_TONE_CLASSES } from '../utils/styles'
import { resolveDateColumn, resolveTitleColumn } from '../utils/viewColumns'

type CalendarMode = 'month' | 'week' | 'day'

interface CalendarViewProps {
    date_column?: string | undefined
    end_date_column?: string | undefined
    title_column?: string | undefined
    tone_column?: string | undefined
    default_mode?: CalendarMode | undefined
    reschedule_interaction?: string | undefined
}

const props = defineProps<ViewModeComponentProps<TCells, CalendarViewProps>>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
}>()

const plugin = useTabulaContext()
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))

const calendarMode = shallowRef<CalendarMode>(props.viewProps?.default_mode ?? 'month')
const rescheduleError = shallowRef<string | null>(null)
const draggedRowKey = shallowRef<string | null>(null)

const isMinimal = computed(() => isMinimalTheme(props.schema))

const dateColumn = computed<ColumnSchema | null>(() =>
    resolveDateColumn(props.schema.columns, props.viewProps?.date_column),
)

const titleColumn = computed<ColumnSchema | null>(() =>
    resolveTitleColumn(props.schema.columns, {
        explicitKey: props.viewProps?.title_column,
        excludedKeys: [dateColumn.value?.key],
    }),
)

const rescheduleInteraction = computed<string>(
    () => props.viewProps?.reschedule_interaction ?? 'update',
)

const sortedRows = computed<readonly TableRow<TCells>[]>(() =>
    compareRowsChronologically(
        props.rows,
        dateColumn.value?.key,
        props.viewProps?.end_date_column,
    ),
)

function toIsoDayKey(raw: unknown): string | null {
    return toIsoDateString(raw)
}

function resolveInitialMode(): CalendarMode {
    const serverPeriod = props.table.queryState.value.date_period ?? props.meta.date_window?.period
    if (serverPeriod === 'month' || serverPeriod === 'week' || serverPeriod === 'day') {
        return serverPeriod
    }
    return props.viewProps?.default_mode ?? 'month'
}

calendarMode.value = resolveInitialMode()

function resolveInitialAnchor(): string {
    const windowStart =
        toIsoDayKey(props.table.queryState.value.date_start) ??
        toIsoDayKey(props.meta.date_window?.start)
    if (windowStart) {
        return windowStart
    }
    if (dateColumn.value) {
        for (const row of sortedRows.value) {
            const iso = toIsoDayKey(row.cells[dateColumn.value.key])
            if (iso) {
                return iso
            }
        }
    }
    return toIsoDayKey(props.table.queryState.value.now) ?? '2026-01-01'
}

const anchorDay = shallowRef<string>(resolveInitialAnchor())

watch(
    () => props.viewProps?.default_mode,
    (mode) => {
        if (mode && !props.table.queryState.value.date_period && !props.meta.date_window?.period) {
            calendarMode.value = mode
        }
    },
)

watch(
    () => [
        props.meta.date_window?.start,
        props.meta.date_window?.period,
        props.table.queryState.value.date_start,
        props.table.queryState.value.date_period,
    ] as const,
    ([metaStart, metaPeriod, queryStart, queryPeriod]) => {
        const nextStart = toIsoDayKey(queryStart ?? metaStart)
        if (nextStart) {
            anchorDay.value = nextStart
        }
        const nextPeriod = queryPeriod ?? metaPeriod
        if (nextPeriod === 'month' || nextPeriod === 'week' || nextPeriod === 'day') {
            calendarMode.value = nextPeriod
        }
    },
)

const periodTitle = computed(() =>
    resolveCalendarPeriodTitle({
        mode: calendarMode.value,
        anchorDay: anchorDay.value,
        locale: props.schema.locale || 'en',
        metaWindow: props.meta.date_window,
        queryDateStart: props.table.queryState.value.date_start,
    }),
)

const weekdayHeaders = computed<string[]>(() => buildWeekdayHeaders(props.schema.locale || 'en'))

const visibleDays = computed<readonly CalendarDayCell[]>(() =>
    buildCalendarVisibleDays(calendarMode.value, anchorDay.value),
)

const eventsByDay = computed<Map<string, TableRow<TCells>[]>>(() => {
    const map = new Map<string, TableRow<TCells>[]>()
    const colKey = dateColumn.value?.key
    if (!colKey) {
        return map
    }
    for (const row of sortedRows.value) {
        const iso = toIsoDayKey(row.cells[colKey])
        if (!iso) {
            continue
        }
        const existing = map.get(iso)
        if (existing) {
            existing.push(row)
        } else {
            map.set(iso, [row])
        }
    }
    return map
})

function stepPeriod(delta: -1 | 1): void {
    const nextAnchor = stepCalendarAnchor(calendarMode.value, anchorDay.value, delta)
    anchorDay.value = nextAnchor

    if (!props.table.isDatePaginated.value) {
        return
    }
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
    const range = computeDateWindowRange(calendarMode.value, nextAnchor)
    props.table.setDateWindow(range.start, range.end, calendarMode.value)
}

function goToday(): void {
    const todayIso = toIsoDayKey(props.table.queryState.value.now) ?? formatUtcIsoDate(new Date())
    anchorDay.value = todayIso
    if (props.table.isDatePaginated.value) {
        props.table.goToTodayDateWindow(calendarMode.value)
    }
}

function switchCalendarMode(mode: CalendarMode): void {
    calendarMode.value = mode
    if (props.table.isDatePaginated.value) {
        props.table.setDatePeriod(mode, anchorDay.value)
    }
}

function resolveEventTitle(row: TableRow<TCells>): string {
    if (!titleColumn.value) {
        return row._key
    }
    const raw = row.cells[titleColumn.value.key]
    return raw !== null && raw !== undefined && raw !== '' ? String(raw) : row._key
}

function resolveEventToneClass(row: TableRow<TCells>): string {
    const toneKey = props.viewProps?.tone_column
    const rawTone = toneKey ? row.cells[toneKey] : row._tone
    if (isSemanticTone(rawTone)) {
        return PILL_TONE_CLASSES[rawTone]
    }
    return PILL_TONE_CLASSES.neutral
}

function canReschedule(row: TableRow<TCells>): boolean {
    if (!dateColumn.value) {
        return false
    }
    const allowed = row._interactions?.[dateColumn.value.key]
    return allowed !== undefined && allowed.includes(rescheduleInteraction.value)
}

async function rescheduleRow(row: TableRow<TCells>, targetIsoDate: string): Promise<void> {
    if (!dateColumn.value || !canReschedule(row) || targetIsoDate === '') {
        return
    }
    rescheduleError.value = null
    try {
        await props.invokeCellInteraction(
            row._key,
            dateColumn.value.key,
            rescheduleInteraction.value,
            { value: targetIsoDate },
            { optimisticValue: targetIsoDate },
        )
    } catch (err) {
        rescheduleError.value = resolveHttpErrorMessage(err, props.schema, plugin.t, 'errors.generic')
    }
}

function onEventClick(row: TableRow<TCells>, event: MouseEvent): void {
    handleRowSurfaceClick({
        row,
        event,
        table: props.table,
        schema: props.schema,
        onRowClick: (clickedRow, clickedEvent) => emit('row-click', clickedRow, clickedEvent),
        openDetailOnClick: true,
        ignoreInteractiveTargets: false,
    })
}

function onDragStart(row: TableRow<TCells>, event: DragEvent): void {
    if (!canReschedule(row)) {
        event.preventDefault()
        return
    }
    draggedRowKey.value = row._key
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData('text/plain', row._key)
    }
}

async function onDropDay(targetIso: string, event: DragEvent): Promise<void> {
    event.preventDefault()
    const rowKey = draggedRowKey.value ?? event.dataTransfer?.getData('text/plain') ?? ''
    draggedRowKey.value = null
    if (!rowKey) {
        return
    }
    const row = props.rows.find((entry) => entry._key === rowKey)
    if (row) {
        await rescheduleRow(row, targetIso)
    }
}

function onRescheduleInput(row: TableRow<TCells>, event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement && target.value) {
        void rescheduleRow(row, target.value)
    }
}
</script>

<template>
    <div
        data-tabula-view="calendar"
        :class="isMinimal ? 'space-y-2 bg-transparent p-1' : 'space-y-3 bg-tabula-surface p-4 sm:p-5'"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-1.5">
                <button
                    type="button"
                    data-tabula-calendar-prev
                    :aria-label="translate(props.schema, plugin.t, 'pagination.previous')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="stepPeriod(-1)"
                >
                    <component :is="prevIcon" class="h-4 w-4 rtl:rotate-180" />
                </button>
                <button
                    type="button"
                    data-tabula-calendar-today
                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="goToday"
                >
                    {{ translate(props.schema, plugin.t, 'pagination.today') }}
                </button>
                <button
                    type="button"
                    data-tabula-calendar-next
                    :aria-label="translate(props.schema, plugin.t, 'pagination.next')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="stepPeriod(1)"
                >
                    <component :is="nextIcon" class="h-4 w-4 rtl:rotate-180" />
                </button>
                <h3 data-tabula-calendar-title class="ms-2 text-sm font-semibold text-tabula-text">
                    {{ periodTitle }}
                </h3>
            </div>

            <div
                role="group"
                aria-label="Calendar view mode"
                class="inline-flex rounded-md border border-tabula-border bg-tabula-surface-subtle p-0.5"
            >
                <button
                    v-for="mode in (['month', 'week', 'day'] as const)"
                    :key="mode"
                    type="button"
                    :data-tabula-calendar-mode="mode"
                    :aria-pressed="calendarMode === mode"
                    class="min-h-7 rounded px-2.5 text-xs font-medium capitalize transition-colors"
                    :class="
                        calendarMode === mode
                            ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="switchCalendarMode(mode)"
                >
                    {{ mode }}
                </button>
            </div>
        </div>

        <p
            v-if="rescheduleError"
            role="alert"
            class="rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
        >
            {{ rescheduleError }}
        </p>

        <div v-if="calendarMode === 'day'" class="space-y-2 rounded-tabula border border-tabula-border p-4">
            <p class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                {{ anchorDay }}
            </p>
            <div
                v-if="(eventsByDay.get(anchorDay)?.length ?? 0) === 0"
                class="py-6 text-center text-xs text-tabula-muted"
            >
                No scheduled records for this day.
            </div>
            <div
                v-for="row in eventsByDay.get(anchorDay) ?? []"
                :key="row._key"
                :data-tabula-row="row._key"
                :data-tabula-calendar-event="row._key"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2 text-xs"
                :class="resolveEventToneClass(row)"
            >
                <button
                    type="button"
                    class="font-semibold text-start hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onEventClick(row, $event)"
                >
                    {{ resolveEventTitle(row) }}
                </button>
                <input
                    v-if="canReschedule(row)"
                    type="date"
                    :data-tabula-calendar-reschedule="row._key"
                    :value="toIsoDayKey(row.cells[dateColumn!.key]) ?? ''"
                    :aria-label="`Reschedule ${resolveEventTitle(row)}`"
                    class="rounded border border-tabula-border bg-tabula-surface px-1.5 py-0.5 text-[11px] text-tabula-text"
                    @change="onRescheduleInput(row, $event)"
                />
            </div>
        </div>

        <div v-else class="overflow-x-auto">
            <div class="min-w-[40rem] overflow-hidden rounded-tabula border border-tabula-border">
                <div class="grid grid-cols-7 border-b border-tabula-border bg-tabula-surface-subtle text-center text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                    <div v-for="dayName in weekdayHeaders" :key="dayName" class="px-2 py-2">
                        {{ dayName }}
                    </div>
                </div>
                <div class="grid grid-cols-7 divide-x divide-y divide-tabula-border">
                    <div
                        v-for="dayCell in visibleDays"
                        :key="dayCell.iso"
                        :data-tabula-calendar-day="dayCell.iso"
                        class="min-h-24 p-2 text-start"
                        :class="dayCell.inCurrentMonth ? 'bg-tabula-surface' : 'bg-tabula-surface-subtle/40 text-tabula-muted'"
                        @dragover.prevent
                        @drop="onDropDay(dayCell.iso, $event)"
                    >
                        <div class="mb-1 text-xs font-semibold tabular-nums">
                            {{ dayCell.dayNumber }}
                        </div>
                        <div class="space-y-1">
                            <div
                                v-for="row in eventsByDay.get(dayCell.iso) ?? []"
                                :key="row._key"
                                :data-tabula-row="row._key"
                                :data-tabula-calendar-event="row._key"
                                :draggable="canReschedule(row)"
                                class="flex items-center justify-between gap-1 rounded border px-1.5 py-0.5 text-[11px]"
                                :class="resolveEventToneClass(row)"
                                @dragstart="onDragStart(row, $event)"
                            >
                                <button
                                    type="button"
                                    class="min-w-0 flex-1 truncate text-start font-medium hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onEventClick(row, $event)"
                                >
                                    {{ resolveEventTitle(row) }}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
