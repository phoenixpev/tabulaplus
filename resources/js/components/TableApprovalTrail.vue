<script setup lang="ts">
import { computed } from 'vue'
import { useTabulaCellEnv } from '../cells/cellEnv'
import { formatDate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { SemanticTone } from '../types/schema'
import type {
    ApprovalRequestStatus,
    ApprovalStageState,
    ApprovalTrailSectionData,
    ApprovalTrailStageItem,
    ApprovalTrailStepItem,
} from '../types/wire'
import { formatSlaRemaining } from '../utils/approvals'
import { BADGE_TONE_CLASSES, DOT_TONE_CLASSES } from '../utils/styles'
import { sanitizeSafeUrl } from '../utils/url'

const {
    data,
    locale,
    timezone,
} = defineProps<{
    data: ApprovalTrailSectionData
    locale?: string | undefined
    timezone?: string | undefined
}>()

const plugin = useTabulaContext()
const cellEnv = useTabulaCellEnv()

const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const xIcon = computed(() => resolveIcon('x', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const externalLinkIcon = computed(() => resolveIcon('externalLink', plugin.icons))

const resolvedLocale = computed(() => locale ?? cellEnv.locale.value ?? 'en')
const resolvedTimezone = computed(() => timezone ?? cellEnv.timezone.value ?? 'UTC')

const REQUEST_STATUS_META: Record<ApprovalRequestStatus, { label: string; tone: SemanticTone }> = {
    pending: { label: 'Pending', tone: 'warning' },
    approved: { label: 'Approved', tone: 'success' },
    rejected: { label: 'Rejected', tone: 'danger' },
    cancelled: { label: 'Cancelled', tone: 'muted' },
}

const STAGE_STATE_META: Record<
    ApprovalStageState,
    { label: string; borderClass: string; badgeTone: SemanticTone }
> = {
    approved: {
        label: 'Approved',
        borderClass: 'border-emerald-300 bg-emerald-50/40 dark:border-emerald-800/70 dark:bg-emerald-950/20',
        badgeTone: 'success',
    },
    rejected: {
        label: 'Rejected',
        borderClass: 'border-rose-300 bg-rose-50/40 dark:border-rose-800/70 dark:bg-rose-950/20',
        badgeTone: 'danger',
    },
    active: {
        label: 'Active',
        borderClass: 'border-tabula-accent bg-tabula-accent/5 ring-1 ring-tabula-accent/30',
        badgeTone: 'info',
    },
    pending: {
        label: 'Pending',
        borderClass: 'border-dashed border-tabula-border bg-tabula-surface',
        badgeTone: 'neutral',
    },
    skipped: {
        label: 'Skipped',
        borderClass: 'border-tabula-border bg-tabula-surface-subtle/50 opacity-75',
        badgeTone: 'muted',
    },
}

const DECISION_META: Record<
    ApprovalTrailStepItem['decision'],
    { label: string; tone: SemanticTone }
> = {
    submit: { label: 'Submitted', tone: 'info' },
    withdraw: { label: 'Withdrawn', tone: 'muted' },
    approve: { label: 'Approved', tone: 'success' },
    reject: { label: 'Rejected', tone: 'danger' },
    return: { label: 'Returned', tone: 'warning' },
    skip: { label: 'Skipped', tone: 'muted' },
}

const statusMeta = computed(() => REQUEST_STATUS_META[data.status])

const visibleStages = computed(() =>
    data.show_pending_stages
        ? data.stages
        : data.stages.filter((stage) => stage.state !== 'pending'),
)

const safeExternalUrl = computed(() => sanitizeSafeUrl(data.external_reference_url))

const externalLinkLabel = computed(() => {
    const driver = data.external_driver?.trim()
    const refId = data.external_reference_id?.trim()
    if (driver && refId) {
        return `Open in ${driver} (${refId})`
    }
    if (refId) {
        return `Open reference (${refId})`
    }
    if (driver) {
        return `Open in ${driver}`
    }
    return 'Open external workflow'
})

const hasExternalMetadata = computed(
    () =>
        safeExternalUrl.value !== '' ||
        (data.external_reference_id ?? '').trim() !== '',
)

function formatTimestamp(value: string | null | undefined): string {
    return formatDate(
        value,
        {
            format: 'datetime',
            locale: resolvedLocale.value,
            timezone: resolvedTimezone.value,
        },
        plugin.formatters,
    )
}

function getStageSlaLabel(stage: ApprovalTrailStageItem): string | null {
    if (!data.show_sla) {
        return null
    }
    if (stage.state !== 'active' && !stage.is_overdue) {
        return null
    }
    return formatSlaRemaining(stage)
}

function getQuorumPercent(stage: ApprovalTrailStageItem): number {
    const required = Math.max(1, stage.quorum_required)
    return Math.min(100, Math.round((stage.quorum_current / required) * 100))
}
</script>

<template>
    <div
        :data-tabula-approval-trail="data.chain_key"
        :data-tabula-approval-attempt="String(data.submission_attempt)"
        class="space-y-4 text-start"
    >
        <div
            class="flex flex-wrap items-start justify-between gap-3 rounded-md border border-tabula-border bg-tabula-surface p-3"
        >
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
                        :class="BADGE_TONE_CLASSES[statusMeta.tone]"
                    >
                        <span
                            class="h-1.5 w-1.5 rounded-full"
                            :class="DOT_TONE_CLASSES[statusMeta.tone]"
                            aria-hidden="true"
                        />
                        <span>{{ statusMeta.label }}</span>
                    </span>

                    <span
                        v-if="data.submission_attempt > 1"
                        class="inline-flex items-center rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-text ring-1 ring-inset ring-tabula-border"
                    >
                        Attempt #{{ data.submission_attempt }}
                    </span>

                    <span
                        v-if="data.submitted_by_label"
                        class="text-xs text-tabula-text"
                    >
                        Submitted by
                        <strong class="font-semibold">{{ data.submitted_by_label }}</strong>
                    </span>

                    <span
                        v-if="data.submitted_at"
                        class="text-xs text-tabula-muted"
                    >
                        {{ formatTimestamp(data.submitted_at) }}
                    </span>
                </div>

                <p
                    v-if="data.submission_note"
                    class="text-xs text-tabula-muted"
                >
                    {{ data.submission_note }}
                </p>
            </div>

            <a
                v-if="safeExternalUrl !== ''"
                :href="safeExternalUrl"
                target="_blank"
                rel="noopener noreferrer"
                data-tabula-approval-external-link
                class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface-subtle px-2.5 py-1 text-xs font-medium text-tabula-accent hover:bg-tabula-surface focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <span>{{ externalLinkLabel }}</span>
                <component :is="externalLinkIcon" class="h-3.5 w-3.5 shrink-0" />
            </a>

            <span
                v-else-if="hasExternalMetadata"
                class="inline-flex items-center rounded-md border border-tabula-border bg-tabula-surface-subtle px-2.5 py-1 text-xs font-medium text-tabula-muted"
            >
                {{ data.external_driver ? `${data.external_driver} · ` : '' }}{{ data.external_reference_id }}
            </span>
        </div>

        <div
            v-if="data.maker_checker?.blocked"
            role="note"
            class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-100"
        >
            <component :is="lockIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
            <div class="space-y-0.5">
                <p class="font-medium">
                    {{
                        data.maker_checker.reason ??
                        'Self-approval is blocked by maker-checker controls.'
                    }}
                </p>
                <p v-if="data.maker_checker.can_break_glass" class="opacity-90">
                    Break-glass override is permitted with a documented justification.
                </p>
            </div>
        </div>

        <ol
            v-if="visibleStages.length > 0"
            role="list"
            aria-label="Approval stages"
            class="flex flex-col gap-2.5 sm:flex-row sm:items-stretch sm:gap-2"
        >
            <li
                v-for="stage in visibleStages"
                :key="stage.key"
                :data-tabula-approval-step="stage.key"
                :data-tabula-approval-step-state="stage.state"
                :aria-current="stage.state === 'active' ? 'step' : undefined"
                class="flex flex-1 flex-col justify-between gap-2 rounded-md border p-2.5 transition-colors"
                :class="STAGE_STATE_META[stage.state].borderClass"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="flex min-w-0 items-center gap-2">
                        <span
                            class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full"
                            :class="BADGE_TONE_CLASSES[STAGE_STATE_META[stage.state].badgeTone]"
                            aria-hidden="true"
                        >
                            <component
                                :is="checkIcon"
                                v-if="stage.state === 'approved'"
                                class="h-3 w-3"
                            />
                            <component
                                :is="xIcon"
                                v-else-if="stage.state === 'rejected'"
                                class="h-3 w-3"
                            />
                            <span
                                v-else-if="stage.state === 'active'"
                                class="h-2 w-2 animate-pulse rounded-full bg-tabula-accent motion-reduce:animate-none"
                            />
                            <span
                                v-else-if="stage.state === 'skipped'"
                                class="h-0.5 w-2 rounded-full bg-current"
                            />
                            <span
                                v-else
                                class="h-1.5 w-1.5 rounded-full bg-current opacity-50"
                            />
                        </span>
                        <span
                            class="truncate text-xs font-semibold text-tabula-text"
                            :class="stage.state === 'skipped' ? 'line-through text-tabula-muted' : ''"
                        >
                            {{ stage.label }}
                        </span>
                    </div>

                    <span
                        class="inline-flex shrink-0 items-center rounded-full px-1.5 py-0.5 text-[10px] font-medium ring-1 ring-inset"
                        :class="BADGE_TONE_CLASSES[STAGE_STATE_META[stage.state].badgeTone]"
                    >
                        {{ STAGE_STATE_META[stage.state].label }}
                    </span>
                </div>

                <div class="space-y-1.5 text-[11px] text-tabula-muted">
                    <div v-if="stage.quorum_required > 1" class="space-y-1">
                        <div class="flex items-center justify-between gap-2 tabular-nums">
                            <span>Quorum</span>
                            <span class="font-medium text-tabula-text">
                                {{ stage.quorum_current }} / {{ stage.quorum_required }} approvals
                            </span>
                        </div>
                        <div class="h-1 w-full overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700">
                            <div
                                class="h-full rounded-full bg-tabula-accent transition-[width] duration-200"
                                :style="{ width: `${getQuorumPercent(stage)}%` }"
                            />
                        </div>
                    </div>

                    <div
                        v-if="getStageSlaLabel(stage) !== null"
                        class="inline-flex items-center gap-1 rounded px-1.5 py-0.5 font-medium ring-1 ring-inset"
                        :class="
                            stage.is_overdue
                                ? BADGE_TONE_CLASSES.danger
                                : BADGE_TONE_CLASSES.muted
                        "
                    >
                        <component
                            :is="stage.is_overdue ? alertIcon : clockIcon"
                            class="h-3 w-3 shrink-0"
                        />
                        <span>{{ getStageSlaLabel(stage) }}</span>
                    </div>

                    <p v-else-if="stage.completed_at" class="tabular-nums">
                        {{ formatTimestamp(stage.completed_at) }}
                    </p>
                </div>
            </li>
        </ol>

        <div v-if="data.steps.length > 0" class="space-y-2">
            <h6 class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                Decision Timeline
            </h6>
            <ol
                role="list"
                aria-label="Approval audit log"
                class="space-y-3 border-s-2 border-tabula-border ps-4"
            >
                <li
                    v-for="step in data.steps"
                    :key="step.id"
                    :data-tabula-approval-history-item="step.id"
                    class="relative space-y-1 rounded-md border border-tabula-border bg-tabula-surface p-2.5 text-xs"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset"
                                :class="BADGE_TONE_CLASSES[DECISION_META[step.decision].tone]"
                            >
                                {{ DECISION_META[step.decision].label }}
                            </span>

                            <span class="font-medium text-tabula-text">
                                {{ step.stage_label }}
                            </span>

                            <span class="text-tabula-muted">
                                by <strong class="font-medium text-tabula-text">{{ step.actor_label }}</strong>
                            </span>

                            <span
                                v-if="data.submission_attempt > 1 || step.submission_attempt > 1"
                                class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted ring-1 ring-tabula-border"
                            >
                                Attempt #{{ step.submission_attempt }}
                            </span>

                            <span
                                v-if="step.delegated_from_label"
                                data-tabula-approval-delegated="true"
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset"
                                :class="BADGE_TONE_CLASSES.info"
                            >
                                Acting for {{ step.delegated_from_label }}
                            </span>

                            <span
                                v-if="step.is_break_glass"
                                data-tabula-approval-break-glass="true"
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset"
                                :class="BADGE_TONE_CLASSES.warning"
                            >
                                Break-glass override
                            </span>
                        </div>

                        <time
                            :datetime="step.decided_at"
                            class="text-[11px] tabular-nums text-tabula-muted"
                        >
                            {{ formatTimestamp(step.decided_at) }}
                        </time>
                    </div>

                    <p
                        v-if="step.is_break_glass && step.break_glass_reason"
                        class="text-[11px] text-amber-800 dark:text-amber-200"
                    >
                        Justification: {{ step.break_glass_reason }}
                    </p>

                    <p
                        v-if="step.comment"
                        class="rounded bg-tabula-surface-subtle px-2.5 py-1.5 text-xs text-tabula-text"
                    >
                        {{ step.comment }}
                    </p>
                </li>
            </ol>
        </div>
    </div>
</template>
