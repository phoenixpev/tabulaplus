<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    nextTick,
    onScopeDispose,
    ref,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type ComponentPublicInstance,
} from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import {
    WEEKDAY_OPTIONS,
    applyCadencePresetChange,
    buildAutomationViewState,
    buildDefaultCadence,
    collectRemainingFieldErrors,
    formatCadenceSummary,
    getAutomationStatusTone,
    getAvailableTimezones,
    normalizeCadenceForSubmit,
    parseRecipientDraftTokens,
    resolveEffectiveTargetMode,
    useTableAutomations,
    validateRecipientsLocally,
} from '../composables/useTableAutomations'
import { formatDate, translate } from '../formatters'
import { isElementRtl } from '../utils/dom'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    DeliveryChannelSchema,
    ScheduleCadenceConfig,
    ScheduleCadencePreset,
    ScheduledReportRecordSchema,
    ScheduledReportsSchema,
} from '../types/automations'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiSchedulePrefill, SavedViewStateSchema } from '../types/wire'

type ScheduleModalPrefill =
    | {
          savedViewId?: string | null | undefined
          format?: string | undefined
          columns?: string[] | undefined
      }
    | (AiSchedulePrefill & { savedViewId?: string | null | undefined })

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    prefill?: ScheduleModalPrefill | null | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'clear-prefill': []
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const modalTitleId = useId()
const listTabId = useId()
const formTabId = useId()
const listPanelId = useId()
const formPanelId = useId()
const nameInputId = useId()
const nameErrId = useId()
const viewSelectId = useId()
const formatGroupName = useId()
const presetSelectId = useId()
const timezoneSelectId = useId()
const dowSelectId = useId()
const domInputId = useId()
const hourInputId = useId()
const minuteInputId = useId()
const channelSelectId = useId()
const channelHintId = useId()
const recipientInputId = useId()
const recipientsErrId = useId()

const dialogRef = useTemplateRef<HTMLElement>('scheduleDialogEl')
const listTabRef = useTemplateRef<HTMLButtonElement>('listTabEl')
const formTabRef = useTemplateRef<HTMLButtonElement>('formTabEl')
const deleteBtnRefs = new Map<string, HTMLButtonElement>()
const confirmDeleteBtnRefs = new Map<string, HTMLButtonElement>()
const automations = useTableAutomations(props.table)

useDialogFocusTrap(
    computed(() => props.open),
    dialogRef,
    () => onClose(),
)

const activeTab = shallowRef<'list' | 'form'>('list')
const pendingDeleteScheduleId = shallowRef<string | null>(null)
const editingScheduleId = shallowRef<string | null>(null)
const originalSavedViewId = shallowRef<string | null>(null)
const editingOriginalState = shallowRef<SavedViewStateSchema | null>(null)
const statusMessage = shallowRef<string | null>(null)
const localRecipientError = shallowRef<string | null>(null)
const localNameError = shallowRef<string | null>(null)
const isPrefillBannerVisible = shallowRef(false)

const formName = shallowRef('')
const formSavedViewId = shallowRef<string>('')
const formFormat = shallowRef('csv')
const formColumns = ref<string[]>([])
const formCadence = ref<ScheduleCadenceConfig>({
    preset: 'daily',
    hour: 9,
    minute: 0,
    day_of_week: 1,
    day_of_month: 1,
})
const formTimezone = shallowRef('UTC')
const formChannel = shallowRef('mail')
const formRecipients = ref<string[]>([])
const recipientDraft = shallowRef('')

const scheduleConfig = computed<ScheduledReportsSchema>(() => {
    const cfg = props.table.schema.value.scheduled_reports
    if (cfg) {
        return cfg
    }
    return {
        presets: ['daily', 'weekly', 'monthly'],
        allow_custom_time: true,
        allow_column_selection: props.table.schema.value.exports?.allow_column_selection ?? true,
        allow_team_recipients: false,
        allow_run_now: true,
        allowed_recipient_domains: [],
        max_per_user: 5,
        max_recipients: 5,
        min_interval_minutes: 60,
        formats: props.table.schema.value.exports?.formats ?? [{ key: 'csv', label: 'CSV' }],
        channels: [{ key: 'mail', label: 'Email', target_mode: 'self_only' }],
        default_timezone: props.table.schema.value.timezone || 'UTC',
    }
})

const availableTimezones = computed(() =>
    getAvailableTimezones(scheduleConfig.value.default_timezone, formTimezone.value),
)

const activeChannel = computed<DeliveryChannelSchema | undefined>(
    () =>
        scheduleConfig.value.channels.find((c) => c.key === formChannel.value) ??
        scheduleConfig.value.channels[0],
)

const ENTERPRISE_CHANNEL_META: Record<
    string,
    { label: string; badgeClass: string; hint: string }
> = {
    slack: {
        label: 'Slack',
        badgeClass:
            'border-indigo-200 bg-indigo-50 text-indigo-800 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200',
        hint: 'Posts scheduled report notifications to allowlisted Slack channels.',
    },
    teams: {
        label: 'Microsoft Teams',
        badgeClass:
            'border-violet-200 bg-violet-50 text-violet-800 dark:border-violet-800 dark:bg-violet-950/40 dark:text-violet-200',
        hint: 'Posts scheduled report cards to allowlisted Teams workflows.',
    },
    webhook: {
        label: 'Webhook',
        badgeClass:
            'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200',
        hint: 'Delivers HMAC-signed JSON payloads to allowlisted webhook targets.',
    },
    storage_drop: {
        label: 'Storage Drop',
        badgeClass:
            'border-teal-200 bg-teal-50 text-teal-800 dark:border-teal-800 dark:bg-teal-950/40 dark:text-teal-200',
        hint: 'Writes exported report files to allowlisted storage destinations.',
    },
}

const DEFAULT_CHANNEL_BADGE_CLASS =
    'border-tabula-border bg-tabula-surface-subtle text-tabula-text'

function channelDisplayLabel(channelKey: string): string {
    const schemaChannel = scheduleConfig.value.channels.find((c) => c.key === channelKey)
    if (schemaChannel?.label) {
        return schemaChannel.label
    }
    return ENTERPRISE_CHANNEL_META[channelKey]?.label ?? channelKey
}

function channelBadgeClass(channelKey: string): string {
    return ENTERPRISE_CHANNEL_META[channelKey]?.badgeClass ?? DEFAULT_CHANNEL_BADGE_CLASS
}

function formatItemTargetLabels(channelKey: string, recipients: readonly string[]): string[] {
    const schemaChannel = scheduleConfig.value.channels.find((c) => c.key === channelKey)
    if (!schemaChannel || schemaChannel.target_mode !== 'select_targets') {
        return []
    }
    const labelMap = new Map((schemaChannel.targets ?? []).map((opt) => [opt.key, opt.label]))
    return recipients
        .filter((key) => key !== 'self')
        .map((key) => labelMap.get(key) ?? key)
}

const activeEnterpriseChannelMeta = computed(() => ENTERPRISE_CHANNEL_META[formChannel.value] ?? null)

const effectiveTargetMode = computed<DeliveryChannelSchema['target_mode']>(() =>
    resolveEffectiveTargetMode(activeChannel.value, scheduleConfig.value.allow_team_recipients),
)

const remainingFieldErrors = computed(() =>
    collectRemainingFieldErrors(automations.fieldErrors.value, ['name', 'recipients']),
)

const quotaDisplay = computed(() => {
    const q = automations.scheduleQuota.value
    const used = q ? q.used : automations.schedules.value.length
    const max = q ? q.max : scheduleConfig.value.max_per_user
    return translate(props.table.schema.value, plugin.t, 'scheduled_reports.quota', {
        used: String(used),
        max: String(max),
    })
})

function visibleColumnKeys(): string[] {
    return props.table.table.getVisibleLeafColumns().map((col) => col.id)
}

function isAiSchedulePrefill(
    prefill: ScheduleModalPrefill | null | undefined,
): prefill is AiSchedulePrefill & { savedViewId?: string | null | undefined } {
    return Boolean(prefill && 'cadence' in prefill && prefill.cadence !== undefined)
}

function hasSchedulePrefillValues(
    prefill: ScheduleModalPrefill | null | undefined,
): prefill is ScheduleModalPrefill {
    if (!prefill) {
        return false
    }
    return Boolean(
        isAiSchedulePrefill(prefill) ||
            prefill.savedViewId !== undefined ||
            prefill.format !== undefined ||
            prefill.columns !== undefined,
    )
}

function resetForm(prefill?: ScheduleModalPrefill | null): void {
    const cfg = scheduleConfig.value
    const aiPrefill = isAiSchedulePrefill(prefill) ? prefill : null
    editingScheduleId.value = null
    originalSavedViewId.value = null
    editingOriginalState.value = null
    localRecipientError.value = null
    localNameError.value = null
    isPrefillBannerVisible.value = aiPrefill !== null
    automations.clearErrors()

    const defaultViewId =
        prefill && 'savedViewId' in prefill && prefill.savedViewId !== undefined
            ? (prefill.savedViewId ?? '')
            : (props.table.activeViewId.value ?? '')

    formName.value = aiPrefill?.name ?? ''
    formSavedViewId.value = defaultViewId

    const defaultFormat =
        prefill?.format && cfg.formats.some((f) => f.key === prefill.format)
            ? prefill.format
            : (cfg.formats[0]?.key ?? 'csv')
    formFormat.value = defaultFormat

    const validSchemaKeys = new Set(props.table.schema.value.columns.map((col) => col.key))
    const intersectedCols =
        prefill?.columns && prefill.columns.length > 0
            ? prefill.columns.filter((key) => validSchemaKeys.has(key))
            : []
    formColumns.value = intersectedCols.length > 0 ? intersectedCols : visibleColumnKeys()

    if (aiPrefill) {
        const preset = cfg.presets.includes(aiPrefill.cadence.preset)
            ? aiPrefill.cadence.preset
            : (cfg.presets[0] ?? 'daily')
        formCadence.value = {
            preset,
            hour: aiPrefill.cadence.hour ?? (preset === 'hourly' ? null : 9),
            minute: aiPrefill.cadence.minute ?? 0,
            day_of_week: aiPrefill.cadence.day_of_week ?? 1,
            day_of_month: aiPrefill.cadence.day_of_month ?? 1,
        }
        formTimezone.value =
            aiPrefill.timezone || cfg.default_timezone || props.table.schema.value.timezone || 'UTC'
        formChannel.value = cfg.channels.some((c) => c.key === aiPrefill.channel)
            ? aiPrefill.channel
            : (cfg.channels[0]?.key ?? 'mail')
        formRecipients.value = aiPrefill.recipients.filter((r) => r !== 'self')
    } else {
        formCadence.value = buildDefaultCadence(cfg.presets)
        formTimezone.value = cfg.default_timezone || props.table.schema.value.timezone || 'UTC'
        formChannel.value = cfg.channels[0]?.key ?? 'mail'
        formRecipients.value = []
    }
    recipientDraft.value = ''
}

function onResetPrefill(): void {
    resetForm(null)
    emit('clear-prefill')
}

function onClose(): void {
    isPrefillBannerVisible.value = false
    emit('clear-prefill')
    emit('close')
}

function setDeleteBtnRef(
    scheduleId: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLButtonElement) {
        deleteBtnRefs.set(scheduleId, el)
    } else {
        deleteBtnRefs.delete(scheduleId)
    }
}

function setConfirmDeleteBtnRef(
    scheduleId: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLButtonElement) {
        confirmDeleteBtnRefs.set(scheduleId, el)
    } else {
        confirmDeleteBtnRefs.delete(scheduleId)
    }
}

function onTablistKeydown(event: KeyboardEvent): void {
    const targetEl = event.currentTarget instanceof Element ? event.currentTarget : dialogRef.value
    const isRtl = isElementRtl(targetEl)
    let nextTab: 'list' | 'form' | null = null

    if (event.key === 'Home') {
        nextTab = 'list'
    } else if (event.key === 'End') {
        nextTab = 'form'
    } else if (event.key === 'ArrowRight') {
        nextTab = isRtl
            ? activeTab.value === 'form'
                ? 'list'
                : 'form'
            : activeTab.value === 'list'
              ? 'form'
              : 'list'
    } else if (event.key === 'ArrowLeft') {
        nextTab = isRtl
            ? activeTab.value === 'list'
                ? 'form'
                : 'list'
            : activeTab.value === 'form'
              ? 'list'
              : 'form'
    }

    if (nextTab === null) {
        return
    }

    event.preventDefault()
    if (nextTab === 'list') {
        showListTab()
        listTabRef.value?.focus()
    } else {
        startCreate()
        formTabRef.value?.focus()
    }
}

function showListTab(): void {
    pendingDeleteScheduleId.value = null
    editingScheduleId.value = null
    originalSavedViewId.value = null
    editingOriginalState.value = null
    localRecipientError.value = null
    localNameError.value = null
    automations.clearErrors()
    activeTab.value = 'list'
}

function startCreate(): void {
    pendingDeleteScheduleId.value = null
    statusMessage.value = null
    resetForm(null)
    activeTab.value = 'form'
}

function startEdit(item: ScheduledReportRecordSchema): void {
    pendingDeleteScheduleId.value = null
    statusMessage.value = null
    localRecipientError.value = null
    localNameError.value = null
    automations.clearErrors()

    editingScheduleId.value = item.id
    originalSavedViewId.value = item.saved_view_id
    editingOriginalState.value = item.state
    formName.value = item.name
    formSavedViewId.value = item.saved_view_id ?? ''
    formFormat.value = item.format
    formColumns.value =
        item.columns.length > 0 ? [...item.columns] : visibleColumnKeys()
    formCadence.value = {
        preset: item.cadence.preset,
        hour: item.cadence.hour ?? (item.cadence.preset === 'hourly' ? null : 9),
        minute: item.cadence.minute ?? 0,
        day_of_week: item.cadence.day_of_week ?? 1,
        day_of_month: item.cadence.day_of_month ?? 1,
    }
    formTimezone.value = item.timezone
    formChannel.value = item.channel
    formRecipients.value = item.recipients.filter((r) => r !== 'self')
    recipientDraft.value = ''
    activeTab.value = 'form'
}

watch(
    [() => props.open, () => props.prefill],
    ([isOpen, prefill], prev) => {
        const wasOpen = prev?.[0] ?? false
        const prevPrefill = prev?.[1] ?? null
        props.table.registerActiveOverlay('schedule-modal', isOpen)
        if (!isOpen) {
            pendingDeleteScheduleId.value = null
            return
        }
        if (!wasOpen) {
            statusMessage.value = null
            void automations.fetchSchedules()
            if (hasSchedulePrefillValues(prefill)) {
                resetForm(prefill)
                activeTab.value = 'form'
            } else {
                resetForm(null)
                activeTab.value = 'list'
            }
            return
        }
        if (prefill !== prevPrefill && hasSchedulePrefillValues(prefill)) {
            resetForm(prefill)
            activeTab.value = 'form'
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    deleteBtnRefs.clear()
    confirmDeleteBtnRefs.clear()
    props.table.registerActiveOverlay('schedule-modal', false)
})

function toggleColumn(key: string): void {
    if (formColumns.value.includes(key)) {
        formColumns.value = formColumns.value.filter((c) => c !== key)
    } else {
        formColumns.value = [...formColumns.value, key]
    }
}

function toggleSelectTarget(targetKey: string): void {
    if (formRecipients.value.includes(targetKey)) {
        formRecipients.value = formRecipients.value.filter((k) => k !== targetKey)
    } else {
        formRecipients.value = [...formRecipients.value, targetKey]
    }
    localRecipientError.value = null
}

function addRecipientChip(): boolean {
    const tokens = parseRecipientDraftTokens(recipientDraft.value)
    if (tokens.length === 0) {
        return true
    }

    const nextList = [...formRecipients.value, ...tokens]
    const validation = validateRecipientsLocally(
        activeChannel.value,
        nextList,
        scheduleConfig.value.allowed_recipient_domains,
        scheduleConfig.value.max_recipients,
    )
    if (validation.error !== null) {
        localRecipientError.value = validation.error
        return false
    }

    localRecipientError.value = null
    formRecipients.value = validation.recipients
    recipientDraft.value = ''
    return true
}

function removeRecipientChip(entry: string): void {
    formRecipients.value = formRecipients.value.filter((item) => item !== entry)
    localRecipientError.value = null
}

function onRecipientKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' || event.key === ',') {
        event.preventDefault()
        addRecipientChip()
    }
}

function onChannelChange(): void {
    formRecipients.value = []
    recipientDraft.value = ''
    localRecipientError.value = null
}

function onPresetChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    formCadence.value = applyCadencePresetChange(
        formCadence.value,
        target.value as ScheduleCadencePreset,
    )
}

function presetLabel(preset: ScheduleCadencePreset): string {
    return translate(props.table.schema.value, plugin.t, `scheduled_reports.presets.${preset}`)
}

function statusLabel(item: ScheduledReportRecordSchema): string {
    return translate(
        props.table.schema.value,
        plugin.t,
        `scheduled_reports.status_${item.status}`,
    )
}

function savedViewDisplayName(item: ScheduledReportRecordSchema): string {
    if (item.saved_view_id === null) {
        return translate(props.table.schema.value, plugin.t, 'scheduled_reports.scope_current')
    }
    return item.saved_view_name ?? item.saved_view_id
}

async function onSubmit(): Promise<void> {
    statusMessage.value = null
    localNameError.value = null

    const trimmedName = formName.value.trim()
    if (trimmedName === '') {
        localNameError.value = 'Please enter a schedule name.'
        return
    }

    if (
        (effectiveTargetMode.value === 'emails' ||
            effectiveTargetMode.value === 'users_or_emails') &&
        recipientDraft.value.trim() !== ''
    ) {
        if (!addRecipientChip()) {
            return
        }
    }

    const availableTargets = activeChannel.value?.targets ?? []
    if (effectiveTargetMode.value === 'select_targets') {
        if (availableTargets.length === 0) {
            localRecipientError.value = translate(
                props.table.schema.value,
                plugin.t,
                'automations.empty_targets',
            )
            return
        }
        if (formRecipients.value.length === 0) {
            localRecipientError.value = 'Please select at least one delivery target.'
            return
        }
    }

    const recipientValidation = validateRecipientsLocally(
        {
            ...(activeChannel.value ?? { key: formChannel.value, label: formChannel.value, target_mode: 'self_only' }),
            target_mode: effectiveTargetMode.value,
        },
        formRecipients.value,
        scheduleConfig.value.allowed_recipient_domains,
        scheduleConfig.value.max_recipients,
    )
    if (recipientValidation.error !== null) {
        localRecipientError.value = recipientValidation.error
        return
    }
    localRecipientError.value = null

    const chosenViewId = formSavedViewId.value.trim() !== '' ? formSavedViewId.value.trim() : null
    const normalizedCadence = normalizeCadenceForSubmit(
        formCadence.value,
        scheduleConfig.value.allow_custom_time,
    )

    if (editingScheduleId.value !== null) {
        const shouldDetach =
            originalSavedViewId.value !== null && chosenViewId === null
        const statePayload =
            chosenViewId !== null
                ? { state: buildAutomationViewState(props.table, chosenViewId) }
                : shouldDetach
                  ? {
                        state:
                            editingOriginalState.value ??
                            buildAutomationViewState(props.table, null),
                    }
                  : {}
        const updated = await automations.updateSchedule(editingScheduleId.value, {
            name: trimmedName,
            saved_view_id: chosenViewId,
            ...(shouldDetach ? { detached_from_view: true } : {}),
            ...statePayload,
            format: formFormat.value,
            ...(scheduleConfig.value.allow_column_selection
                ? { columns: [...formColumns.value] }
                : {}),
            cadence: normalizedCadence,
            timezone: formTimezone.value,
            channel: formChannel.value,
            recipients: recipientValidation.recipients,
        })
        if (updated) {
            statusMessage.value = 'Schedule updated.'
            activeTab.value = 'list'
            editingScheduleId.value = null
            originalSavedViewId.value = null
            editingOriginalState.value = null
        }
        return
    }

    const snapshotState = buildAutomationViewState(props.table, chosenViewId)
    const created = await automations.createSchedule({
        name: trimmedName,
        saved_view_id: chosenViewId,
        state: snapshotState,
        format: formFormat.value,
        ...(scheduleConfig.value.allow_column_selection
            ? { columns: [...formColumns.value] }
            : {}),
        cadence: normalizedCadence,
        timezone: formTimezone.value,
        channel: formChannel.value,
        recipients: recipientValidation.recipients,
    })
    if (created) {
        statusMessage.value = 'Schedule created.'
        activeTab.value = 'list'
    }
}

async function onToggleSchedule(id: string, nextEnabled: boolean): Promise<void> {
    statusMessage.value = null
    const res = await automations.toggleSchedule(id, nextEnabled)
    if (res) {
        statusMessage.value = nextEnabled ? 'Schedule active.' : 'Schedule paused.'
    }
}

async function requestDeleteSchedule(id: string): Promise<void> {
    pendingDeleteScheduleId.value = id
    await nextTick()
    confirmDeleteBtnRefs.get(id)?.focus()
}

async function cancelDeleteSchedule(id: string): Promise<void> {
    pendingDeleteScheduleId.value = null
    await nextTick()
    deleteBtnRefs.get(id)?.focus()
}

async function onDeleteSchedule(id: string): Promise<void> {
    statusMessage.value = null
    const ok = await automations.deleteSchedule(id)
    if (ok) {
        pendingDeleteScheduleId.value = null
        if (editingScheduleId.value === id) {
            editingScheduleId.value = null
        }
        statusMessage.value = 'Schedule deleted.'
        await nextTick()
        listTabRef.value?.focus()
    }
}

async function onRunNow(id: string): Promise<void> {
    statusMessage.value = null
    const res = await automations.runScheduleNow(id)
    if (res) {
        statusMessage.value = translate(
            props.table.schema.value,
            plugin.t,
            'scheduled_reports.run_now_queued',
        )
    }
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-schedule-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="scheduleDialogEl"
            role="dialog"
            aria-modal="true"
            :aria-labelledby="modalTitleId"
            class="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[props.ui?.modal, props.ui?.scheduleModal]"
        >
            <div class="flex shrink-0 items-start justify-between gap-3 px-5 pt-5">
                <div class="space-y-0.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <component :is="clockIcon" class="h-4 w-4 text-tabula-accent" aria-hidden="true" />
                        <h3 :id="modalTitleId" class="text-base font-semibold">
                            {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.title') }}
                        </h3>
                        <span
                            data-tabula-schedule-quota
                            class="rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-muted"
                        >
                            {{ quotaDisplay }}
                        </span>
                    </div>
                    <p class="text-xs text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.subtitle') }}
                    </p>
                </div>

                <button
                    type="button"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div
                role="tablist"
                aria-label="Schedule views"
                class="mt-4 flex shrink-0 items-center gap-2 border-b border-tabula-border px-5 pb-2"
                @keydown="onTablistKeydown"
            >
                <button
                    :id="listTabId"
                    ref="listTabEl"
                    type="button"
                    role="tab"
                    :aria-selected="activeTab === 'list'"
                    :aria-controls="listPanelId"
                    :tabindex="activeTab === 'list' ? 0 : -1"
                    data-tabula-schedule-tab="list"
                    class="inline-flex min-h-8 items-center rounded-md px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeTab === 'list'
                            ? 'bg-tabula-accent text-white dark:bg-indigo-600 dark:text-white'
                            : 'bg-tabula-surface-subtle text-tabula-text hover:bg-tabula-border/50'
                    "
                    @click="showListTab"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.my_schedules') }}
                    ({{ automations.schedules.value.length }})
                </button>
                <button
                    :id="formTabId"
                    ref="formTabEl"
                    type="button"
                    role="tab"
                    :aria-selected="activeTab === 'form'"
                    :aria-controls="formPanelId"
                    :tabindex="activeTab === 'form' ? 0 : -1"
                    data-tabula-schedule-tab="form"
                    class="inline-flex min-h-8 items-center gap-1 rounded-md px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeTab === 'form'
                            ? 'bg-tabula-accent text-white dark:bg-indigo-600 dark:text-white'
                            : 'bg-tabula-surface-subtle text-tabula-text hover:bg-tabula-border/50'
                    "
                    @click="startCreate"
                >
                    <component :is="plusIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                    <span>
                        {{
                            editingScheduleId !== null
                                ? translate(props.table.schema.value, plugin.t, 'scheduled_reports.edit')
                                : translate(props.table.schema.value, plugin.t, 'scheduled_reports.create')
                        }}
                    </span>
                </button>
            </div>

            <div
                v-if="automations.error.value || remainingFieldErrors.length > 0"
                role="alert"
                class="mx-5 mt-3 shrink-0 space-y-1 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
            >
                <p v-if="automations.error.value">{{ automations.error.value }}</p>
                <ul v-if="remainingFieldErrors.length > 0" class="list-disc ps-4">
                    <li v-for="msg in remainingFieldErrors" :key="msg">{{ msg }}</li>
                </ul>
            </div>

            <p
                v-if="statusMessage"
                role="status"
                class="mx-5 mt-3 shrink-0 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-100"
            >
                {{ statusMessage }}
            </p>

            <!-- Tab 1: My Schedules -->
            <div
                v-if="activeTab === 'list'"
                :id="listPanelId"
                role="tabpanel"
                :aria-labelledby="listTabId"
                data-tabula-schedule-list
                class="flex-1 space-y-3 overflow-y-auto overscroll-contain px-5 py-4"
            >
                <p
                    v-if="automations.isLoadingSchedules.value"
                    role="status"
                    class="py-6 text-center text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'actions.processing') }}
                </p>

                <div
                    v-else-if="automations.schedules.value.length === 0"
                    class="rounded-md border border-dashed border-tabula-border bg-tabula-surface-subtle/50 p-6 text-center"
                >
                    <p class="text-xs text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.empty') }}
                    </p>
                    <button
                        type="button"
                        class="mt-3 inline-flex min-h-8 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:bg-indigo-600 dark:text-white"
                        @click="startCreate"
                    >
                        <component :is="plusIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.create') }}</span>
                    </button>
                </div>

                <div
                    v-for="item in automations.schedules.value"
                    :key="item.id"
                    :data-tabula-schedule-item="item.id"
                    class="space-y-2.5 rounded-md border border-tabula-border bg-tabula-surface p-3.5"
                >
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="text-sm font-semibold text-tabula-text">
                                    {{ item.name }}
                                </span>
                                <span
                                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-medium"
                                    :class="getAutomationStatusTone(item.status)"
                                >
                                    {{ statusLabel(item) }}
                                </span>
                            </div>
                            <div class="flex flex-wrap items-center gap-2 text-xs text-tabula-muted">
                                <span class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 font-medium text-tabula-text">
                                    {{ savedViewDisplayName(item) }}
                                </span>
                                <span class="uppercase">{{ item.format }}</span>
                                <span>·</span>
                                <span
                                    :data-tabula-schedule-channel-badge="item.channel"
                                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-medium"
                                    :class="channelBadgeClass(item.channel)"
                                >
                                    {{ channelDisplayLabel(item.channel) }}
                                </span>
                                <template v-if="formatItemTargetLabels(item.channel, item.recipients).length > 0">
                                    <span
                                        v-for="targetLabel in formatItemTargetLabels(item.channel, item.recipients)"
                                        :key="targetLabel"
                                        :data-tabula-schedule-target-badge="targetLabel"
                                        class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[11px] text-tabula-text"
                                    >
                                        {{ targetLabel }}
                                    </span>
                                </template>
                                <span>·</span>
                                <span>{{ formatCadenceSummary(item.cadence, item.timezone) }}</span>
                            </div>
                            <div class="flex flex-wrap items-center gap-3 text-[11px] text-tabula-muted">
                                <span v-if="item.last_run_at">
                                    Last run:
                                    {{
                                        formatDate(item.last_run_at, {
                                            locale: props.table.schema.value.locale,
                                            timezone: item.timezone,
                                            format: 'datetime',
                                        })
                                    }}
                                    <template v-if="item.last_status">({{ item.last_status }})</template>
                                </span>
                                <span v-if="item.next_run_at">
                                    Next:
                                    {{
                                        formatDate(item.next_run_at, {
                                            locale: props.table.schema.value.locale,
                                            timezone: item.timezone,
                                            format: 'datetime',
                                        })
                                    }}
                                </span>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-1.5">
                            <button
                                v-if="scheduleConfig.allow_run_now && item.status !== 'paused_unauthorized'"
                                type="button"
                                :data-tabula-schedule-run-now="item.id"
                                :disabled="automations.isSubmitting.value"
                                class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onRunNow(item.id)"
                            >
                                <component :is="refreshIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.run_now') }}</span>
                            </button>

                            <button
                                type="button"
                                :data-tabula-schedule-toggle="item.id"
                                :disabled="automations.isSubmitting.value"
                                class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onToggleSchedule(item.id, !item.is_enabled)"
                            >
                                {{
                                    item.status === 'paused_unauthorized'
                                        ? translate(props.table.schema.value, plugin.t, 'scheduled_reports.reverify_resume')
                                        : item.is_enabled
                                          ? translate(props.table.schema.value, plugin.t, 'scheduled_reports.pause')
                                          : translate(props.table.schema.value, plugin.t, 'scheduled_reports.resume')
                                }}
                            </button>

                            <button
                                type="button"
                                :data-tabula-schedule-edit="item.id"
                                :aria-label="`Edit ${item.name}`"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="startEdit(item)"
                            >
                                <component :is="pencilIcon" class="h-3.5 w-3.5" />
                            </button>

                            <div
                                v-if="pendingDeleteScheduleId === item.id"
                                :data-tabula-schedule-delete-confirm-group="item.id"
                                class="inline-flex items-center gap-1"
                            >
                                <button
                                    :ref="(el) => setConfirmDeleteBtnRef(item.id, el)"
                                    type="button"
                                    :data-tabula-schedule-confirm-delete="item.id"
                                    :disabled="automations.isSubmitting.value"
                                    :aria-label="`Confirm delete ${item.name}`"
                                    class="inline-flex min-h-8 items-center rounded bg-rose-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-rose-800 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-rose-600 dark:text-white dark:hover:bg-rose-700"
                                    @click="onDeleteSchedule(item.id)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'actions.confirm') }}
                                </button>
                                <button
                                    type="button"
                                    :data-tabula-schedule-cancel-delete="item.id"
                                    :disabled="automations.isSubmitting.value"
                                    class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="cancelDeleteSchedule(item.id)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                                </button>
                            </div>
                            <button
                                v-else
                                :ref="(el) => setDeleteBtnRef(item.id, el)"
                                type="button"
                                :data-tabula-schedule-delete="item.id"
                                :disabled="automations.isSubmitting.value"
                                :aria-label="`Delete ${item.name}`"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-rose-50 hover:text-rose-800 disabled:opacity-50 dark:hover:bg-rose-950/30 dark:hover:text-rose-200 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="requestDeleteSchedule(item.id)"
                            >
                                <component :is="trashIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="item.status === 'paused_unauthorized'"
                        data-tabula-schedule-paused-banner
                        role="alert"
                        class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
                    >
                        <div class="flex items-start gap-2">
                            <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                            <span>
                                {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.paused_unauthorized_hint') }}
                                <template v-if="item.paused_reason"> ({{ item.paused_reason }})</template>
                            </span>
                        </div>
                        <button
                            type="button"
                            :disabled="automations.isSubmitting.value"
                            class="inline-flex min-h-7 items-center rounded border border-amber-400 bg-white/80 px-2.5 py-1 text-xs font-medium text-amber-950 hover:bg-white dark:border-amber-600 dark:bg-amber-900/50 dark:text-amber-100 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onToggleSchedule(item.id, true)"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.reverify_resume') }}
                        </button>
                    </div>

                    <p
                        v-else-if="item.status === 'paused_failed' && item.last_error"
                        role="alert"
                        class="rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                    >
                        {{ item.last_error }}
                    </p>
                </div>
            </div>

            <!-- Tab 2: Create / Edit Schedule Form -->
            <form
                v-else
                :id="formPanelId"
                role="tabpanel"
                :aria-labelledby="formTabId"
                data-tabula-schedule-form
                novalidate
                class="flex min-h-0 flex-1 flex-col overflow-hidden"
                @submit.prevent="onSubmit"
            >
                <div class="flex-1 space-y-4 overflow-y-auto overscroll-contain px-5 py-4">
                <div
                    v-if="isPrefillBannerVisible"
                    data-tabula-ai-prefill-banner
                    role="status"
                    class="rounded-md border border-tabula-accent/40 bg-tabula-accent/10 px-3 py-2 text-xs text-tabula-text"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5 font-medium">
                            <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'ai.prefill_modal_banner') }}</span>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                data-tabula-ai-prefill-reset
                                class="inline-flex min-h-7 items-center rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onResetPrefill"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'ai.prefill_reset') }}
                            </button>
                            <button
                                type="button"
                                :aria-label="translate(props.table.schema.value, plugin.t, 'ai.dismiss')"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="isPrefillBannerVisible = false"
                            >
                                <component :is="closeIcon" class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                </div>
                <div class="flex flex-col gap-1">
                    <label
                        :for="nameInputId"
                        class="text-xs font-medium text-tabula-muted"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.name') }}
                    </label>
                    <input
                        :id="nameInputId"
                        v-model="formName"
                        type="text"
                        required
                        maxlength="120"
                        :aria-invalid="Boolean(localNameError || automations.fieldErrors.value['name']?.[0])"
                        :aria-describedby="
                            localNameError || automations.fieldErrors.value['name']?.[0]
                                ? nameErrId
                                : undefined
                        "
                        :placeholder="
                            translate(props.table.schema.value, plugin.t, 'scheduled_reports.name_placeholder')
                        "
                        class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                    <p
                        v-if="localNameError || automations.fieldErrors.value['name']?.[0]"
                        :id="nameErrId"
                        role="alert"
                        class="text-xs text-tabula-danger"
                    >
                        {{ localNameError ?? automations.fieldErrors.value['name']?.[0] }}
                    </p>
                </div>

                <div class="flex flex-col gap-1">
                    <label
                        :for="viewSelectId"
                        class="text-xs font-medium text-tabula-muted"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.scope') }}
                    </label>
                    <select
                        :id="viewSelectId"
                        v-model="formSavedViewId"
                        class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        <option value="">
                            {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.scope_current') }}
                        </option>
                        <option
                            v-for="view in props.table.views.value"
                            :key="view.id"
                            :value="view.id"
                        >
                            {{ view.name }}
                        </option>
                    </select>
                </div>

                <fieldset class="space-y-1.5">
                    <legend class="block text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.format') }}
                    </legend>
                    <div class="flex flex-wrap gap-2">
                        <label
                            v-for="fmt in scheduleConfig.formats"
                            :key="fmt.key"
                            class="inline-flex min-h-9 cursor-pointer items-center gap-2 rounded-md border px-3 py-1.5 text-xs font-medium"
                            :class="
                                formFormat === fmt.key
                                    ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                    : 'border-tabula-border bg-tabula-surface text-tabula-text'
                            "
                        >
                            <input
                                v-model="formFormat"
                                type="radio"
                                :name="formatGroupName"
                                :value="fmt.key"
                                :data-tabula-schedule-format="fmt.key"
                                class="h-3.5 w-3.5 text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                            <span>{{ fmt.label }}</span>
                        </label>
                    </div>
                </fieldset>

                <div v-if="scheduleConfig.allow_column_selection" class="space-y-1.5">
                    <span class="block text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.columns') }}
                    </span>
                    <div class="grid max-h-36 grid-cols-2 gap-1.5 overflow-y-auto rounded-md border border-tabula-border p-2.5">
                        <label
                            v-for="col in props.table.schema.value.columns"
                            :key="col.key"
                            class="flex cursor-pointer items-center gap-2 text-xs text-tabula-text"
                        >
                            <input
                                type="checkbox"
                                :checked="formColumns.includes(col.key)"
                                :data-tabula-schedule-col="col.key"
                                class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="toggleColumn(col.key)"
                            />
                            <span class="truncate">{{ col.label }}</span>
                        </label>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div class="flex flex-col gap-1">
                        <label
                            :for="presetSelectId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.cadence') }}
                        </label>
                        <select
                            :id="presetSelectId"
                            :value="formCadence.preset"
                            data-tabula-schedule-preset
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onPresetChange"
                        >
                            <option
                                v-for="preset in scheduleConfig.presets"
                                :key="preset"
                                :value="preset"
                            >
                                {{ presetLabel(preset) }}
                            </option>
                        </select>
                    </div>

                    <div class="flex flex-col gap-1">
                        <label
                            :for="timezoneSelectId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.timezone') }}
                        </label>
                        <select
                            :id="timezoneSelectId"
                            v-model="formTimezone"
                            data-tabula-schedule-timezone
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            <option v-for="tz in availableTimezones" :key="tz" :value="tz">
                                {{ tz }}
                            </option>
                        </select>
                    </div>
                </div>

                <div class="flex flex-wrap items-end gap-3">
                    <div v-if="formCadence.preset === 'weekly'" class="flex flex-col gap-1">
                        <label
                            :for="dowSelectId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            Day of week
                        </label>
                        <select
                            :id="dowSelectId"
                            v-model.number="formCadence.day_of_week"
                            data-tabula-schedule-dow
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            <option
                                v-for="day in WEEKDAY_OPTIONS"
                                :key="day.value"
                                :value="day.value"
                            >
                                {{ day.label }}
                            </option>
                        </select>
                    </div>

                    <div v-if="formCadence.preset === 'monthly'" class="flex flex-col gap-1">
                        <label
                            :for="domInputId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            Day of month (1–28)
                        </label>
                        <input
                            :id="domInputId"
                            v-model.number="formCadence.day_of_month"
                            type="number"
                            min="1"
                            max="28"
                            data-tabula-schedule-dom
                            class="min-h-9 w-24 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                    </div>

                    <div
                        v-if="scheduleConfig.allow_custom_time && formCadence.preset !== 'hourly'"
                        class="flex flex-col gap-1"
                    >
                        <label
                            :for="hourInputId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            Hour (0–23)
                        </label>
                        <input
                            :id="hourInputId"
                            v-model.number="formCadence.hour"
                            type="number"
                            min="0"
                            max="23"
                            data-tabula-schedule-hour
                            class="min-h-9 w-20 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                    </div>

                    <div v-if="scheduleConfig.allow_custom_time" class="flex flex-col gap-1">
                        <label
                            :for="minuteInputId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            Minute (0–59)
                        </label>
                        <input
                            :id="minuteInputId"
                            v-model.number="formCadence.minute"
                            type="number"
                            min="0"
                            max="59"
                            data-tabula-schedule-minute
                            class="min-h-9 w-20 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                    </div>
                </div>

                <div class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-3">
                    <div class="flex flex-col gap-1">
                        <label
                            :for="channelSelectId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.channel') }}
                        </label>
                        <select
                            :id="channelSelectId"
                            v-model="formChannel"
                            data-tabula-schedule-channel
                            :aria-describedby="activeEnterpriseChannelMeta ? channelHintId : undefined"
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onChannelChange"
                        >
                            <option
                                v-for="ch in scheduleConfig.channels"
                                :key="ch.key"
                                :value="ch.key"
                            >
                                {{ ch.label }}
                            </option>
                        </select>
                        <p
                            v-if="activeEnterpriseChannelMeta"
                            :id="channelHintId"
                            :data-tabula-channel-hint="formChannel"
                            class="text-[11px] text-tabula-muted"
                        >
                            {{ activeEnterpriseChannelMeta.hint }}
                        </p>
                    </div>

                    <div v-if="effectiveTargetMode === 'self_only'" data-tabula-recipients-self-only>
                        <p class="text-xs text-tabula-muted">
                            {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.self_only_notice') }}
                        </p>
                    </div>

                    <div
                        v-else-if="effectiveTargetMode === 'select_targets'"
                        data-tabula-select-targets
                        class="space-y-1.5"
                    >
                        <div class="flex items-center justify-between text-xs text-tabula-muted">
                            <span>{{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.recipients') }}</span>
                            <span>{{ formRecipients.length }} / {{ scheduleConfig.max_recipients }}</span>
                        </div>
                        <p
                            v-if="(activeChannel?.targets ?? []).length === 0"
                            data-tabula-empty-targets
                            role="status"
                            class="rounded-md border border-dashed border-tabula-border bg-tabula-surface px-3 py-2 text-xs text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'automations.empty_targets') }}
                        </p>
                        <div
                            v-else
                            role="group"
                            :aria-label="translate(props.table.schema.value, plugin.t, 'scheduled_reports.recipients')"
                            :aria-describedby="
                                localRecipientError || automations.fieldErrors.value['recipients']?.[0]
                                    ? recipientsErrId
                                    : undefined
                            "
                            class="flex flex-wrap gap-2"
                        >
                            <label
                                v-for="targetOpt in activeChannel?.targets ?? []"
                                :key="targetOpt.key"
                                class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs"
                            >
                                <input
                                    type="checkbox"
                                    :checked="formRecipients.includes(targetOpt.key)"
                                    :data-tabula-target-option="targetOpt.key"
                                    class="h-3.5 w-3.5 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @change="toggleSelectTarget(targetOpt.key)"
                                />
                                <span>{{ targetOpt.label }}</span>
                            </label>
                        </div>
                    </div>

                    <div v-else class="space-y-2">
                        <div class="flex items-center justify-between text-xs text-tabula-muted">
                            <label :for="recipientInputId">
                                {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.recipients') }}
                            </label>
                            <span>{{ formRecipients.length }} / {{ scheduleConfig.max_recipients }}</span>
                        </div>

                        <div class="flex gap-2">
                            <input
                                :id="recipientInputId"
                                v-model="recipientDraft"
                                type="text"
                                :placeholder="activeChannel?.placeholder ?? 'Add recipient and press Enter'"
                                :aria-invalid="Boolean(localRecipientError || automations.fieldErrors.value['recipients']?.[0])"
                                :aria-describedby="
                                    localRecipientError || automations.fieldErrors.value['recipients']?.[0]
                                        ? recipientsErrId
                                        : undefined
                                "
                                data-tabula-recipient-input
                                class="min-h-9 flex-1 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @keydown="onRecipientKeydown"
                            />
                            <button
                                type="button"
                                data-tabula-recipient-add
                                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="addRecipientChip"
                            >
                                Add
                            </button>
                        </div>

                        <p
                            v-if="scheduleConfig.allowed_recipient_domains.length > 0"
                            class="text-[11px] text-tabula-muted"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'scheduled_reports.allowed_domains', {
                                    domains: scheduleConfig.allowed_recipient_domains.map((d) => `@${d}`).join(', '),
                                })
                            }}
                        </p>

                        <div v-if="formRecipients.length > 0" class="flex flex-wrap gap-1.5">
                            <span
                                v-for="entry in formRecipients"
                                :key="entry"
                                :data-tabula-recipient-chip="entry"
                                class="inline-flex items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-text"
                            >
                                <span>{{ entry }}</span>
                                <button
                                    type="button"
                                    :aria-label="`Remove ${entry}`"
                                    class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full text-tabula-muted hover:text-tabula-danger focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="removeRecipientChip(entry)"
                                >
                                    <component :is="closeIcon" class="h-3 w-3" aria-hidden="true" />
                                </button>
                            </span>
                        </div>
                    </div>

                    <p
                        v-if="localRecipientError || automations.fieldErrors.value['recipients']?.[0]"
                        :id="recipientsErrId"
                        role="alert"
                        class="text-xs text-tabula-danger"
                    >
                        {{ localRecipientError ?? automations.fieldErrors.value['recipients']?.[0] }}
                    </p>
                </div>

                </div>

                <div class="flex shrink-0 items-center justify-end gap-2 border-t border-tabula-border bg-tabula-surface px-5 py-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="showListTab"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                    </button>
                    <button
                        type="submit"
                        data-tabula-schedule-submit
                        :disabled="automations.isSubmitting.value"
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                    >
                        {{
                            automations.isSubmitting.value
                                ? translate(props.table.schema.value, plugin.t, 'actions.processing')
                                : editingScheduleId !== null
                                  ? translate(props.table.schema.value, plugin.t, 'scheduled_reports.update')
                                  : translate(props.table.schema.value, plugin.t, 'scheduled_reports.save')
                        }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
