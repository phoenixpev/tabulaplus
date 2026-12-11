<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { UseServerTableReturn } from '../types/components'
import type {
    AiChartDateBucket,
    AiChartPreviewPayload,
    AiChartProposalSpec,
    AiChartType,
} from '../types/wire'
import TableChartRenderer from './TableChartRenderer.vue'

const ALL_CHART_TYPES: readonly AiChartType[] = ['bar', 'line', 'area', 'donut']
const ALL_DATE_BUCKETS: readonly AiChartDateBucket[] = ['day', 'week', 'month', 'quarter', 'year']

const CHART_TYPE_LABELS: Record<AiChartType, string> = {
    bar: 'Bar',
    line: 'Line',
    area: 'Area',
    donut: 'Donut',
}

const DATE_BUCKET_LABELS: Record<AiChartDateBucket, string> = {
    day: 'Day',
    week: 'Week',
    month: 'Month',
    quarter: 'Quarter',
    year: 'Year',
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    spec: AiChartProposalSpec
    preview: AiChartPreviewPayload
}>()

const plugin = useTabulaContext()
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const barChartIcon = computed(() => resolveIcon('barChart', plugin.icons))

const allowedChartTypes = computed<readonly AiChartType[]>(() => {
    const configured = props.table.schema.value.ai?.chart_types
    return configured !== undefined ? configured : ALL_CHART_TYPES
})

const canSwitchToBarSplit = computed<boolean>(
    () =>
        props.preview.currency_status === 'blocked' &&
        allowedChartTypes.value.includes('bar'),
)

const isPreviewLoading = computed<boolean>(
    () => props.table.ai.chartPreviewStatus.value === 'loading',
)

const isPreviewError = computed<boolean>(
    () => props.table.ai.chartPreviewStatus.value === 'error',
)

const hasRenderableSeries = computed<boolean>(
    () =>
        props.preview.currency_status !== 'blocked' &&
        (props.preview.series !== null || props.preview.multi_series.length > 0),
)

const specMetaLabel = computed<string>(() => {
    const agg = props.spec.aggregate.toUpperCase()
    const metric = props.spec.metric_column ? `${agg}(${props.spec.metric_column})` : agg
    const bucketSuffix = props.spec.date_bucket ? ` (${props.spec.date_bucket})` : ''
    return `${metric} · by ${props.spec.x_column}${bucketSuffix}`
})

const previewStatusAnnouncement = computed<string>(() => {
    if (isPreviewLoading.value) {
        return translate(props.table.schema.value, plugin.t, 'accessibility.loading')
    }
    if (props.preview.currency_warning !== null) {
        return props.preview.currency_warning.message
    }
    return `${props.spec.title} (${props.preview.bucket_count} buckets)`
})

function onSwitchType(nextType: AiChartType): void {
    if (isPreviewLoading.value) {
        return
    }
    if (nextType === props.spec.chart_type && !props.spec.pie_style) {
        return
    }
    void props.table.ai.updateProposedChartSpec({ chart_type: nextType })
}

function onSwitchBucket(nextBucket: AiChartDateBucket): void {
    if (isPreviewLoading.value || nextBucket === props.spec.date_bucket) {
        return
    }
    void props.table.ai.updateProposedChartSpec({ date_bucket: nextBucket })
}

function onSelectCurrencyFilter(code: string): void {
    const filterKey = props.preview.currency_warning?.currency_filter_key
    if (!filterKey || isPreviewLoading.value) {
        return
    }
    void props.table.ai.updateProposedChartSpec({}, { [filterKey]: code })
}
</script>

<template>
    <div
        data-tabula-ai-chart-preview
        class="mt-3 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-3 text-start"
    >
        <p class="sr-only" aria-live="polite">
            {{ previewStatusAnnouncement }}
        </p>

        <div class="flex flex-wrap items-start justify-between gap-2">
            <div class="min-w-0 flex-1 space-y-0.5">
                <div class="flex items-center gap-1.5">
                    <component :is="barChartIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                    <span class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.chart_preview_title') }}
                    </span>
                </div>
                <h4 class="truncate text-xs font-semibold text-tabula-text">
                    {{ props.spec.title }}
                </h4>
                <p class="text-[11px] text-tabula-muted">
                    {{ specMetaLabel }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-1.5">
                <div
                    v-if="allowedChartTypes.length > 0"
                    role="group"
                    aria-label="Chart type"
                    class="inline-flex items-center rounded-md border border-tabula-border bg-tabula-surface p-0.5"
                >
                    <button
                        v-for="chartTypeOption in allowedChartTypes"
                        :key="chartTypeOption"
                        type="button"
                        :data-tabula-ai-chart-type="chartTypeOption"
                        :aria-pressed="props.spec.chart_type === chartTypeOption"
                        :disabled="isPreviewLoading"
                        class="inline-flex min-h-8 items-center rounded px-2 py-1 text-[11px] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            props.spec.chart_type === chartTypeOption
                                ? 'bg-tabula-accent text-white'
                                : 'text-tabula-muted hover:text-tabula-text'
                        "
                        @click="onSwitchType(chartTypeOption)"
                    >
                        {{ CHART_TYPE_LABELS[chartTypeOption] }}
                    </button>
                </div>

                <div
                    v-if="props.spec.date_bucket !== null"
                    role="group"
                    aria-label="Date granularity"
                    class="inline-flex items-center rounded-md border border-tabula-border bg-tabula-surface p-0.5"
                >
                    <button
                        v-for="bucket in ALL_DATE_BUCKETS"
                        :key="bucket"
                        type="button"
                        :data-tabula-ai-chart-bucket="bucket"
                        :aria-pressed="props.spec.date_bucket === bucket"
                        :disabled="isPreviewLoading"
                        class="inline-flex min-h-8 items-center rounded px-2 py-1 text-[11px] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            props.spec.date_bucket === bucket
                                ? 'bg-tabula-accent text-white'
                                : 'text-tabula-muted hover:text-tabula-text'
                        "
                        @click="onSwitchBucket(bucket)"
                    >
                        {{ DATE_BUCKET_LABELS[bucket] }}
                    </button>
                </div>
            </div>
        </div>

        <div
            v-if="props.preview.currency_warning !== null"
            data-tabula-ai-chart-currency-warning
            class="mt-2.5 space-y-2 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
        >
            <p class="flex items-start gap-1.5 font-medium">
                <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                <span>{{ props.preview.currency_warning.message }}</span>
            </p>

            <div
                v-if="
                    (props.preview.currency_warning.currency_filter_key !== null &&
                        props.preview.currency_warning.detected_currencies.length > 0) ||
                    canSwitchToBarSplit
                "
                class="flex flex-wrap items-center gap-1.5 ps-5"
            >
                <template
                    v-if="
                        props.preview.currency_warning.currency_filter_key !== null &&
                        props.preview.currency_warning.detected_currencies.length > 0
                    "
                >
                    <button
                        v-for="code in props.preview.currency_warning.detected_currencies"
                        :key="code"
                        type="button"
                        :data-tabula-ai-chart-currency-option="code"
                        :disabled="isPreviewLoading"
                        class="inline-flex min-h-8 items-center rounded-md border border-amber-400/80 bg-tabula-surface px-2.5 py-1 text-[11px] font-medium text-tabula-text hover:bg-amber-100/70 dark:border-amber-600 dark:hover:bg-amber-900/40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onSelectCurrencyFilter(code)"
                    >
                        {{
                            translate(props.table.schema.value, plugin.t, 'ai.chart_filter_currency', {
                                currency: code,
                            })
                        }}
                    </button>
                </template>

                <button
                    v-if="canSwitchToBarSplit"
                    type="button"
                    data-tabula-ai-chart-switch-split
                    :disabled="isPreviewLoading"
                    class="inline-flex min-h-8 items-center rounded-md bg-tabula-accent px-2.5 py-1 text-[11px] font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onSwitchType('bar')"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.chart_switch_bar_split') }}
                </button>
            </div>
        </div>

        <div class="mt-2.5">
            <div
                v-if="isPreviewLoading && !hasRenderableSeries"
                data-tabula-ai-chart-loading
                class="flex h-28 items-center justify-center rounded border border-dashed border-tabula-border text-xs text-tabula-muted"
            >
                {{ translate(props.table.schema.value, plugin.t, 'accessibility.loading') }}
            </div>

            <div
                v-else-if="hasRenderableSeries"
                class="rounded border border-tabula-border/70 bg-tabula-surface p-2.5"
                :class="isPreviewLoading ? 'opacity-60 transition-opacity' : ''"
            >
                <TableChartRenderer
                    :series="props.preview.series"
                    :multi-series="props.preview.multi_series"
                    :chart-type="props.spec.chart_type"
                    :pie-style="props.spec.pie_style"
                    :title="props.spec.title"
                    :locale="props.table.schema.value.locale"
                />
            </div>

            <p
                v-if="isPreviewError"
                role="alert"
                class="mt-1.5 text-[11px] text-tabula-danger"
            >
                {{
                    props.table.ai.chartPreviewError?.value ??
                    translate(props.table.schema.value, plugin.t, 'errors.generic')
                }}
            </p>
        </div>

        <div class="mt-2 flex flex-wrap items-center justify-between gap-2 text-[11px] text-tabula-muted">
            <span v-if="props.preview.truncated" data-tabula-ai-chart-truncated>
                {{
                    translate(props.table.schema.value, plugin.t, 'ai.chart_truncated_notice', {
                        count: props.preview.bucket_count,
                    })
                }}
            </span>
            <span class="ms-auto">
                <template v-if="props.preview.based_on_row_count !== null">
                    Aggregates computed by server ({{ props.preview.based_on_row_count }} rows)
                </template>
                <template v-else>
                    Aggregates computed by server
                </template>
            </span>
        </div>
    </div>
</template>
