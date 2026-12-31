<script setup lang="ts">
import { computed } from 'vue'
import { getCurrencyExponent } from '../formatters'
import type { AiChartType, TableChartPoint, TableChartSeries } from '../types/wire'
import { isChartPointInteractive, toChartCompositeKey } from '../utils/chartCrossFilter'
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
        interactive?: boolean | undefined
        activeKeys?: ReadonlySet<string> | readonly string[] | undefined
        activeCompositeKeys?: ReadonlySet<string> | readonly string[] | undefined
        isPointInteractive?:
            | ((point: TableChartPoint, series?: TableChartSeries) => boolean)
            | undefined
    }>(),
    {
        series: null,
        multiSeries: undefined,
        chartType: undefined,
        pieStyle: undefined,
        title: undefined,
        locale: 'en',
        interactive: false,
        activeKeys: undefined,
        activeCompositeKeys: undefined,
        isPointInteractive: undefined,
    },
)

const emit = defineEmits<{
    selectPoint: [
        payload: {
            point: TableChartPoint
            series: TableChartSeries
            seriesKey: string
            event: MouseEvent | KeyboardEvent
        },
    ]
}>()

const resolvedLocale = computed<string>(() => props.locale || 'en')

const activeMultiSeries = computed<readonly TableChartSeries[] | null>(() =>
    props.multiSeries && props.multiSeries.length > 0 ? props.multiSeries : null,
)

const multiSeriesByKey = computed<Map<string, TableChartSeries>>(() => {
    const map = new Map<string, TableChartSeries>()
    for (const item of activeMultiSeries.value ?? []) {
        map.set(item.key, item)
    }
    return map
})

const activeKeySet = computed<ReadonlySet<string>>(() => {
    if (!props.activeKeys) {
        return new Set<string>()
    }
    return props.activeKeys instanceof Set ? props.activeKeys : new Set(props.activeKeys)
})

const activeCompositeKeySet = computed<ReadonlySet<string>>(() => {
    if (!props.activeCompositeKeys) {
        return new Set<string>()
    }
    return props.activeCompositeKeys instanceof Set
        ? props.activeCompositeKeys
        : new Set(props.activeCompositeKeys)
})

const hasAnyActiveFilter = computed<boolean>(
    () => props.interactive && (activeKeySet.value.size > 0 || activeCompositeKeySet.value.size > 0),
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

function formatCompactAxisTick(
    value: number,
    seriesMeta?: Record<string, unknown>,
): string {
    if (!Number.isFinite(value)) {
        return '—'
    }
    if (seriesMeta?.['format'] === 'money') {
        const currency =
            typeof seriesMeta['currency'] === 'string' && seriesMeta['currency'].trim() !== ''
                ? seriesMeta['currency'].trim().toUpperCase()
                : 'USD'
        const inCents = seriesMeta['in_cents'] !== false
        const exponent = getCurrencyExponent(currency)
        const majorAmount = inCents ? value / 10 ** exponent : value
        if (/^[A-Z]{3}$/.test(currency)) {
            try {
                return new Intl.NumberFormat(resolvedLocale.value, {
                    style: 'currency',
                    currency,
                    notation: 'compact',
                    maximumFractionDigits: majorAmount === 0 ? 0 : 1,
                }).format(majorAmount)
            } catch {
                // Fall through to compact numeric formatting.
            }
        }
        try {
            return `${currency} ${new Intl.NumberFormat(resolvedLocale.value, {
                notation: 'compact',
                maximumFractionDigits: majorAmount === 0 ? 0 : 1,
            }).format(majorAmount)}`
        } catch {
            return formatChartMetricValue(value, seriesMeta, resolvedLocale.value)
        }
    }

    const unit =
        typeof seriesMeta?.['unit'] === 'string' && seriesMeta['unit'].trim() !== ''
            ? seriesMeta['unit'].trim()
            : undefined
    try {
        const formatted = new Intl.NumberFormat(resolvedLocale.value, {
            notation: 'compact',
            maximumFractionDigits: value === 0 ? 0 : 1,
        }).format(value)
        return unit !== undefined ? `${formatted} ${unit}` : formatted
    } catch {
        return formatChartMetricValue(value, seriesMeta, resolvedLocale.value)
    }
}

function buildYAxisTicks(
    maxVal: number,
    seriesMeta?: Record<string, unknown>,
): Array<{ y: number; label: string }> {
    const midVal =
        seriesMeta?.['format'] === 'money' || !Number.isInteger(maxVal)
            ? maxVal / 2
            : Math.round(maxVal / 2)
    return [
        { y: 16, label: formatCompactAxisTick(maxVal, seriesMeta) },
        { y: 60, label: formatCompactAxisTick(midVal, seriesMeta) },
        { y: 104, label: formatCompactAxisTick(0, seriesMeta) },
    ]
}

const singleBarTicks = computed(() => {
    const maxVal = Math.max(1, ...singlePoints.value.map((pt) => Math.max(0, pt.value)))
    return buildYAxisTicks(maxVal, props.series?.meta)
})

const groupedBarTicks = computed(() => {
    let maxVal = 1
    for (const slot of groupedBarSlots.value) {
        for (const bar of slot.bars) {
            if (bar.point.value > maxVal) {
                maxVal = bar.point.value
            }
        }
    }
    return buildYAxisTicks(maxVal, activeMultiSeries.value?.[0]?.meta)
})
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

function getTargetSeries(seriesKey?: string): TableChartSeries | null {
    if (seriesKey !== undefined) {
        return multiSeriesByKey.value.get(seriesKey) ?? null
    }
    return props.series ?? null
}

function canInteract(point: TableChartPoint, targetSeries: TableChartSeries | null): boolean {
    if (!props.interactive || !targetSeries) {
        return false
    }
    if (props.isPointInteractive) {
        return props.isPointInteractive(point, targetSeries)
    }
    return isChartPointInteractive(targetSeries, point)
}

function isPointActive(point: TableChartPoint, seriesKey?: string): boolean {
    if (!props.interactive || point.key === undefined) {
        return false
    }
    if (activeCompositeKeySet.value.size > 0 && seriesKey !== undefined) {
        return activeCompositeKeySet.value.has(toChartCompositeKey(seriesKey, point.key))
    }
    return activeKeySet.value.has(point.key)
}

function pointOpacity(point: TableChartPoint, seriesKey?: string): number | undefined {
    if (!hasAnyActiveFilter.value) {
        return undefined
    }
    return isPointActive(point, seriesKey) ? 1 : 0.72
}

const hasInteractivePoints = computed<boolean>(() => {
    if (!props.interactive) {
        return false
    }
    if (resolvedType.value === 'donut') {
        return donutSlices.value.some((slice) => canInteract(slice.point, props.series))
    }
    if (isMultiSeriesChart.value && (resolvedType.value === 'line' || resolvedType.value === 'area')) {
        return multiLineSeries.value.some((item) => {
            const target = getTargetSeries(item.seriesKey)
            return item.coords.some((coord) => canInteract(coord.point, target))
        })
    }
    if (isMultiSeriesChart.value) {
        return groupedBarSlots.value.some((slot) =>
            slot.bars.some((bar) => canInteract(bar.point, getTargetSeries(bar.seriesKey))),
        )
    }
    if (resolvedType.value === 'line' || resolvedType.value === 'area') {
        return singleLineGeometry.value.coords.some((coord) =>
            canInteract(coord.point, props.series),
        )
    }
    return singleBarRects.value.some((bar) => canInteract(bar.point, props.series))
})

function getBarHitRect(bar: { x: number; y: number; width: number; height: number }): {
    x: number
    y: number
    width: number
    height: number
} {
    const width = Math.max(bar.width, 24)
    const x = Math.min(Math.max(0, bar.x - (width - bar.width) / 2), 280 - width)
    const height = Math.max(bar.height, 24)
    const baseY = bar.y + bar.height
    const y = Math.max(0, baseY - height)
    return { x, y, width, height }
}

function pointAriaLabel(
    point: TableChartPoint,
    targetSeries: TableChartSeries | null,
    seriesLabel?: string,
): string {
    const formatted = formatPointValue(point, targetSeries?.meta)
    return seriesLabel ? `${seriesLabel} — ${point.label}: ${formatted}` : `${point.label}: ${formatted}`
}

function onSelectPoint(
    point: TableChartPoint,
    targetSeries: TableChartSeries | null,
    event: MouseEvent | KeyboardEvent,
): void {
    if (!canInteract(point, targetSeries) || !targetSeries) {
        return
    }
    emit('selectPoint', {
        point,
        series: targetSeries,
        seriesKey: targetSeries.key,
        event,
    })
}

function onPointKeydown(
    point: TableChartPoint,
    targetSeries: TableChartSeries | null,
    event: KeyboardEvent,
): void {
    if (event.key !== 'Enter' && event.key !== ' ') {
        return
    }
    if (!canInteract(point, targetSeries) || !targetSeries) {
        return
    }
    event.preventDefault()
    emit('selectPoint', {
        point,
        series: targetSeries,
        seriesKey: targetSeries.key,
        event,
    })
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
                :role="hasInteractivePoints ? 'group' : 'img'"
                :aria-label="`${resolvedTitle} ${isPieStyle ? 'pie' : 'donut'} chart`"
                class="h-24 w-24 shrink-0 overflow-visible"
            >
                <circle
                    cx="60"
                    cy="60"
                    :r="donutRadius"
                    fill="none"
                    stroke="currentColor"
                    :stroke-width="donutStrokeWidth"
                    :aria-hidden="hasInteractivePoints ? 'true' : undefined"
                    class="text-tabula-surface-subtle"
                />
                <g transform="rotate(-90 60 60)" pointer-events="none" aria-hidden="true">
                    <circle
                        v-for="(slice, idx) in donutSlices"
                        :key="`active-ring-${idx}`"
                        v-show="isPointActive(slice.point, props.series?.key)"
                        cx="60"
                        cy="60"
                        :r="donutRadius"
                        fill="none"
                        stroke="var(--color-tabula-text)"
                        :stroke-width="donutStrokeWidth + 4"
                        :stroke-dasharray="slice.dashArray"
                        :stroke-dashoffset="slice.dashOffset"
                    />
                </g>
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
                        :opacity="pointOpacity(slice.point, props.series?.key)"
                        :role="canInteract(slice.point, props.series) ? 'button' : undefined"
                        :tabindex="canInteract(slice.point, props.series) ? 0 : undefined"
                        :aria-pressed="
                            canInteract(slice.point, props.series)
                                ? isPointActive(slice.point, props.series?.key)
                                : undefined
                        "
                        :aria-label="
                            canInteract(slice.point, props.series)
                                ? pointAriaLabel(slice.point, props.series)
                                : undefined
                        "
                        :data-tabula-chart-point-key="slice.point.key ?? undefined"
                        :data-tabula-chart-interactive="
                            canInteract(slice.point, props.series) ? 'true' : undefined
                        "
                        :data-tabula-chart-active="
                            isPointActive(slice.point, props.series?.key) ? 'true' : undefined
                        "
                        :class="
                            canInteract(slice.point, props.series)
                                ? 'cursor-pointer transition-opacity focus-visible:outline-2 focus-visible:outline-tabula-accent'
                                : hasAnyActiveFilter
                                  ? 'transition-opacity'
                                  : undefined
                        "
                        @click="onSelectPoint(slice.point, props.series, $event)"
                        @keydown="onPointKeydown(slice.point, props.series, $event)"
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
                    <button
                        v-if="canInteract(pt, props.series)"
                        type="button"
                        :aria-pressed="isPointActive(pt, props.series?.key)"
                        :data-tabula-chart-legend-key="pt.key ?? undefined"
                        :data-tabula-chart-active="
                            isPointActive(pt, props.series?.key) ? 'true' : undefined
                        "
                        class="flex min-h-6 w-full items-center justify-between gap-2 rounded px-1 py-0.5 text-start transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="[
                            isPointActive(pt, props.series?.key)
                                ? 'bg-tabula-accent/10 font-semibold ring-1 ring-inset ring-tabula-text/60'
                                : '',
                            hasAnyActiveFilter && !isPointActive(pt, props.series?.key)
                                ? 'text-tabula-muted'
                                : '',
                        ]"
                        @click="onSelectPoint(pt, props.series, $event)"
                    >
                        <span class="flex min-w-0 items-center gap-1.5">
                            <span
                                class="h-2.5 w-2.5 shrink-0 rounded-full"
                                :style="{ backgroundColor: resolveChartColor(pt.tone, idx) }"
                                aria-hidden="true"
                            />
                            <span
                                class="truncate"
                                :class="
                                    hasAnyActiveFilter && !isPointActive(pt, props.series?.key)
                                        ? 'text-tabula-muted'
                                        : 'text-tabula-text'
                                "
                            >
                                {{ pt.label }}
                            </span>
                        </span>
                        <span class="shrink-0 font-mono tabular-nums text-tabula-muted">
                            {{ formatPointValue(pt, props.series?.meta) }}
                        </span>
                    </button>
                    <template v-else>
                        <span class="flex min-w-0 items-center gap-1.5">
                            <span
                                class="h-2.5 w-2.5 shrink-0 rounded-full"
                                :style="{ backgroundColor: resolveChartColor(pt.tone, idx) }"
                                aria-hidden="true"
                            />
                            <span
                                class="truncate"
                                :class="hasAnyActiveFilter ? 'text-tabula-muted' : 'text-tabula-text'"
                            >
                                {{ pt.label }}
                            </span>
                        </span>
                        <span class="shrink-0 font-mono tabular-nums text-tabula-muted">
                            {{ formatPointValue(pt, props.series?.meta) }}
                        </span>
                    </template>
                </li>
            </ul>
        </div>

        <div v-else-if="isMultiSeriesChart && (resolvedType === 'line' || resolvedType === 'area')" class="space-y-2">
            <svg
                :data-tabula-chart-svg="resolvedType"
                viewBox="0 0 280 120"
                :role="hasInteractivePoints ? 'group' : 'img'"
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
                    :aria-hidden="hasInteractivePoints ? 'true' : undefined"
                />
                <template v-for="item in multiLineSeries" :key="item.seriesKey">
                    <path
                        v-if="resolvedType === 'area' && item.areaPath"
                        :d="item.areaPath"
                        :fill="item.color"
                        fill-opacity="0.16"
                        :aria-hidden="hasInteractivePoints ? 'true' : undefined"
                    />
                    <polyline
                        v-if="item.polyline"
                        fill="none"
                        :stroke="item.color"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                        :points="item.polyline"
                        :aria-hidden="hasInteractivePoints ? 'true' : undefined"
                    />
                    <g v-for="(coord, idx) in item.coords" :key="`${item.seriesKey}-${idx}`">
                        <circle
                            v-if="canInteract(coord.point, getTargetSeries(item.seriesKey))"
                            :cx="coord.x"
                            :cy="coord.y"
                            r="12"
                            fill="transparent"
                            aria-hidden="true"
                            class="cursor-pointer"
                            @click="onSelectPoint(coord.point, getTargetSeries(item.seriesKey), $event)"
                        />
                        <circle
                            :cx="coord.x"
                            :cy="coord.y"
                            :r="isPointActive(coord.point, item.seriesKey) ? 4.4 : 3"
                            :fill="item.color"
                            :stroke="
                                isPointActive(coord.point, item.seriesKey)
                                    ? 'var(--color-tabula-text)'
                                    : undefined
                            "
                            :stroke-width="isPointActive(coord.point, item.seriesKey) ? 2 : undefined"
                            :opacity="pointOpacity(coord.point, item.seriesKey)"
                            :role="canInteract(coord.point, getTargetSeries(item.seriesKey)) ? 'button' : undefined"
                            :tabindex="canInteract(coord.point, getTargetSeries(item.seriesKey)) ? 0 : undefined"
                            :aria-pressed="
                                canInteract(coord.point, getTargetSeries(item.seriesKey))
                                    ? isPointActive(coord.point, item.seriesKey)
                                    : undefined
                            "
                            :aria-label="
                                canInteract(coord.point, getTargetSeries(item.seriesKey))
                                    ? pointAriaLabel(
                                          coord.point,
                                          getTargetSeries(item.seriesKey),
                                          item.seriesLabel,
                                      )
                                    : undefined
                            "
                            :data-tabula-chart-point-key="coord.point.key ?? undefined"
                            :data-tabula-chart-series-key="props.interactive ? item.seriesKey : undefined"
                            :data-tabula-chart-interactive="
                                canInteract(coord.point, getTargetSeries(item.seriesKey))
                                    ? 'true'
                                    : undefined
                            "
                            :data-tabula-chart-active="
                                isPointActive(coord.point, item.seriesKey) ? 'true' : undefined
                            "
                            :class="
                                canInteract(coord.point, getTargetSeries(item.seriesKey))
                                    ? 'cursor-pointer transition-opacity focus-visible:outline-2 focus-visible:outline-tabula-accent'
                                    : hasAnyActiveFilter
                                      ? 'transition-opacity'
                                      : undefined
                            "
                            @click="onSelectPoint(coord.point, getTargetSeries(item.seriesKey), $event)"
                            @keydown="onPointKeydown(coord.point, getTargetSeries(item.seriesKey), $event)"
                        >
                            <title>
                                {{ item.seriesLabel }} — {{ coord.point.label }}: {{ formatPointValue(coord.point, item.meta) }}
                            </title>
                        </circle>
                    </g>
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
                viewBox="0 0 324 132"
                :role="hasInteractivePoints ? 'group' : 'img'"
                :aria-label="`${resolvedTitle} grouped bar chart`"
                class="h-32 w-full overflow-visible"
            >
                <g aria-hidden="true">
                    <template v-for="(tick, tIdx) in groupedBarTicks" :key="`mb-tick-${tIdx}`">
                        <line
                            x1="48"
                            :y1="tick.y + 12"
                            x2="304"
                            :y2="tick.y + 12"
                            stroke="currentColor"
                            :stroke-opacity="tick.y === 104 ? 0.2 : 0.1"
                            :stroke-dasharray="tick.y === 104 ? undefined : '2 2'"
                            stroke-width="1"
                        />
                        <text
                            x="44"
                            :y="tick.y + 15"
                            text-anchor="end"
                            font-size="8"
                            class="fill-tabula-muted tabular-nums"
                        >
                            {{ tick.label }}
                        </text>
                    </template>
                </g>
                <g transform="translate(36, 12)">
                    <g v-for="(slot, sIdx) in groupedBarSlots" :key="sIdx">
                        <rect
                            v-for="(bar, bIdx) in slot.bars"
                            v-show="canInteract(bar.point, getTargetSeries(bar.seriesKey))"
                            :key="`hit-${sIdx}-${bIdx}`"
                            :x="getBarHitRect(bar).x"
                            :y="getBarHitRect(bar).y"
                            :width="getBarHitRect(bar).width"
                            :height="getBarHitRect(bar).height"
                            fill="transparent"
                            aria-hidden="true"
                            class="cursor-pointer"
                            @click="onSelectPoint(bar.point, getTargetSeries(bar.seriesKey), $event)"
                        />
                        <rect
                            v-for="(bar, bIdx) in slot.bars"
                            :key="`${sIdx}-${bIdx}`"
                            :x="bar.x"
                            :y="bar.y"
                            :width="bar.width"
                            :height="bar.height"
                            rx="2"
                            :fill="bar.color"
                            :stroke="
                                isPointActive(bar.point, bar.seriesKey)
                                    ? 'var(--color-tabula-text)'
                                    : undefined
                            "
                            :stroke-width="isPointActive(bar.point, bar.seriesKey) ? 2 : undefined"
                            :opacity="pointOpacity(bar.point, bar.seriesKey)"
                            :role="canInteract(bar.point, getTargetSeries(bar.seriesKey)) ? 'button' : undefined"
                            :tabindex="canInteract(bar.point, getTargetSeries(bar.seriesKey)) ? 0 : undefined"
                            :aria-pressed="
                                canInteract(bar.point, getTargetSeries(bar.seriesKey))
                                    ? isPointActive(bar.point, bar.seriesKey)
                                    : undefined
                            "
                            :aria-label="
                                canInteract(bar.point, getTargetSeries(bar.seriesKey))
                                    ? pointAriaLabel(
                                          bar.point,
                                          getTargetSeries(bar.seriesKey),
                                          bar.seriesLabel,
                                      )
                                    : undefined
                            "
                            :data-tabula-chart-point-key="bar.point.key ?? undefined"
                            :data-tabula-chart-series-key="props.interactive ? bar.seriesKey : undefined"
                            :data-tabula-chart-interactive="
                                canInteract(bar.point, getTargetSeries(bar.seriesKey))
                                    ? 'true'
                                    : undefined
                            "
                            :data-tabula-chart-active="
                                isPointActive(bar.point, bar.seriesKey) ? 'true' : undefined
                            "
                            :class="
                                canInteract(bar.point, getTargetSeries(bar.seriesKey))
                                    ? 'cursor-pointer transition-opacity focus-visible:outline-2 focus-visible:outline-tabula-accent'
                                    : hasAnyActiveFilter
                                      ? 'transition-opacity'
                                      : undefined
                            "
                            @click="onSelectPoint(bar.point, getTargetSeries(bar.seriesKey), $event)"
                            @keydown="onPointKeydown(bar.point, getTargetSeries(bar.seriesKey), $event)"
                        >
                            <title>
                                {{ bar.seriesLabel }} — {{ bar.point.label }}: {{ formatPointValue(bar.point, bar.meta) }}
                            </title>
                        </rect>
                        <text
                            v-for="(bar, bIdx) in slot.bars"
                            v-show="bar.point.value > 0 && bar.width >= 18"
                            :key="`lbl-${sIdx}-${bIdx}`"
                            :x="bar.x + bar.width / 2"
                            :y="Math.max(-2, bar.y - 3)"
                            text-anchor="middle"
                            :font-size="slot.bars.length > 1 ? 7 : 8"
                            class="pointer-events-none fill-tabula-muted tabular-nums"
                            aria-hidden="true"
                        >
                            {{ formatPointValue(bar.point, bar.meta) }}
                        </text>
                    </g>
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
                :role="hasInteractivePoints ? 'group' : 'img'"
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
                    :aria-hidden="hasInteractivePoints ? 'true' : undefined"
                />
                <path
                    v-if="resolvedType === 'area' && singleLineGeometry.areaPath"
                    :d="singleLineGeometry.areaPath"
                    fill="#2563eb"
                    fill-opacity="0.18"
                    :aria-hidden="hasInteractivePoints ? 'true' : undefined"
                />
                <polyline
                    v-if="singleLineGeometry.polyline"
                    fill="none"
                    stroke="#2563eb"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    :points="singleLineGeometry.polyline"
                    :aria-hidden="hasInteractivePoints ? 'true' : undefined"
                />
                <g v-for="(coord, idx) in singleLineGeometry.coords" :key="idx">
                    <circle
                        v-if="canInteract(coord.point, props.series)"
                        :cx="coord.x"
                        :cy="coord.y"
                        r="12"
                        fill="transparent"
                        aria-hidden="true"
                        class="cursor-pointer"
                        @click="onSelectPoint(coord.point, props.series, $event)"
                    />
                    <circle
                        :cx="coord.x"
                        :cy="coord.y"
                        :r="isPointActive(coord.point, props.series?.key) ? 4.4 : 3.2"
                        :fill="coord.color"
                        :stroke="
                            isPointActive(coord.point, props.series?.key)
                                ? 'var(--color-tabula-text)'
                                : undefined
                        "
                        :stroke-width="isPointActive(coord.point, props.series?.key) ? 2 : undefined"
                        :opacity="pointOpacity(coord.point, props.series?.key)"
                        :role="canInteract(coord.point, props.series) ? 'button' : undefined"
                        :tabindex="canInteract(coord.point, props.series) ? 0 : undefined"
                        :aria-pressed="
                            canInteract(coord.point, props.series)
                                ? isPointActive(coord.point, props.series?.key)
                                : undefined
                        "
                        :aria-label="
                            canInteract(coord.point, props.series)
                                ? pointAriaLabel(coord.point, props.series)
                                : undefined
                        "
                        :data-tabula-chart-point-key="coord.point.key ?? undefined"
                        :data-tabula-chart-interactive="
                            canInteract(coord.point, props.series) ? 'true' : undefined
                        "
                        :data-tabula-chart-active="
                            isPointActive(coord.point, props.series?.key) ? 'true' : undefined
                        "
                        :class="
                            canInteract(coord.point, props.series)
                                ? 'cursor-pointer transition-opacity focus-visible:outline-2 focus-visible:outline-tabula-accent'
                                : hasAnyActiveFilter
                                  ? 'transition-opacity'
                                  : undefined
                        "
                        @click="onSelectPoint(coord.point, props.series, $event)"
                        @keydown="onPointKeydown(coord.point, props.series, $event)"
                    >
                        <title>{{ coord.point.label }}: {{ formatPointValue(coord.point, props.series?.meta) }}</title>
                    </circle>
                </g>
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
                viewBox="0 0 324 132"
                :role="hasInteractivePoints ? 'group' : 'img'"
                :aria-label="`${resolvedTitle} bar chart`"
                class="h-32 w-full overflow-visible"
            >
                <g aria-hidden="true">
                    <template v-for="(tick, tIdx) in singleBarTicks" :key="`sb-tick-${tIdx}`">
                        <line
                            x1="48"
                            :y1="tick.y + 12"
                            x2="304"
                            :y2="tick.y + 12"
                            stroke="currentColor"
                            :stroke-opacity="tick.y === 104 ? 0.2 : 0.1"
                            :stroke-dasharray="tick.y === 104 ? undefined : '2 2'"
                            stroke-width="1"
                        />
                        <text
                            x="44"
                            :y="tick.y + 15"
                            text-anchor="end"
                            font-size="8"
                            class="fill-tabula-muted tabular-nums"
                        >
                            {{ tick.label }}
                        </text>
                    </template>
                </g>
                <g transform="translate(36, 12)">
                    <rect
                        v-for="(bar, idx) in singleBarRects"
                        v-show="canInteract(bar.point, props.series)"
                        :key="`hit-${idx}`"
                        :x="getBarHitRect(bar).x"
                        :y="getBarHitRect(bar).y"
                        :width="getBarHitRect(bar).width"
                        :height="getBarHitRect(bar).height"
                        fill="transparent"
                        aria-hidden="true"
                        class="cursor-pointer"
                        @click="onSelectPoint(bar.point, props.series, $event)"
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
                        :stroke="
                            isPointActive(bar.point, props.series?.key)
                                ? 'var(--color-tabula-text)'
                                : undefined
                        "
                        :stroke-width="isPointActive(bar.point, props.series?.key) ? 2 : undefined"
                        :opacity="pointOpacity(bar.point, props.series?.key)"
                        :role="canInteract(bar.point, props.series) ? 'button' : undefined"
                        :tabindex="canInteract(bar.point, props.series) ? 0 : undefined"
                        :aria-pressed="
                            canInteract(bar.point, props.series)
                                ? isPointActive(bar.point, props.series?.key)
                                : undefined
                        "
                        :aria-label="
                            canInteract(bar.point, props.series)
                                ? pointAriaLabel(bar.point, props.series)
                                : undefined
                        "
                        :data-tabula-chart-point-key="bar.point.key ?? undefined"
                        :data-tabula-chart-interactive="
                            canInteract(bar.point, props.series) ? 'true' : undefined
                        "
                        :data-tabula-chart-active="
                            isPointActive(bar.point, props.series?.key) ? 'true' : undefined
                        "
                        :class="
                            canInteract(bar.point, props.series)
                                ? 'cursor-pointer transition-opacity focus-visible:outline-2 focus-visible:outline-tabula-accent'
                                : hasAnyActiveFilter
                                  ? 'transition-opacity'
                                  : undefined
                        "
                        @click="onSelectPoint(bar.point, props.series, $event)"
                        @keydown="onPointKeydown(bar.point, props.series, $event)"
                    >
                        <title>{{ bar.point.label }}: {{ formatPointValue(bar.point, props.series?.meta) }}</title>
                    </rect>
                    <text
                        v-for="(bar, idx) in singleBarRects"
                        v-show="bar.point.value > 0"
                        :key="`sb-lbl-${idx}`"
                        :x="bar.x + bar.width / 2"
                        :y="Math.max(-2, bar.y - 3)"
                        text-anchor="middle"
                        font-size="8"
                        class="pointer-events-none fill-tabula-muted tabular-nums"
                        aria-hidden="true"
                    >
                        {{ formatPointValue(bar.point, props.series?.meta) }}
                    </text>
                </g>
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
