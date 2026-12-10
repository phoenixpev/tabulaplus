<script setup lang="ts">
import { computed } from 'vue'
import { translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'
import type { ColumnSchema, ComparisonFormat, TableSchema } from '../types/schema'
import type {
    ComparisonDirection,
    ComparisonMeta,
    ComparisonMetricPayload,
    ComparisonSentiment,
    SummaryComparisonPayload,
} from '../types/wire'
import {
    buildComparisonAriaLabel,
    formatComparisonDelta,
    formatComparisonPercent,
    formatComparisonScalarValue,
    formatSingleMetricAriaSegment,
    isMultiCurrencyComparison,
} from '../utils/comparisonSparkline'

const {
    comparison,
    column,
    schema,
    meta = null,
    variant = 'footer',
    currency,
    ui,
} = defineProps<{
    comparison: SummaryComparisonPayload
    column?: ColumnSchema | undefined
    schema: TableSchema
    meta?: ComparisonMeta | null | undefined
    variant?: 'footer' | 'group' | 'cell' | undefined
    currency?: string | undefined
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()

interface RenderedVarianceEntry {
    key: string
    currencyCode: string | null
    metric: ComparisonMetricPayload
    directionGlyph: string
    deltaText: string | null
    percentText: string | null
    priorText: string | null
    toneClass: string
    ariaLabel: string
}

const SENTIMENT_CLASSES: Record<ComparisonSentiment, string> = {
    positive:
        'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20 dark:bg-emerald-950/50 dark:text-emerald-300 dark:ring-emerald-400/25',
    negative:
        'bg-rose-50 text-rose-700 ring-1 ring-inset ring-rose-600/20 dark:bg-rose-950/50 dark:text-rose-300 dark:ring-rose-400/25',
    neutral:
        'bg-tabula-surface-subtle text-tabula-muted ring-1 ring-inset ring-tabula-border',
}

function resolveDirectionGlyph(direction: ComparisonDirection): string {
    if (direction === 'up') {
        return '↑'
    }
    if (direction === 'down') {
        return '↓'
    }
    if (direction === 'flat') {
        return '→'
    }
    return ''
}

function buildEntry(
    key: string,
    metric: ComparisonMetricPayload,
    entryCurrency: string | undefined,
    parentFormat: ComparisonFormat | undefined,
): RenderedVarianceEntry {
    const format: ComparisonFormat =
        metric.format ??
        parentFormat ??
        column?.comparison?.format ??
        schema.period_comparison?.default_format ??
        'delta_and_percent'

    const isMismatch = metric.status === 'currency_mismatch'
    const deltaText =
        !isMismatch && format !== 'percent_only'
            ? formatComparisonDelta(metric, column, schema, {
                  currency: entryCurrency,
                  formatters: plugin.formatters,
              })
            : null
    const percentText =
        isMismatch || format !== 'delta_only'
            ? formatComparisonPercent(metric, schema, plugin.t)
            : deltaText === null
              ? formatComparisonPercent(metric, schema, plugin.t)
              : null
    const priorVal = !isMismatch
        ? formatComparisonScalarValue(metric.prior, column, schema, {
              currency: entryCurrency,
              formatters: plugin.formatters,
          })
        : null
    const priorLabel = translate(schema, plugin.t, 'comparison.prior_label')
    const ariaLabel = formatSingleMetricAriaSegment(metric, column, schema, meta, {
        currency: entryCurrency,
        format,
        translator: plugin.t,
        formatters: plugin.formatters,
    })

    return {
        key,
        currencyCode: entryCurrency ?? null,
        metric,
        directionGlyph: resolveDirectionGlyph(metric.direction),
        deltaText,
        percentText,
        priorText: priorVal !== null ? `${priorLabel}: ${priorVal}` : null,
        toneClass: SENTIMENT_CLASSES[metric.sentiment] ?? SENTIMENT_CLASSES.neutral,
        ariaLabel,
    }
}

const entries = computed<readonly RenderedVarianceEntry[]>(() => {
    if (isMultiCurrencyComparison(comparison)) {
        return Object.entries(comparison.by_currency).map(([code, metric]) =>
            buildEntry(code, metric, code, comparison.format),
        )
    }

    return [buildEntry('default', comparison, currency, undefined)]
})

const isMultiCurrency = computed<boolean>(() => isMultiCurrencyComparison(comparison))

const containerAriaLabel = computed<string>(() =>
    buildComparisonAriaLabel(comparison, column, schema, meta, {
        translator: plugin.t,
        formatters: plugin.formatters,
    }),
)
</script>

<template>
    <div
        v-if="entries.length > 0"
        :aria-label="isMultiCurrency ? containerAriaLabel : undefined"
        :class="
            isMultiCurrency
                ? 'flex flex-col gap-0.5'
                : variant === 'footer'
                  ? 'flex flex-col gap-0.5'
                  : 'inline-flex flex-wrap items-center gap-1'
        "
    >
        <div
            v-for="entry in entries"
            :key="entry.key"
            class="inline-flex flex-wrap items-center gap-1"
        >
            <span
                :data-tabula-variance-badge="variant"
                :data-tabula-variance-sentiment="entry.metric.sentiment"
                :data-tabula-variance-direction="entry.metric.direction"
                :aria-label="entry.ariaLabel"
                :title="entry.ariaLabel"
                class="inline-flex items-center gap-1 rounded px-1.5 py-0.5 font-medium leading-tight"
                :class="[
                    variant === 'footer' ? 'text-[11px]' : 'text-[10px]',
                    entry.toneClass,
                    ui?.varianceBadge,
                ]"
            >
                <span
                    v-if="entry.currencyCode && isMultiCurrency"
                    class="text-[9px] font-semibold uppercase tracking-wide opacity-80"
                >
                    {{ entry.currencyCode }}
                </span>
                <span
                    v-if="entry.directionGlyph !== ''"
                    aria-hidden="true"
                    class="shrink-0 leading-none"
                >
                    {{ entry.directionGlyph }}
                </span>
                <span
                    v-if="entry.deltaText !== null"
                    dir="ltr"
                    class="font-mono tabular-nums"
                >
                    {{ entry.deltaText }}
                </span>
                <span
                    v-if="entry.percentText !== null"
                    dir="ltr"
                    class="font-mono tabular-nums"
                >
                    {{ entry.deltaText !== null ? `(${entry.percentText})` : entry.percentText }}
                </span>
            </span>

            <span
                v-if="entry.priorText !== null"
                data-tabula-variance-prior
                dir="ltr"
                class="font-mono tabular-nums font-normal text-tabula-muted"
                :class="variant === 'footer' ? 'text-[10px]' : 'text-[10px]'"
            >
                {{ entry.priorText }}
            </span>
        </div>
    </div>
</template>
