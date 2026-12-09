<script setup lang="ts">
import { computed } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import type { ApprovalStatusCellSchemaProps } from '../types/schema'
import type { ApprovalStatusCellValue } from '../types/wire'
import {
    formatApprovalProgress,
    formatSlaRemaining,
    isApprovalStatusCellValue,
} from '../utils/approvals'
import { BADGE_TONE_CLASSES, DOT_TONE_CLASSES } from '../utils/styles'
import { sanitizeSafeUrl } from '../utils/url'
import { useTabulaCellEnv } from './cellEnv'

const props = defineProps<
    CellComponentProps<
        ApprovalStatusCellValue | string | null | undefined,
        Partial<ApprovalStatusCellSchemaProps>
    >
>()

const cellEnv = useTabulaCellEnv()

const alertIcon = computed(() => resolveIcon('alertCircle', cellEnv.icons))
const clockIcon = computed(() => resolveIcon('clock', cellEnv.icons))
const externalLinkIcon = computed(() => resolveIcon('externalLink', cellEnv.icons))

const approval = computed<ApprovalStatusCellValue | null>(() => {
    if (isApprovalStatusCellValue(props.rowProps)) {
        return props.rowProps
    }
    if (isApprovalStatusCellValue(props.value)) {
        return props.value
    }
    if (isApprovalStatusCellValue(props.componentProps)) {
        return props.componentProps
    }
    return null
})

const showSlaBadge = computed(() => props.componentProps.show_sla_badge !== false)
const showQuorumCount = computed(() => props.componentProps.show_quorum_count !== false)
const compact = computed(() => props.componentProps.compact === true)

const progressText = computed(() =>
    approval.value ? formatApprovalProgress(approval.value) : '',
)

const compactText = computed(() => {
    const data = approval.value
    if (!data) {
        return ''
    }
    if (data.status === 'pending' && data.total_stages > 0 && data.stage_index > 0) {
        return `${data.stage_index}/${data.total_stages}`
    }
    if (data.status === 'approved') {
        return 'Approved'
    }
    if (data.status === 'rejected') {
        return 'Rejected'
    }
    if (data.status === 'cancelled') {
        return 'Cancelled'
    }
    return 'Pending'
})

const showQuorum = computed(() => {
    const data = approval.value
    return Boolean(
        data &&
            showQuorumCount.value &&
            data.status === 'pending' &&
            (data.quorum_required > 1 || data.quorum_current > 0),
    )
})

const slaLabel = computed(() => {
    const data = approval.value
    if (!data || !showSlaBadge.value || data.status !== 'pending') {
        return null
    }
    return formatSlaRemaining(data)
})

const safeExternalUrl = computed(() =>
    sanitizeSafeUrl(approval.value?.external_reference_url),
)

const externalLabel = computed(() => {
    const data = approval.value
    if (!data) {
        return ''
    }
    const driver = data.external_driver?.trim()
    const refId = data.external_reference_id?.trim()
    if (driver && refId) {
        return `${driver} · ${refId}`
    }
    return refId || driver || 'External'
})

const hasExternalBadge = computed(
    () =>
        safeExternalUrl.value !== '' ||
        (approval.value?.external_reference_id ?? '').trim() !== '',
)

const toneBadgeClass = computed(() =>
    approval.value
        ? (BADGE_TONE_CLASSES[approval.value.tone] ?? BADGE_TONE_CLASSES.neutral)
        : BADGE_TONE_CLASSES.muted,
)

const toneDotClass = computed(() =>
    approval.value
        ? (DOT_TONE_CLASSES[approval.value.tone] ?? DOT_TONE_CLASSES.neutral)
        : DOT_TONE_CLASSES.muted,
)

const accessibleSummary = computed(() => {
    const data = approval.value
    if (!data) {
        return ''
    }
    const parts: string[] = [progressText.value]
    if (showQuorum.value) {
        parts.push(`Quorum ${data.quorum_current}/${data.quorum_required}`)
    }
    if (slaLabel.value) {
        parts.push(slaLabel.value)
    }
    if (data.can_act && data.status === 'pending') {
        parts.push('Action needed')
    }
    if (data.maker_blocked && data.status === 'pending') {
        parts.push('Self-approval blocked')
    }
    return parts.join(' · ')
})
</script>

<template>
    <span v-if="approval === null" class="text-xs text-tabula-muted">—</span>
    <div
        v-else
        :data-tabula-approval-status="approval.status"
        :data-tabula-approval-stage="approval.current_stage_key ?? undefined"
        :data-tabula-approval-overdue="approval.is_overdue ? 'true' : 'false'"
        :data-tabula-approval-actionable="approval.can_act ? 'true' : 'false'"
        :title="compact ? accessibleSummary : undefined"
        class="inline-flex flex-wrap items-center gap-1.5 text-start"
    >
        <template v-if="compact">
            <span
                class="inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium tabular-nums ring-1 ring-inset"
                :class="[
                    toneBadgeClass,
                    approval.can_act && approval.status === 'pending'
                        ? 'ring-2 ring-tabula-accent/70'
                        : '',
                ]"
            >
                <span
                    class="h-1.5 w-1.5 shrink-0 rounded-full"
                    :class="toneDotClass"
                    aria-hidden="true"
                />
                <span>{{ compactText }}</span>
                <span
                    v-if="approval.is_overdue && approval.status === 'pending'"
                    class="h-1.5 w-1.5 shrink-0 rounded-full bg-rose-500 dark:bg-rose-400"
                    aria-hidden="true"
                />
                <span class="sr-only">{{ accessibleSummary }}</span>
            </span>
        </template>

        <template v-else>
            <span
                class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
                :class="[
                    toneBadgeClass,
                    approval.can_act && approval.status === 'pending'
                        ? 'ring-2 ring-tabula-accent/70'
                        : '',
                ]"
            >
                <span class="relative flex h-2 w-2 shrink-0 items-center justify-center" aria-hidden="true">
                    <span
                        v-if="approval.can_act && approval.status === 'pending'"
                        class="absolute inline-flex h-full w-full animate-ping rounded-full opacity-60 motion-reduce:animate-none"
                        :class="toneDotClass"
                    />
                    <span class="relative inline-flex h-1.5 w-1.5 rounded-full" :class="toneDotClass" />
                </span>
                <span>{{ progressText }}</span>
            </span>

            <span
                v-if="showQuorum"
                class="inline-flex items-center rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium tabular-nums text-tabula-text ring-1 ring-inset ring-tabula-border"
                :aria-label="`Quorum ${approval.quorum_current} of ${approval.quorum_required}`"
            >
                {{ approval.quorum_current }}/{{ approval.quorum_required }}
            </span>

            <span
                v-if="approval.can_act && approval.status === 'pending'"
                class="inline-flex items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
            >
                Action needed
            </span>

            <span
                v-if="slaLabel !== null"
                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset"
                :class="
                    approval.is_overdue
                        ? BADGE_TONE_CLASSES.danger
                        : BADGE_TONE_CLASSES.muted
                "
            >
                <component
                    :is="approval.is_overdue ? alertIcon : clockIcon"
                    class="h-3 w-3 shrink-0"
                />
                <span>{{ slaLabel }}</span>
            </span>
        </template>

        <a
            v-if="safeExternalUrl !== ''"
            :href="safeExternalUrl"
            target="_blank"
            rel="noopener noreferrer"
            data-tabula-stop-row-click
            data-tabula-approval-external-link
            class="inline-flex items-center gap-1 rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-accent ring-1 ring-inset ring-tabula-border hover:bg-tabula-surface focus-visible:outline-2 focus-visible:outline-tabula-accent"
            @click.stop
        >
            <span>{{ externalLabel }}</span>
            <component :is="externalLinkIcon" class="h-3 w-3 shrink-0" />
        </a>

        <span
            v-else-if="hasExternalBadge"
            class="inline-flex items-center rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-muted ring-1 ring-inset ring-tabula-border"
        >
            {{ externalLabel }}
        </span>
    </div>
</template>
