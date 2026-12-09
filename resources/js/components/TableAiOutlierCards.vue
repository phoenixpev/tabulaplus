<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiOutlierCardCategory, AiOutlierInvestigationCard } from '../types/wire'

const CARD_SEVERITY_CLASSES: Record<AiOutlierInvestigationCard['severity'], string> = {
    info: 'border-sky-200 border-s-sky-500 bg-sky-50/70 text-sky-950 dark:border-sky-800/70 dark:border-s-sky-400 dark:bg-sky-950/30 dark:text-sky-100',
    warning:
        'border-amber-300 border-s-amber-500 bg-amber-50/70 text-amber-950 dark:border-amber-700/70 dark:border-s-amber-400 dark:bg-amber-950/30 dark:text-amber-100',
    critical:
        'border-rose-300 border-s-rose-600 bg-rose-50/70 text-rose-950 dark:border-rose-700/70 dark:border-s-rose-400 dark:bg-rose-950/30 dark:text-rose-100',
}

const SEVERITY_BADGE_CLASSES: Record<AiOutlierInvestigationCard['severity'], string> = {
    info: 'bg-sky-100 text-sky-900 dark:bg-sky-900/60 dark:text-sky-200',
    warning: 'bg-amber-100 text-amber-900 dark:bg-amber-900/60 dark:text-amber-200',
    critical: 'bg-rose-100 text-rose-900 dark:bg-rose-900/60 dark:text-rose-200',
}

const CATEGORY_LABELS: Record<AiOutlierCardCategory, string> = {
    numeric_outlier: 'Numeric outlier',
    missing_data: 'Missing data',
    date_anomaly: 'Date anomaly',
    category_skew: 'Category skew',
    cross_column_inconsistency: 'Cross-column check',
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    inspect: [card: AiOutlierInvestigationCard]
    dismiss: []
}>()

const plugin = useTabulaContext()
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const filterIcon = computed(() => resolveIcon('filter', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const status = computed(() => props.table.ai.outlierStatus.value)
const investigation = computed(() => props.table.ai.outlierInvestigation.value)
const error = computed(() => props.table.ai.outlierError.value)
const errorDetail = computed(() => props.table.ai.outlierErrorDetail.value)
const activeCardId = computed(() => props.table.ai.activeOutlierCardId.value)
const cards = computed(() => investigation.value?.cards ?? [])
const isClean = computed(
    () =>
        status.value === 'ready' &&
        investigation.value !== null &&
        (investigation.value.status === 'clean' || cards.value.length === 0),
)

function formatRowCountLabel(card: AiOutlierInvestigationCard): string | null {
    if (card.estimated_row_count === null) {
        return null
    }
    const key = card.estimated_row_count_is_exact
        ? 'ai.investigate_outliers_exact_rows'
        : 'ai.investigate_outliers_approx_rows'
    return translate(props.table.schema.value, plugin.t, key, {
        count: card.estimated_row_count,
    })
}

function onInspect(card: AiOutlierInvestigationCard): void {
    emit('inspect', card)
}

function onDismiss(): void {
    props.table.ai.clearOutlierInvestigation()
    emit('dismiss')
}
</script>

<template>
    <div
        v-if="status !== 'idle'"
        data-tabula-ai-outlier-cards
        class="mt-3 space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3 text-start text-xs text-tabula-text shadow-2xs"
        :class="props.ui?.aiOutlierCards"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <span class="inline-flex items-center gap-1.5 font-semibold text-tabula-text">
                    <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                    <span>
                        {{
                            translate(
                                props.table.schema.value,
                                plugin.t,
                                'ai.investigate_outliers_title',
                            )
                        }}
                    </span>
                </span>

                <span
                    data-tabula-ai-outlier-privacy-badge
                    class="inline-flex items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface-subtle px-2.5 py-0.5 text-[11px] font-medium text-tabula-muted"
                >
                    <component :is="lockIcon" class="h-3 w-3 shrink-0 text-tabula-accent" />
                    <span>
                        {{
                            translate(
                                props.table.schema.value,
                                plugin.t,
                                'ai.investigate_outliers_privacy_badge',
                            )
                        }}
                    </span>
                </span>
            </div>

            <button
                type="button"
                data-tabula-ai-outlier-dismiss
                :aria-label="translate(props.table.schema.value, plugin.t, 'ai.dismiss')"
                class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md px-2 py-1 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onDismiss"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5" />
                <span class="sr-only">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.dismiss') }}
                </span>
            </button>
        </div>

        <p
            v-if="status === 'loading'"
            role="status"
            aria-live="polite"
            data-tabula-ai-outlier-loading
            class="text-xs text-tabula-muted"
        >
            {{
                translate(
                    props.table.schema.value,
                    plugin.t,
                    'ai.investigate_outliers_loading',
                )
            }}
        </p>

        <div
            v-else-if="status === 'error' && error"
            role="alert"
            data-tabula-ai-outlier-error
            class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="flex items-start gap-1.5 font-medium">
                <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                <span>{{ error }}</span>
            </p>
            <p
                v-if="errorDetail"
                data-tabula-ai-outlier-error-detail
                class="mt-1 break-words ps-5 font-mono text-[11px] opacity-90"
            >
                {{ errorDetail }}
            </p>
        </div>

        <div v-else-if="investigation !== null" class="space-y-2.5">
            <div class="space-y-1">
                <p v-if="investigation.summary" class="text-xs font-medium text-tabula-text">
                    {{ investigation.summary }}
                </p>
                <div class="flex flex-wrap items-center gap-2 text-[11px] text-tabula-muted">
                    <span v-if="investigation.profiled_row_count !== null">
                        {{
                            translate(
                                props.table.schema.value,
                                plugin.t,
                                'ai.investigate_outliers_exact_rows',
                                { count: investigation.profiled_row_count },
                            )
                        }}
                    </span>
                    <span v-if="investigation.profiled_column_count > 0">
                        · {{ investigation.profiled_column_count }} columns profiled
                    </span>
                    <span
                        v-if="investigation.profile_truncated"
                        class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted"
                    >
                        {{
                            translate(
                                props.table.schema.value,
                                plugin.t,
                                'ai.investigate_outliers_truncated_notice',
                            )
                        }}
                    </span>
                </div>
            </div>

            <div
                v-if="isClean"
                data-tabula-ai-outlier-clean
                class="flex items-center gap-2 rounded-md border border-emerald-200 bg-emerald-50/70 px-3 py-2.5 text-xs text-emerald-950 dark:border-emerald-800/70 dark:bg-emerald-950/30 dark:text-emerald-100"
            >
                <component :is="checkIcon" class="h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                <span>
                    {{
                        investigation.profiled_row_count === 0
                            ? translate(
                                  props.table.schema.value,
                                  plugin.t,
                                  'ai.investigate_outliers_empty_dataset',
                              )
                            : translate(
                                  props.table.schema.value,
                                  plugin.t,
                                  'ai.investigate_outliers_clean',
                              )
                    }}
                </span>
            </div>

            <div v-else class="space-y-2.5">
                <article
                    v-for="card in cards"
                    :key="card.id"
                    data-tabula-ai-outlier-card
                    :data-tabula-ai-outlier-severity="card.severity"
                    class="rounded-md border border-s-4 p-3 transition-shadow"
                    :class="[
                        CARD_SEVERITY_CLASSES[card.severity],
                        activeCardId === card.id ? 'ring-2 ring-tabula-accent' : '',
                    ]"
                >
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span
                                class="inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide"
                                :class="SEVERITY_BADGE_CLASSES[card.severity]"
                            >
                                <component :is="alertIcon" class="h-3 w-3 shrink-0" />
                                <span>{{ card.severity }}</span>
                            </span>
                            <span class="text-[11px] font-medium opacity-80">
                                {{ CATEGORY_LABELS[card.category] }}
                            </span>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <span
                                v-if="card.metric_badge"
                                class="rounded bg-tabula-surface/80 px-2 py-0.5 text-[11px] font-semibold text-tabula-text"
                            >
                                {{ card.metric_badge }}
                            </span>
                            <span
                                v-else-if="formatRowCountLabel(card)"
                                class="rounded bg-tabula-surface/80 px-2 py-0.5 text-[11px] font-medium text-tabula-text"
                            >
                                {{ formatRowCountLabel(card) }}
                            </span>
                        </div>
                    </div>

                    <h4 class="mt-1.5 text-xs font-semibold">
                        {{ card.title }}
                    </h4>
                    <p class="mt-1 text-xs leading-relaxed opacity-90">
                        {{ card.explanation }}
                    </p>

                    <div
                        v-if="card.applied_chips.length > 0"
                        class="mt-2 flex flex-wrap items-center gap-1.5"
                    >
                        <span
                            v-for="(chip, chipIdx) in card.applied_chips"
                            :key="`${card.id}-${chip.type}-${chip.key}-${chipIdx}`"
                            class="inline-flex items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-[11px] text-tabula-text"
                        >
                            <component :is="filterIcon" class="h-3 w-3 shrink-0 text-tabula-muted" />
                            <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                            <span>{{ chip.value_label }}</span>
                        </span>
                    </div>

                    <div class="mt-2.5 flex flex-wrap items-center justify-between gap-2">
                        <span
                            v-if="activeCardId === card.id"
                            class="inline-flex items-center gap-1 rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-semibold text-tabula-accent"
                        >
                            <component :is="checkIcon" class="h-3 w-3 shrink-0" />
                            <span>
                                {{
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.investigate_outliers_active',
                                    )
                                }}
                            </span>
                        </span>
                        <span v-else class="text-[11px] opacity-75">
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.confidence', {
                                    percent: Math.round(card.confidence * 100),
                                })
                            }}
                        </span>

                        <button
                            type="button"
                            data-tabula-ai-outlier-inspect
                            :aria-pressed="activeCardId === card.id"
                            class="ms-auto inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onInspect(card)"
                        >
                            <component
                                :is="activeCardId === card.id ? checkIcon : filterIcon"
                                class="h-3.5 w-3.5 shrink-0"
                            />
                            <span>
                                {{
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.investigate_outliers_inspect',
                                    )
                                }}
                            </span>
                        </button>
                    </div>
                </article>
            </div>
        </div>
    </div>
</template>
