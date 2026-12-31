<script setup lang="ts">
import { computed, useId } from 'vue'
import { isExportReasonNoteRequired } from '../composables/useTableExport'
import { formatDate, formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { TableExportState } from '../types/components'
import type { ExportGovernanceSchema, TableSchema } from '../types/schema'
import type { ExportQuotaBucketStatus } from '../types/wire'
import { computeProgressPercent } from '../utils/progress'

const props = defineProps<{
    schema: TableSchema
    governance: ExportGovernanceSchema
    exportState: TableExportState
    quotaBuckets?: readonly ExportQuotaBucketStatus[] | null | undefined
    selectedScope: 'filtered' | 'selected' | 'page'
    selectedColumns: readonly string[]
    estimatedRowCount: number | null
    allowColumnSelection: boolean
}>()

const reasonCode = defineModel<string>('reasonCode', { default: '' })
const reasonNote = defineModel<string>('reasonNote', { default: '' })

const emit = defineEmits<{
    checkStatus: []
}>()

const plugin = useTabulaContext()
const uid = useId()
const reasonCodeId = `${uid}-reason-code`
const reasonCodeErrorId = `${uid}-reason-code-error`
const reasonNoteId = `${uid}-reason-note`
const reasonNoteHintId = `${uid}-reason-note-hint`
const reasonNoteErrorId = `${uid}-reason-note-error`

const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const infoIcon = computed(() => resolveIcon('info', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))

const redactionProfileText = computed<string | null>(
    () => props.governance.redaction_profile_label || props.governance.redaction_profile || null,
)

const isNoteRequired = computed<boolean>(() =>
    props.governance.reason
        ? isExportReasonNoteRequired(props.governance.reason, reasonCode.value)
        : false,
)

const reasonCodeError = computed<string | null>(
    () => props.exportState.fieldErrors?.['reason_code']?.[0] ?? null,
)

const reasonNoteError = computed<string | null>(
    () => props.exportState.fieldErrors?.['reason_note']?.[0] ?? null,
)

const reasonNoteDescribedBy = computed<string | undefined>(() => {
    const ids: string[] = []
    if ((props.governance.reason?.min_length ?? 0) > 0) {
        ids.push(reasonNoteHintId)
    }
    if (reasonNoteError.value) {
        ids.push(reasonNoteErrorId)
    }
    return ids.length > 0 ? ids.join(' ') : undefined
})

const showApprovalNotice = computed<boolean>(() => {
    const approval = props.governance.approval
    if (!approval?.enabled) {
        return false
    }
    if (
        props.exportState.status === 'pending_approval' ||
        props.exportState.status === 'ready' ||
        props.exportState.status === 'rejected' ||
        props.exportState.status === 'expired'
    ) {
        return false
    }
    if (
        approval.row_threshold !== null &&
        props.estimatedRowCount !== null &&
        props.estimatedRowCount > approval.row_threshold
    ) {
        return true
    }

    const activeColumnKeys = props.allowColumnSelection
        ? props.selectedColumns
        : props.schema.columns.map((col) => col.key)
    const activeColumnSet = new Set(activeColumnKeys)
    const columnRedactions = props.governance.column_redactions

    if (approval.triggers_on_sensitive_columns) {
        for (const col of props.schema.columns) {
            if (!activeColumnSet.has(col.key)) {
                continue
            }
            const strategy = columnRedactions[col.key]
            if (strategy === 'omit') {
                continue
            }
            if (
                col.component.name === 'tabula:masked-text' ||
                col.meta?.['sensitive'] === true ||
                strategy !== undefined
            ) {
                return true
            }
        }
    }

    if (approval.triggers_on_unmasked_columns) {
        for (const col of props.schema.columns) {
            if (!activeColumnSet.has(col.key)) {
                continue
            }
            const strategy = columnRedactions[col.key]
            const isSensitiveOrMasked =
                col.component.name === 'tabula:masked-text' || col.meta?.['sensitive'] === true
            if (isSensitiveOrMasked && (strategy === undefined || strategy === 'allow')) {
                return true
            }
        }
    }

    return (
        approval.row_threshold === null &&
        !approval.triggers_on_sensitive_columns &&
        !approval.triggers_on_unmasked_columns
    )
})

function formatGovernanceTimestamp(iso: string | null | undefined): string | null {
    if (!iso) {
        return null
    }
    return formatDate(
        iso,
        {
            locale: props.schema.locale,
            timezone: props.schema.timezone,
            format: 'datetime',
        },
        plugin.formatters,
    )
}

const formattedExpiresAt = computed<string | null>(() =>
    formatGovernanceTimestamp(props.exportState.approval?.expires_at),
)

const formattedQuotaResetAt = computed<string | null>(() =>
    formatGovernanceTimestamp(props.exportState.quotaExceeded?.quota.reset_at),
)

function formatQuotaWindow(windowSeconds: number): string {
    if (!Number.isFinite(windowSeconds) || windowSeconds <= 0) {
        return ''
    }
    if (windowSeconds === 86400) {
        return 'per day'
    }
    if (windowSeconds === 3600) {
        return 'per hour'
    }
    if (windowSeconds === 60) {
        return 'per minute'
    }
    if (windowSeconds % 86400 === 0) {
        return `per ${windowSeconds / 86400} days`
    }
    if (windowSeconds % 3600 === 0) {
        return `per ${windowSeconds / 3600} hours`
    }
    if (windowSeconds % 60 === 0) {
        return `per ${windowSeconds / 60} minutes`
    }
    return `per ${windowSeconds}s`
}

const rejectionMessage = computed<string | null>(
    () => props.exportState.approval?.rejection_reason ?? props.exportState.error ?? null,
)
</script>

<template>
    <div data-tabula-export-governance class="space-y-3">
        <div
            v-if="redactionProfileText"
            data-tabula-export-redaction-profile
            class="flex items-center gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-xs text-tabula-text"
        >
            <component :is="lockIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
            <span>
                <span class="text-tabula-muted">
                    {{ translate(props.schema, plugin.t, 'exports.governance.redaction_profile') }}:
                </span>
                <span class="ms-1 font-medium">{{ redactionProfileText }}</span>
            </span>
        </div>

        <div
            v-if="props.quotaBuckets && props.quotaBuckets.length > 0"
            data-tabula-export-quota
            class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3 text-xs"
        >
            <div
                v-for="(bucket, idx) in props.quotaBuckets"
                :key="`${bucket.scope}-${bucket.metric}-${bucket.window_seconds}-${idx}`"
                class="space-y-1"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <span class="font-medium capitalize text-tabula-text">
                        {{ bucket.scope }} · {{ bucket.metric }}<template v-if="formatQuotaWindow(bucket.window_seconds)">
                            <span class="font-normal normal-case text-tabula-muted"> · {{ formatQuotaWindow(bucket.window_seconds) }}</span>
                        </template>
                    </span>
                    <span class="text-tabula-muted tabular-nums">
                        {{
                            translate(props.schema, plugin.t, 'exports.governance.quota_remaining', {
                                remaining: formatNumber(bucket.remaining, { locale: props.schema.locale }, plugin.formatters),
                                limit: formatNumber(bucket.limit, { locale: props.schema.locale }, plugin.formatters),
                            })
                        }}
                    </span>
                </div>
                <div class="h-1.5 w-full overflow-hidden rounded-full bg-tabula-border">
                    <div
                        class="h-full transition-all"
                        :class="bucket.remaining === 0 ? 'bg-tabula-danger' : 'bg-tabula-accent'"
                        :style="{ width: `${computeProgressPercent(bucket.used, bucket.limit)}%` }"
                    />
                </div>
            </div>
        </div>

        <fieldset
            v-if="props.governance.reason"
            class="space-y-2.5 rounded-md border border-tabula-border p-3"
        >
            <legend class="px-1 text-xs font-medium text-tabula-text">
                {{ translate(props.schema, plugin.t, 'exports.governance.reason_label') }}
            </legend>

            <div v-if="props.governance.reason.presets.length > 0" class="flex flex-col gap-1.5">
                <label :for="reasonCodeId" class="text-xs font-medium text-tabula-muted">
                    <span>{{ translate(props.schema, plugin.t, 'exports.governance.reason_preset_label') }}</span>
                    <span
                        v-if="props.governance.reason.required"
                        class="ms-0.5 text-tabula-danger"
                        aria-hidden="true"
                    >*</span>
                </label>
                <select
                    :id="reasonCodeId"
                    v-model="reasonCode"
                    data-tabula-export-reason-code
                    :required="props.governance.reason.required"
                    :aria-required="props.governance.reason.required ? 'true' : undefined"
                    :aria-invalid="reasonCodeError ? 'true' : undefined"
                    :aria-describedby="reasonCodeError ? reasonCodeErrorId : undefined"
                    class="min-h-9 w-full rounded-md border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="reasonCodeError ? 'border-tabula-danger' : 'border-tabula-border'"
                >
                    <option value="">
                        {{ translate(props.schema, plugin.t, 'exports.governance.reason_preset_placeholder') }}
                    </option>
                    <option
                        v-for="preset in props.governance.reason.presets"
                        :key="preset.code"
                        :value="preset.code"
                    >
                        {{ preset.label }}
                    </option>
                    <option v-if="props.governance.reason.allow_custom_reason" value="other">
                        {{ translate(props.schema, plugin.t, 'exports.governance.reason_other') }}
                    </option>
                </select>
                <p
                    v-if="reasonCodeError"
                    :id="reasonCodeErrorId"
                    role="alert"
                    class="text-xs text-tabula-danger"
                >
                    {{ reasonCodeError }}
                </p>
            </div>

            <div class="flex flex-col gap-1.5">
                <label :for="reasonNoteId" class="text-xs font-medium text-tabula-muted">
                    <span>{{ translate(props.schema, plugin.t, 'exports.governance.reason_note_label') }}</span>
                    <span
                        v-if="isNoteRequired"
                        class="ms-0.5 text-tabula-danger"
                        aria-hidden="true"
                    >*</span>
                </label>
                <textarea
                    :id="reasonNoteId"
                    v-model="reasonNote"
                    data-tabula-export-reason-note
                    rows="3"
                    :maxlength="props.governance.reason.max_length > 0 ? props.governance.reason.max_length : undefined"
                    :placeholder="translate(props.schema, plugin.t, 'exports.governance.reason_note_placeholder')"
                    :required="isNoteRequired"
                    :aria-required="isNoteRequired ? 'true' : undefined"
                    :aria-invalid="reasonNoteError ? 'true' : undefined"
                    :aria-describedby="reasonNoteDescribedBy"
                    class="w-full rounded-md border bg-tabula-surface px-3 py-2 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="reasonNoteError ? 'border-tabula-danger' : 'border-tabula-border'"
                />
                <div class="flex items-center justify-between gap-2 text-[11px] text-tabula-muted">
                    <span v-if="props.governance.reason.min_length > 0" :id="reasonNoteHintId">
                        {{
                            translate(props.schema, plugin.t, 'exports.governance.reason_min_hint', {
                                min: props.governance.reason.min_length,
                            })
                        }}
                    </span>
                    <span v-else />
                    <span v-if="props.governance.reason.max_length > 0" class="ms-auto tabular-nums">
                        {{ reasonNote.length }} / {{ props.governance.reason.max_length }}
                    </span>
                </div>
                <p
                    v-if="reasonNoteError"
                    :id="reasonNoteErrorId"
                    role="alert"
                    class="text-xs text-tabula-danger"
                >
                    {{ reasonNoteError }}
                </p>
            </div>
        </fieldset>

        <div
            v-if="showApprovalNotice"
            data-tabula-export-approval-notice
            class="flex items-start gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3 text-xs text-tabula-text"
        >
            <component :is="infoIcon" class="mt-0.5 h-4 w-4 shrink-0 text-tabula-accent" />
            <p>{{ translate(props.schema, plugin.t, 'exports.governance.approval_notice') }}</p>
        </div>

        <div
            v-if="props.exportState.status === 'pending_approval'"
            data-tabula-export-pending-approval
            role="status"
            class="space-y-2 rounded-md border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
        >
            <div class="flex items-start justify-between gap-2">
                <div class="flex items-start gap-2">
                    <component :is="clockIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                    <div class="space-y-1">
                        <p class="font-semibold">
                            {{ translate(props.schema, plugin.t, 'exports.governance.pending_approval_title') }}
                        </p>
                        <p>
                            {{ translate(props.schema, plugin.t, 'exports.governance.pending_approval_description') }}
                        </p>
                        <p v-if="props.exportState.exportId" class="font-mono text-[11px] opacity-85">
                            #{{ props.exportState.exportId }}
                        </p>
                        <p v-if="formattedExpiresAt" class="text-[11px] opacity-85">
                            {{
                                translate(props.schema, plugin.t, 'exports.governance.approval_expires_at', {
                                    time: formattedExpiresAt,
                                })
                            }}
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    data-tabula-export-check-status
                    class="inline-flex min-h-8 shrink-0 items-center gap-1.5 rounded border border-amber-400 bg-white/80 px-2.5 py-1 text-xs font-medium text-amber-950 hover:bg-white focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-amber-600 dark:bg-amber-900/60 dark:text-amber-50 dark:hover:bg-amber-900"
                    @click="emit('checkStatus')"
                >
                    <component :is="refreshIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.schema, plugin.t, 'exports.governance.check_status') }}</span>
                </button>
            </div>
        </div>

        <div
            v-else-if="props.exportState.status === 'rejected' || props.exportState.status === 'expired'"
            data-tabula-export-rejected
            role="alert"
            class="flex items-start gap-2 rounded-md border border-rose-300 bg-rose-50 p-3 text-xs text-rose-900 dark:border-rose-700 dark:bg-rose-950/40 dark:text-rose-100"
        >
            <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0 text-tabula-danger" />
            <div class="space-y-1">
                <p class="font-semibold">
                    {{
                        props.exportState.status === 'expired'
                            ? translate(props.schema, plugin.t, 'exports.governance.expired_title')
                            : translate(props.schema, plugin.t, 'exports.governance.rejected_title')
                    }}
                </p>
                <p v-if="rejectionMessage">
                    {{ rejectionMessage }}
                </p>
            </div>
        </div>

        <div
            v-else-if="props.exportState.status === 'failed' && props.exportState.quotaExceeded"
            data-tabula-export-quota-exceeded
            role="alert"
            class="flex items-start gap-2 rounded-md border border-rose-300 bg-rose-50 p-3 text-xs text-rose-900 dark:border-rose-700 dark:bg-rose-950/40 dark:text-rose-100"
        >
            <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0 text-tabula-danger" />
            <div class="space-y-1">
                <p class="font-semibold">
                    {{ translate(props.schema, plugin.t, 'exports.governance.quota_exceeded_title') }}
                </p>
                <p>{{ props.exportState.quotaExceeded.message }}</p>
                <p class="text-[11px] opacity-90">
                    {{
                        formatNumber(props.exportState.quotaExceeded.quota.used, { locale: props.schema.locale }, plugin.formatters)
                    }}
                    /
                    {{
                        formatNumber(props.exportState.quotaExceeded.quota.limit, { locale: props.schema.locale }, plugin.formatters)
                    }}
                    ({{
                        translate(props.schema, plugin.t, 'exports.governance.quota_remaining', {
                            remaining: formatNumber(props.exportState.quotaExceeded.quota.remaining, { locale: props.schema.locale }, plugin.formatters),
                            limit: formatNumber(props.exportState.quotaExceeded.quota.limit, { locale: props.schema.locale }, plugin.formatters),
                        })
                    }})
                    <span v-if="formattedQuotaResetAt" class="ms-1.5">
                        ·
                        {{
                            translate(props.schema, plugin.t, 'exports.governance.quota_reset_at', {
                                time: formattedQuotaResetAt,
                            })
                        }}
                    </span>
                </p>
            </div>
        </div>
    </div>
</template>
