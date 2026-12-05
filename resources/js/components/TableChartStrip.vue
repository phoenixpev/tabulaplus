<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { SemanticTone } from '../types/schema'
import type { TableChartPoint, TableChartSeries } from '../types/wire'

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

const isEnabled = computed(() => tableState.schema.value.charts_enabled)
const isExpanded = computed(() => tableState.isChartsExpanded.value)
const seriesList = computed<TableChartSeries[]>(() => Object.values(tableState.charts.value))

const DEFAULT_PALETTE = [
    '#2563eb',
    '#10b981',
    '#f59e0b',
    '#8b5cf6',
    '#ec4899',
    '#06b6d4',
] as const

const TONE_COLORS: Record<SemanticTone, string> = {
    neutral: '#64748b',
    info: '#0284c7',
    success: '#10b981',
    warning: '#f59e0b',
    danger: '#ef4444',
    muted: '#94a3b8',
}

function getChartSlot(key: string) {
    return slots[`chart-${key}`]
}

function resolveColor(tone: SemanticTone | string | undefined, index: number): string {
    if (tone && tone in TONE_COLORS) {
        return TONE_COLORS[tone as SemanticTone]
    }
    return DEFAULT_PALETTE[index % DEFAULT_PALETTE.length] ?? '#2563eb'
}

function normalizePoints(series: TableChartSeries): TableChartPoint[] {
    if (Array.isArray(series.points) && series.points.length > 0) {
        return series.points
    }
    const labels = series.labels ?? []
    const values = series.values ?? []
    const tones = series.tones ?? []
    return labels.map((label, idx) => {
        const tone = tones[idx]
        return {
            label,
            value: Number(values[idx] ?? 0),
            ...(tone !== undefined ? { tone } : {}),
        }
    })
}

function computeBarRects(points: readonly TableChartPoint[]) {
    if (points.length === 0) {
        return []
    }
    const maxVal = Math.max(1, ...points.map((pt) => Math.max(0, pt.value)))
    const plotWidth = 256
    const slotWidth = plotWidth / points.length
    const barWidth = Math.max(6, Math.min(34, slotWidth * 0.65))
    const baseY = 104
    const maxHeight = 88

    return points.map((pt, idx) => {
        const clamped = Math.max(0, pt.value)
        const height = maxVal > 0 ? (clamped / maxVal) * maxHeight : 0
        const x = 12 + idx * slotWidth + (slotWidth - barWidth) / 2
        const y = baseY - height
        return {
            x,
            y,
            width: barWidth,
            height: Math.max(height, clamped > 0 ? 2 : 0),
            color: resolveColor(pt.tone, idx),
            point: pt,
        }
    })
}

function computeLineCoords(points: readonly TableChartPoint[]) {
    if (points.length === 0) {
        return { coords: [], polyline: '', areaPath: '' }
    }
    const maxVal = Math.max(1, ...points.map((pt) => Math.max(0, pt.value)))
    const minVal = Math.min(0, ...points.map((pt) => pt.value))
    const span = Math.max(1, maxVal - minVal)
    const startX = 12
    const endX = 268
    const topY = 12
    const baseY = 104
    const height = baseY - topY

    const coords = points.map((pt, idx) => {
        const x =
            points.length === 1
                ? (startX + endX) / 2
                : startX + (idx / (points.length - 1)) * (endX - startX)
        const ratio = (pt.value - minVal) / span
        const y = baseY - ratio * height
        return {
            x,
            y,
            color: resolveColor(pt.tone, idx),
            point: pt,
        }
    })

    const polyline = coords.map((c) => `${c.x.toFixed(1)},${c.y.toFixed(1)}`).join(' ')
    const first = coords[0]
    const last = coords[coords.length - 1]
    const areaPath =
        first && last
            ? `M ${first.x.toFixed(1)},${baseY} ${coords
                  .map((c) => `L ${c.x.toFixed(1)},${c.y.toFixed(1)}`)
                  .join(' ')} L ${last.x.toFixed(1)},${baseY} Z`
            : ''

    return { coords, polyline, areaPath }
}

const DONUT_RADIUS = 40
const DONUT_CIRCUMFERENCE = 2 * Math.PI * DONUT_RADIUS

function computeDonutSlices(points: readonly TableChartPoint[]) {
    const positive = points.filter((pt) => pt.value > 0)
    const total = positive.reduce((acc, pt) => acc + pt.value, 0)
    if (total <= 0) {
        return []
    }

    let cumulative = 0
    return positive.map((pt, idx) => {
        const fraction = pt.value / total
        const length = fraction * DONUT_CIRCUMFERENCE
        const offset = -cumulative * DONUT_CIRCUMFERENCE
        cumulative += fraction
        return {
            point: pt,
            color: resolveColor(pt.tone, idx),
            dashArray: `${length.toFixed(2)} ${(DONUT_CIRCUMFERENCE - length).toFixed(2)}`,
            dashOffset: offset.toFixed(2),
            percent: Math.round(fraction * 100),
        }
    })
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
                v-if="seriesList.length === 0"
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

                    <template v-else>
                        <div
                            v-if="series.type === 'donut'"
                            class="flex items-center gap-4 pt-1"
                        >
                            <svg
                                data-tabula-chart-svg="donut"
                                viewBox="0 0 120 120"
                                role="img"
                                :aria-label="`${series.label} donut chart`"
                                class="h-24 w-24 shrink-0"
                            >
                                <circle
                                    cx="60"
                                    cy="60"
                                    :r="DONUT_RADIUS"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="14"
                                    class="text-tabula-surface-subtle"
                                />
                                <g transform="rotate(-90 60 60)">
                                    <circle
                                        v-for="(slice, idx) in computeDonutSlices(normalizePoints(series))"
                                        :key="idx"
                                        cx="60"
                                        cy="60"
                                        :r="DONUT_RADIUS"
                                        fill="none"
                                        :stroke="slice.color"
                                        stroke-width="14"
                                        :stroke-dasharray="slice.dashArray"
                                        :stroke-dashoffset="slice.dashOffset"
                                    >
                                        <title>
                                            {{ slice.point.label }}: {{ slice.point.formatted ?? slice.point.value }} ({{ slice.percent }}%)
                                        </title>
                                    </circle>
                                </g>
                            </svg>

                            <ul data-tabula-chart-legend class="min-w-0 flex-1 space-y-1 text-xs">
                                <li
                                    v-for="(pt, idx) in normalizePoints(series)"
                                    :key="`${series.key}-legend-${idx}`"
                                    class="flex items-center justify-between gap-2"
                                >
                                    <span class="flex min-w-0 items-center gap-1.5">
                                        <span
                                            class="h-2.5 w-2.5 shrink-0 rounded-full"
                                            :style="{ backgroundColor: resolveColor(pt.tone, idx) }"
                                        />
                                        <span class="truncate text-tabula-text">{{ pt.label }}</span>
                                    </span>
                                    <span class="shrink-0 font-mono tabular-nums text-tabula-muted">
                                        {{ pt.formatted ?? pt.value }}
                                    </span>
                                </li>
                            </ul>
                        </div>

                        <div v-else-if="series.type === 'line' || series.type === 'area'" class="space-y-1.5">
                            <svg
                                :data-tabula-chart-svg="series.type"
                                viewBox="0 0 280 120"
                                role="img"
                                :aria-label="`${series.label} ${series.type} chart`"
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
                                    v-if="series.type === 'area' && computeLineCoords(normalizePoints(series)).areaPath"
                                    :d="computeLineCoords(normalizePoints(series)).areaPath"
                                    fill="#2563eb"
                                    fill-opacity="0.18"
                                />
                                <polyline
                                    v-if="computeLineCoords(normalizePoints(series)).polyline"
                                    fill="none"
                                    stroke="#2563eb"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    :points="computeLineCoords(normalizePoints(series)).polyline"
                                />
                                <circle
                                    v-for="(coord, idx) in computeLineCoords(normalizePoints(series)).coords"
                                    :key="idx"
                                    :cx="coord.x"
                                    :cy="coord.y"
                                    r="3.2"
                                    :fill="coord.color"
                                >
                                    <title>{{ coord.point.label }}: {{ coord.point.formatted ?? coord.point.value }}</title>
                                </circle>
                            </svg>

                            <div class="flex items-center justify-between gap-2 text-[11px] text-tabula-muted">
                                <span
                                    v-if="normalizePoints(series).length > 0"
                                    class="truncate"
                                >
                                    {{ normalizePoints(series)[0]?.label }}
                                </span>
                                <span
                                    v-if="normalizePoints(series).length > 1"
                                    class="truncate"
                                >
                                    {{ normalizePoints(series)[normalizePoints(series).length - 1]?.label }}
                                </span>
                            </div>
                        </div>

                        <div v-else class="space-y-1.5">
                            <svg
                                data-tabula-chart-svg="bar"
                                viewBox="0 0 280 120"
                                role="img"
                                :aria-label="`${series.label} bar chart`"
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
                                    v-for="(bar, idx) in computeBarRects(normalizePoints(series))"
                                    :key="idx"
                                    :x="bar.x"
                                    :y="bar.y"
                                    :width="bar.width"
                                    :height="bar.height"
                                    rx="2"
                                    :fill="bar.color"
                                >
                                    <title>{{ bar.point.label }}: {{ bar.point.formatted ?? bar.point.value }}</title>
                                </rect>
                            </svg>

                            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-tabula-muted">
                                <span
                                    v-for="(pt, idx) in normalizePoints(series).slice(0, 6)"
                                    :key="`${series.key}-lbl-${idx}`"
                                    class="truncate"
                                >
                                    {{ pt.label }}
                                </span>
                            </div>
                        </div>
                    </template>
                </article>
            </div>
        </div>
    </section>
</template>
