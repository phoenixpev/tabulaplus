import type { SemanticTone } from '../types/schema'
import type { TableChartPoint, TableChartSeries } from '../types/wire'

export const DEFAULT_PALETTE = [
    '#2563eb',
    '#10b981',
    '#f59e0b',
    '#8b5cf6',
    '#ec4899',
    '#06b6d4',
] as const

export const TONE_COLORS: Record<SemanticTone, string> = {
    neutral: '#64748b',
    info: '#0284c7',
    success: '#10b981',
    warning: '#f59e0b',
    danger: '#ef4444',
    muted: '#94a3b8',
}

export const DONUT_RADIUS = 40
export const DONUT_CIRCUMFERENCE = 2 * Math.PI * DONUT_RADIUS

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

/** Resolves a chart series/point color from its semantic tone or cycles through the default palette. */
export function resolveChartColor(
    tone: SemanticTone | string | undefined,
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
            color: resolveChartColor(pt.tone, idx),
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

/** Computes SVG stroke-dasharray / stroke-dashoffset segments for positive donut chart slices. */
export function computeDonutSlices(points: readonly TableChartPoint[]): ChartDonutSlice[] {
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
            color: resolveChartColor(pt.tone, idx),
            dashArray: `${length.toFixed(2)} ${(DONUT_CIRCUMFERENCE - length).toFixed(2)}`,
            dashOffset: offset.toFixed(2),
            percent: Math.round(fraction * 100),
        }
    })
}
