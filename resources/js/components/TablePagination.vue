<script setup lang="ts">
import { computed, unref, type ComputedRef, type MaybeRef } from 'vue'
import {
    computeDateWindowRange,
    formatDateWindowLabel,
    formatNumber,
    formatUtcIsoDate,
    isMinimalTheme,
    toIsoDateString,
    translate,
} from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, VirtualWindowState } from '../types/components'
import type { DatePeriod, TableSchema } from '../types/schema'
import type { TableQueryState } from '../types/state'
import type { PaginationMeta } from '../types/wire'

const DATE_PERIOD_OPTIONS: readonly DatePeriod[] = ['month', 'week', 'day', 'quarter']

const {
    meta,
    perPage,
    schema,
    ui,
    isLoadingMore = false,
    datePaginated = false,
    queryState,
    virtualWindow,
} = defineProps<{
    meta: PaginationMeta
    perPage: number
    schema: TableSchema
    ui?: DataTableUiClasses | undefined
    isLoadingMore?: boolean | undefined
    datePaginated?: boolean | undefined
    queryState?: TableQueryState | undefined
    virtualWindow?: MaybeRef<VirtualWindowState> | ComputedRef<VirtualWindowState> | undefined
}>()

const emit = defineEmits<{
    firstPage: []
    previousPage: []
    nextPage: []
    loadMore: []
    lastPage: []
    'update:perPage': [size: number]
    previousDateWindow: []
    nextDateWindow: []
    todayDateWindow: []
    'update:datePeriod': [period: DatePeriod]
}>()

const plugin = useTabulaContext()

const firstIcon = computed(() => resolveIcon('chevronsLeft', plugin.icons))
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const lastIcon = computed(() => resolveIcon('chevronsRight', plugin.icons))

const isMinimal = computed(() => isMinimalTheme(schema))

const activeDatePeriod = computed<DatePeriod>(
    () => queryState?.date_period ?? meta.date_window?.period ?? 'month',
)

const dateWindowLabel = computed<string>(() => {
    const win = meta.date_window
    if (
        win &&
        win.label !== '' &&
        (!queryState?.date_start || queryState.date_start === win.start) &&
        (!queryState?.date_period || queryState.date_period === win.period)
    ) {
        return win.label
    }
    const period = activeDatePeriod.value
    const anchor =
        toIsoDateString(queryState?.date_start) ??
        win?.start ??
        toIsoDateString(queryState?.now) ??
        formatUtcIsoDate(new Date())
    const range = computeDateWindowRange(period, anchor)
    const start = queryState?.date_start ?? range.start
    const end = queryState?.date_end ?? range.end
    return formatDateWindowLabel(start, end, period, schema.locale || 'en')
})

const summaryText = computed(() => {
    const locale = schema.locale || 'en'

    if (meta.mode === 'offset') {
        if (meta.total === 0 || meta.from === null || meta.to === null) {
            return translate(schema, plugin.t, 'pagination.no_results')
        }

        const fromFormatted = formatNumber(meta.from, { locale }, plugin.formatters)
        const toFormatted = formatNumber(meta.to, { locale }, plugin.formatters)
        const totalFormatted = formatNumber(meta.total, { locale }, plugin.formatters)

        if (meta.total_capped) {
            return translate(schema, plugin.t, 'pagination.showing_capped', {
                from: fromFormatted,
                to: toFormatted,
                total: totalFormatted,
            })
        }

        if (meta.total_is_estimate) {
            return translate(schema, plugin.t, 'pagination.showing_estimated', {
                from: fromFormatted,
                to: toFormatted,
                total: totalFormatted,
            })
        }

        return translate(schema, plugin.t, 'pagination.showing', {
            from: fromFormatted,
            to: toFormatted,
            total: totalFormatted,
        })
    }

    if (meta.mode === 'simple') {
        if (meta.from === null || meta.to === null) {
            return translate(schema, plugin.t, 'pagination.no_results')
        }

        return translate(schema, plugin.t, 'pagination.showing_simple', {
            from: formatNumber(meta.from, { locale }, plugin.formatters),
            to: formatNumber(meta.to, { locale }, plugin.formatters),
        })
    }

    if (meta.mode === 'none') {
        if (meta.total === 0) {
            return translate(schema, plugin.t, 'pagination.no_results')
        }

        return translate(schema, plugin.t, 'pagination.showing_all', {
            total: formatNumber(meta.total, { locale }, plugin.formatters),
        })
    }

    if (meta.total !== null) {
        const totalFormatted = formatNumber(meta.total, { locale }, plugin.formatters)
        return meta.total_capped ? `${totalFormatted}+` : `${totalFormatted} results`
    }

    return ''
})

const virtualPositionText = computed<string | null>(() => {
    if (
        meta.mode !== 'none' ||
        schema.virtualization?.enabled !== true ||
        meta.total === 0
    ) {
        return null
    }

    const resolvedWindow = unref(virtualWindow)
    const total = resolvedWindow?.total ?? meta.total
    if (total <= 0) {
        return null
    }

    const locale = schema.locale || 'en'
    const rawStart = resolvedWindow?.start ?? 0
    const rawEnd = resolvedWindow?.end ?? (meta.to ?? 0)
    const from = Math.min(total, Math.max(1, rawStart + 1))
    const to = Math.min(total, Math.max(from, rawEnd))

    return translate(schema, plugin.t, 'pagination.virtual_position', {
        from: formatNumber(from, { locale }, plugin.formatters),
        to: formatNumber(to, { locale }, plugin.formatters),
        total: formatNumber(total, { locale }, plugin.formatters),
    })
})

const pageLabel = computed(() => {
    const locale = schema.locale || 'en'
    if (meta.mode === 'offset') {
        return translate(schema, plugin.t, 'pagination.page_of', {
            page: formatNumber(meta.current_page, { locale }, plugin.formatters),
            last_page: formatNumber(meta.last_page, { locale }, plugin.formatters),
        })
    }
    if (meta.mode === 'simple') {
        return translate(schema, plugin.t, 'pagination.page', {
            page: formatNumber(meta.current_page, { locale }, plugin.formatters),
        })
    }
    return ''
})

interface PerPageSelectOption {
    value: number
    label: string
}

const perPageSelectOptions = computed<readonly PerPageSelectOption[]>(() => {
    const gridPagination = meta.grid_pagination
    if (gridPagination && gridPagination.rows_per_page_options.length > 0) {
        return gridPagination.rows_per_page_options.map((rows) => {
            const items = rows * gridPagination.items_per_row
            return {
                value: items,
                label: `${rows} (${items} items)`,
            }
        })
    }
    return schema.per_page_options.map((optionSize) => ({
        value: optionSize,
        label: String(optionSize),
    }))
})

const selectedPerPageValue = computed<number>(() => {
    if (perPageSelectOptions.value.some((option) => option.value === perPage)) {
        return perPage
    }
    return meta.grid_pagination?.items_per_page ?? perPage
})

function onPerPageChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const parsed = Number(target.value)
    if (Number.isFinite(parsed) && parsed > 0) {
        emit('update:perPage', parsed)
    }
}
</script>

<template>
    <div
        data-tabula-pagination
        :class="[
            isMinimal
                ? 'flex flex-col gap-1 border-t border-tabula-border/50 bg-transparent px-1 py-1 text-xs sm:flex-row sm:items-center sm:justify-between'
                : 'flex flex-col gap-3 border-t border-tabula-border bg-tabula-surface-subtle/70 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-5',
            ui?.pagination,
        ]"
    >
        <div
            v-if="datePaginated"
            data-tabula-date-pagination
            class="flex w-full flex-wrap items-center justify-between"
            :class="isMinimal ? 'gap-1' : 'gap-2'"
        >
            <nav
                :aria-label="translate(schema, plugin.t, 'accessibility.date_pagination_nav')"
                class="flex flex-wrap items-center"
                :class="isMinimal ? 'gap-1' : 'gap-1.5'"
            >
                <button
                    type="button"
                    data-tabula-date-prev
                    :aria-label="translate(schema, plugin.t, 'pagination.previous')"
                    class="inline-flex items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="isMinimal ? 'min-h-7 px-2 py-0.5' : 'min-h-9 px-2.5'"
                    @click="emit('previousDateWindow')"
                >
                    <component :is="prevIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                    <span>{{ translate(schema, plugin.t, 'pagination.previous') }}</span>
                </button>

                <span
                    data-tabula-date-label
                    class="px-2 text-xs font-semibold text-tabula-text"
                >
                    {{ dateWindowLabel }}
                </span>

                <button
                    type="button"
                    data-tabula-date-today
                    class="inline-flex items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="isMinimal ? 'min-h-7 px-2 py-0.5' : 'min-h-9 px-2.5'"
                    @click="emit('todayDateWindow')"
                >
                    {{ translate(schema, plugin.t, 'pagination.today') }}
                </button>

                <button
                    type="button"
                    data-tabula-date-next
                    :aria-label="translate(schema, plugin.t, 'pagination.next')"
                    class="inline-flex items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="isMinimal ? 'min-h-7 px-2 py-0.5' : 'min-h-9 px-2.5'"
                    @click="emit('nextDateWindow')"
                >
                    <span>{{ translate(schema, plugin.t, 'pagination.next') }}</span>
                    <component :is="nextIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                </button>
            </nav>

            <div
                role="group"
                aria-label="Date period"
                class="inline-flex rounded-md border border-tabula-border bg-tabula-surface-subtle p-0.5"
            >
                <button
                    v-for="period in DATE_PERIOD_OPTIONS"
                    :key="period"
                    type="button"
                    :data-tabula-date-period="period"
                    :aria-pressed="activeDatePeriod === period"
                    class="rounded px-2 text-xs font-medium transition-colors"
                    :class="[
                        isMinimal ? 'min-h-6 py-0.5' : 'min-h-7',
                        activeDatePeriod === period
                            ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                            : 'text-tabula-muted hover:text-tabula-text',
                    ]"
                    @click="emit('update:datePeriod', period)"
                >
                    {{ translate(schema, plugin.t, `pagination.period_${period}`) }}
                </button>
            </div>
        </div>

        <template v-else>
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <p :class="isMinimal ? 'text-xs text-tabula-muted' : 'text-sm text-tabula-muted'">
                    {{ summaryText }}
                </p>
                <p
                    v-if="virtualPositionText !== null"
                    data-tabula-virtual-position
                    class="text-xs tabular-nums text-tabula-muted"
                >
                    {{ virtualPositionText }}
                </p>
            </div>

            <div
                v-if="meta.mode !== 'none'"
                class="flex flex-wrap items-center justify-between sm:justify-end"
                :class="isMinimal ? 'gap-1' : 'gap-4'"
            >
                <div
                    v-if="perPageSelectOptions.length > 0"
                    class="flex items-center"
                    :class="isMinimal ? 'gap-1' : 'gap-2'"
                >
                    <label
                        :for="`tabula-per-page-${schema.name}`"
                        class="text-xs font-medium text-tabula-muted"
                    >
                        {{ translate(schema, plugin.t, 'pagination.rows_per_page') }}
                    </label>
                    <select
                        :id="`tabula-per-page-${schema.name}`"
                        :value="selectedPerPageValue"
                        class="rounded-md border border-tabula-border bg-tabula-surface text-tabula-text shadow-2xs transition-colors hover:border-slate-400"
                        :class="isMinimal ? 'min-h-7 px-1.5 py-0.5 text-xs' : 'min-h-9 px-2.5 py-1.5 text-sm'"
                        @change="onPerPageChange"
                    >
                        <option
                            v-for="option in perPageSelectOptions"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </select>
                </div>

                <nav
                    :aria-label="translate(schema, plugin.t, 'accessibility.pagination_nav')"
                    class="flex items-center"
                    :class="isMinimal ? 'gap-1' : 'gap-1.5'"
                >
                    <button
                        v-if="meta.mode === 'offset'"
                        type="button"
                        :aria-label="translate(schema, plugin.t, 'pagination.first')"
                        :disabled="!meta.has_previous"
                        class="inline-flex items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                        :class="isMinimal ? 'min-h-7 min-w-7 px-1.5' : 'min-h-9 min-w-9 px-2.5'"
                        @click="emit('firstPage')"
                    >
                        <component :is="firstIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                        <span class="hidden sm:inline">
                            {{ translate(schema, plugin.t, 'pagination.first') }}
                        </span>
                    </button>

                    <button
                        v-if="meta.mode !== 'load_more'"
                        type="button"
                        :aria-label="translate(schema, plugin.t, 'pagination.previous')"
                        :disabled="!meta.has_previous"
                        class="inline-flex items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                        :class="isMinimal ? 'min-h-7 min-w-7 px-1.5' : 'min-h-9 min-w-9 px-2.5'"
                        @click="emit('previousPage')"
                    >
                        <component :is="prevIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                        <span>{{ translate(schema, plugin.t, 'pagination.previous') }}</span>
                    </button>

                    <span
                        v-if="pageLabel !== ''"
                        class="px-2 text-xs font-medium tabular-nums text-tabula-text"
                    >
                        {{ pageLabel }}
                    </span>

                    <button
                        type="button"
                        :aria-label="translate(schema, plugin.t, 'pagination.next')"
                        :disabled="!meta.has_more || (meta.mode === 'load_more' && isLoadingMore)"
                        :data-tabula-load-more="meta.mode === 'load_more' ? 'true' : undefined"
                        class="inline-flex items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                        :class="isMinimal ? 'min-h-7 min-w-7 px-1.5' : 'min-h-9 min-w-9 px-2.5'"
                        @click="meta.mode === 'load_more' ? emit('loadMore') : emit('nextPage')"
                    >
                        <span>
                            {{
                                meta.mode === 'load_more'
                                    ? isLoadingMore
                                        ? translate(schema, plugin.t, 'pagination.loading_more')
                                        : translate(schema, plugin.t, 'pagination.load_more')
                                    : translate(schema, plugin.t, 'pagination.next')
                            }}
                        </span>
                        <component :is="nextIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                    </button>

                    <button
                        v-if="meta.mode === 'offset'"
                        type="button"
                        :aria-label="translate(schema, plugin.t, 'pagination.last')"
                        :disabled="!meta.has_more"
                        class="inline-flex items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                        :class="isMinimal ? 'min-h-7 min-w-7 px-1.5' : 'min-h-9 min-w-9 px-2.5'"
                        @click="emit('lastPage')"
                    >
                        <span class="hidden sm:inline">
                            {{ translate(schema, plugin.t, 'pagination.last') }}
                        </span>
                        <component :is="lastIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                    </button>
                </nav>
            </div>
        </template>
    </div>
</template>
