<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiSummaryAnomaly } from '../types/wire'

const TableAiApprovalTriagePanel = defineAsyncComponent(
    () => import('@tabula/components/TableAiApprovalTriagePanel.vue'),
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
    initialMode?: 'summary' | 'approval_triage' | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'run-follow-up': [prompt: string]
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))

const drawerRef = useTemplateRef<HTMLElement>('drawerEl')
const summaryTabRef = useTemplateRef<HTMLButtonElement>('summaryTabEl')
const triageTabRef = useTemplateRef<HTMLButtonElement>('triageTabEl')
const focusPrompt = shallowRef('')

const canSummarize = computed<boolean>(() => props.table.ai.canSummarize.value)
const canTriageApprovals = computed<boolean>(() => props.table.ai.canTriageApprovals.value)
const hasBothModes = computed<boolean>(() => canSummarize.value && canTriageApprovals.value)

function resolveMode(requested?: 'summary' | 'approval_triage'): 'summary' | 'approval_triage' {
    if (requested === 'approval_triage' && canTriageApprovals.value) {
        return 'approval_triage'
    }
    if (requested === 'summary' && canSummarize.value) {
        return 'summary'
    }
    if (!canSummarize.value && canTriageApprovals.value) {
        return 'approval_triage'
    }
    return 'summary'
}

const activeMode = shallowRef<'summary' | 'approval_triage'>(resolveMode(props.initialMode))

const drawerTitle = computed<string>(() =>
    activeMode.value === 'approval_triage'
        ? translate(props.table.schema.value, plugin.t, 'ai.triage_title')
        : translate(props.table.schema.value, plugin.t, 'ai.summary_title'),
)

useDialogFocusTrap(
    computed(() => props.open),
    drawerRef,
    () => emit('close'),
)

watch(
    [() => props.open, () => props.initialMode],
    ([isOpen, nextInitialMode], [wasOpen, prevInitialMode]) => {
        props.table.registerActiveOverlay('ai-summary', isOpen)
        if (!isOpen) {
            return
        }
        if (!wasOpen || nextInitialMode !== prevInitialMode) {
            activeMode.value = resolveMode(nextInitialMode)
        }
        if (
            activeMode.value === 'summary' &&
            props.table.ai.summaryStatus.value === 'idle' &&
            canSummarize.value
        ) {
            void props.table.ai.requestAiSummary()
        } else if (
            activeMode.value === 'approval_triage' &&
            props.table.ai.triageStatus.value === 'idle' &&
            canTriageApprovals.value
        ) {
            void props.table.ai.requestApprovalTriage()
        }
    },
    { immediate: true, flush: 'sync' },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('ai-summary', false)
})

const summary = computed(() => props.table.ai.summary.value)
const isLoading = computed(() => props.table.ai.summaryStatus.value === 'loading')

const includesRowSample = computed<boolean>(
    () => summary.value?.included_row_sample ?? props.table.schema.value.ai?.allow_row_sample ?? false,
)

const privacyBadgeText = computed<string>(() =>
    includesRowSample.value
        ? translate(props.table.schema.value, plugin.t, 'ai.row_sample_badge')
        : translate(props.table.schema.value, plugin.t, 'ai.aggregates_only_badge'),
)

function selectMode(mode: 'summary' | 'approval_triage'): void {
    if (mode === 'summary' && !canSummarize.value) {
        return
    }
    if (mode === 'approval_triage' && !canTriageApprovals.value) {
        return
    }
    activeMode.value = mode
    if (
        mode === 'summary' &&
        props.table.ai.summaryStatus.value === 'idle' &&
        canSummarize.value
    ) {
        void props.table.ai.requestAiSummary()
    } else if (
        mode === 'approval_triage' &&
        props.table.ai.triageStatus.value === 'idle' &&
        canTriageApprovals.value
    ) {
        void props.table.ai.requestApprovalTriage()
    }
}

function onTabKeydown(event: KeyboardEvent): void {
    if (!hasBothModes.value) {
        return
    }
    const isRtl = props.table.schema.value.dir === 'rtl'
    let nextMode: 'summary' | 'approval_triage' | null = null

    if (event.key === 'Home') {
        nextMode = 'summary'
    } else if (event.key === 'End') {
        nextMode = 'approval_triage'
    } else if (
        event.key === 'ArrowRight' ||
        event.key === 'ArrowLeft'
    ) {
        const moveForward = isRtl ? event.key === 'ArrowLeft' : event.key === 'ArrowRight'
        nextMode = moveForward
            ? activeMode.value === 'summary'
                ? 'approval_triage'
                : 'summary'
            : activeMode.value === 'approval_triage'
              ? 'summary'
              : 'approval_triage'
    }

    if (nextMode === null) {
        return
    }
    event.preventDefault()
    selectMode(nextMode)
    if (nextMode === 'summary') {
        summaryTabRef.value?.focus()
    } else {
        triageTabRef.value?.focus()
    }
}

function onFocusPromptInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        focusPrompt.value = target.value
    }
}

function onRegenerate(): void {
    void props.table.ai.requestAiSummary(focusPrompt.value)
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
                        {{ drawerTitle }}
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

            <div
                v-if="hasBothModes"
                role="tablist"
                :aria-label="drawerTitle"
                class="flex items-center gap-1 border-b border-tabula-border bg-tabula-surface-subtle/40 px-5 py-2"
                @keydown="onTabKeydown"
            >
                <button
                    id="tabula-ai-drawer-tab-summary"
                    ref="summaryTabEl"
                    type="button"
                    role="tab"
                    data-tabula-ai-drawer-tab="summary"
                    :aria-selected="activeMode === 'summary'"
                    aria-controls="tabula-ai-drawer-panel-summary"
                    :tabindex="activeMode === 'summary' ? 0 : -1"
                    class="inline-flex min-h-9 items-center rounded-md px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeMode === 'summary'
                            ? 'bg-tabula-surface text-tabula-text shadow-2xs ring-1 ring-tabula-border'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectMode('summary')"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.triage_tab_summary') }}
                </button>
                <button
                    id="tabula-ai-drawer-tab-approval_triage"
                    ref="triageTabEl"
                    type="button"
                    role="tab"
                    data-tabula-ai-drawer-tab="approval_triage"
                    :aria-selected="activeMode === 'approval_triage'"
                    aria-controls="tabula-ai-drawer-panel-approval_triage"
                    :tabindex="activeMode === 'approval_triage' ? 0 : -1"
                    class="inline-flex min-h-9 items-center rounded-md px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeMode === 'approval_triage'
                            ? 'bg-tabula-surface text-tabula-text shadow-2xs ring-1 ring-tabula-border'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectMode('approval_triage')"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.triage_tab_approvals') }}
                </button>
            </div>

            <template v-if="activeMode === 'approval_triage' && canTriageApprovals">
                <div
                    id="tabula-ai-drawer-panel-approval_triage"
                    :role="hasBothModes ? 'tabpanel' : undefined"
                    :aria-labelledby="hasBothModes ? 'tabula-ai-drawer-tab-approval_triage' : undefined"
                    class="flex-1 overflow-y-auto p-5"
                >
                    <TableAiApprovalTriagePanel
                        :table="props.table"
                        :ui="props.ui"
                        @handoff-completed="emit('close')"
                    />
                </div>
            </template>

            <template v-else-if="canSummarize">
                <div class="border-b border-tabula-border bg-tabula-surface-subtle/50 px-5 py-2.5">
                    <span
                        data-tabula-ai-privacy-badge
                        class="inline-flex items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-[11px] font-medium text-tabula-muted"
                    >
                        <component :is="lockIcon" class="h-3 w-3 text-tabula-accent" />
                        <span>{{ privacyBadgeText }}</span>
                    </span>
                </div>

                <div
                    id="tabula-ai-drawer-panel-summary"
                    :role="hasBothModes ? 'tabpanel' : undefined"
                    :aria-labelledby="hasBothModes ? 'tabula-ai-drawer-tab-summary' : undefined"
                    class="flex-1 space-y-4 overflow-y-auto p-5"
                >
                <form class="flex items-center gap-2" @submit.prevent="onRegenerate">
                    <input
                        type="text"
                        data-tabula-ai-summary-focus-input
                        :value="focusPrompt"
                        :placeholder="
                            translate(props.table.schema.value, plugin.t, 'ai.summary_focus_placeholder')
                        "
                        :aria-label="
                            translate(props.table.schema.value, plugin.t, 'ai.summary_focus_placeholder')
                        "
                        class="min-h-9 flex-1 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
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
                </form>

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

                <div v-if="summary !== null" class="space-y-4">
                    <div class="rounded-tabula border border-tabula-border bg-tabula-surface-subtle/60 p-3.5">
                        <h4 class="text-sm font-semibold text-tabula-text">
                            {{ summary.headline }}
                        </h4>
                        <p
                            v-if="summary.based_on_row_count !== null"
                            class="mt-1 text-[11px] text-tabula-muted"
                        >
                            Based on {{ summary.based_on_row_count }} matching rows
                        </p>
                    </div>

                    <ul
                        v-if="(summary.bullets?.length ?? 0) > 0"
                        class="list-disc space-y-1.5 ps-5 text-xs leading-relaxed text-tabula-text"
                    >
                        <li v-for="(bullet, idx) in summary.bullets" :key="idx">
                            {{ bullet }}
                        </li>
                    </ul>

                    <div v-if="(summary.anomalies?.length ?? 0) > 0" class="space-y-2">
                        <h5 class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                            {{ translate(props.table.schema.value, plugin.t, 'ai.summary_anomalies') }}
                        </h5>
                        <div
                            v-for="(anomaly, idx) in summary.anomalies"
                            :key="idx"
                            :data-tabula-ai-anomaly="anomaly.severity"
                            class="rounded-md border p-3 text-xs"
                            :class="ANOMALY_SEVERITY_CLASSES[anomaly.severity]"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <span class="font-semibold">{{ anomaly.title }}</span>
                                <span
                                    v-if="anomaly.metric"
                                    class="rounded bg-tabula-surface/70 px-1.5 py-0.5 text-[11px] font-medium"
                                >
                                    {{ anomaly.metric }}
                                </span>
                            </div>
                            <p class="mt-1 opacity-90">
                                {{ anomaly.detail }}
                            </p>
                        </div>
                    </div>

                    <div v-if="(summary.suggested_follow_ups?.length ?? 0) > 0" class="space-y-2">
                        <h5 class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
                            {{ translate(props.table.schema.value, plugin.t, 'ai.summary_follow_ups') }}
                        </h5>
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="(followUp, idx) in summary.suggested_follow_ups"
                                :key="idx"
                                type="button"
                                data-tabula-ai-follow-up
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
            </template>
        </div>
    </div>
</template>
