<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiChartType, TableChartSeries } from '../types/wire'
import TableChartRenderer from './TableChartRenderer.vue'

const ALL_AI_CHART_TYPES: readonly AiChartType[] = ['bar', 'line', 'area', 'donut']
const CHART_TYPE_LABELS: Record<AiChartType, string> = {
    bar: 'Bar',
    line: 'Line',
    area: 'Area',
    donut: 'Donut',
}

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const slots = defineSlots<{
    [key: `chart-${string}`]: ((props: { series: TableChartSeries }) => unknown) | undefined
}>()

const plugin = useTabulaContext()

const barChartIcon = computed(() => resolveIcon('barChart', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))

const isEnabled = computed(
    () => tableState.schema.value.charts_enabled || tableState.composedCharts.value.length > 0,
)
const isExpanded = computed(() => tableState.isChartsExpanded.value)
const seriesList = computed<TableChartSeries[]>(() => Object.values(tableState.charts.value))
const composedList = computed(() => tableState.composedCharts.value)
const allowedAiChartTypes = computed<readonly AiChartType[]>(
    () => tableState.schema.value.ai?.chart_types ?? ALL_AI_CHART_TYPES,
)

function getChartSlot(key: string) {
    return slots[`chart-${key}`]
}

function onChangeComposedChartType(key: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const nextType = target.value as AiChartType
    void tableState.updateComposedChartType(key, nextType)
}
</script>

<template>
    <section
        v-if="isEnabled"
        data-tabula-charts
        :aria-label="translate(tableState.schema.value, plugin.t, 'charts.title')"
        class="border-b border-tabula-border bg-tabula-surface-subtle/30 px-4 py-2.5 sm:px-5"
        :class="ui?.charts"
    >
        <div class="flex items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <component :is="barChartIcon" class="h-4 w-4 text-tabula-muted" />
                <span class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(tableState.schema.value, plugin.t, 'charts.title') }}
                </span>
            </div>

            <button
                type="button"
                data-tabula-charts-toggle
                :aria-expanded="isExpanded"
                class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="tableState.toggleCharts()"
            >
                <span>
                    {{
                        translate(
                            tableState.schema.value,
                            plugin.t,
                            isExpanded ? 'charts.hide' : 'charts.show',
                        )
                    }}
                </span>
                <component
                    :is="chevronDownIcon"
                    class="h-3.5 w-3.5 transition-transform"
                    :class="isExpanded ? 'rotate-180' : ''"
                />
            </button>
        </div>

        <div v-if="isExpanded" data-tabula-charts-body class="pt-3">
            <p
                v-if="seriesList.length === 0 && composedList.length === 0"
                class="py-3 text-center text-xs text-tabula-muted"
            >
                {{
                    tableState.isFetching.value
                        ? translate(tableState.schema.value, plugin.t, 'accessibility.loading')
                        : 'No chart data available.'
                }}
            </p>

            <div v-else class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <article
                    v-for="series in seriesList"
                    :key="series.key"
                    :data-tabula-chart-card="series.key"
                    class="flex flex-col gap-2 rounded-lg border border-tabula-border bg-tabula-surface p-3.5 shadow-2xs"
                >
                    <div class="flex items-center justify-between gap-2">
                        <h3 class="truncate text-xs font-semibold text-tabula-text">
                            {{ series.label }}
                        </h3>
                        <span class="text-[11px] uppercase tracking-wide text-tabula-muted">
                            {{ series.type }}
                        </span>
                    </div>

                    <slot
                        v-if="getChartSlot(series.key)"
                        :name="`chart-${series.key}`"
                        :series="series"
                    />

                    <TableChartRenderer
                        v-else
                        :series="series"
                        :locale="tableState.schema.value.locale"
                    />
                </article>

                <article
                    v-for="entry in composedList"
                    :key="entry.spec.key"
                    :data-tabula-chart-card="entry.spec.key"
                    data-tabula-chart-composed="true"
                    class="flex flex-col gap-2 rounded-lg border border-tabula-border bg-tabula-surface p-3.5 shadow-2xs"
                    :class="entry.isRefreshing ? 'opacity-60 transition-opacity' : ''"
                >
                    <div class="flex items-center justify-between gap-2">
                        <div class="flex min-w-0 items-center gap-1.5">
                            <h3 class="truncate text-xs font-semibold text-tabula-text">
                                {{ entry.spec.title }}
                            </h3>
                            <span
                                data-tabula-chart-ai-badge
                                class="inline-flex shrink-0 items-center rounded-full bg-tabula-accent/15 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-tabula-accent"
                            >
                                {{ translate(tableState.schema.value, plugin.t, 'ai.chart_badge') }}
                            </span>
                        </div>

                        <div class="flex shrink-0 items-center gap-1">
                            <select
                                v-if="allowedAiChartTypes.length > 0"
                                data-tabula-chart-type-switch
                                :value="entry.spec.chart_type"
                                :aria-label="`Chart type for ${entry.spec.title}`"
                                :disabled="entry.isRefreshing"
                                class="min-h-7 rounded border border-tabula-border bg-tabula-surface px-1.5 py-0.5 text-[11px] text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="onChangeComposedChartType(entry.spec.key, $event)"
                            >
                                <option
                                    v-for="typeOpt in allowedAiChartTypes"
                                    :key="typeOpt"
                                    :value="typeOpt"
                                >
                                    {{ CHART_TYPE_LABELS[typeOpt] }}
                                </option>
                            </select>

                            <button
                                type="button"
                                data-tabula-chart-remove
                                :aria-label="`${translate(tableState.schema.value, plugin.t, 'ai.chart_remove')}: ${entry.spec.title}`"
                                :title="translate(tableState.schema.value, plugin.t, 'ai.chart_remove')"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="tableState.removeComposedChart(entry.spec.key)"
                            >
                                <component :is="closeIcon" class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>

                    <p
                        v-if="entry.preview.currency_warning !== null"
                        class="rounded border border-amber-300 bg-amber-50/80 px-2 py-1 text-[11px] text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        {{ entry.preview.currency_warning.message }}
                    </p>

                    <TableChartRenderer
                        :series="entry.preview.series"
                        :multi-series="entry.preview.multi_series"
                        :chart-type="entry.spec.chart_type"
                        :pie-style="entry.spec.pie_style"
                        :title="entry.spec.title"
                        :locale="tableState.schema.value.locale"
                    />
                </article>
            </div>
        </div>
    </section>
</template>
