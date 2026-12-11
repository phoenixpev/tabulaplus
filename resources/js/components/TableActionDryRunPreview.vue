<script setup lang="ts">
import { computed } from 'vue'
import { formatMoney, formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ActionDryRunState, DataTableUiClasses } from '../types/components'
import type { SemanticTone, TableSchema } from '../types/schema'
import type { DryRunImpactItem } from '../types/wire'

const {
    dryRun,
    schema,
    ui,
} = defineProps<{
    dryRun: ActionDryRunState
    schema: TableSchema
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    refresh: []
}>()

const plugin = useTabulaContext()
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const infoIcon = computed(() => resolveIcon('info', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))

const IMPACT_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: 'text-tabula-text',
    info: 'text-sky-700 dark:text-sky-300',
    success: 'text-emerald-700 dark:text-emerald-300',
    warning: 'text-amber-700 dark:text-amber-300',
    danger: 'text-tabula-danger',
    muted: 'text-tabula-muted',
}

function formatCount(value: number): string {
    return formatNumber(value, { locale: schema.locale, decimals: 0 }, plugin.formatters)
}

function formatImpactLines(impact: DryRunImpactItem): string[] {
    if (typeof impact.formatted === 'string' && impact.formatted !== '') {
        return [impact.formatted]
    }

    const val = impact.value
    if (val === null || val === undefined) {
        return ['—']
    }

    if (typeof val === 'object') {
        if (Array.isArray(val)) {
            const list = val as unknown[]
            return list.length === 0 ? ['—'] : list.map((item) => String(item))
        }
        const entries = Object.entries(val)
        if (entries.length === 0) {
            return ['—']
        }
        if (impact.format === 'money') {
            return entries.map(([currency, amount]) =>
                formatMoney(
                    amount,
                    currency,
                    {
                        locale: schema.locale,
                        timezone: schema.timezone,
                        inCents: impact.in_cents ?? true,
                    },
                    plugin.formatters,
                ),
            )
        }

        const numberCtx = {
            locale: schema.locale,
            timezone: schema.timezone,
            ...(impact.format === 'percent' ? { suffix: '%' } : {}),
        }
        return entries.map(
            ([entryKey, entryValue]) =>
                `${entryKey}: ${formatNumber(entryValue, numberCtx, plugin.formatters)}`,
        )
    }

    if (impact.format === 'money') {
        return [
            formatMoney(
                val,
                impact.currency ?? 'USD',
                {
                    locale: schema.locale,
                    timezone: schema.timezone,
                    inCents: impact.in_cents ?? true,
                },
                plugin.formatters,
            ),
        ]
    }

    if (impact.format === 'percent') {
        return [
            formatNumber(
                val,
                { locale: schema.locale, timezone: schema.timezone, suffix: '%' },
                plugin.formatters,
            ),
        ]
    }

    if (impact.format === 'number' || typeof val === 'number') {
        return [
            formatNumber(
                val,
                { locale: schema.locale, timezone: schema.timezone },
                plugin.formatters,
            ),
        ]
    }

    return [String(val)]
}

function formatSampleCell(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—'
    }
    if (typeof value === 'object') {
        return JSON.stringify(value)
    }
    return String(value)
}

const formattedEligibleCount = computed(() =>
    dryRun.result ? formatCount(dryRun.result.eligible_count) : '0',
)

const formattedSkippedCount = computed(() =>
    dryRun.result ? formatCount(dryRun.result.skipped_count) : '0',
)

const eligibleLabel = computed(() =>
    translate(schema, plugin.t, 'dry_run.eligible_count', {
        count: formattedEligibleCount.value,
    }),
)

const skippedLabel = computed(() =>
    translate(schema, plugin.t, 'dry_run.skipped_count', {
        count: formattedSkippedCount.value,
    }),
)

const sampledNoticeText = computed(() => {
    if (!dryRun.result) {
        return ''
    }
    return translate(schema, plugin.t, 'dry_run.sampled_notice', {
        evaluated: formatCount(dryRun.result.evaluated_count),
        total: formatCount(dryRun.result.total_matched_count),
    })
})

const sampleCaption = computed(() => {
    if (!dryRun.result) {
        return ''
    }
    const heading = translate(schema, plugin.t, 'dry_run.sample_heading')
    return `${heading} (showing ${formatCount(dryRun.result.sample_rows.length)} of ${formattedEligibleCount.value})`
})

const formattedImpacts = computed(() => {
    if (!dryRun.result) {
        return []
    }
    return dryRun.result.impacts.map((impact) => ({
        key: impact.key,
        label: impact.label,
        help: impact.help ?? null,
        lines: formatImpactLines(impact),
        toneClass: IMPACT_TONE_CLASSES[impact.tone ?? 'neutral'] ?? IMPACT_TONE_CLASSES.neutral,
    }))
})

const resolvedErrorMessage = computed(() => {
    const raw = dryRun.error?.trim() ?? ''
    if (raw === '') {
        return translate(schema, plugin.t, 'errors.generic')
    }
    const lower = raw.toLowerCase()
    if (lower === 'forbidden' || lower === 'unauthorized' || lower === 'http 403') {
        return translate(schema, plugin.t, 'errors.unauthorized')
    }
    return raw
})

const liveAnnouncement = computed(() => {
    if (dryRun.status === 'loading') {
        return translate(schema, plugin.t, 'dry_run.loading')
    }
    if (dryRun.status === 'error') {
        return resolvedErrorMessage.value
    }
    if (dryRun.status === 'ready' && dryRun.result) {
        const parts = [eligibleLabel.value]
        if (dryRun.result.skipped_count > 0) {
            parts.push(skippedLabel.value)
        }
        if (dryRun.result.blockers.length > 0) {
            parts.push(dryRun.result.blockers.map((blocker) => blocker.message).join(' '))
        }
        return parts.join('. ')
    }
    return ''
})
</script>

<template>
    <div
        data-tabula-dry-run
        :data-status="dryRun.status"
        class="space-y-3 text-start"
        :class="ui?.dryRunPreview"
    >
        <p class="sr-only" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <div
            v-if="dryRun.status === 'loading'"
            role="status"
            aria-busy="true"
            class="space-y-2.5 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
        >
            <p class="text-xs font-medium text-tabula-muted">
                {{ translate(schema, plugin.t, 'dry_run.loading') }}
            </p>
            <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                <div class="h-14 animate-pulse rounded-md bg-tabula-border/50" />
                <div class="h-14 animate-pulse rounded-md bg-tabula-border/50" />
            </div>
        </div>

        <div
            v-else-if="dryRun.status === 'error'"
            role="alert"
            class="flex flex-wrap items-start justify-between gap-2 rounded-md border border-rose-300 bg-rose-50 p-3 text-xs text-rose-900 dark:border-rose-700 dark:bg-rose-950/50 dark:text-rose-100"
        >
            <div class="flex items-start gap-2">
                <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                <p>{{ resolvedErrorMessage }}</p>
            </div>
            <button
                type="button"
                data-tabula-dry-run-refresh
                class="inline-flex min-h-7 items-center gap-1 rounded border border-rose-300 bg-white px-2.5 py-1 text-xs font-medium text-rose-900 hover:bg-rose-100 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-rose-700 dark:bg-rose-950 dark:text-rose-100 dark:hover:bg-rose-900/60"
                @click="emit('refresh')"
            >
                <component :is="refreshIcon" class="h-3.5 w-3.5" />
                <span>{{ translate(schema, plugin.t, 'dry_run.refresh_preview') }}</span>
            </button>
        </div>

        <div
            v-else-if="dryRun.result !== null"
            class="space-y-3"
            :class="dryRun.status === 'stale' ? 'opacity-65 transition-opacity' : ''"
        >
            <div
                data-tabula-dry-run-counts
                :data-eligible="dryRun.result.eligible_count"
                :data-skipped="dryRun.result.skipped_count"
                class="flex flex-wrap items-center gap-2"
            >
                <span
                    class="inline-flex items-center gap-1.5 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-semibold tabular-nums text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-200"
                >
                    <component :is="checkIcon" class="h-3.5 w-3.5" />
                    <span>{{ eligibleLabel }}</span>
                </span>

                <span
                    v-if="dryRun.result.skipped_count > 0"
                    class="inline-flex items-center rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-medium tabular-nums text-amber-800 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-200"
                >
                    {{ skippedLabel }}
                </span>

                <span
                    v-if="dryRun.result.will_queue"
                    class="inline-flex items-center gap-1 rounded-full border border-sky-200 bg-sky-50 px-2.5 py-0.5 text-xs font-medium text-sky-800 dark:border-sky-800 dark:bg-sky-950/50 dark:text-sky-200"
                >
                    <component :is="clockIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(schema, plugin.t, 'dry_run.queued_notice') }}</span>
                </span>
            </div>

            <div
                v-if="dryRun.result.is_sampled"
                class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50/70 px-3 py-2 text-xs text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
            >
                <component :is="infoIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                <p>{{ sampledNoticeText }}</p>
            </div>

            <div
                v-if="dryRun.result.blockers.length > 0"
                data-tabula-dry-run-blockers
                role="alert"
                class="space-y-1.5 rounded-md border border-rose-300 bg-rose-50 p-3 text-xs text-rose-900 dark:border-rose-700 dark:bg-rose-950/50 dark:text-rose-100"
            >
                <div
                    v-for="blocker in dryRun.result.blockers"
                    :key="blocker.code"
                    class="flex items-start gap-2"
                >
                    <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                    <p class="font-medium">{{ blocker.message }}</p>
                </div>
            </div>

            <div
                v-if="dryRun.result.warnings.length > 0"
                data-tabula-dry-run-warnings
                class="space-y-1.5 rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-100"
            >
                <div
                    v-for="warning in dryRun.result.warnings"
                    :key="warning.code"
                    class="flex items-start gap-2"
                >
                    <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                    <p>{{ warning.message }}</p>
                </div>
            </div>

            <div
                v-if="formattedImpacts.length > 0"
                data-tabula-dry-run-impacts
                class="grid grid-cols-1 gap-2.5 sm:grid-cols-2"
            >
                <div
                    v-for="impact in formattedImpacts"
                    :key="impact.key"
                    :data-tabula-dry-run-impact="impact.key"
                    class="rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
                >
                    <p class="text-xs font-medium text-tabula-muted">{{ impact.label }}</p>
                    <div
                        class="mt-1 space-y-0.5 text-sm font-semibold tabular-nums"
                        :class="impact.toneClass"
                    >
                        <p v-for="(line, idx) in impact.lines" :key="idx">
                            {{ line }}
                        </p>
                    </div>
                    <p v-if="impact.help" class="mt-1 text-[11px] text-tabula-muted">
                        {{ impact.help }}
                    </p>
                </div>
            </div>

            <details
                v-if="dryRun.result.skipped_reasons.length > 0"
                data-tabula-dry-run-skipped-reasons
                :open="dryRun.result.skipped_reasons.length <= 4"
                class="rounded-md border border-tabula-border bg-tabula-surface-subtle"
            >
                <summary class="flex cursor-pointer items-center justify-between gap-2 px-3 py-2 text-xs font-medium text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent">
                    <span>{{ translate(schema, plugin.t, 'dry_run.skipped_heading') }}</span>
                    <span class="font-mono tabular-nums text-tabula-muted">
                        {{ formattedSkippedCount }}
                    </span>
                </summary>
                <ul class="divide-y divide-tabula-border border-t border-tabula-border text-xs">
                    <li
                        v-for="reason in dryRun.result.skipped_reasons"
                        :key="reason.code"
                        :data-tabula-dry-run-skipped-reason="reason.code"
                        class="flex items-center justify-between gap-3 px-3 py-2"
                    >
                        <span class="text-start text-tabula-text">{{ reason.label }}</span>
                        <span class="shrink-0 text-end font-mono tabular-nums text-tabula-muted">
                            {{ formatCount(reason.count) }}
                        </span>
                    </li>
                </ul>
            </details>

            <div
                v-if="dryRun.result.sample_rows.length > 0"
                data-tabula-dry-run-samples
                class="space-y-1.5"
            >
                <div class="overflow-x-auto rounded-md border border-tabula-border">
                    <table class="min-w-full divide-y divide-tabula-border text-xs">
                        <caption class="border-b border-tabula-border bg-tabula-surface-subtle px-3 py-1.5 text-start text-[11px] font-medium text-tabula-muted">
                            {{ sampleCaption }}
                        </caption>
                        <thead class="bg-tabula-surface-subtle">
                            <tr>
                                <th
                                    v-for="col in dryRun.result.sample_columns"
                                    :key="col.key"
                                    scope="col"
                                    class="px-3 py-1.5 text-start text-[11px] font-semibold text-tabula-muted"
                                >
                                    {{ col.label }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-tabula-border bg-tabula-surface">
                            <tr v-for="row in dryRun.result.sample_rows" :key="row._key">
                                <td
                                    v-for="col in dryRun.result.sample_columns"
                                    :key="col.key"
                                    class="whitespace-nowrap px-3 py-1.5 text-start text-tabula-text"
                                >
                                    {{ formatSampleCell(row.cells[col.key]) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</template>
