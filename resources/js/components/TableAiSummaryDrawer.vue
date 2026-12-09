<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { resolveAiTextDirection, type ResolvedAiTextDirection } from '../utils/locale'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiOutlierInvestigationCard, AiSummaryAnomaly } from '../types/wire'

const TableAiOutlierCards = defineAsyncComponent(
    () => import('@tabula/components/TableAiOutlierCards.vue'),
)

const ANOMALY_SEVERITY_CLASSES: Record<AiSummaryAnomaly['severity'], string> = {
    info: 'border-sky-200 bg-sky-50/70 text-sky-900 dark:border-sky-800/70 dark:bg-sky-950/30 dark:text-sky-200',
    warning:
        'border-amber-300 bg-amber-50/70 text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-200',
    critical:
        'border-rose-300 bg-rose-50/70 text-rose-900 dark:border-rose-700/70 dark:bg-rose-950/30 dark:text-rose-200',
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'run-follow-up': [prompt: string]
    'inspect-outlier': [card: AiOutlierInvestigationCard]
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))

const drawerRef = useTemplateRef<HTMLElement>('drawerEl')
const focusPrompt = shallowRef('')

useDialogFocusTrap(
    computed(() => props.open),
    drawerRef,
    () => emit('close'),
)

watch(
    () => props.open,
    (isOpen) => {
        props.table.registerActiveOverlay('ai-summary', isOpen)
        if (
            isOpen &&
            props.table.ai.summaryStatus.value === 'idle' &&
            props.table.ai.canSummarize.value
        ) {
            void props.table.ai.requestAiSummary()
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('ai-summary', false)
})

const summary = computed(() => props.table.ai.summary.value)
const isLoading = computed(() => props.table.ai.summaryStatus.value === 'loading')
const canInvestigateOutliers = computed(
    () => props.table.ai.canInvestigateOutliers.value,
)
const isOutlierLoading = computed(() => props.table.ai.outlierStatus.value === 'loading')

const summaryTextMeta = computed<ResolvedAiTextDirection>(() =>
    resolveAiTextDirection(
        summary.value?.response_dir,
        summary.value?.response_locale,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    ),
)

const includesRowSample = computed<boolean>(
    () => summary.value?.included_row_sample ?? props.table.schema.value.ai?.allow_row_sample ?? false,
)

const privacyBadgeText = computed<string>(() =>
    includesRowSample.value
        ? translate(props.table.schema.value, plugin.t, 'ai.row_sample_badge')
        : translate(props.table.schema.value, plugin.t, 'ai.aggregates_only_badge'),
)

function onFocusPromptInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        focusPrompt.value = target.value
    }
}

function onRegenerate(): void {
    void props.table.ai.requestAiSummary(focusPrompt.value)
}

function onInvestigateOutliers(): void {
    if (!canInvestigateOutliers.value || isOutlierLoading.value) {
        return
    }
    const trimmed = focusPrompt.value.trim()
    void props.table.ai.requestOutlierInvestigation(trimmed === '' ? null : trimmed)
}

function onInspectOutlier(card: AiOutlierInvestigationCard): void {
    props.table.ai.applyOutlierCard(card)
    emit('inspect-outlier', card)
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-ai-summary-backdrop
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50"
        @click.self="emit('close')"
        @keydown.escape.prevent.stop="emit('close')"
    >
        <div
            ref="drawerEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-ai-summary-title"
            data-tabula-ai-summary-drawer
            class="flex h-full w-full max-w-lg flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[props.ui?.modal, props.ui?.aiSummaryDrawer]"
        >
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex min-w-0 items-center gap-2">
                    <component :is="sparklesIcon" class="h-4 w-4 shrink-0 text-tabula-accent" />
                    <h3 id="tabula-ai-summary-title" class="truncate text-base font-semibold">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.summary_title') }}
                    </h3>
                </div>
                <button
                    type="button"
                    data-tabula-ai-summary-close
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_drawer')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('close')"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div class="border-b border-tabula-border bg-tabula-surface-subtle/50 px-5 py-2.5">
                <span
                    data-tabula-ai-privacy-badge
                    class="inline-flex items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-[11px] font-medium text-tabula-muted"
                >
                    <component :is="lockIcon" class="h-3 w-3 text-tabula-accent" />
                    <span>{{ privacyBadgeText }}</span>
                </span>
            </div>

            <div class="flex-1 space-y-4 overflow-y-auto p-5">
                <form class="flex flex-wrap items-center gap-2" @submit.prevent="onRegenerate">
                    <input
                        type="text"
                        dir="auto"
                        data-tabula-ai-summary-focus-input
                        :value="focusPrompt"
                        :placeholder="
                            translate(props.table.schema.value, plugin.t, 'ai.summary_focus_placeholder')
                        "
                        :aria-label="
                            translate(props.table.schema.value, plugin.t, 'ai.summary_focus_placeholder')
                        "
                        class="min-h-9 min-w-48 flex-1 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @input="onFocusPromptInput"
                    />
                    <button
                        type="submit"
                        data-tabula-ai-summary-regenerate
                        :disabled="isLoading"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        <component :is="refreshIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>
                            {{ translate(props.table.schema.value, plugin.t, 'ai.summary_regenerate') }}
                        </span>
                    </button>
                    <button
                        v-if="canInvestigateOutliers"
                        type="button"
                        data-tabula-ai-summary-investigate
                        :disabled="isOutlierLoading"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onInvestigateOutliers"
                    >
                        <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                        <span>
                            {{
                                translate(
                                    props.table.schema.value,
                                    plugin.t,
                                    'ai.investigate_outliers_label',
                                )
                            }}
                        </span>
                    </button>
                </form>

                <TableAiOutlierCards
                    v-if="canInvestigateOutliers && props.table.ai.outlierStatus.value !== 'idle'"
                    :table="props.table"
                    :ui="props.ui"
                    @inspect="onInspectOutlier"
                />

                <p
                    v-if="isLoading"
                    role="status"
                    aria-live="polite"
                    data-tabula-ai-summary-loading
                    class="text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.loading_summary') }}
                </p>

                <div
                    v-if="props.table.ai.summaryError.value"
                    role="alert"
                    data-tabula-ai-summary-error
                    class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
                >
                    <p class="font-medium">
                        {{ props.table.ai.summaryError.value }}
                    </p>
                    <p
                        v-if="props.table.ai.summaryErrorDetail.value"
                        data-tabula-ai-summary-error-detail
                        class="mt-1 break-words font-mono text-[11px] opacity-90"
                    >
                        {{ props.table.ai.summaryErrorDetail.value }}
                    </p>
                </div>

                <div
                    v-if="summary !== null"
                    data-tabula-ai-summary-content
                    :lang="summaryTextMeta.lang"
                    :dir="summaryTextMeta.dir"
                    class="space-y-4 text-start"
                >
                    <div class="rounded-tabula border border-tabula-border bg-tabula-surface-subtle/60 p-3.5">
                        <h4
                            data-tabula-ai-summary-headline
                            :lang="summaryTextMeta.lang"
                            :dir="summaryTextMeta.dir"
                            class="text-start text-sm font-semibold text-tabula-text"
                        >
                            {{ summary.headline }}
                        </h4>
                        <p
                            v-if="summary.based_on_row_count !== null"
                            :lang="props.table.schema.value.locale"
                            :dir="props.table.schema.value.dir"
                            class="mt-1 text-start text-[11px] text-tabula-muted"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.summary_based_on_rows', {
                                    count: summary.based_on_row_count,
                                })
                            }}
                        </p>
                    </div>

                    <ul
                        v-if="summary.bullets.length > 0"
                        data-tabula-ai-summary-bullets
                        :lang="summaryTextMeta.lang"
                        :dir="summaryTextMeta.dir"
                        class="list-disc space-y-1.5 ps-5 text-start text-xs leading-relaxed text-tabula-text"
                    >
                        <li v-for="(bullet, idx) in summary.bullets" :key="idx">
                            {{ bullet }}
                        </li>
                    </ul>

                    <div v-if="summary.anomalies.length > 0" class="space-y-2">
                        <h5
                            :lang="props.table.schema.value.locale"
                            :dir="props.table.schema.value.dir"
                            class="text-start text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'ai.summary_anomalies') }}
                        </h5>
                        <div
                            v-for="(anomaly, idx) in summary.anomalies"
                            :key="idx"
                            :data-tabula-ai-anomaly="anomaly.severity"
                            :lang="summaryTextMeta.lang"
                            :dir="summaryTextMeta.dir"
                            class="rounded-md border p-3 text-start text-xs"
                            :class="ANOMALY_SEVERITY_CLASSES[anomaly.severity]"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-semibold">{{ anomaly.title }}</span>
                                <bdi
                                    v-if="anomaly.metric"
                                    dir="auto"
                                    class="rounded bg-tabula-surface/70 px-1.5 py-0.5 text-[11px] font-medium"
                                >
                                    {{ anomaly.metric }}
                                </bdi>
                            </div>
                            <p class="mt-1 opacity-90">
                                {{ anomaly.detail }}
                            </p>
                        </div>
                    </div>

                    <div v-if="summary.suggested_follow_ups.length > 0" class="space-y-2">
                        <h5
                            :lang="props.table.schema.value.locale"
                            :dir="props.table.schema.value.dir"
                            class="text-start text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'ai.summary_follow_ups') }}
                        </h5>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="(followUp, idx) in summary.suggested_follow_ups"
                                :key="idx"
                                type="button"
                                data-tabula-ai-follow-up
                                :lang="summaryTextMeta.lang"
                                :dir="summaryTextMeta.dir"
                                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-start text-xs font-medium text-tabula-text hover:border-tabula-accent hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="emit('run-follow-up', followUp)"
                            >
                                <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                                <span>{{ followUp }}</span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
