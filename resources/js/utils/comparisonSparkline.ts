import { formatMoney, formatNumber, translate } from '../formatters'
import type { TabulaFormatters, TabulaTranslator } from '../types/components'
import type {
    ColumnSchema,
    ComparisonFormat,
    ComparisonMode,
    TableSchema,
} from '../types/schema'
import type {
    ComparisonMeta,
    ComparisonMetricPayload,
    MultiCurrencyComparisonPayload,
    ComparisonSentiment,
    ComparisonSparklinePayload,
    SummaryComparisonPayload,
} from '../types/wire'

export interface SparklinePointCoord {
    x: number
    y: number
    value: number
    index: number
    label: string | null
}

export interface SparklineGeometryOptions {
    width?: number | undefined
    height?: number | undefined
    paddingX?: number | undefined
    paddingY?: number | undefined
}

export interface SparklineGeometry {
    width: number
    height: number
    segments: readonly string[]
    singlePoints: readonly SparklinePointCoord[]
    endPoint: SparklinePointCoord | null
    hasData: boolean
}

function roundCoord(value: number): number {
    return Number(value.toFixed(2))
}

function resolveDimension(candidate: number | undefined, fallback: number): number {
    return typeof candidate === 'number' && Number.isFinite(candidate) && candidate > 0
        ? candidate
        : fallback
}

function resolvePadding(candidate: number | undefined, fallback: number, limit: number): number {
    const raw =
        typeof candidate === 'number' && Number.isFinite(candidate) && candidate >= 0
            ? candidate
            : fallback
    return Math.min(raw, Math.max(0, limit / 2 - 0.5))
}

/**
 * Computes viewBox-scaled SVG polyline segments, isolated single-point markers, and end-cap
 * coordinates for inline comparison sparklines, splitting polylines across null/non-finite gaps.
 */
export function computeSparklineGeometry(
    payload: ComparisonSparklinePayload | null | undefined,
    options?: SparklineGeometryOptions,
): SparklineGeometry {
    const width = resolveDimension(options?.width, 64)
    const height = resolveDimension(options?.height, 18)

    if (!payload || !Array.isArray(payload.values) || payload.values.length === 0) {
        return {
            width,
            height,
            segments: [],
            singlePoints: [],
            endPoint: null,
            hasData: false,
        }
    }

    const paddingX = resolvePadding(options?.paddingX, 2, width)
    const paddingY = resolvePadding(options?.paddingY, 3, height)
    const rawValues = payload.values
    const count = rawValues.length

    const finiteEntries: Array<{ index: number; value: number }> = []
    for (let i = 0; i < count; i++) {
        const val = rawValues[i]
        if (typeof val === 'number' && Number.isFinite(val)) {
            finiteEntries.push({ index: i, value: val })
        }
    }

    if (finiteEntries.length === 0) {
        return {
            width,
            height,
            segments: [],
            singlePoints: [],
            endPoint: null,
            hasData: false,
        }
    }

    const firstFinite = finiteEntries[0]
    let dataMin = firstFinite?.value ?? 0
    let dataMax = firstFinite?.value ?? 0
    for (const entry of finiteEntries) {
        if (entry.value < dataMin) {
            dataMin = entry.value
        }
        if (entry.value > dataMax) {
            dataMax = entry.value
        }
    }

    const scaleMin =
        typeof payload.min === 'number' && Number.isFinite(payload.min) && payload.min <= dataMin
            ? payload.min
            : dataMin
    const scaleMax =
        typeof payload.max === 'number' && Number.isFinite(payload.max) && payload.max >= dataMax
            ? payload.max
            : dataMax
    const span = scaleMax - scaleMin
    const plotWidth = width - paddingX * 2
    const plotHeight = height - paddingY * 2

    const segments: string[] = []
    const singlePoints: SparklinePointCoord[] = []
    let currentRun: SparklinePointCoord[] = []
    let endPoint: SparklinePointCoord | null = null

    const flushRun = (): void => {
        if (currentRun.length === 1 && currentRun[0] !== undefined) {
            singlePoints.push(currentRun[0])
        } else if (currentRun.length >= 2) {
            segments.push(currentRun.map((pt) => `${pt.x},${pt.y}`).join(' '))
        }
        currentRun = []
    }

    for (let i = 0; i < count; i++) {
        const rawVal = rawValues[i]
        if (typeof rawVal !== 'number' || !Number.isFinite(rawVal)) {
            flushRun()
            continue
        }

        const xRaw = count === 1 ? width / 2 : paddingX + (i / (count - 1)) * plotWidth
        const yRaw =
            span <= 0
                ? height / 2
                : paddingY + (1 - (rawVal - scaleMin) / span) * plotHeight

        if (!Number.isFinite(xRaw) || !Number.isFinite(yRaw)) {
            flushRun()
            continue
        }

        const coord: SparklinePointCoord = {
            x: roundCoord(xRaw),
            y: roundCoord(yRaw),
            value: rawVal,
            index: i,
            label: payload.labels?.[i] ?? null,
        }
        currentRun.push(coord)
        endPoint = coord
    }

    flushRun()

    return {
        width,
        height,
        segments,
        singlePoints,
        endPoint,
        hasData: segments.length > 0 || singlePoints.length > 0,
    }
}

export function isMultiCurrencyComparison(
    payload: SummaryComparisonPayload | null | undefined,
): payload is MultiCurrencyComparisonPayload {
    return (
        payload !== null &&
        payload !== undefined &&
        typeof payload === 'object' &&
        'by_currency' in payload
    )
}

function normalizeComparisonNumber(value: number): number {
    return Object.is(value, -0) || value === 0 ? 0 : value
}

/**
 * Formats a comparison numeric value (`prior`, `current`, `delta`, or sparkline extrema)
 * matching the owning column's Money/Number formatting configuration.
 */
export function formatComparisonScalarValue(
    value: number | null | undefined,
    column: ColumnSchema | undefined,
    schema: Pick<TableSchema, 'locale' | 'timezone'>,
    options?: {
        currency?: string | undefined
        formatters?: TabulaFormatters | undefined
        signed?: boolean | undefined
    },
): string | null {
    if (value === null || value === undefined || !Number.isFinite(value)) {
        return null
    }

    const normalized = normalizeComparisonNumber(value)
    const componentName = column?.component.name
    const componentProps = column?.component.props ?? {}
    const locale =
        typeof componentProps['locale'] === 'string' && componentProps['locale'] !== ''
            ? componentProps['locale']
            : schema.locale || 'en'

    let formatted: string
    if (
        options?.currency !== undefined ||
        componentName === 'tabula:money' ||
        componentName === 'tabula:editable-money'
    ) {
        const currency =
            options?.currency ??
            (typeof componentProps['currency'] === 'string' && componentProps['currency'] !== ''
                ? componentProps['currency']
                : 'USD')
        const inCents =
            typeof componentProps['in_cents'] === 'boolean' ? componentProps['in_cents'] : true

        formatted = formatMoney(
            normalized,
            currency,
            {
                locale,
                timezone: schema.timezone || 'UTC',
                inCents,
                ...(column !== undefined ? { column } : {}),
            },
            options?.formatters,
        )
    } else {
        const decimals =
            typeof componentProps['decimals'] === 'number'
                ? componentProps['decimals']
                : Number.isInteger(normalized)
                  ? 0
                  : undefined
        const prefix =
            typeof componentProps['prefix'] === 'string' ? componentProps['prefix'] : undefined
        const suffix =
            typeof componentProps['suffix'] === 'string' ? componentProps['suffix'] : undefined

        formatted = formatNumber(
            normalized,
            {
                locale,
                timezone: schema.timezone || 'UTC',
                ...(decimals !== undefined ? { decimals } : {}),
                ...(prefix !== undefined ? { prefix } : {}),
                ...(suffix !== undefined ? { suffix } : {}),
                ...(column !== undefined ? { column } : {}),
            },
            options?.formatters,
        )
    }

    if (options?.signed === true && normalized > 0 && !formatted.startsWith('+')) {
        return `+${formatted}`
    }

    return formatted
}

/** Formats the signed absolute delta (e.g. `+$1,250.00` or `-42`) for a comparison metric. */
export function formatComparisonDelta(
    metric: Pick<ComparisonMetricPayload, 'delta'>,
    column: ColumnSchema | undefined,
    schema: Pick<TableSchema, 'locale' | 'timezone'>,
    options?: {
        currency?: string | undefined
        formatters?: TabulaFormatters | undefined
    },
): string | null {
    return formatComparisonScalarValue(metric.delta, column, schema, {
        ...options,
        signed: true,
    })
}

/** Formats the percentage variance or zero-baseline/mismatch status badge text (`+12.5%`, `N/A`, `New`, `>+999.9%`, `Mixed FX`). */
export function formatComparisonPercent(
    metric: Pick<ComparisonMetricPayload, 'delta_percent' | 'status'>,
    schema: TableSchema | null | undefined,
    translator?: TabulaTranslator,
): string {
    if (metric.status === 'currency_mismatch') {
        return translate(schema, translator, 'comparison.status_currency_mismatch')
    }

    if (metric.status === 'new') {
        return translate(schema, translator, 'comparison.status_new')
    }

    if (metric.status === 'zero_baseline' || metric.status === 'missing_current') {
        return translate(schema, translator, 'comparison.status_na')
    }

    const locale = schema?.locale || 'en'

    if (metric.status === 'capped') {
        const cap =
            metric.delta_percent !== null && Number.isFinite(metric.delta_percent)
                ? normalizeComparisonNumber(metric.delta_percent)
                : (schema?.period_comparison?.infinity_cap_percent ?? 999.9)
        const formattedCap = formatNumber(cap, { locale, decimals: 1 })
        return cap >= 0 ? `>+${formattedCap}%` : `<${formattedCap}%`
    }

    if (metric.delta_percent === null || !Number.isFinite(metric.delta_percent)) {
        return translate(schema, translator, 'comparison.status_na')
    }

    const pct = normalizeComparisonNumber(metric.delta_percent)
    const formattedPct = formatNumber(pct, { locale, decimals: 1 })
    const signPrefix = pct > 0 && !formattedPct.startsWith('+') ? '+' : ''
    return `${signPrefix}${formattedPct}%`
}

function sentimentLabelKey(sentiment: ComparisonSentiment): string {
    if (sentiment === 'positive') {
        return 'comparison.sentiment_positive'
    }
    if (sentiment === 'negative') {
        return 'comparison.sentiment_negative'
    }
    return 'comparison.sentiment_neutral'
}

export function formatSingleMetricAriaSegment(
    metric: ComparisonMetricPayload,
    column: ColumnSchema | undefined,
    schema: TableSchema,
    meta?: ComparisonMeta | null,
    options?: {
        currency?: string | undefined
        format?: ComparisonFormat | undefined
        translator?: TabulaTranslator | undefined
        formatters?: TabulaFormatters | undefined
    },
): string {
    const resolvedFormat =
        options?.format ??
        metric.format ??
        column?.comparison?.format ??
        schema.period_comparison?.default_format ??
        'delta_and_percent'

    const deltaText =
        resolvedFormat === 'percent_only'
            ? null
            : formatComparisonDelta(metric, column, schema, {
                  currency: options?.currency,
                  formatters: options?.formatters,
              })
    const percentText =
        resolvedFormat === 'delta_only'
            ? null
            : formatComparisonPercent(metric, schema, options?.translator)

    const changeParts = [deltaText, percentText].filter(
        (part): part is string => part !== null && part !== '',
    )
    const sentimentText = translate(schema, options?.translator, sentimentLabelKey(metric.sentiment))
    const priorValText = formatComparisonScalarValue(metric.prior, column, schema, {
        currency: options?.currency,
        formatters: options?.formatters,
    })

    const prefix = options?.currency ? `${options.currency}: ` : ''
    const segments: string[] = []
    if (changeParts.length > 0) {
        segments.push(`${prefix}${changeParts.join(' ')} (${sentimentText})`)
    } else {
        segments.push(`${prefix}${sentimentText}`)
    }

    if (priorValText !== null) {
        const priorLabel = translate(schema, options?.translator, 'comparison.prior_label')
        const vsPrefix = translate(schema, options?.translator, 'comparison.versus_prefix')
        const comparePeriod =
            meta?.compare_label && meta.compare_label !== '' ? ` ${vsPrefix} ${meta.compare_label}` : ''
        segments.push(`${priorLabel}: ${priorValText}${comparePeriod}`)
    }

    return segments.join(', ')
}

/** Builds an accessible plain-text ARIA label summarizing single or multi-currency period comparison variance. */
export function buildComparisonAriaLabel(
    payload: SummaryComparisonPayload,
    column: ColumnSchema | undefined,
    schema: TableSchema,
    meta?: ComparisonMeta | null,
    options?: {
        translator?: TabulaTranslator | undefined
        formatters?: TabulaFormatters | undefined
    },
): string {
    if (isMultiCurrencyComparison(payload)) {
        const parts = Object.entries(payload.by_currency).map(([currency, entry]) =>
            formatSingleMetricAriaSegment(entry, column, schema, meta, {
                currency,
                ...(payload.format !== undefined ? { format: payload.format } : {}),
                ...options,
            }),
        )
        return parts.join('; ')
    }

    return formatSingleMetricAriaSegment(payload, column, schema, meta, options)
}

/** Builds a screen-reader summary string describing a sparkline's trend, first/last values, and range. */
export function buildSparklineSrSummary(
    sparkline: ComparisonSparklinePayload,
    column: ColumnSchema | undefined,
    schema: Pick<TableSchema, 'locale' | 'timezone' | 'i18n'>,
    options?: {
        translator?: TabulaTranslator | undefined
        formatters?: TabulaFormatters | undefined
    },
): string {
    const finiteValues = sparkline.values.filter(
        (val): val is number => typeof val === 'number' && Number.isFinite(val),
    )
    const firstVal = finiteValues[0]
    const lastVal = finiteValues[finiteValues.length - 1]
    const computedMin = finiteValues.length > 0 ? Math.min(...finiteValues) : undefined
    const computedMax = finiteValues.length > 0 ? Math.max(...finiteValues) : undefined
    const minVal =
        typeof sparkline.min === 'number' && Number.isFinite(sparkline.min)
            ? sparkline.min
            : computedMin
    const maxVal =
        typeof sparkline.max === 'number' && Number.isFinite(sparkline.max)
            ? sparkline.max
            : computedMax

    const formatOrDash = (val: number | undefined): string =>
        formatComparisonScalarValue(val, column, schema, { formatters: options?.formatters }) ?? '—'

    return translate(schema as TableSchema, options?.translator, 'comparison.sr_sparkline', {
        buckets: sparkline.buckets || sparkline.values.length,
        trend: sparkline.trend,
        first: formatOrDash(firstVal),
        last: formatOrDash(lastVal),
        min: formatOrDash(minVal),
        max: formatOrDash(maxVal),
    })
}

export function resolveComparisonModeShortLabel(
    mode: ComparisonMode,
    schema: TableSchema | null | undefined,
    translator?: TabulaTranslator,
): string {
    if (mode === 'off') {
        return translate(schema, translator, 'comparison.modes.off')
    }
    return translate(schema, translator, `comparison.short_modes.${mode}`)
}
