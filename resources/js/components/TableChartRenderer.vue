<script setup lang="ts">
import { computed } from 'vue'
import type { AiChartType, TableChartPoint, TableChartSeries } from '../types/wire'
import {
    DONUT_RADIUS,
    PIE_RADIUS,
    computeBarRects,
    computeDonutSlices,
    computeGroupedBarGroups,
    computeLineCoords,
    computeMultiLineSeries,
    formatChartMetricValue,
    normalizeChartPoints,
    resolveChartColor,
} from '../utils/chartGeometry'

const props = withDefaults(
    defineProps<{
        series?: TableChartSeries | null | undefined
        multiSeries?: readonly TableChartSeries[] | undefined
        chartType?: AiChartType | undefined
        pieStyle?: boolean | undefined
        title?: string | undefined
        locale?: string | undefined
    }>(),
    {
        series: null,
        multiSeries: undefined,
        chartType: undefined,
        pieStyle: undefined,
        title: undefined,
        locale: 'en',
    },
)

const resolvedLocale = computed<string>(() => props.locale || 'en')

const activeMultiSeries = computed<readonly TableChartSeries[] | null>(() =>
    props.multiSeries && props.multiSeries.length > 0 ? props.multiSeries : null,
)

const resolvedType = computed<AiChartType>(
    () => props.chartType ?? props.series?.type ?? activeMultiSeries.value?.[0]?.type ?? 'bar',
)

const resolvedTitle = computed<string>(
    () => props.title ?? props.series?.label ?? activeMultiSeries.value?.[0]?.label ?? 'Chart',
)

const isPieStyle = computed<boolean>(() =>
    Boolean(props.pieStyle ?? props.series?.meta?.['pie_style']),
)

const isMultiSeriesChart = computed<boolean>(
    () => activeMultiSeries.value !== null && resolvedType.value !== 'donut',
)

const singlePoints = computed<TableChartPoint[]>(() =>
    props.series ? normalizeChartPoints(props.series) : [],
)

const donutRadius = computed<number>(() => (isPieStyle.value ? PIE_RADIUS : DONUT_RADIUS))
const donutStrokeWidth = computed<number>(() => (isPieStyle.value ? 40 : 14))
const donutSlices = computed(() => computeDonutSlices(singlePoints.value, isPieStyle.value))

const singleLineGeometry = computed(() => computeLineCoords(singlePoints.value))
const singleBarRects = computed(() => computeBarRects(singlePoints.value))

const groupedBarSlots = computed(() =>
    activeMultiSeries.value ? computeGroupedBarGroups(activeMultiSeries.value) : [],
)
const multiLineSeries = computed(() =>
    activeMultiSeries.value ? computeMultiLineSeries(activeMultiSeries.value) : [],
)

const multiSeriesLegend = computed(() =>
    (activeMultiSeries.value ?? []).map((item, idx) => ({
        key: item.key,
        label: item.label,
        color: resolveChartColor(
            typeof item.meta?.['tone'] === 'string' ? item.meta['tone'] : undefined,
            idx,
        ),
    })),
)

const multiSeriesTableRows = computed(() => {
    const seriesList = activeMultiSeries.value
    if (!seriesList || seriesList.length === 0) {
        return []
    }
    const pointMaps = seriesList.map((entry) => {
        const map = new Map<string, TableChartPoint>()
        for (const pt of normalizeChartPoints(entry)) {
            if (!map.has(pt.label)) {
                map.set(pt.label, pt)
            }
        }
        return map
    })

    const orderedLabels: string[] = []
    const seen = new Set<string>()
    for (const entry of seriesList) {
        for (const pt of normalizeChartPoints(entry)) {
            if (!seen.has(pt.label)) {
                seen.add(pt.label)
                orderedLabels.push(pt.label)
            }
        }
    }

    return orderedLabels.map((label) => ({
        label,
        cells: seriesList.map((entry, idx) => {
            const pt = pointMaps[idx]?.get(label) ?? { label, value: 0 }
            return {
                seriesKey: entry.key,
                formatted: formatPointValue(pt, entry.meta),
            }
        }),
    }))
})

const multiAxisLabels = computed<string[]>(() => {
    if (groupedBarSlots.value.length > 0) {
        return groupedBarSlots.value.map((slot) => slot.label)
    }
    const firstSeries = multiLineSeries.value[0]
    return firstSeries ? firstSeries.coords.map((coord) => coord.point.label) : []
})

function formatPointValue(
    point: TableChartPoint,
    seriesMeta?: Record<string, unknown>,
): string {
    if (typeof point.formatted === 'string' && point.formatted !== '') {
        return point.formatted
    }
    const effectiveMeta =
        typeof point.currency === 'string' && point.currency.trim() !== ''
            ? { ...(seriesMeta ?? {}), format: 'money', currency: point.currency }
            : seriesMeta
    return formatChartMetricValue(point.value, effectiveMeta, resolvedLocale.value)
}
</script>

<template>
    <div class="space-y-2">
        <div
            v-if="resolvedType === 'donut'"
            class="flex items-center gap-4 pt-1"
        >
            <svg
                data-tabula-chart-svg="donut"
                viewBox="0 0 120 120"
                role="img"
                :aria-label="`${resolvedTitle} ${isPieStyle ? 'pie' : 'donut'} chart`"
                class="h-24 w-24 shrink-0"
            >
                <circle
                    cx="60"
                    cy="60"
                    :r="donutRadius"
                    fill="none"
                    stroke="currentColor"
                    :stroke-width="donutStrokeWidth"
                    class="text-tabula-surface-subtle"
                />
                <g transform="rotate(-90 60 60)">
                    <circle
                        v-for="(slice, idx) in donutSlices"
                        :key="idx"
                        cx="60"
                        cy="60"
                        :r="donutRadius"
                        fill="none"
                        :stroke="slice.color"
                        :stroke-width="donutStrokeWidth"
                        :stroke-dasharray="slice.dashArray"
                        :stroke-dashoffset="slice.dashOffset"
                    >
                        <title>
                            {{ slice.point.label }}: {{ formatPointValue(slice.point, props.series?.meta) }} ({{ slice.percent }}%)
                        </title>
                    </circle>
                </g>
            </svg>

            <ul data-tabula-chart-legend class="min-w-0 flex-1 space-y-1 text-xs">
                <li
                    v-for="(pt, idx) in singlePoints"
                    :key="`donut-legend-${idx}`"
                    class="flex items-center justify-between gap-2"
                >
                    <span class="flex min-w-0 items-center gap-1.5">
                        <span
                            class="h-2.5 w-2.5 shrink-0 rounded-full"
                            :style="{ backgroundColor: resolveChartColor(pt.tone, idx) }"
                        />
                        <span class="truncate text-tabula-text">{{ pt.label }}</span>
                    </span>
                    <span class="shrink-0 font-mono tabular-nums text-tabula-muted">
                        {{ formatPointValue(pt, props.series?.meta) }}
                    </span>
                </li>
            </ul>
        </div>

        <div v-else-if="isMultiSeriesChart && (resolvedType === 'line' || resolvedType === 'area')" class="space-y-2">
            <svg
                :data-tabula-chart-svg="resolvedType"
                viewBox="0 0 280 120"
                role="img"
                :aria-label="`${resolvedTitle} ${resolvedType} chart`"
                class="h-28 w-full overflow-visible"
            >
                <line
                    x1="12"
                    y1="104"
                    x2="268"
                    y2="104"
                    stroke="currentColor"
                    stroke-opacity="0.2"
                    stroke-width="1"
                />
                <template v-for="item in multiLineSeries" :key="item.seriesKey">
                    <path
                        v-if="resolvedType === 'area' && item.areaPath"
                        :d="item.areaPath"
                        :fill="item.color"
                        fill-opacity="0.16"
                    />
                    <polyline
                        v-if="item.polyline"
                        fill="none"
                        :stroke="item.color"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        :points="item.polyline"
                    />
                    <circle
                        v-for="(coord, idx) in item.coords"
                        :key="`${item.seriesKey}-${idx}`"
                        :cx="coord.x"
                        :cy="coord.y"
                        r="3"
                        :fill="item.color"
                    >
                        <title>
                            {{ item.seriesLabel }} — {{ coord.point.label }}: {{ formatPointValue(coord.point, item.meta) }}
                        </title>
                    </circle>
                </template>
            </svg>

            <div class="flex items-center justify-between gap-2 text-[11px] text-tabula-muted">
                <span v-if="multiAxisLabels.length > 0" class="truncate">
                    {{ multiAxisLabels[0] }}
                </span>
                <span v-if="multiAxisLabels.length > 1" class="truncate">
                    {{ multiAxisLabels[multiAxisLabels.length - 1] }}
                </span>
            </div>

            <ul data-tabula-chart-legend class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-tabula-muted">
                <li
                    v-for="item in multiSeriesLegend"
                    :key="item.key"
                    class="inline-flex items-center gap-1.5"
                >
                    <span
                        class="h-2 w-2 shrink-0 rounded-full"
                        :style="{ backgroundColor: item.color }"
                    />
                    <span class="text-tabula-text">{{ item.label }}</span>
                </li>
            </ul>
        </div>

        <div v-else-if="isMultiSeriesChart" class="space-y-2">
            <svg
                data-tabula-chart-svg="bar"
                viewBox="0 0 280 120"
                role="img"
                :aria-label="`${resolvedTitle} grouped bar chart`"
                class="h-28 w-full overflow-visible"
            >
                <line
                    x1="12"
                    y1="104"
                    x2="268"
                    y2="104"
                    stroke="currentColor"
                    stroke-opacity="0.2"
                    stroke-width="1"
                />
                <g v-for="(slot, sIdx) in groupedBarSlots" :key="sIdx">
                    <rect
                        v-for="(bar, bIdx) in slot.bars"
                        :key="`${sIdx}-${bIdx}`"
                        :x="bar.x"
                        :y="bar.y"
                        :width="bar.width"
                        :height="bar.height"
                        rx="2"
                        :fill="bar.color"
                    >
                        <title>
                            {{ bar.seriesLabel }} — {{ bar.point.label }}: {{ formatPointValue(bar.point, bar.meta) }}
                        </title>
                    </rect>
                </g>
            </svg>

            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-tabula-muted">
                <span
                    v-for="(label, idx) in multiAxisLabels.slice(0, 6)"
                    :key="`multi-bar-lbl-${idx}`"
                    class="truncate"
                >
                    {{ label }}
                </span>
            </div>

            <ul data-tabula-chart-legend class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-tabula-muted">
                <li
                    v-for="item in multiSeriesLegend"
                    :key="item.key"
                    class="inline-flex items-center gap-1.5"
                >
                    <span
                        class="h-2 w-2 shrink-0 rounded-full"
                        :style="{ backgroundColor: item.color }"
                    />
                    <span class="text-tabula-text">{{ item.label }}</span>
                </li>
            </ul>
        </div>

        <div v-else-if="resolvedType === 'line' || resolvedType === 'area'" class="space-y-1.5">
            <svg
                :data-tabula-chart-svg="resolvedType"
                viewBox="0 0 280 120"
                role="img"
                :aria-label="`${resolvedTitle} ${resolvedType} chart`"
                class="h-28 w-full overflow-visible"
            >
                <line
                    x1="12"
                    y1="104"
                    x2="268"
                    y2="104"
                    stroke="currentColor"
                    stroke-opacity="0.2"
                    stroke-width="1"
                />
                <path
                    v-if="resolvedType === 'area' && singleLineGeometry.areaPath"
                    :d="singleLineGeometry.areaPath"
                    fill="#2563eb"
                    fill-opacity="0.18"
                />
                <polyline
                    v-if="singleLineGeometry.polyline"
                    fill="none"
                    stroke="#2563eb"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    :points="singleLineGeometry.polyline"
                />
                <circle
                    v-for="(coord, idx) in singleLineGeometry.coords"
                    :key="idx"
                    :cx="coord.x"
                    :cy="coord.y"
                    r="3.2"
                    :fill="coord.color"
                >
                    <title>{{ coord.point.label }}: {{ formatPointValue(coord.point, props.series?.meta) }}</title>
                </circle>
            </svg>

            <div class="flex items-center justify-between gap-2 text-[11px] text-tabula-muted">
                <span v-if="singlePoints.length > 0" class="truncate">
                    {{ singlePoints[0]?.label }}
                </span>
                <span v-if="singlePoints.length > 1" class="truncate">
                    {{ singlePoints[singlePoints.length - 1]?.label }}
                </span>
            </div>
        </div>

        <div v-else class="space-y-1.5">
            <svg
                data-tabula-chart-svg="bar"
                viewBox="0 0 280 120"
                role="img"
                :aria-label="`${resolvedTitle} bar chart`"
                class="h-28 w-full overflow-visible"
            >
                <line
                    x1="12"
                    y1="104"
                    x2="268"
                    y2="104"
                    stroke="currentColor"
                    stroke-opacity="0.2"
                    stroke-width="1"
                />
                <rect
                    v-for="(bar, idx) in singleBarRects"
                    :key="idx"
                    :x="bar.x"
                    :y="bar.y"
                    :width="bar.width"
                    :height="bar.height"
                    rx="2"
                    :fill="bar.color"
                >
                    <title>{{ bar.point.label }}: {{ formatPointValue(bar.point, props.series?.meta) }}</title>
                </rect>
            </svg>

            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-tabula-muted">
                <span
                    v-for="(pt, idx) in singlePoints.slice(0, 6)"
                    :key="`single-bar-lbl-${idx}`"
                    class="truncate"
                >
                    {{ pt.label }}
                </span>
            </div>
        </div>

        <table
            v-if="isMultiSeriesChart && multiSeriesTableRows.length > 0"
            class="sr-only"
            data-tabula-chart-sr-table
        >
            <caption>{{ resolvedTitle }}</caption>
            <thead>
                <tr>
                    <th scope="col">Bucket</th>
                    <th v-for="s in activeMultiSeries" :key="s.key" scope="col">
                        {{ s.label }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, idx) in multiSeriesTableRows" :key="idx">
                    <th scope="row">{{ row.label }}</th>
                    <td v-for="cell in row.cells" :key="cell.seriesKey">
                        {{ cell.formatted }}
                    </td>
                </tr>
            </tbody>
        </table>
        <table
            v-else-if="singlePoints.length > 0"
            class="sr-only"
            data-tabula-chart-sr-table
        >
            <caption>{{ resolvedTitle }}</caption>
            <thead>
                <tr>
                    <th scope="col">Bucket</th>
                    <th scope="col">Value</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(pt, idx) in singlePoints" :key="idx">
                    <th scope="row">{{ pt.label }}</th>
                    <td>{{ formatPointValue(pt, props.series?.meta) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
