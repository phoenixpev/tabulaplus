<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { useChangeHistory } from '../composables/useChangeHistory'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatDate, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { getServerTableRuntimeBridge } from '../transports/types'
import type {
    DataTableUiClasses,
    UseChangeHistoryReturn,
    UseServerTableReturn,
} from '../types/components'
import type { SemanticTone } from '../types/schema'
import type {
    ChangeHistoryApprovalLinkPayload,
    ChangeHistoryEntryPayload,
    ChangeHistoryEventType,
    ChangeHistoryFieldDiffPayload,
    ChangeHistorySectionData,
    PointInTimeFieldComparison,
} from '../types/wire'
import { BADGE_TONE_CLASSES } from '../utils/styles'
import { sanitizeSafeUrl } from '../utils/url'

type ConfirmDialogState =
    | {
          mode: 'field'
          entryId: string
          field: string
          label: string
          currentDisplay: string
          targetDisplay: string
          target: 'before' | 'after'
      }
    | {
          mode: 'snapshot'
          entryId: string
          occurredAt: string
          fields: string[] | undefined
      }

const EVENT_TONE_MAP: Record<string, SemanticTone> = {
    created: 'success',
    inline_edit: 'info',
    batch_edit: 'info',
    action: 'info',
    bulk_action: 'info',
    approval: 'success',
    revert_field: 'warning',
    restore_snapshot: 'warning',
    eloquent_created: 'neutral',
    eloquent_updated: 'neutral',
    eloquent_restored: 'warning',
    external: 'muted',
}

const APPROVAL_STATUS_TONE: Record<string, SemanticTone> = {
    pending: 'warning',
    approved: 'success',
    rejected: 'danger',
    cancelled: 'muted',
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    rowKey: string
    history?: UseChangeHistoryReturn<TCells> | undefined
    sectionData?: ChangeHistorySectionData | undefined
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const instanceId = useId()
const panelRef = useTemplateRef<HTMLElement>('panelEl')
const confirmDialogRef = useTemplateRef<HTMLElement>('confirmDialogEl')

const bridge = props.history ? undefined : getServerTableRuntimeBridge<TCells>(props.table)
const scopedHistory =
    props.history === undefined && bridge !== undefined
        ? useChangeHistory<TCells>({
              schema: computed(() => props.table.schema.value),
              endpoints: computed(() => props.table.endpoints.value),
              httpClient: bridge.httpClient,
              rows: computed(() => props.table.rows.value),
              patchRows: bridge.patchRows,
              perPageOverride: props.sectionData?.per_page,
              translator: plugin.t,
          })
        : null

const historyController: UseChangeHistoryReturn<TCells> =
    props.history ?? scopedHistory ?? props.table.changeHistory

if (props.history === undefined) {
    watch(
        () => props.rowKey,
        (nextRowKey) => {
            if (nextRowKey !== '') {
                void historyController.loadForRow(nextRowKey, true)
            }
        },
        { immediate: true },
    )
}

const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const revertIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const externalLinkIcon = computed(() => resolveIcon('externalLink', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const filterIcon = computed(() => resolveIcon('filter', plugin.icons))
const alertCircleIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))

const historyConfig = computed(() => props.table.schema.value.change_history ?? null)
const trackedColumns = computed(() => historyConfig.value?.tracked_columns ?? [])
const showIp = computed(() => historyConfig.value?.show_ip === true)
const showUserAgent = computed(() => historyConfig.value?.show_user_agent === true)
const requireRevertReason = computed(() => historyConfig.value?.require_revert_reason === true)
const revertReasonMinLength = computed(() => historyConfig.value?.revert_reason_min_length ?? 5)
const revertUsesApproval = computed(() => historyConfig.value?.revert_uses_approval === true)

const canShowPointInTimeDiff = computed<boolean>(() => {
    if (!historyConfig.value?.point_in_time_diff || !props.table.endpoints.value.row_history_snapshot) {
        return false
    }
    if (props.sectionData !== undefined && props.sectionData.show_point_in_time_diff === false) {
        return false
    }
    return true
})

const hasActiveFilters = computed<boolean>(() => {
    const f = historyController.filters.value
    return Boolean(f.column || f.actorId || f.event || f.from || f.to)
})

const showSnapshotChangedOnly = shallowRef(true)
const selectedSnapshotFields = shallowRef<string[]>([])
const confirmState = shallowRef<ConfirmDialogState | null>(null)
const confirmReason = shallowRef('')
const confirmTicketId = shallowRef('')
const actionNotice = shallowRef<string | null>(null)

watch(
    () => props.rowKey,
    () => {
        confirmState.value = null
        confirmReason.value = ''
        confirmTicketId.value = ''
        actionNotice.value = null
    },
)

watch(
    () => historyController.activeSnapshot.value,
    (snapshot) => {
        if (!snapshot) {
            selectedSnapshotFields.value = []
            return
        }
        selectedSnapshotFields.value = snapshot.fields
            .filter(
                (field) =>
                    field.changed &&
                    field.revertible &&
                    !field.redacted &&
                    field.reconstructed !== false,
            )
            .map((field) => field.field)
    },
    { immediate: true },
)

const visibleSnapshotFields = computed<readonly PointInTimeFieldComparison[]>(() => {
    const snapshot = historyController.activeSnapshot.value
    if (!snapshot) {
        return []
    }
    return showSnapshotChangedOnly.value
        ? snapshot.fields.filter((field) => field.changed)
        : snapshot.fields
})

const isActiveSnapshotTruncated = computed<boolean>(
    () => historyController.activeSnapshot.value?.truncated === true,
)

const isConfirmReasonInvalid = computed<boolean>(() => {
    if (!requireRevertReason.value) {
        return false
    }
    return confirmReason.value.trim().length < revertReasonMinLength.value
})

const isConfirmSubmitDisabled = computed<boolean>(() => {
    if (historyController.isReverting.value || isConfirmReasonInvalid.value) {
        return true
    }
    if (confirmState.value?.mode === 'snapshot') {
        if (confirmState.value.fields !== undefined && confirmState.value.fields.length === 0) {
            return true
        }
        const snap = historyController.activeSnapshot.value
        if (
            snap !== null &&
            snap.target_entry_id === confirmState.value.entryId &&
            (snap.truncated || !snap.can_restore_snapshot)
        ) {
            return true
        }
    }
    return false
})

const confirmDialogTitleId = computed(() => `${instanceId}-confirm-title`)

function t(key: string, params?: Record<string, string | number>): string {
    return translate(props.table.schema.value, plugin.t, key, params)
}

function formatTimestamp(iso: string | null | undefined): string {
    if (!iso) {
        return ''
    }
    return formatDate(
        iso,
        {
            format: 'datetime',
            locale: props.table.schema.value.locale,
            timezone: props.table.schema.value.timezone,
        },
        plugin.formatters,
    )
}

function formatEventLabel(event: ChangeHistoryEventType): string {
    const key = `history.events.${event}`
    const translated = t(key)
    if (translated !== key) {
        return translated
    }
    return event.replace(/_/g, ' ')
}

function resolveEventToneClass(event: ChangeHistoryEventType): string {
    const tone = EVENT_TONE_MAP[event] ?? 'neutral'
    return BADGE_TONE_CLASSES[tone]
}

function resolveApprovalToneClass(status: ChangeHistoryApprovalLinkPayload['status']): string {
    const tone = (status ? APPROVAL_STATUS_TONE[status] : undefined) ?? 'info'
    return BADGE_TONE_CLASSES[tone]
}

function formatDiffValue(display: string | null | undefined, raw: unknown): string {
    if (typeof display === 'string' && display !== '') {
        return display
    }
    if (raw === null || raw === undefined || raw === '') {
        return '—'
    }
    if (typeof raw === 'boolean') {
        return raw ? 'true' : 'false'
    }
    if (typeof raw === 'object') {
        try {
            return JSON.stringify(raw)
        } catch {
            return String(raw)
        }
    }
    return String(raw)
}

function buildFieldRevertAriaLabel(
    entry: ChangeHistoryEntryPayload,
    change: ChangeHistoryFieldDiffPayload,
): string {
    const action = t('history.revert_field')
    const target = formatDiffValue(change.old_display, change.old_value)
    const time = formatTimestamp(entry.occurred_at)
    const details = time !== '' ? `${target}, ${time}` : target
    return `${action} ${change.label} (${details})`
}

function buildEntryActionAriaLabel(
    labelKey: 'history.compare_with_current' | 'history.restore_snapshot',
    entry: ChangeHistoryEntryPayload,
): string {
    const action = t(labelKey)
    const time = formatTimestamp(entry.occurred_at)
    const actor = entry.actor?.label?.trim() || entry.id
    const context = time !== '' ? `${time}, ${actor}` : actor
    return `${action} (${context})`
}

function safeApprovalUrl(approval: ChangeHistoryApprovalLinkPayload): string {
    return sanitizeSafeUrl(approval.external_reference_url)
}

function isRestoreDisabledForEntry(entry: ChangeHistoryEntryPayload): boolean {
    if (historyController.isReverting.value || historyController.isLoadingSnapshot.value) {
        return true
    }
    const snap = historyController.activeSnapshot.value
    if (snap !== null && snap.target_entry_id === entry.id && snap.compare_entry_id === null) {
        return snap.truncated || !snap.can_restore_snapshot
    }
    return false
}

function toggleSnapshotField(fieldKey: string): void {
    if (selectedSnapshotFields.value.includes(fieldKey)) {
        selectedSnapshotFields.value = selectedSnapshotFields.value.filter((k) => k !== fieldKey)
    } else {
        selectedSnapshotFields.value = [...selectedSnapshotFields.value, fieldKey]
    }
}

function openFieldRevertConfirm(
    entry: ChangeHistoryEntryPayload,
    change: ChangeHistoryFieldDiffPayload,
): void {
    if (change.redacted || !change.revertible || !historyController.canRevertField.value) {
        return
    }
    actionNotice.value = null
    historyController.clearRevertFeedback()
    confirmReason.value = ''
    confirmTicketId.value = ''
    confirmState.value = {
        mode: 'field',
        entryId: entry.id,
        field: change.field,
        label: change.label,
        currentDisplay: formatDiffValue(change.new_display, change.new_value),
        targetDisplay: formatDiffValue(change.old_display, change.old_value),
        target: 'before',
    }
}

function openSnapshotRestoreConfirm(
    entryId: string,
    occurredAt: string,
    fields: string[] | undefined,
): void {
    if (!historyController.canRestoreVersion.value) {
        return
    }
    actionNotice.value = null
    historyController.clearRevertFeedback()
    confirmReason.value = ''
    confirmTicketId.value = ''
    confirmState.value = {
        mode: 'snapshot',
        entryId,
        occurredAt,
        fields,
    }
}

async function openEntrySnapshotRestore(entry: ChangeHistoryEntryPayload): Promise<void> {
    if (!historyController.canRestoreVersion.value || !entry.can_restore_snapshot) {
        return
    }
    const rowKeyAtStart = props.rowKey
    const snap = historyController.activeSnapshot.value

    if (snap !== null && snap.target_entry_id === entry.id && snap.compare_entry_id === null) {
        if (snap.truncated || !snap.can_restore_snapshot) {
            return
        }
        openSnapshotRestoreConfirm(
            snap.target_entry_id,
            snap.target_occurred_at,
            selectedSnapshotFields.value,
        )
        return
    }

    if (canShowPointInTimeDiff.value) {
        await historyController.loadPointInTimeDiff(entry.id)
        if (props.rowKey !== rowKeyAtStart || historyController.activeRowKey.value !== rowKeyAtStart) {
            return
        }
        const loadedSnap = historyController.activeSnapshot.value
        if (
            !loadedSnap ||
            loadedSnap.target_entry_id !== entry.id ||
            loadedSnap.truncated ||
            !loadedSnap.can_restore_snapshot
        ) {
            return
        }
        const fields = loadedSnap.fields
            .filter(
                (field) =>
                    field.changed &&
                    field.revertible &&
                    !field.redacted &&
                    field.reconstructed !== false,
            )
            .map((field) => field.field)
        if (fields.length === 0) {
            return
        }
        openSnapshotRestoreConfirm(
            loadedSnap.target_entry_id,
            loadedSnap.target_occurred_at,
            fields,
        )
        return
    }

    openSnapshotRestoreConfirm(entry.id, entry.occurred_at, undefined)
}

function openLoadedSnapshotRestore(): void {
    const snap = historyController.activeSnapshot.value
    if (!snap || snap.truncated || !snap.can_restore_snapshot) {
        return
    }
    openSnapshotRestoreConfirm(snap.target_entry_id, snap.target_occurred_at, selectedSnapshotFields.value)
}

function closeConfirmDialog(): void {
    confirmState.value = null
    historyController.clearRevertFeedback()
}

const isConfirmOpen = computed(() => confirmState.value !== null)

useDialogFocusTrap(isConfirmOpen, confirmDialogRef, closeConfirmDialog)

watch(
    isConfirmOpen,
    (isOpen, wasOpen) => {
        if (!wasOpen || isOpen) {
            return
        }
        const panel = panelRef.value
        if (!panel || !panel.isConnected) {
            return
        }
        const active = typeof document !== 'undefined' ? document.activeElement : null
        const parentDialog = panel.closest<HTMLElement>('[role="dialog"][aria-modal="true"]')
        const container = parentDialog ?? panel
        const focusStayedInside =
            active instanceof HTMLElement &&
            active.isConnected &&
            active !== document.body &&
            container.contains(active)
        if (!focusStayedInside) {
            panel.focus()
        }
    },
    { flush: 'post' },
)

async function submitConfirmRevert(): Promise<void> {
    const state = confirmState.value
    if (!state || isConfirmSubmitDisabled.value) {
        return
    }
    const rowKeyAtStart = props.rowKey

    try {
        const result =
            state.mode === 'field'
                ? await historyController.revertField({
                      entryId: state.entryId,
                      field: state.field,
                      target: state.target,
                      reason: confirmReason.value,
                      ticketId: confirmTicketId.value,
                  })
                : await historyController.restoreSnapshot({
                      entryId: state.entryId,
                      ...(state.fields !== undefined ? { fields: state.fields } : {}),
                      reason: confirmReason.value,
                      ticketId: confirmTicketId.value,
                  })

        if (props.rowKey !== rowKeyAtStart || historyController.activeRowKey.value !== rowKeyAtStart) {
            return
        }
        actionNotice.value =
            result.message ||
            t(
                result.status === 'pending_approval'
                    ? 'history.revert_queued_approval'
                    : 'history.reverted_success',
            )
        confirmState.value = null
    } catch {
        if (props.rowKey !== rowKeyAtStart || historyController.activeRowKey.value !== rowKeyAtStart) {
            return
        }
        // Keep confirm dialog open on 422 validation feedback; close it on 409/423 so conflict/lock banners are unobstructed.
        if (historyController.conflictMessage.value !== null || historyController.lockedBy.value !== null) {
            confirmState.value = null
        }
    }
}

function onColumnFilterChange(event: Event): void {
    const value = (event.target as HTMLSelectElement).value
    void historyController.setFilter({ column: value || null })
}

function onActorFilterChange(event: Event): void {
    const value = (event.target as HTMLSelectElement).value
    void historyController.setFilter({ actorId: value || null })
}

function onEventFilterChange(event: Event): void {
    const value = (event.target as HTMLSelectElement).value
    void historyController.setFilter({ event: value ? (value as ChangeHistoryEventType) : null })
}
</script>

<template>
    <div
        ref="panelEl"
        tabindex="-1"
        data-tabula-history-panel
        class="relative space-y-4 text-start text-sm text-tabula-text outline-none"
        :class="props.ui?.historyPanel"
    >
        <div
            data-tabula-history-live
            role="status"
            aria-live="polite"
            class="sr-only"
        >
            {{ historyController.statusAnnouncement.value }}
        </div>

        <div
            v-if="historyController.conflictMessage.value"
            data-tabula-history-conflict-banner
            role="alert"
            class="flex items-start justify-between gap-3 rounded-md border border-rose-300 bg-rose-50 px-3.5 py-2.5 text-xs text-rose-900 dark:border-rose-800/70 dark:bg-rose-950/40 dark:text-rose-100"
        >
            <div class="flex items-start gap-2">
                <component :is="alertCircleIcon" class="mt-0.5 h-4 w-4 shrink-0 text-rose-600 dark:text-rose-300" />
                <span>{{ historyController.conflictMessage.value }}</span>
            </div>
            <button
                type="button"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded text-current/70 hover:text-current focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :aria-label="t('actions.close')"
                @click="historyController.clearRevertFeedback()"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div
            v-if="historyController.lockedBy.value"
            data-tabula-history-locked-banner
            role="alert"
            class="flex items-start justify-between gap-3 rounded-md border border-amber-300 bg-amber-50 px-3.5 py-2.5 text-xs text-amber-900 dark:border-amber-800/70 dark:bg-amber-950/40 dark:text-amber-100"
        >
            <div class="flex items-start gap-2">
                <component :is="lockIcon" class="mt-0.5 h-4 w-4 shrink-0 text-amber-700 dark:text-amber-300" />
                <span>
                    {{ historyController.revertError.value || 'Row is currently locked' }}
                    <template v-if="historyController.lockedBy.value.name">
                        ({{ historyController.lockedBy.value.name }})
                    </template>
                </span>
            </div>
            <button
                type="button"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded text-current/70 hover:text-current focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :aria-label="t('actions.close')"
                @click="historyController.clearRevertFeedback()"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div
            v-if="actionNotice"
            data-tabula-history-notice
            class="flex items-center justify-between gap-2 rounded-md border border-emerald-300 bg-emerald-50 px-3.5 py-2 text-xs text-emerald-900 dark:border-emerald-800/60 dark:bg-emerald-950/35 dark:text-emerald-100"
        >
            <div class="flex items-center gap-2">
                <component :is="checkIcon" class="h-4 w-4 shrink-0" />
                <span>{{ actionNotice }}</span>
            </div>
            <button
                type="button"
                class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded text-current/70 hover:text-current focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :aria-label="t('actions.close')"
                @click="actionNotice = null"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div class="flex flex-wrap items-center gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/60 p-2.5">
            <span class="inline-flex items-center gap-1 text-xs font-medium text-tabula-muted">
                <component :is="filterIcon" class="h-3.5 w-3.5 shrink-0" />
            </span>

            <select
                data-tabula-history-filter-column
                :aria-label="t('history.filter_column_all')"
                :value="historyController.filters.value.column ?? ''"
                class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @change="onColumnFilterChange"
            >
                <option value="">{{ t('history.filter_column_all') }}</option>
                <option
                    v-for="col in trackedColumns"
                    :key="col.key"
                    :value="col.key"
                >
                    {{ col.label }}
                </option>
            </select>

            <select
                data-tabula-history-filter-actor
                :aria-label="t('history.filter_actor_all')"
                :value="historyController.filters.value.actorId ?? ''"
                class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @change="onActorFilterChange"
            >
                <option value="">{{ t('history.filter_actor_all') }}</option>
                <option
                    v-for="actor in historyController.availableActors.value"
                    :key="actor.id"
                    :value="actor.id"
                >
                    {{ actor.label }}
                </option>
            </select>

            <select
                data-tabula-history-filter-event
                :aria-label="t('history.filter_event_all')"
                :value="historyController.filters.value.event ?? ''"
                class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @change="onEventFilterChange"
            >
                <option value="">{{ t('history.filter_event_all') }}</option>
                <option
                    v-for="evt in historyController.availableEvents.value"
                    :key="evt"
                    :value="evt"
                >
                    {{ formatEventLabel(evt) }}
                </option>
            </select>

            <button
                v-if="hasActiveFilters"
                type="button"
                class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="void historyController.resetFilters()"
            >
                {{ t('history.clear_filters') }}
            </button>

            <button
                type="button"
                data-tabula-history-refresh
                :disabled="historyController.isLoading.value"
                :aria-label="t('actions.refresh')"
                class="ms-auto inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface px-2 text-tabula-muted hover:text-tabula-text disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="void historyController.loadForRow(props.rowKey, true)"
            >
                <component :is="refreshIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <section
            v-if="
                canShowPointInTimeDiff &&
                (historyController.isLoadingSnapshot.value ||
                    historyController.snapshotError.value ||
                    historyController.activeSnapshot.value)
            "
            data-tabula-history-snapshot-diff
            class="space-y-3 rounded-md border border-tabula-border bg-tabula-surface p-3.5 shadow-xs"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-tabula-border pb-2.5">
                <div class="space-y-0.5">
                    <h4 class="text-xs font-semibold uppercase tracking-wide text-tabula-text">
                        {{ t('history.snapshot_heading') }}
                    </h4>
                    <p
                        v-if="historyController.activeSnapshot.value"
                        class="text-xs text-tabula-muted"
                    >
                        {{
                            t('history.snapshot_state_at', {
                                time: formatTimestamp(historyController.activeSnapshot.value.target_occurred_at),
                            })
                        }}
                        ·
                        {{
                            historyController.activeSnapshot.value.compare_entry_id
                                ? formatTimestamp(historyController.activeSnapshot.value.compare_occurred_at)
                                : t('history.snapshot_current_row')
                        }}
                    </p>
                </div>

                <button
                    type="button"
                    class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface-subtle px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="historyController.clearPointInTimeDiff()"
                >
                    <component :is="closeIcon" class="h-3.5 w-3.5" />
                    <span>{{ t('history.close_comparison') }}</span>
                </button>
            </div>

            <div
                v-if="historyController.isLoadingSnapshot.value"
                role="status"
                aria-busy="true"
                class="py-3 text-xs text-tabula-muted"
            >
                {{ t('history.loading_snapshot') }}
            </div>

            <div
                v-else-if="historyController.snapshotError.value"
                role="alert"
                class="rounded border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/60 dark:bg-rose-950/35"
            >
                {{ historyController.snapshotError.value }}
            </div>

            <template v-else-if="historyController.activeSnapshot.value">
                <div
                    v-if="isActiveSnapshotTruncated"
                    data-tabula-history-snapshot-truncated
                    role="alert"
                    class="flex items-start gap-2 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-100"
                >
                    <component :is="alertCircleIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>
                        {{
                            t('history.snapshot_truncated_warning', {
                                max: historyController.activeSnapshot.value.walked_entries,
                                count: historyController.activeSnapshot.value.walked_entries,
                            })
                        }}
                    </span>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-2">
                    <label class="inline-flex items-center gap-2 text-xs text-tabula-text">
                        <input
                            v-model="showSnapshotChangedOnly"
                            data-tabula-history-snapshot-changed-only
                            type="checkbox"
                            class="h-3.5 w-3.5 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                        <span>{{ t('history.snapshot_differences_only') }}</span>
                    </label>

                    <button
                        v-if="historyController.canRestoreVersion.value"
                        type="button"
                        data-tabula-history-snapshot-restore-btn
                        :disabled="
                            isActiveSnapshotTruncated ||
                            !historyController.activeSnapshot.value.can_restore_snapshot ||
                            selectedSnapshotFields.length === 0 ||
                            historyController.isReverting.value
                        "
                        class="inline-flex min-h-8 items-center gap-1.5 rounded border border-tabula-border bg-tabula-accent px-2.5 py-1 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-45 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="openLoadedSnapshotRestore"
                    >
                        <component :is="revertIcon" class="h-3.5 w-3.5 shrink-0" />
                        <span>{{ t('history.snapshot_restore_selected') }}</span>
                    </button>
                </div>

                <p
                    v-if="visibleSnapshotFields.length === 0"
                    class="py-2 text-xs text-tabula-muted"
                >
                    {{ t('history.snapshot_no_differences') }}
                </p>

                <div v-else class="divide-y divide-tabula-border rounded border border-tabula-border">
                    <div
                        v-for="field in visibleSnapshotFields"
                        :key="field.field"
                        :data-tabula-history-snapshot-field="field.field"
                        class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs"
                        :class="field.changed ? 'bg-tabula-accent/5' : ''"
                    >
                        <div class="flex min-w-0 items-center gap-2">
                            <input
                                v-if="
                                    historyController.canRestoreVersion.value &&
                                    field.revertible &&
                                    !field.redacted
                                "
                                type="checkbox"
                                :checked="selectedSnapshotFields.includes(field.field)"
                                :disabled="isActiveSnapshotTruncated"
                                :aria-label="field.label"
                                class="h-3.5 w-3.5 rounded border-tabula-border text-tabula-accent"
                                @change="toggleSnapshotField(field.field)"
                            />
                            <span class="font-medium text-tabula-text">{{ field.label }}</span>
                        </div>

                        <div v-if="field.redacted" class="inline-flex items-center gap-1 text-tabula-muted">
                            <component :is="lockIcon" class="h-3 w-3 shrink-0" />
                            <span>{{ field.redacted_label ?? t('history.changed_redacted') }}</span>
                        </div>

                        <div v-else class="flex flex-wrap items-center gap-1.5 font-mono text-[11px]">
                            <span class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-tabula-text">
                                {{ formatDiffValue(field.snapshot_display, field.snapshot_value) }}
                            </span>
                            <span class="inline-block text-tabula-muted rtl:rotate-180" aria-hidden="true">
                                →
                            </span>
                            <span class="rounded bg-tabula-surface px-1.5 py-0.5 text-tabula-muted ring-1 ring-inset ring-tabula-border">
                                {{ formatDiffValue(field.compare_display, field.compare_value) }}
                            </span>
                        </div>
                    </div>
                </div>
            </template>
        </section>

        <div
            v-if="historyController.error.value !== null"
            role="alert"
            class="flex items-center justify-between gap-3 rounded-md border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs text-tabula-danger dark:border-rose-800/60 dark:bg-rose-950/40"
        >
            <span>{{ historyController.error.value }}</span>
            <button
                type="button"
                class="inline-flex min-h-8 items-center rounded border border-current px-2.5 py-0.5 font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="void historyController.loadForRow(props.rowKey, true)"
            >
                {{ t('errors.retry') }}
            </button>
        </div>

        <div
            v-if="historyController.isLoading.value && historyController.entries.value.length === 0"
            role="status"
            aria-busy="true"
            class="space-y-2 py-4"
        >
            <p class="text-xs text-tabula-muted">{{ t('history.loading') }}</p>
            <div class="h-12 w-full animate-pulse rounded bg-tabula-border/70" />
            <div class="h-12 w-full animate-pulse rounded bg-tabula-border/50" />
        </div>

        <div
            v-else-if="historyController.entries.value.length === 0 && historyController.error.value === null"
            class="flex flex-col items-center justify-center gap-2 rounded-md border border-dashed border-tabula-border py-8 text-center text-xs text-tabula-muted"
        >
            <component :is="clockIcon" class="h-5 w-5 opacity-60" />
            <p>{{ t('history.empty') }}</p>
        </div>

        <ol
            v-else-if="historyController.entries.value.length > 0"
            role="list"
            :aria-label="t('history.title')"
            class="space-y-3 border-s-2 border-tabula-border ps-4"
        >
            <li
                v-for="entry in historyController.entries.value"
                :key="entry.id"
                :data-tabula-history-entry="entry.id"
                class="space-y-2.5 rounded-md border border-tabula-border bg-tabula-surface p-3 text-xs shadow-2xs"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset"
                            :class="resolveEventToneClass(entry.event)"
                        >
                            {{ formatEventLabel(entry.event) }}
                        </span>

                        <strong class="font-semibold text-tabula-text">
                            {{ entry.actor.label }}
                        </strong>

                        <span
                            v-if="showIp && entry.ip_address"
                            class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 font-mono text-[10px] text-tabula-muted"
                        >
                            {{ entry.ip_address }}
                        </span>

                        <span
                            v-if="showUserAgent && entry.user_agent"
                            class="max-w-44 truncate rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] text-tabula-muted"
                            :title="entry.user_agent"
                        >
                            {{ entry.user_agent }}
                        </span>

                        <span
                            v-if="entry.ticket_id"
                            class="rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-[10px] font-medium text-tabula-text ring-1 ring-inset ring-tabula-border"
                        >
                            {{ entry.ticket_id }}
                        </span>

                        <span
                            v-if="entry.reverted_from_entry_id"
                            class="rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset"
                            :class="BADGE_TONE_CLASSES.warning"
                        >
                            {{ t('history.reverted_from', { id: entry.reverted_from_entry_id }) }}
                        </span>

                        <template v-if="entry.approval">
                            <a
                                v-if="safeApprovalUrl(entry.approval) !== ''"
                                :data-tabula-history-approval-badge="entry.approval.request_id"
                                :href="safeApprovalUrl(entry.approval)"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset hover:opacity-85"
                                :class="resolveApprovalToneClass(entry.approval.status)"
                            >
                                <span>
                                    {{ entry.approval.chain_key ?? entry.approval.request_id }}
                                    <template v-if="entry.approval.status">
                                        ({{ entry.approval.status }})
                                    </template>
                                </span>
                                <component :is="externalLinkIcon" class="h-3 w-3 shrink-0" />
                            </a>
                            <span
                                v-else
                                :data-tabula-history-approval-badge="entry.approval.request_id"
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset"
                                :class="resolveApprovalToneClass(entry.approval.status)"
                            >
                                {{ entry.approval.chain_key ?? entry.approval.request_id }}
                                <template v-if="entry.approval.status">
                                    ({{ entry.approval.status }})
                                </template>
                            </span>
                        </template>
                    </div>

                    <time
                        :datetime="entry.occurred_at"
                        class="inline-flex items-center gap-1 text-[11px] tabular-nums text-tabula-muted"
                    >
                        <component :is="clockIcon" class="h-3 w-3 shrink-0" />
                        <span>{{ formatTimestamp(entry.occurred_at) }}</span>
                    </time>
                </div>

                <p
                    v-if="entry.reason"
                    class="rounded bg-tabula-surface-subtle px-2.5 py-1.5 text-xs text-tabula-text"
                >
                    {{ entry.reason }}
                </p>

                <div class="space-y-1.5">
                    <div
                        v-for="change in entry.changes"
                        :key="change.field"
                        :data-tabula-history-change="change.field"
                        class="flex flex-wrap items-center justify-between gap-2 rounded border border-tabula-border/70 bg-tabula-surface-subtle/40 px-2.5 py-1.5"
                    >
                        <div class="flex min-w-0 flex-wrap items-center gap-2">
                            <span class="font-medium text-tabula-text">
                                {{ change.label }}
                            </span>

                            <span
                                v-if="change.redacted"
                                :data-tabula-history-redacted="change.field"
                                class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset"
                                :class="BADGE_TONE_CLASSES.muted"
                            >
                                <component :is="lockIcon" class="h-3 w-3 shrink-0" />
                                <span>{{ change.redacted_label ?? t('history.changed_redacted') }}</span>
                            </span>

                            <div v-else class="flex flex-wrap items-center gap-1.5 font-mono text-[11px]">
                                <span class="rounded bg-tabula-surface px-1.5 py-0.5 text-tabula-muted line-through ring-1 ring-inset ring-tabula-border">
                                    {{ formatDiffValue(change.old_display, change.old_value) }}
                                </span>
                                <span class="inline-block text-tabula-muted rtl:rotate-180" aria-hidden="true">
                                    →
                                </span>
                                <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-emerald-900 ring-1 ring-inset ring-emerald-200 dark:bg-emerald-950/40 dark:text-emerald-200 dark:ring-emerald-800/60">
                                    {{ formatDiffValue(change.new_display, change.new_value) }}
                                </span>
                            </div>
                        </div>

                        <button
                            v-if="
                                historyController.canRevertField.value &&
                                change.revertible &&
                                !change.redacted
                            "
                            type="button"
                            :data-tabula-history-revert-field="change.field"
                            :aria-label="buildFieldRevertAriaLabel(entry, change)"
                            :disabled="historyController.isReverting.value"
                            class="ms-auto inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:border-tabula-accent hover:text-tabula-accent disabled:cursor-not-allowed disabled:opacity-45 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="openFieldRevertConfirm(entry, change)"
                        >
                            <component :is="revertIcon" class="h-3 w-3 shrink-0" />
                            <span>{{ t('history.revert_field') }}</span>
                        </button>
                    </div>
                </div>

                <div
                    v-if="
                        canShowPointInTimeDiff ||
                        (historyController.canRestoreVersion.value && entry.can_restore_snapshot)
                    "
                    class="flex flex-wrap items-center justify-end gap-2 pt-1"
                >
                    <button
                        v-if="canShowPointInTimeDiff"
                        type="button"
                        :data-tabula-history-compare="entry.id"
                        :aria-label="buildEntryActionAriaLabel('history.compare_with_current', entry)"
                        :disabled="historyController.isLoadingSnapshot.value"
                        class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="void historyController.loadPointInTimeDiff(entry.id)"
                    >
                        <span>{{ t('history.compare_with_current') }}</span>
                    </button>

                    <button
                        v-if="historyController.canRestoreVersion.value && entry.can_restore_snapshot"
                        type="button"
                        :data-tabula-history-restore-snapshot="entry.id"
                        :aria-label="buildEntryActionAriaLabel('history.restore_snapshot', entry)"
                        :disabled="isRestoreDisabledForEntry(entry)"
                        class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:border-tabula-accent hover:text-tabula-accent disabled:cursor-not-allowed disabled:opacity-45 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="void openEntrySnapshotRestore(entry)"
                    >
                        <component :is="revertIcon" class="h-3 w-3 shrink-0" />
                        <span>{{ t('history.restore_snapshot') }}</span>
                    </button>
                </div>
            </li>
        </ol>

        <div v-if="historyController.hasMore.value" class="flex justify-center pt-1">
            <button
                type="button"
                data-tabula-history-load-more
                :disabled="historyController.isLoadingMore.value"
                class="inline-flex min-h-8 items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="void historyController.loadMore()"
            >
                <span>
                    {{ historyController.isLoadingMore.value ? t('history.loading') : t('history.load_more') }}
                </span>
            </button>
        </div>

        <div
            v-if="confirmState !== null"
            data-tabula-history-confirm-dialog
            class="fixed inset-0 z-[60] flex items-center justify-center bg-slate-950/50 p-4"
            @click.self="closeConfirmDialog()"
            @keydown.escape.prevent.stop="closeConfirmDialog()"
        >
            <div
                ref="confirmDialogEl"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="confirmDialogTitleId"
                class="w-full max-w-md space-y-4 rounded-tabula border border-tabula-border bg-tabula-surface p-4 text-start text-xs text-tabula-text shadow-xl"
            >
                <div class="flex items-start justify-between gap-2 border-b border-tabula-border pb-2.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <h4 :id="confirmDialogTitleId" class="text-sm font-semibold text-tabula-text">
                            {{
                                confirmState.mode === 'field'
                                    ? t('history.confirm_revert_title')
                                    : t('history.confirm_restore_title')
                            }}
                        </h4>
                        <span
                            v-if="revertUsesApproval"
                            data-tabula-history-approval-required
                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset"
                            :class="BADGE_TONE_CLASSES.info"
                        >
                            {{ t('history.approval_required_notice') }}
                        </span>
                    </div>

                    <button
                        type="button"
                        class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :aria-label="t('accessibility.close_modal')"
                        @click="closeConfirmDialog()"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>

                <div
                    v-if="confirmState.mode === 'field'"
                    class="space-y-1 rounded border border-tabula-border bg-tabula-surface-subtle/60 p-2.5"
                >
                    <p class="font-medium text-tabula-text">{{ confirmState.label }}</p>
                    <div class="flex flex-wrap items-center gap-1.5 font-mono text-[11px]">
                        <span class="rounded bg-tabula-surface px-1.5 py-0.5 text-tabula-muted ring-1 ring-tabula-border">
                            {{ confirmState.currentDisplay }}
                        </span>
                        <span class="inline-block text-tabula-muted rtl:rotate-180" aria-hidden="true">
                            →
                        </span>
                        <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-emerald-900 ring-1 ring-emerald-200 dark:bg-emerald-950/40 dark:text-emerald-200 dark:ring-emerald-800/60">
                            {{ confirmState.targetDisplay }}
                        </span>
                    </div>
                </div>

                <div
                    v-else
                    class="space-y-1 rounded border border-tabula-border bg-tabula-surface-subtle/60 p-2.5"
                >
                    <p class="font-medium text-tabula-text">
                        {{
                            t('history.snapshot_state_at', {
                                time: formatTimestamp(confirmState.occurredAt),
                            })
                        }}
                    </p>
                    <p v-if="confirmState.fields !== undefined" class="text-tabula-muted">
                        {{ confirmState.fields.join(', ') }}
                    </p>
                    <p v-else class="text-tabula-muted">
                        {{ t('history.snapshot_restore_all_changed') }}
                    </p>
                </div>

                <div class="space-y-1">
                    <label
                        :for="`${instanceId}-reason`"
                        class="block font-medium text-tabula-text"
                    >
                        {{ t('history.reason_label') }}
                        <span v-if="requireRevertReason" class="text-tabula-danger">*</span>
                    </label>
                    <textarea
                        :id="`${instanceId}-reason`"
                        v-model="confirmReason"
                        data-tabula-history-reason-input
                        rows="3"
                        :required="requireRevertReason"
                        class="w-full rounded border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                    <p
                        v-if="requireRevertReason && isConfirmReasonInvalid"
                        class="text-[11px] text-tabula-muted"
                    >
                        {{ t('history.reason_required', { min: revertReasonMinLength }) }}
                    </p>
                    <p
                        v-for="(msg, idx) in historyController.revertFieldErrors.value['reason'] ?? []"
                        :key="idx"
                        class="text-[11px] text-tabula-danger"
                    >
                        {{ msg }}
                    </p>
                </div>

                <div class="space-y-1">
                    <label
                        :for="`${instanceId}-ticket`"
                        class="block font-medium text-tabula-text"
                    >
                        {{ t('history.ticket_label') }}
                    </label>
                    <input
                        :id="`${instanceId}-ticket`"
                        v-model="confirmTicketId"
                        data-tabula-history-ticket-input
                        type="text"
                        class="w-full rounded border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                </div>

                <p
                    v-if="historyController.revertError.value"
                    role="alert"
                    class="rounded border border-rose-200 bg-rose-50 px-2.5 py-1.5 text-[11px] text-tabula-danger dark:border-rose-800/60 dark:bg-rose-950/35"
                >
                    {{ historyController.revertError.value }}
                </p>

                <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-3 py-1 font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="closeConfirmDialog()"
                    >
                        {{ t('actions.cancel') }}
                    </button>
                    <button
                        type="button"
                        data-tabula-history-confirm-submit
                        :disabled="isConfirmSubmitDisabled"
                        class="min-h-8 rounded bg-tabula-accent px-3 py-1 font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-45 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="void submitConfirmRevert()"
                    >
                        {{ t('actions.confirm') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
