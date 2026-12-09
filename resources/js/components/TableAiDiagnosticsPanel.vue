<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    AiDiagnosticBlocker,
    AiDiagnosticBlockerCategory,
    AiDiagnosticRemediation,
    AiDiagnosticStatus,
} from '../types/wire'

const STATUS_BANNER_CLASSES: Record<AiDiagnosticStatus, string> = {
    blocked:
        'border-amber-300 bg-amber-50/70 text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-100',
    already_visible:
        'border-emerald-300 bg-emerald-50/70 text-emerald-950 dark:border-emerald-700/70 dark:bg-emerald-950/30 dark:text-emerald-100',
    eligible:
        'border-emerald-300 bg-emerald-50/70 text-emerald-950 dark:border-emerald-700/70 dark:bg-emerald-950/30 dark:text-emerald-100',
    not_found_in_scope: 'border-tabula-border bg-tabula-surface-subtle/60 text-tabula-text',
    ambiguous_lookup: 'border-tabula-border bg-tabula-surface-subtle/60 text-tabula-text',
    lookup_unresolved: 'border-tabula-border bg-tabula-surface-subtle/60 text-tabula-text',
    action_unresolved: 'border-tabula-border bg-tabula-surface-subtle/60 text-tabula-text',
}

const BLOCKER_SEVERITY_CLASSES: Record<AiDiagnosticBlocker['severity'], string> = {
    blocking:
        'border-rose-300 bg-rose-50/70 text-rose-950 dark:border-rose-800/70 dark:bg-rose-950/30 dark:text-rose-100',
    warning:
        'border-amber-300 bg-amber-50/70 text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/30 dark:text-amber-100',
    info: 'border-sky-200 bg-sky-50/70 text-sky-950 dark:border-sky-800/70 dark:bg-sky-950/30 dark:text-sky-100',
}

const {
    table: tableState,
    ui,
    showUndoFallback = false,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
    showUndoFallback?: boolean | undefined
}>()

const plugin = useTabulaContext()
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const isRowsExpanded = shallowRef(true)

const status = computed(() => tableState.ai.diagnosticStatus.value)
const result = computed(() => tableState.ai.diagnosticResult.value)
const diagnosticError = computed(() => tableState.ai.diagnosticError.value)
const diagnosticErrorDetail = computed(() => tableState.ai.diagnosticErrorDetail.value)
const isLoading = computed(() => status.value === 'loading')

const statusBannerClass = computed<string>(() => {
    const current = result.value
    if (!current) {
        return 'border-tabula-border bg-tabula-surface-subtle/40 text-tabula-muted'
    }
    return STATUS_BANNER_CLASSES[current.status]
})

const showFallbackUndoBanner = computed<boolean>(
    () =>
        showUndoFallback &&
        tableState.ai.queryStatus.value === 'applied' &&
        tableState.ai.previousStateSnapshot.value !== null,
)

function formatCategoryLabel(category: AiDiagnosticBlockerCategory): string {
    return category.replace(/_/g, ' ')
}

function onApplyRemediation(remediation: AiDiagnosticRemediation): void {
    tableState.ai.applyDiagnosticRemediation(remediation)
}

function onDismiss(): void {
    tableState.ai.clearDiagnostics()
}
</script>

<template>
    <div
        v-if="status !== 'idle'"
        role="region"
        :aria-label="translate(tableState.schema.value, plugin.t, 'ai.diagnostics_title')"
        data-tabula-ai-diagnostics-panel
        data-tabula-no-print
        class="mt-2.5 space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3.5 text-start text-tabula-text shadow-2xs"
        :class="ui?.aiDiagnosticsPanel"
        @keydown.escape.prevent.stop="onDismiss"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-2">
                <h4 class="text-xs font-semibold text-tabula-text">
                    {{ translate(tableState.schema.value, plugin.t, 'ai.diagnostics_title') }}
                </h4>
                <span
                    data-tabula-ai-diagnostics-privacy-badge
                    class="inline-flex items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface-subtle px-2.5 py-0.5 text-[11px] font-medium text-tabula-muted"
                >
                    <component :is="lockIcon" class="h-3 w-3 text-tabula-accent" />
                    <span>
                        {{
                            translate(
                                tableState.schema.value,
                                plugin.t,
                                'ai.diagnostics_privacy_badge',
                            )
                        }}
                    </span>
                </span>
            </div>

            <div class="flex items-center gap-1.5">
                <button
                    v-if="isLoading"
                    type="button"
                    data-tabula-ai-diagnostics-cancel
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="tableState.ai.cancelAiRequests()"
                >
                    {{ translate(tableState.schema.value, plugin.t, 'ai.cancel') }}
                </button>
                <button
                    type="button"
                    data-tabula-ai-diagnostics-dismiss
                    :aria-label="translate(tableState.schema.value, plugin.t, 'ai.dismiss')"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDismiss"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>
        </div>

        <div
            v-if="diagnosticError"
            role="alert"
            data-tabula-ai-diagnostics-error
            class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ diagnosticError }}
            </p>
            <p
                v-if="diagnosticErrorDetail"
                data-tabula-ai-diagnostics-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ diagnosticErrorDetail }}
            </p>
        </div>

        <div
            v-if="isLoading || result !== null"
            role="status"
            aria-live="polite"
            :data-tabula-ai-diagnostics-status="result?.status ?? status"
            class="rounded-md border px-3 py-2.5 text-xs"
            :class="statusBannerClass"
        >
            <p v-if="isLoading" class="font-medium">
                {{ translate(tableState.schema.value, plugin.t, 'ai.loading_diagnostics') }}
            </p>
            <template v-else-if="result !== null">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs font-semibold">
                        {{ result.headline }}
                    </p>
                    <span
                        v-if="result.resolved_action"
                        class="inline-flex items-center rounded-full bg-tabula-surface/80 px-2 py-0.5 text-[11px] font-medium text-tabula-text"
                    >
                        {{ result.resolved_action.label }}
                    </span>
                </div>
                <p v-if="result.summary" class="mt-1 text-xs opacity-90">
                    {{ result.summary }}
                </p>
            </template>
        </div>

        <div v-if="result !== null && result.blockers.length > 0" class="space-y-2">
            <div
                v-for="blocker in result.blockers"
                :key="blocker.id"
                :data-tabula-ai-diagnostics-blocker="blocker.category"
                class="rounded-md border p-3 text-xs"
                :class="BLOCKER_SEVERITY_CLASSES[blocker.severity]"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <component :is="alertIcon" class="h-3.5 w-3.5 shrink-0" />
                        <span class="font-semibold">{{ blocker.title }}</span>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span
                            class="inline-flex items-center rounded-full bg-tabula-surface/80 px-2 py-0.5 text-[10px] font-medium uppercase tracking-wide text-tabula-muted"
                        >
                            {{ formatCategoryLabel(blocker.category) }}
                        </span>
                        <span
                            v-if="blocker.redacted"
                            data-tabula-ai-diagnostics-redacted
                            class="inline-flex items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[10px] font-semibold text-tabula-text"
                        >
                            <component :is="lockIcon" class="h-2.5 w-2.5 text-tabula-accent" />
                            <span>
                                {{
                                    translate(
                                        tableState.schema.value,
                                        plugin.t,
                                        'ai.diagnostics_redacted',
                                    )
                                }}
                            </span>
                        </span>
                    </div>
                </div>

                <p class="mt-1 opacity-90">
                    {{ blocker.reason }}
                </p>

                <div
                    v-if="blocker.expected_value !== null || blocker.actual_value !== null"
                    class="mt-2 flex flex-wrap items-center gap-3 text-[11px] opacity-90"
                >
                    <span v-if="blocker.expected_value !== null">
                        <strong class="font-medium">
                            {{
                                translate(
                                    tableState.schema.value,
                                    plugin.t,
                                    'ai.diagnostics_expected',
                                )
                            }}:
                        </strong>
                        {{ blocker.expected_value }}
                    </span>
                    <span v-if="blocker.actual_value !== null">
                        <strong class="font-medium">
                            {{
                                translate(
                                    tableState.schema.value,
                                    plugin.t,
                                    'ai.diagnostics_actual',
                                )
                            }}:
                        </strong>
                        {{ blocker.actual_value }}
                    </span>
                </div>

                <p v-if="blocker.remediation_hint" class="mt-1.5 text-[11px] font-medium opacity-85">
                    {{ blocker.remediation_hint }}
                </p>
            </div>
        </div>

        <div
            v-if="result !== null && result.remediations.length > 0"
            class="flex flex-wrap items-center gap-2"
        >
            <button
                v-for="rem in result.remediations"
                :key="rem.id"
                type="button"
                data-tabula-ai-diagnostics-remediate
                :data-tabula-ai-remediation-id="rem.id"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    rem.primary
                        ? 'border-transparent bg-tabula-accent text-white hover:opacity-90'
                        : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                "
                @click="onApplyRemediation(rem)"
            >
                <component
                    :is="checkIcon"
                    v-if="rem.verified"
                    class="h-3.5 w-3.5 shrink-0"
                />
                <span>{{ rem.label }}</span>
                <span
                    v-if="rem.verified"
                    class="rounded-full px-1.5 py-0.5 text-[10px] font-medium"
                    :class="
                        rem.primary
                            ? 'bg-white/20 text-white'
                            : 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300'
                    "
                >
                    {{ translate(tableState.schema.value, plugin.t, 'ai.diagnostics_verified') }}
                </span>
            </button>
        </div>

        <div
            v-if="result !== null && result.row_diagnostics.length > 0"
            class="rounded-md border border-tabula-border bg-tabula-surface-subtle/40"
        >
            <button
                type="button"
                data-tabula-ai-diagnostics-rows-toggle
                :aria-expanded="isRowsExpanded"
                class="flex min-h-9 w-full items-center justify-between gap-2 px-3 py-2 text-start text-xs font-semibold text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="isRowsExpanded = !isRowsExpanded"
            >
                <span>
                    {{
                        translate(tableState.schema.value, plugin.t, 'ai.diagnostics_rows_heading', {
                            count: result.row_diagnostics.length,
                        })
                    }}
                </span>
                <component
                    :is="isRowsExpanded ? chevronDownIcon : chevronRightIcon"
                    class="h-3.5 w-3.5 text-tabula-muted rtl:rotate-180"
                />
            </button>

            <ul
                v-if="isRowsExpanded"
                class="divide-y divide-tabula-border border-t border-tabula-border"
            >
                <li
                    v-for="rowReport in result.row_diagnostics"
                    :key="rowReport.row_key"
                    :data-tabula-ai-diagnostics-row="rowReport.row_key"
                    class="flex flex-col gap-1 px-3 py-2 text-xs"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span class="font-medium text-tabula-text">
                            {{ rowReport.row_label }}
                        </span>
                        <span
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold"
                            :class="
                                rowReport.eligible
                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-200'
                                    : 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-200'
                            "
                        >
                            {{
                                translate(
                                    tableState.schema.value,
                                    plugin.t,
                                    rowReport.eligible
                                        ? 'ai.diagnostics_eligible'
                                        : 'ai.diagnostics_blocked',
                                )
                            }}
                        </span>
                    </div>
                    <ul
                        v-if="rowReport.reasons.length > 0"
                        class="list-disc space-y-0.5 ps-5 text-[11px] text-tabula-muted"
                    >
                        <li v-for="(reason, rIdx) in rowReport.reasons" :key="rIdx">
                            {{ reason }}
                        </li>
                    </ul>
                </li>
            </ul>
        </div>

        <div
            v-if="showFallbackUndoBanner"
            data-tabula-ai-applied-banner
            class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 px-3 py-2 text-xs"
        >
            <div class="min-w-0 flex-1">
                <span class="font-medium text-tabula-text">
                    {{ translate(tableState.schema.value, plugin.t, 'ai.applied_notice') }}
                </span>
                <span
                    v-if="tableState.ai.lastAppliedExplanation.value"
                    class="ms-2 text-tabula-muted"
                >
                    {{ tableState.ai.lastAppliedExplanation.value }}
                </span>
            </div>
            <button
                type="button"
                data-tabula-ai-undo
                class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="tableState.ai.undoLastAiQuery()"
            >
                <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>{{ translate(tableState.schema.value, plugin.t, 'ai.undo') }}</span>
            </button>
        </div>
    </div>
</template>
