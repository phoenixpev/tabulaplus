import { formatMoney, formatNumber } from '../formatters'
import type { SemanticTone } from '../types/schema'
import type { TableChartPoint, TableChartSeries } from '../types/wire'

/**
 * Default categorical chart palette.
 * Contrast note (WCAG 1.4.11 non-text graphical objects >= 3:1 on `#ffffff`):
 * `#10b981`, `#f59e0b`, and `#06b6d4` fall below 3:1 on pure white when rendered
 * without accompanying text labels, borders, or darker stroke/outline tokens.
 */
export const DEFAULT_PALETTE = [
    '#2563eb',
    '#10b981',
    '#f59e0b',
    '#8b5cf6',
    '#ec4899',
    '#06b6d4',
] as const

/**
 * Semantic tone chart colors.
 * Contrast note (WCAG 1.4.11 non-text graphical objects >= 3:1 on `#ffffff`):
 * `success` (`#10b981`), `warning` (`#f59e0b`), and `muted` (`#94a3b8`) fall below
 * 3:1 on pure white; pair chart marks with labels, patterns, or high-contrast borders.
 */
export const TONE_COLORS: Record<SemanticTone, string> = {
    neutral: '#64748b',
    info: '#0284c7',
    success: '#10b981',
    warning: '#f59e0b',
    danger: '#ef4444',
    muted: '#94a3b8',
}

/** Minimum interactive hit-target dimension in CSS pixels (WCAG 2.2 SC 2.5.8). */
export const CHART_MIN_HIT_TARGET_PX = 24

export interface ChartHitTargetRect {
    x: number
    y: number
    width: number
    height: number
}

/**
 * Expands a chart element's bounding box around its center so interactive SVG
 * hit areas meet the minimum target size (`CHART_MIN_HIT_TARGET_PX`, default 24px).
 */
export function expandHitTargetBounds(
    rect: ChartHitTargetRect,
    minSize = CHART_MIN_HIT_TARGET_PX,
): ChartHitTargetRect {
    const target = Math.max(0, minSize)
    const width = Math.max(rect.width, target)
    const height = Math.max(rect.height, target)
    return {
        x: rect.x - (width - rect.width) / 2,
        y: rect.y - (height - rect.height) / 2,
        width,
        height,
    }
}

export const DONUT_RADIUS = 40
export const DONUT_CIRCUMFERENCE = 2 * Math.PI * DONUT_RADIUS
export const PIE_RADIUS = 20
export const PIE_CIRCUMFERENCE = 2 * Math.PI * PIE_RADIUS

export interface ChartBarRect {
    x: number
    y: number
    width: number
    height: number
    color: string
    point: TableChartPoint
}

export interface ChartLineCoord {
    x: number
    y: number
    color: string
    point: TableChartPoint
}

export interface ChartLineGeometry {
    coords: ChartLineCoord[]
    polyline: string
    areaPath: string
}

export interface ChartDonutSlice {
    point: TableChartPoint
    color: string
    dashArray: string
    dashOffset: string
    percent: number
}

export interface GroupedBarItem {
    seriesKey: string
    seriesLabel: string
    seriesIndex: number
    x: number
    y: number
    width: number
    height: number
    color: string
    point: TableChartPoint
    meta?: Record<string, unknown> | undefined
}

export interface GroupedBarSlot {
    label: string
    x: number
    width: number
    bars: GroupedBarItem[]
}

export interface MultiLineSeriesGeometry extends ChartLineGeometry {
    seriesKey: string
    seriesLabel: string
    seriesIndex: number
    color: string
    meta?: Record<string, unknown> | undefined
}

/** Resolves a chart series/point color from its semantic tone or cycles through the default palette. */
export function resolveChartColor(
    tone: SemanticTone | string | null | undefined,
    index: number,
): string {
    if (tone && tone in TONE_COLORS) {
        return TONE_COLORS[tone as SemanticTone]
    }
    return DEFAULT_PALETTE[index % DEFAULT_PALETTE.length] ?? '#2563eb'
}

/** Normalizes either explicit `points` or parallel `labels`/`values`/`tones` chart arrays into TableChartPoint[]. */
export function normalizeChartPoints(series: TableChartSeries): TableChartPoint[] {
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

function buildLineGeometryFromScale(
    points: readonly TableChartPoint[],
    minVal: number,
    span: number,
    colorOverride?: string,
): ChartLineGeometry {
    if (points.length === 0) {
        return { coords: [], polyline: '', areaPath: '' }
    }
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
            color: colorOverride ?? resolveChartColor(pt.tone, idx),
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

function alignSeriesPoints(seriesList: readonly TableChartSeries[]): {
    bucketLabels: string[]
    alignedPerSeries: TableChartPoint[][]
} {
    const normalized = seriesList.map((s) => normalizeChartPoints(s))
    const bucketLabels: string[] = []
    const seen = new Set<string>()
    const maps = normalized.map((pts) => {
        const map = new Map<string, TableChartPoint>()
        for (const pt of pts) {
            if (!seen.has(pt.label)) {
                seen.add(pt.label)
                bucketLabels.push(pt.label)
            }
            if (!map.has(pt.label)) {
                map.set(pt.label, pt)
            }
        }
        return map
    })

    const alignedPerSeries = maps.map((map) =>
        bucketLabels.map((label) => map.get(label) ?? { label, value: 0 }),
    )

    return { bucketLabels, alignedPerSeries }
}

function resolveSeriesColor(series: TableChartSeries, index: number): string {
    const metaTone = typeof series.meta?.['tone'] === 'string' ? series.meta['tone'] : undefined
    return resolveChartColor(metaTone, index)
}

/** Computes SVG `<rect>` geometry for vertical bar charts. */
export function computeBarRects(points: readonly TableChartPoint[]): ChartBarRect[] {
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
            color: resolveChartColor(pt.tone, idx),
            point: pt,
        }
    })
}

/** Computes SVG polyline points and closed area fill path for line and area charts. */
export function computeLineCoords(points: readonly TableChartPoint[]): ChartLineGeometry {
    if (points.length === 0) {
        return { coords: [], polyline: '', areaPath: '' }
    }
    const maxVal = Math.max(1, ...points.map((pt) => Math.max(0, pt.value)))
    const minVal = Math.min(0, ...points.map((pt) => pt.value))
    const span = Math.max(1, maxVal - minVal)
    return buildLineGeometryFromScale(points, minVal, span)
}

/** Computes SVG stroke-dasharray / stroke-dashoffset segments for positive donut or filled pie slices. */
export function computeDonutSlices(
    points: readonly TableChartPoint[],
    pieStyle = false,
): ChartDonutSlice[] {
    const positive = points.filter((pt) => pt.value > 0)
    const total = positive.reduce((acc, pt) => acc + pt.value, 0)
    if (total <= 0) {
        return []
    }

    const circumference = pieStyle ? PIE_CIRCUMFERENCE : DONUT_CIRCUMFERENCE
    let cumulative = 0
    return positive.map((pt, idx) => {
        const fraction = pt.value / total
        const length = fraction * circumference
        const offset = -cumulative * circumference
        cumulative += fraction
        return {
            point: pt,
            color: resolveChartColor(pt.tone, idx),
            dashArray: `${length.toFixed(2)} ${(circumference - length).toFixed(2)}`,
            dashOffset: offset.toFixed(2),
            percent: Math.round(fraction * 100),
        }
    })
}

/** Computes aligned grouped `<rect>` slots across multi-series bar datasets (up to 6 series). */
export function computeGroupedBarGroups(
    seriesList: readonly TableChartSeries[],
): GroupedBarSlot[] {
    if (seriesList.length === 0) {
        return []
    }
    const { bucketLabels, alignedPerSeries } = alignSeriesPoints(seriesList)
    if (bucketLabels.length === 0) {
        return []
    }

    let maxVal = 1
    for (const pts of alignedPerSeries) {
        for (const pt of pts) {
            if (pt.value > maxVal) {
                maxVal = pt.value
            }
        }
    }

    const plotWidth = 256
    const slotWidth = plotWidth / bucketLabels.length
    const groupPadding = Math.min(8, slotWidth * 0.18)
    const innerWidth = Math.max(4, slotWidth - groupPadding)
    const seriesCount = seriesList.length
    const barGap = seriesCount > 1 ? Math.min(2, innerWidth * 0.08) : 0
    const barWidth = Math.max(
        2,
        Math.min(24, (innerWidth - barGap * (seriesCount - 1)) / seriesCount),
    )
    const totalBarsWidth = seriesCount * barWidth + (seriesCount - 1) * barGap
    const baseY = 104
    const maxHeight = 88

    return bucketLabels.map((label, slotIdx) => {
        const slotX = 12 + slotIdx * slotWidth
        const groupStartX = slotX + (slotWidth - totalBarsWidth) / 2
        const bars: GroupedBarItem[] = seriesList.map((series, seriesIndex) => {
            const point = alignedPerSeries[seriesIndex]?.[slotIdx] ?? { label, value: 0 }
            const clamped = Math.max(0, point.value)
            const height = maxVal > 0 ? (clamped / maxVal) * maxHeight : 0
            const resolvedHeight = Math.max(height, clamped > 0 ? 2 : 0)
            return {
                seriesKey: series.key,
                seriesLabel: series.label,
                seriesIndex,
                x: groupStartX + seriesIndex * (barWidth + barGap),
                y: baseY - resolvedHeight,
                width: barWidth,
                height: resolvedHeight,
                color: resolveSeriesColor(series, seriesIndex),
                point,
                ...(series.meta !== undefined ? { meta: series.meta } : {}),
            }
        })

        return {
            label,
            x: slotX,
            width: slotWidth,
            bars,
        }
    })
}

/** Computes multi-series line/area geometries sharing one synchronized Y-axis scale. */
export function computeMultiLineSeries(
    seriesList: readonly TableChartSeries[],
): MultiLineSeriesGeometry[] {
    if (seriesList.length === 0) {
        return []
    }
    const { bucketLabels, alignedPerSeries } = alignSeriesPoints(seriesList)
    if (bucketLabels.length === 0) {
        return []
    }

    let maxVal = 1
    let minVal = 0
    for (const pts of alignedPerSeries) {
        for (const pt of pts) {
            if (pt.value > maxVal) {
                maxVal = pt.value
            }
            if (pt.value < minVal) {
                minVal = pt.value
            }
        }
    }
    const span = Math.max(1, maxVal - minVal)

    return seriesList.map((series, seriesIndex) => {
        const color = resolveSeriesColor(series, seriesIndex)
        const points = alignedPerSeries[seriesIndex] ?? []
        const geometry = buildLineGeometryFromScale(points, minVal, span, color)
        return {
            seriesKey: series.key,
            seriesLabel: series.label,
            seriesIndex,
            color,
            ...geometry,
            ...(series.meta !== undefined ? { meta: series.meta } : {}),
        }
    })
}

/** Formats a chart point value using money or numeric Intl rules from series/point metadata. */
export function formatChartMetricValue(
    value: number,
    meta?: Record<string, unknown>,
    locale = 'en',
): string {
    if (!Number.isFinite(value)) {
        return '—'
    }

    if (meta?.['format'] === 'money') {
        const currency =
            typeof meta['currency'] === 'string' && meta['currency'].trim() !== ''
                ? meta['currency'].trim().toUpperCase()
                : 'USD'
        const inCents = meta['in_cents'] !== false
        try {
            return formatMoney(value, currency, { locale, inCents })
        } catch {
            return formatNumber(value, { locale })
        }
    }

    const unit =
        typeof meta?.['unit'] === 'string' && meta['unit'].trim() !== ''
            ? meta['unit'].trim()
            : undefined

    return formatNumber(value, {
        locale,
        ...(unit !== undefined ? { suffix: ` ${unit}` } : {}),
    })
}
