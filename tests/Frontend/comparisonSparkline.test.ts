// @vitest-environment node
import { describe, expect, it } from 'vitest'
import {
    createColumnSchema,
    createTablePayload,
} from '../../resources/js/testing'
import { buildFlatQueryParams, serializeQueryStateKey } from '../../resources/js/transports/types'
import type { ComparisonMetricPayload, ComparisonSparklinePayload } from '../../resources/js/types/wire'
import {
    buildComparisonAriaLabel,
    buildSparklineSrSummary,
    computeSparklineGeometry,
    formatComparisonDelta,
    formatComparisonPercent,
} from '../../resources/js/utils/comparisonSparkline'
import {
    cloneQueryState,
    resetFingerprint,
    toNonPaginatedQueryState,
} from '../../resources/js/utils/queryState'
import {
    formatQueryString,
    parseUrlQueryState,
    serializeUrlQueryParams,
} from '../../resources/js/utils/urlQueryState'

function makeMetric(overrides: Partial<ComparisonMetricPayload> = {}): ComparisonMetricPayload {
    return {
        current: 112500,
        prior: 100000,
        delta: 12500,
        delta_percent: 12.5,
        direction: 'up',
        sentiment: 'positive',
        status: 'ok',
        ...overrides,
    }
}

describe('utils/comparisonSparkline', () => {
    it('builds a single polyline segment and endPoint for continuous data', () => {
        const sparkline: ComparisonSparklinePayload = {
            buckets: 4,
            values: [10, 20, 30, 40],
            labels: ['W1', 'W2', 'W3', 'W4'],
            min: 10,
            max: 40,
            trend: 'up',
        }

        const geom = computeSparklineGeometry(sparkline)

        expect(geom.hasData).toBe(true)
        expect(geom.width).toBe(64)
        expect(geom.height).toBe(18)
        expect(geom.segments).toHaveLength(1)
        expect(geom.singlePoints).toHaveLength(0)
        expect(geom.segments[0]).toBe('2,15 22,11 42,7 62,3')
        expect(geom.endPoint).toEqual({
            x: 62,
            y: 3,
            value: 40,
            index: 3,
            label: 'W4',
        })
    })

    it('splits polylines across null gaps and renders isolated points as circles', () => {
        const sparkline: ComparisonSparklinePayload = {
            buckets: 5,
            values: [10, 20, null, 30, 40],
            min: 10,
            max: 40,
            trend: 'up',
        }

        const geom = computeSparklineGeometry(sparkline)

        expect(geom.hasData).toBe(true)
        expect(geom.segments).toHaveLength(2)
        expect(geom.singlePoints).toHaveLength(0)
        expect(geom.segments[0]).toBe('2,15 17,11')
        expect(geom.segments[1]).toBe('47,7 62,3')

        const isolated = computeSparklineGeometry({
            buckets: 3,
            values: [10, null, 30],
            min: 10,
            max: 30,
            trend: 'up',
        })
        expect(isolated.hasData).toBe(true)
        expect(isolated.segments).toHaveLength(0)
        expect(isolated.singlePoints).toHaveLength(2)
        expect(isolated.singlePoints[0]).toMatchObject({ x: 2, y: 15, value: 10, index: 0 })
        expect(isolated.singlePoints[1]).toMatchObject({ x: 62, y: 3, value: 30, index: 2 })
    })

    it('centers flat lines and single-value sparklines vertically without division by zero', () => {
        const flat = computeSparklineGeometry({
            buckets: 3,
            values: [50, 50, 50],
            min: 50,
            max: 50,
            trend: 'flat',
        })

        expect(flat.hasData).toBe(true)
        expect(flat.segments).toEqual(['2,9 32,9 62,9'])
        expect(flat.endPoint).toMatchObject({ x: 62, y: 9, value: 50 })

        const single = computeSparklineGeometry({
            buckets: 1,
            values: [42],
            min: 42,
            max: 42,
            trend: 'flat',
        })

        expect(single.hasData).toBe(true)
        expect(single.segments).toHaveLength(0)
        expect(single.singlePoints).toEqual([
            { x: 32, y: 9, value: 42, index: 0, label: null },
        ])
        expect(single.endPoint).toEqual({ x: 32, y: 9, value: 42, index: 0, label: null })
    })

    it('guards empty, all-null, NaN, and Infinity sparkline values cleanly', () => {
        expect(computeSparklineGeometry(null).hasData).toBe(false)
        expect(
            computeSparklineGeometry({
                buckets: 3,
                values: [null, null, null],
                min: null,
                max: null,
                trend: 'none',
            }),
        ).toMatchObject({ hasData: false, segments: [], singlePoints: [], endPoint: null })

        const poisoned = computeSparklineGeometry({
            buckets: 4,
            values: [10, Number.NaN, Number.POSITIVE_INFINITY, 30],
            min: null,
            max: null,
            trend: 'up',
        })
        expect(poisoned.hasData).toBe(true)
        expect(poisoned.segments).toHaveLength(0)
        expect(poisoned.singlePoints).toHaveLength(2)
        for (const pt of poisoned.singlePoints) {
            expect(Number.isFinite(pt.x)).toBe(true)
            expect(Number.isFinite(pt.y)).toBe(true)
        }
    })

    it('formats comparison deltas, percentages, zero-baseline statuses, and ARIA strings accurately', () => {
        const payload = createTablePayload({
            schema: {
                locale: 'en-US',
                capabilities: { period_comparison: true },
            },
        })
        const moneyCol = createColumnSchema({
            key: 'revenue',
            label: 'Revenue',
            component: { name: 'tabula:money', props: { currency: 'USD', in_cents: true } },
        })
        const countCol = createColumnSchema({
            key: 'orders',
            label: 'Orders',
            component: { name: 'tabula:number', props: { decimals: 0 } },
        })

        expect(formatComparisonDelta(makeMetric({ delta: 12500 }), moneyCol, payload.schema)).toBe(
            '+$125.00',
        )
        expect(formatComparisonDelta(makeMetric({ delta: -5000 }), moneyCol, payload.schema)).toBe(
            '-$50.00',
        )
        expect(formatComparisonDelta(makeMetric({ delta: 0 }), moneyCol, payload.schema)).toBe(
            '$0.00',
        )
        expect(formatComparisonDelta(makeMetric({ delta: 15 }), countCol, payload.schema)).toBe('+15')

        expect(formatComparisonPercent(makeMetric({ delta_percent: 12.5 }), payload.schema)).toBe(
            '+12.5%',
        )
        expect(formatComparisonPercent(makeMetric({ delta_percent: -4.2 }), payload.schema)).toBe(
            '-4.2%',
        )
        expect(formatComparisonPercent(makeMetric({ delta_percent: -0 }), payload.schema)).toBe(
            '0.0%',
        )
        expect(
            formatComparisonPercent(
                makeMetric({ delta_percent: null, status: 'zero_baseline' }),
                payload.schema,
            ),
        ).toBe('N/A')
        expect(
            formatComparisonPercent(
                makeMetric({ delta_percent: null, status: 'new' }),
                payload.schema,
            ),
        ).toBe('New')
        expect(
            formatComparisonPercent(
                makeMetric({ delta_percent: 999.9, status: 'capped' }),
                payload.schema,
            ),
        ).toBe('>+999.9%')
        expect(
            formatComparisonPercent(
                makeMetric({ delta_percent: null, status: 'currency_mismatch' }),
                payload.schema,
            ),
        ).toBe('Mixed FX')

        const ariaSingle = buildComparisonAriaLabel(
            makeMetric(),
            moneyCol,
            payload.schema,
            {
                active: true,
                mode: 'mom',
                compare_label: 'Feb 2026',
            },
        )
        expect(ariaSingle).toContain('+$125.00 +12.5% (favorable)')
        expect(ariaSingle).toContain('Prior: $1,000.00 vs. Feb 2026')

        const ariaMulti = buildComparisonAriaLabel(
            {
                by_currency: {
                    USD: makeMetric({ delta: 10000, prior: 50000, delta_percent: 20, sentiment: 'positive' }),
                    EUR: makeMetric({ delta: -2000, prior: 40000, delta_percent: -5, sentiment: 'negative', direction: 'down' }),
                },
                sparkline_omitted_reason: 'multi_currency',
            },
            moneyCol,
            payload.schema,
        )
        expect(ariaMulti).toContain('USD: +$100.00 +20.0% (favorable), Prior: $500.00')
        expect(ariaMulti).toContain('EUR: -€20.00 -5.0% (unfavorable), Prior: €400.00')

        const srSummary = buildSparklineSrSummary(
            {
                buckets: 4,
                values: [10000, 12000, null, 15000],
                min: null,
                max: null,
                trend: 'up',
            },
            moneyCol,
            payload.schema,
        )
        expect(srSummary).toBe('4-period trend: up from $100.00 to $150.00 (min $100.00, max $150.00)')
    })
})

describe('period comparison query/URL/transport state integration', () => {
    it('keeps baseline serialization identical when period comparison is disabled or off', () => {
        const baseline = createTablePayload()
        const withUndefined = { ...baseline.state, compare: undefined, compare_start: undefined, compare_end: undefined }

        expect(serializeQueryStateKey(withUndefined)).toBe(serializeQueryStateKey(baseline.state))
        expect(buildFlatQueryParams(withUndefined).toString()).toBe(
            buildFlatQueryParams(baseline.state).toString(),
        )
        expect(resetFingerprint(withUndefined)).toBe(resetFingerprint(baseline.state))

        const cloned = cloneQueryState(baseline.state)
        expect(Object.hasOwn(cloned, 'compare')).toBe(false)
        expect(Object.hasOwn(cloned, 'compare_start')).toBe(false)
        expect(Object.hasOwn(cloned, 'compare_end')).toBe(false)
    })

    it('round-trips prefixed URL comparison params and ignores invalid or unauthorized inputs', () => {
        const enabledPayload = createTablePayload({
            schema: {
                url_param_prefix: 'sales',
                capabilities: { period_comparison: true },
                period_comparison: {
                    allowed_modes: ['previous_period', 'mom', 'custom'],
                    default_mode: 'off',
                    allow_custom_range: true,
                },
            },
        })

        const customState = {
            ...enabledPayload.state,
            compare: 'custom' as const,
            compare_start: '2026-01-01',
            compare_end: '2026-01-31',
        }

        const qs = formatQueryString(
            serializeUrlQueryParams(customState, enabledPayload.schema, '?utm_source=ads'),
        )
        expect(qs).toContain('utm_source=ads')
        expect(qs).toContain('sales[compare]=custom')
        expect(qs).toContain('sales[compare_start]=2026-01-01')
        expect(qs).toContain('sales[compare_end]=2026-01-31')

        const restored = parseUrlQueryState(qs, enabledPayload.schema, enabledPayload.state)
        expect(restored.compare).toBe('custom')
        expect(restored.compare_start).toBe('2026-01-01')
        expect(restored.compare_end).toBe('2026-01-31')

        // Reject disallowed mode & invalid calendar date / inverted range
        const invalidParsed = parseUrlQueryState(
            '?sales[compare]=yoy',
            enabledPayload.schema,
            enabledPayload.state,
        )
        expect(invalidParsed.compare).toBeUndefined()

        const badDatesParsed = parseUrlQueryState(
            '?sales[compare]=custom&sales[compare_start]=2026-02-30&sales[compare_end]=2026-01-01',
            enabledPayload.schema,
            enabledPayload.state,
        )
        expect(badDatesParsed.compare).toBe('custom')
        expect(badDatesParsed.compare_start).toBeUndefined()
        expect(badDatesParsed.compare_end).toBeUndefined()

        // Default non-off mode preserves explicit ?sales[compare]=off
        const defaultMomPayload = createTablePayload({
            schema: {
                url_param_prefix: 'sales',
                capabilities: { period_comparison: true },
                period_comparison: {
                    default_mode: 'mom',
                },
            },
        })
        const offQs = formatQueryString(
            serializeUrlQueryParams(
                { ...defaultMomPayload.state, compare: 'off' },
                defaultMomPayload.schema,
            ),
        )
        expect(offQs).toContain('sales[compare]=off')
        expect(parseUrlQueryState(offQs, defaultMomPayload.schema, defaultMomPayload.state).compare).toBe('off')

        // Disabled comparison strips URL params
        const disabledPayload = createTablePayload({
            schema: { url_param_prefix: 'sales' },
        })
        expect(
            parseUrlQueryState('?sales[compare]=mom', disabledPayload.schema, disabledPayload.state).compare,
        ).toBeUndefined()
        expect(
            formatQueryString(serializeUrlQueryParams(customState, disabledPayload.schema)),
        ).toBe('')

        // Non-paginated export payload preserves active custom range and strips stale dates when not custom
        expect(toNonPaginatedQueryState(customState)).toMatchObject({
            compare: 'custom',
            compare_start: '2026-01-01',
            compare_end: '2026-01-31',
        })
        expect(
            toNonPaginatedQueryState({ ...customState, compare: 'mom' }),
        ).not.toHaveProperty('compare_start')
    })
})
