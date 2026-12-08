// @vitest-environment node
import { describe, expect, it } from 'vitest'
import type { TableChartSeries } from '../../../resources/js/types/wire'
import {
    DEFAULT_PALETTE,
    DONUT_CIRCUMFERENCE,
    TONE_COLORS,
    computeBarRects,
    computeDonutSlices,
    computeLineCoords,
    normalizeChartPoints,
    resolveChartColor,
} from '../../../resources/js/utils/chartGeometry'

describe('utils/chartGeometry', () => {
    it('resolves semantic tone colors and falls back through palette cyclically', () => {
        expect(resolveChartColor('success', 0)).toBe(TONE_COLORS.success)
        expect(resolveChartColor('danger', 3)).toBe(TONE_COLORS.danger)
        expect(resolveChartColor('unknown-tone', 0)).toBe(DEFAULT_PALETTE[0])
        expect(resolveChartColor(undefined, DEFAULT_PALETTE.length + 1)).toBe(DEFAULT_PALETTE[1])
    })

    it('normalizes both explicit point arrays and parallel labels/values/tones series', () => {
        const fromPoints: TableChartSeries = {
            key: 'rev',
            label: 'Revenue',
            type: 'bar',
            points: [{ label: 'Q1', value: 100, tone: 'info' }],
        }
        expect(normalizeChartPoints(fromPoints)).toEqual([
            { label: 'Q1', value: 100, tone: 'info' },
        ])

        const fromParallel: TableChartSeries = {
            key: 'orders',
            label: 'Orders',
            type: 'bar',
            labels: ['Jan', 'Feb'],
            values: [12, 24],
            tones: ['success'],
        }
        expect(normalizeChartPoints(fromParallel)).toEqual([
            { label: 'Jan', value: 12, tone: 'success' },
            { label: 'Feb', value: 24 },
        ])
    })

    it('computes bar, line/area, and donut geometry safely on empty, negative, single, and normal inputs', () => {
        expect(computeBarRects([])).toEqual([])
        const bars = computeBarRects([
            { label: 'Zero', value: 0 },
            { label: 'Neg', value: -5 },
            { label: 'Peak', value: 100, tone: 'warning' },
        ])
        expect(bars).toHaveLength(3)
        expect(bars[0]?.height).toBe(0)
        expect(bars[1]?.height).toBe(0)
        expect(bars[2]?.height).toBeCloseTo(88, 3)
        expect(bars[2]?.color).toBe(TONE_COLORS.warning)

        expect(computeLineCoords([])).toEqual({ coords: [], polyline: '', areaPath: '' })
        const single = computeLineCoords([{ label: 'Only', value: 50 }])
        expect(single.coords).toHaveLength(1)
        expect(single.coords[0]?.x).toBe(140)
        expect(single.areaPath).toContain('M 140.0,104')

        const line = computeLineCoords([
            { label: 'A', value: -10 },
            { label: 'B', value: 30 },
        ])
        expect(line.coords[0]?.y).toBe(104)
        expect(line.coords[1]?.y).toBe(12)
        expect(line.polyline).toBe('12.0,104.0 268.0,12.0')

        expect(computeDonutSlices([])).toEqual([])
        expect(computeDonutSlices([{ label: 'Zero', value: 0 }])).toEqual([])
        const slices = computeDonutSlices([
            { label: 'Ignored', value: -3 },
            { label: 'Half A', value: 50, tone: 'info' },
            { label: 'Half B', value: 50, tone: 'success' },
        ])
        expect(slices).toHaveLength(2)
        expect(slices[0]?.percent).toBe(50)
        expect(slices[0]?.dashOffset).toBe('0.00')
        expect(slices[1]?.dashOffset).toBe((-0.5 * DONUT_CIRCUMFERENCE).toFixed(2))
    })
})
