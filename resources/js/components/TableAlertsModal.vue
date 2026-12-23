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
    formatAlertConditionSummary,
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
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    AlertMetricSchema,
    AlertOperator,
    DeliveryChannelSchema,
    ScheduleCadenceConfig,
    ScheduleCadencePreset,
    TableAlertRecordSchema,
    TableAlertsSchema,
} from '../types/automations'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiAlertPrefill, SavedViewStateSchema } from '../types/wire'

type AlertModalPrefill =
    | {
          savedViewId?: string | null | undefined
      }
    | (AiAlertPrefill & { savedViewId?: string | null | undefined })

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    prefill?: AlertModalPrefill | null | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'clear-prefill': []
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const bellIcon = computed(() => resolveIcon('bell', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const modalTitleId = useId()
const listTabId = useId()
const formTabId = useId()
const listPanelId = useId()
const formPanelId = useId()
const nameInputId = useId()
const nameErrId = useId()
const viewSelectId = useId()
const metricSelectId = useId()
const operatorSelectId = useId()
const thresholdInputId = useId()
const thresholdErrId = useId()
const presetSelectId = useId()
const timezoneSelectId = useId()
const cooldownInputId = useId()
const cooldownErrId = useId()
const dowSelectId = useId()
const domInputId = useId()
const hourInputId = useId()
const minuteInputId = useId()
const stateChangeId = useId()
const recoveryId = useId()
const channelSelectId = useId()
const channelHintId = useId()
const recipientInputId = useId()
const recipientsErrId = useId()

const dialogRef = useTemplateRef<HTMLElement>('alertsDialogEl')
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
const pendingDeleteAlertId = shallowRef<string | null>(null)
const editingAlertId = shallowRef<string | null>(null)
const originalSavedViewId = shallowRef<string | null>(null)
const editingOriginalState = shallowRef<SavedViewStateSchema | null>(null)
const expandedRunsAlertId = shallowRef<string | null>(null)
const statusMessage = shallowRef<string | null>(null)
const localRecipientError = shallowRef<string | null>(null)
const localNameError = shallowRef<string | null>(null)
const localThresholdError = shallowRef<string | null>(null)
const isPrefillBannerVisible = shallowRef(false)

const formName = shallowRef('')
const formSavedViewId = shallowRef<string>('')
const formMetric = shallowRef('row_count')
const formOperator = shallowRef<AlertOperator>('gt')
const formThreshold = shallowRef<number>(10)
const formCooldownMinutes = shallowRef<number>(60)
const formOnlyOnStateChange = shallowRef(true)
const formNotifyOnRecovery = shallowRef(false)
const formCadence = ref<ScheduleCadenceConfig>({
    preset: 'hourly',
    hour: null,
    minute: 0,
    day_of_week: 1,
    day_of_month: 1,
})
const formTimezone = shallowRef('UTC')
const formChannel = shallowRef('mail')
const formRecipients = ref<string[]>([])
const recipientDraft = shallowRef('')

const alertConfig = computed<TableAlertsSchema>(() => {
    const cfg = props.table.schema.value.alerts
    if (cfg) {
        return cfg
    }
    return {
        metrics: [{ key: 'row_count', label: 'Row count', aggregate: 'count', column: null }],
        operators: ['gt', 'gte', 'lt', 'lte', 'eq', 'neq'],
        presets: ['hourly', 'daily', 'weekdays', 'weekly'],
        allow_delta_conditions: false,
        allow_recovery_notification: false,
        allow_team_recipients: false,
        allowed_recipient_domains: [],
        default_cooldown_minutes: 60,
        min_cooldown_minutes: 15,
        max_per_user: 10,
        max_recipients: 5,
        min_interval_minutes: 60,
        channels: [{ key: 'mail', label: 'Email', target_mode: 'self_only' }],
        default_timezone: props.table.schema.value.timezone || 'UTC',
    }
})

const SCALAR_OPS: readonly AlertOperator[] = ['gt', 'gte', 'lt', 'lte', 'eq', 'neq']
const DELTA_OPS: readonly AlertOperator[] = ['delta_gt', 'delta_lt', 'delta_pct_gt', 'delta_pct_lt']

const scalarOperators = computed(() =>
    SCALAR_OPS.filter((op) => alertConfig.value.operators.includes(op)),
)
const deltaOperators = computed(() =>
    alertConfig.value.allow_delta_conditions
        ? DELTA_OPS.filter((op) => alertConfig.value.operators.includes(op))
        : [],
)

const selectedMetric = computed<AlertMetricSchema | undefined>(() =>
    alertConfig.value.metrics.find((m) => m.key === formMetric.value),
)

const thresholdUnitHint = computed<string | null>(() => {
    if (formOperator.value === 'delta_pct_gt' || formOperator.value === 'delta_pct_lt') {
        return '%'
    }
    const fmt = selectedMetric.value?.format
    if (!fmt) {
        return null
    }
    if (fmt.type === 'money') {
        return fmt.currency ?? 'USD'
    }
    if (fmt.type === 'percent') {
        return '%'
    }
    return null
})

const availableTimezones = computed(() =>
    getAvailableTimezones(alertConfig.value.default_timezone, formTimezone.value),
)

const activeChannel = computed<DeliveryChannelSchema | undefined>(
    () =>
        alertConfig.value.channels.find((c) => c.key === formChannel.value) ??
        alertConfig.value.channels[0],
)

const ENTERPRISE_CHANNEL_META: Record<
    string,
    { label: string; badgeClass: string; hint: string }
> = {
    slack: {
        label: 'Slack',
        badgeClass:
            'border-indigo-200 bg-indigo-50 text-indigo-800 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200',
        hint: 'Delivers Block Kit notifications to allowlisted Slack channels.',
    },
    teams: {
        label: 'Microsoft Teams',
        badgeClass:
            'border-violet-200 bg-violet-50 text-violet-800 dark:border-violet-800 dark:bg-violet-950/40 dark:text-violet-200',
        hint: 'Delivers Adaptive Card alerts to allowlisted Teams workflows.',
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
        hint: 'Writes JSON alert payloads to allowlisted storage destinations.',
    },
}

const DEFAULT_CHANNEL_BADGE_CLASS =
    'border-tabula-border bg-tabula-surface-subtle text-tabula-text'

function channelDisplayLabel(channelKey: string): string {
    const schemaChannel = alertConfig.value.channels.find((c) => c.key === channelKey)
    if (schemaChannel?.label) {
        return schemaChannel.label
    }
    return ENTERPRISE_CHANNEL_META[channelKey]?.label ?? channelKey
}

function channelBadgeClass(channelKey: string): string {
    return ENTERPRISE_CHANNEL_META[channelKey]?.badgeClass ?? DEFAULT_CHANNEL_BADGE_CLASS
}

function formatItemTargetLabels(channelKey: string, recipients: readonly string[]): string[] {
    const schemaChannel = alertConfig.value.channels.find((c) => c.key === channelKey)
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
    resolveEffectiveTargetMode(activeChannel.value, alertConfig.value.allow_team_recipients),
)

const remainingFieldErrors = computed(() =>
    collectRemainingFieldErrors(automations.fieldErrors.value, [
        'name',
        'condition.threshold',
        'condition.cooldown_minutes',
        'recipients',
    ]),
)

const quotaDisplay = computed(() => {
    const q = automations.alertQuota.value
    const used = q ? q.used : automations.alerts.value.length
    const max = q ? q.max : alertConfig.value.max_per_user
    return translate(props.table.schema.value, plugin.t, 'alerts.quota', {
        used: String(used),
        max: String(max),
    })
})

function isAiAlertPrefill(
    prefill: AlertModalPrefill | null | undefined,
): prefill is AiAlertPrefill & { savedViewId?: string | null | undefined } {
    return Boolean(prefill && 'condition' in prefill && prefill.condition !== undefined)
}

function hasAlertPrefillValues(
    prefill: AlertModalPrefill | null | undefined,
): prefill is AlertModalPrefill {
    if (!prefill) {
        return false
    }
    return Boolean(
        isAiAlertPrefill(prefill) ||
            ('savedViewId' in prefill && prefill.savedViewId !== undefined),
    )
}

function resetForm(prefill?: AlertModalPrefill | null): void {
    const cfg = alertConfig.value
    const aiPrefill = isAiAlertPrefill(prefill) ? prefill : null
    editingAlertId.value = null
    originalSavedViewId.value = null
    editingOriginalState.value = null
    localRecipientError.value = null
    localNameError.value = null
    localThresholdError.value = null
    isPrefillBannerVisible.value = aiPrefill !== null
    automations.clearErrors()

    const defaultViewId =
        prefill && 'savedViewId' in prefill && prefill.savedViewId !== undefined
            ? (prefill.savedViewId ?? '')
            : (props.table.activeViewId.value ?? '')

    formSavedViewId.value = defaultViewId

    if (aiPrefill) {
        formName.value = aiPrefill.name ?? ''
        formMetric.value = cfg.metrics.some((m) => m.key === aiPrefill.condition.metric)
            ? aiPrefill.condition.metric
            : (cfg.metrics[0]?.key ?? 'row_count')
        formOperator.value = cfg.operators.includes(aiPrefill.condition.operator)
            ? aiPrefill.condition.operator
            : (cfg.operators[0] ?? 'gt')
        formThreshold.value = aiPrefill.condition.threshold
        formCooldownMinutes.value = Math.min(
            10080,
            Math.max(cfg.min_cooldown_minutes, aiPrefill.condition.cooldown_minutes),
        )
        formOnlyOnStateChange.value = aiPrefill.condition.only_on_state_change
        formNotifyOnRecovery.value =
            cfg.allow_recovery_notification && Boolean(aiPrefill.condition.notify_on_recovery)

        const preset = cfg.presets.includes(aiPrefill.cadence.preset)
            ? aiPrefill.cadence.preset
            : cfg.presets.includes('hourly')
              ? 'hourly'
              : (cfg.presets[0] ?? 'hourly')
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
        formName.value = ''
        formMetric.value = cfg.metrics[0]?.key ?? 'row_count'
        formOperator.value = cfg.operators[0] ?? 'gt'
        formThreshold.value = 10
        formCooldownMinutes.value = Math.max(cfg.min_cooldown_minutes, cfg.default_cooldown_minutes)
        formOnlyOnStateChange.value = true
        formNotifyOnRecovery.value = false
        formCadence.value = cfg.presets.includes('hourly')
            ? { preset: 'hourly', hour: null, minute: 0, day_of_week: null, day_of_month: null }
            : buildDefaultCadence(cfg.presets)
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
    alertId: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLButtonElement) {
        deleteBtnRefs.set(alertId, el)
    } else {
        deleteBtnRefs.delete(alertId)
    }
}

function setConfirmDeleteBtnRef(
    alertId: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLButtonElement) {
        confirmDeleteBtnRefs.set(alertId, el)
    } else {
        confirmDeleteBtnRefs.delete(alertId)
    }
}

function onTablistKeydown(event: KeyboardEvent): void {
    const isRtl = props.table.schema.value.dir === 'rtl'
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
    pendingDeleteAlertId.value = null
    editingAlertId.value = null
    originalSavedViewId.value = null
    editingOriginalState.value = null
    localRecipientError.value = null
    localNameError.value = null
    localThresholdError.value = null
    automations.clearErrors()
    activeTab.value = 'list'
}

function startCreate(): void {
    pendingDeleteAlertId.value = null
    statusMessage.value = null
    resetForm(null)
    activeTab.value = 'form'
}

function startEdit(item: TableAlertRecordSchema): void {
    pendingDeleteAlertId.value = null
    statusMessage.value = null
    localRecipientError.value = null
    localNameError.value = null
    localThresholdError.value = null
    automations.clearErrors()

    editingAlertId.value = item.id
    originalSavedViewId.value = item.saved_view_id
    editingOriginalState.value = item.state
    formName.value = item.name
    formSavedViewId.value = item.saved_view_id ?? ''
    formMetric.value = item.condition.metric
    formOperator.value = item.condition.operator
    formThreshold.value = item.condition.threshold
    formCooldownMinutes.value = item.condition.cooldown_minutes
    formOnlyOnStateChange.value = item.condition.only_on_state_change
    formNotifyOnRecovery.value = Boolean(item.condition.notify_on_recovery)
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
        props.table.registerActiveOverlay('alerts-modal', isOpen)
        if (!isOpen) {
            pendingDeleteAlertId.value = null
            return
        }
        if (!wasOpen) {
            statusMessage.value = null
            void automations.fetchAlerts()
            if (hasAlertPrefillValues(prefill)) {
                resetForm(prefill)
                activeTab.value = 'form'
            } else {
                resetForm(null)
                activeTab.value = 'list'
            }
            return
        }
        if (prefill !== prevPrefill && hasAlertPrefillValues(prefill)) {
            resetForm(prefill)
            activeTab.value = 'form'
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    deleteBtnRefs.clear()
    confirmDeleteBtnRefs.clear()
    props.table.registerActiveOverlay('alerts-modal', false)
})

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
        alertConfig.value.allowed_recipient_domains,
        alertConfig.value.max_recipients,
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

function operatorLabel(op: AlertOperator): string {
    return translate(props.table.schema.value, plugin.t, `alerts.operators.${op}`)
}

function alertBadgeLabel(item: TableAlertRecordSchema): string {
    if (item.status === 'paused_unauthorized') {
        return translate(props.table.schema.value, plugin.t, 'alerts.status_paused_unauthorized')
    }
    if (item.status === 'paused_failed') {
        return translate(props.table.schema.value, plugin.t, 'alerts.status_paused_failed')
    }
    if (!item.is_enabled || item.status === 'paused_user') {
        return translate(props.table.schema.value, plugin.t, 'alerts.status_paused_user')
    }
    return item.is_in_alert_state
        ? translate(props.table.schema.value, plugin.t, 'alerts.status_triggered')
        : translate(props.table.schema.value, plugin.t, 'alerts.status_ok')
}

function alertBadgeTone(item: TableAlertRecordSchema): string {
    if (item.status !== 'active' || !item.is_enabled) {
        return getAutomationStatusTone(item.status)
    }
    if (item.is_in_alert_state) {
        return 'border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-700 dark:bg-rose-950/40 dark:text-rose-200'
    }
    return 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-200'
}

function toggleRuns(alertId: string): void {
    expandedRunsAlertId.value = expandedRunsAlertId.value === alertId ? null : alertId
}

const testResultBannerText = computed<string | null>(() => {
    const res = automations.lastTestResult.value
    if (!res) {
        return null
    }
    const displayVal =
        res.formatted_value ?? (res.current_value !== null ? String(res.current_value) : '—')
    if (res.requires_baseline) {
        return translate(props.table.schema.value, plugin.t, 'alerts.test_requires_baseline', {
            value: displayVal,
        })
    }
    if (res.would_trigger) {
        return translate(props.table.schema.value, plugin.t, 'alerts.test_would_trigger', {
            value: displayVal,
        })
    }
    return translate(props.table.schema.value, plugin.t, 'alerts.test_would_not_trigger', {
        value: displayVal,
    })
})

const hasValidThreshold = computed(
    () => typeof formThreshold.value === 'number' && Number.isFinite(formThreshold.value),
)

function resolveFormSnapshotState(chosenViewId: string | null): SavedViewStateSchema {
    if (
        editingAlertId.value !== null &&
        chosenViewId === null &&
        editingOriginalState.value !== null
    ) {
        return editingOriginalState.value
    }
    return buildAutomationViewState(props.table, chosenViewId)
}

async function onTestCondition(): Promise<void> {
    if (!hasValidThreshold.value) {
        localThresholdError.value = 'Please enter a numeric threshold.'
        return
    }
    localThresholdError.value = null
    statusMessage.value = null
    const chosenViewId = formSavedViewId.value.trim() !== '' ? formSavedViewId.value.trim() : null
    const snapshotState = resolveFormSnapshotState(chosenViewId)
    await automations.testAlert({
        saved_view_id: chosenViewId,
        state: snapshotState,
        condition: {
            metric: formMetric.value,
            operator: formOperator.value,
            threshold: Number(formThreshold.value),
            only_on_state_change: formOnlyOnStateChange.value,
            notify_on_recovery:
                alertConfig.value.allow_recovery_notification && formNotifyOnRecovery.value,
            cooldown_minutes: Number(formCooldownMinutes.value),
        },
    })
}

async function onSubmit(): Promise<void> {
    statusMessage.value = null
    localNameError.value = null
    localThresholdError.value = null

    const trimmedName = formName.value.trim()
    if (trimmedName === '') {
        localNameError.value = 'Please enter an alert name.'
        return
    }

    if (!hasValidThreshold.value) {
        localThresholdError.value = 'Please enter a numeric threshold.'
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
        alertConfig.value.allowed_recipient_domains,
        alertConfig.value.max_recipients,
    )
    if (recipientValidation.error !== null) {
        localRecipientError.value = recipientValidation.error
        return
    }
    localRecipientError.value = null

    const chosenViewId = formSavedViewId.value.trim() !== '' ? formSavedViewId.value.trim() : null
    const normalizedCadence = normalizeCadenceForSubmit(formCadence.value, true)
    const condition = {
        metric: formMetric.value,
        operator: formOperator.value,
        threshold: Number(formThreshold.value),
        only_on_state_change: formOnlyOnStateChange.value,
        notify_on_recovery:
            alertConfig.value.allow_recovery_notification && formNotifyOnRecovery.value,
        cooldown_minutes: Math.min(
            10080,
            Math.max(alertConfig.value.min_cooldown_minutes, Math.trunc(Number(formCooldownMinutes.value) || 0)),
        ),
    }

    if (editingAlertId.value !== null) {
        const shouldDetach = originalSavedViewId.value !== null && chosenViewId === null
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
        const updated = await automations.updateAlert(editingAlertId.value, {
            name: trimmedName,
            saved_view_id: chosenViewId,
            ...(shouldDetach ? { detached_from_view: true } : {}),
            ...statePayload,
            condition,
            cadence: normalizedCadence,
            timezone: formTimezone.value,
            channel: formChannel.value,
            recipients: recipientValidation.recipients,
        })
        if (updated) {
            statusMessage.value = 'Alert updated.'
            activeTab.value = 'list'
            editingAlertId.value = null
            originalSavedViewId.value = null
            editingOriginalState.value = null
        }
        return
    }

    const snapshotState = buildAutomationViewState(props.table, chosenViewId)
    const created = await automations.createAlert({
        name: trimmedName,
        saved_view_id: chosenViewId,
        state: snapshotState,
        condition,
        cadence: normalizedCadence,
        timezone: formTimezone.value,
        channel: formChannel.value,
        recipients: recipientValidation.recipients,
    })
    if (created) {
        statusMessage.value = 'Alert created.'
        activeTab.value = 'list'
    }
}

async function onToggleAlert(id: string, nextEnabled: boolean): Promise<void> {
    statusMessage.value = null
    const res = await automations.toggleAlert(id, nextEnabled)
    if (res) {
        statusMessage.value = nextEnabled ? 'Alert active.' : 'Alert paused.'
    }
}

async function requestDeleteAlert(id: string): Promise<void> {
    pendingDeleteAlertId.value = id
    await nextTick()
    confirmDeleteBtnRefs.get(id)?.focus()
}

async function cancelDeleteAlert(id: string): Promise<void> {
    pendingDeleteAlertId.value = null
    await nextTick()
    deleteBtnRefs.get(id)?.focus()
}

async function onDeleteAlert(id: string): Promise<void> {
    statusMessage.value = null
    const ok = await automations.deleteAlert(id)
    if (ok) {
        pendingDeleteAlertId.value = null
        if (editingAlertId.value === id) {
            editingAlertId.value = null
        }
        statusMessage.value = 'Alert deleted.'
        await nextTick()
        listTabRef.value?.focus()
    }
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-alerts-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="alertsDialogEl"
            role="dialog"
            aria-modal="true"
            :aria-labelledby="modalTitleId"
            class="max-h-[90vh] w-full max-w-2xl overflow-y-auto overscroll-contain rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
            :class="[props.ui?.modal, props.ui?.alertsModal]"
        >
            <div class="flex items-start justify-between gap-3">
                <div class="space-y-0.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <component :is="bellIcon" class="h-4 w-4 text-tabula-accent" aria-hidden="true" />
                        <h3 :id="modalTitleId" class="text-base font-semibold">
                            {{ translate(props.table.schema.value, plugin.t, 'alerts.title') }}
                        </h3>
                        <span
                            data-tabula-alerts-quota
                            class="rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-muted"
                        >
                            {{ quotaDisplay }}
                        </span>
                    </div>
                    <p class="text-xs text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'alerts.subtitle') }}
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
                aria-label="Alert views"
                class="mt-4 flex items-center gap-2 border-b border-tabula-border pb-2"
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
                    data-tabula-alerts-tab="list"
                    class="inline-flex min-h-8 items-center rounded-md px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeTab === 'list'
                            ? 'bg-tabula-accent text-white dark:bg-indigo-600 dark:text-white'
                            : 'bg-tabula-surface-subtle text-tabula-text hover:bg-tabula-border/50'
                    "
                    @click="showListTab"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'alerts.my_alerts') }}
                    ({{ automations.alerts.value.length }})
                </button>
                <button
                    :id="formTabId"
                    ref="formTabEl"
                    type="button"
                    role="tab"
                    :aria-selected="activeTab === 'form'"
                    :aria-controls="formPanelId"
                    :tabindex="activeTab === 'form' ? 0 : -1"
                    data-tabula-alerts-tab="form"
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
                            editingAlertId !== null
                                ? translate(props.table.schema.value, plugin.t, 'alerts.edit')
                                : translate(props.table.schema.value, plugin.t, 'alerts.create')
                        }}
                    </span>
                </button>
            </div>

            <div
                v-if="automations.error.value || remainingFieldErrors.length > 0"
                role="alert"
                class="mt-3 space-y-1 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
            >
                <p v-if="automations.error.value">{{ automations.error.value }}</p>
                <ul v-if="remainingFieldErrors.length > 0" class="list-disc ps-4">
                    <li v-for="msg in remainingFieldErrors" :key="msg">{{ msg }}</li>
                </ul>
            </div>

            <p
                v-if="statusMessage"
                role="status"
                class="mt-3 rounded-md border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-100"
            >
                {{ statusMessage }}
            </p>

            <!-- Tab 1: My Alerts -->
            <div
                v-if="activeTab === 'list'"
                :id="listPanelId"
                role="tabpanel"
                :aria-labelledby="listTabId"
                data-tabula-alert-list
                class="mt-4 space-y-3"
            >
                <p
                    v-if="automations.isLoadingAlerts.value"
                    role="status"
                    class="py-6 text-center text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'actions.processing') }}
                </p>

                <div
                    v-else-if="automations.alerts.value.length === 0"
                    class="rounded-md border border-dashed border-tabula-border bg-tabula-surface-subtle/50 p-6 text-center"
                >
                    <p class="text-xs text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'alerts.empty') }}
                    </p>
                    <button
                        type="button"
                        class="mt-3 inline-flex min-h-8 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:bg-indigo-600 dark:text-white"
                        @click="startCreate"
                    >
                        <component :is="plusIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'alerts.create') }}</span>
                    </button>
                </div>

                <div
                    v-for="item in automations.alerts.value"
                    :key="item.id"
                    :data-tabula-alert-item="item.id"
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
                                    :class="alertBadgeTone(item)"
                                >
                                    {{ alertBadgeLabel(item) }}
                                </span>
                                <span class="rounded bg-tabula-surface-subtle px-2 py-0.5 text-[11px] font-medium text-tabula-text">
                                    {{ formatAlertConditionSummary(item.condition, alertConfig.metrics) }}
                                </span>
                            </div>

                            <div class="flex flex-wrap items-center gap-2 text-xs text-tabula-muted">
                                <span>
                                    {{
                                        item.saved_view_id
                                            ? (item.saved_view_name ?? item.saved_view_id)
                                            : translate(props.table.schema.value, plugin.t, 'alerts.scope_current')
                                    }}
                                </span>
                                <span>·</span>
                                <span
                                    :data-tabula-alert-channel-badge="item.channel"
                                    class="inline-flex items-center rounded-full border px-2 py-0.5 text-[11px] font-medium"
                                    :class="channelBadgeClass(item.channel)"
                                >
                                    {{ channelDisplayLabel(item.channel) }}
                                </span>
                                <template v-if="formatItemTargetLabels(item.channel, item.recipients).length > 0">
                                    <span
                                        v-for="targetLabel in formatItemTargetLabels(item.channel, item.recipients)"
                                        :key="targetLabel"
                                        :data-tabula-alert-target-badge="targetLabel"
                                        class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[11px] text-tabula-text"
                                    >
                                        {{ targetLabel }}
                                    </span>
                                </template>
                                <span>·</span>
                                <span>{{ formatCadenceSummary(item.cadence, item.timezone) }}</span>
                            </div>

                            <div class="flex flex-wrap items-center gap-3 text-[11px] text-tabula-muted">
                                <span v-if="item.last_value !== null">
                                    Last value: {{ item.last_value }}
                                </span>
                                <span v-if="item.last_evaluated_at">
                                    Checked:
                                    {{
                                        formatDate(item.last_evaluated_at, {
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
                                type="button"
                                :data-tabula-alert-toggle="item.id"
                                :disabled="automations.isSubmitting.value"
                                class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onToggleAlert(item.id, !item.is_enabled)"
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
                                :data-tabula-alert-edit="item.id"
                                :aria-label="`Edit ${item.name}`"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="startEdit(item)"
                            >
                                <component :is="pencilIcon" class="h-3.5 w-3.5" />
                            </button>

                            <div
                                v-if="pendingDeleteAlertId === item.id"
                                :data-tabula-alert-delete-confirm-group="item.id"
                                class="inline-flex items-center gap-1"
                            >
                                <button
                                    :ref="(el) => setConfirmDeleteBtnRef(item.id, el)"
                                    type="button"
                                    :data-tabula-alert-confirm-delete="item.id"
                                    :disabled="automations.isSubmitting.value"
                                    :aria-label="`Confirm delete ${item.name}`"
                                    class="inline-flex min-h-8 items-center rounded bg-rose-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-rose-800 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-rose-600 dark:text-white dark:hover:bg-rose-700"
                                    @click="onDeleteAlert(item.id)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'actions.confirm') }}
                                </button>
                                <button
                                    type="button"
                                    :data-tabula-alert-cancel-delete="item.id"
                                    :disabled="automations.isSubmitting.value"
                                    class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="cancelDeleteAlert(item.id)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                                </button>
                            </div>
                            <button
                                v-else
                                :ref="(el) => setDeleteBtnRef(item.id, el)"
                                type="button"
                                :data-tabula-alert-delete="item.id"
                                :disabled="automations.isSubmitting.value"
                                :aria-label="`Delete ${item.name}`"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-rose-50 hover:text-rose-800 disabled:opacity-50 dark:hover:bg-rose-950/30 dark:hover:text-rose-200 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="requestDeleteAlert(item.id)"
                            >
                                <component :is="trashIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="item.status === 'paused_unauthorized'"
                        data-tabula-alert-paused-banner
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
                            @click="onToggleAlert(item.id, true)"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.reverify_resume') }}
                        </button>
                    </div>

                    <p
                        v-else-if="item.status === 'paused_failed' && item.recent_runs?.[0]?.error"
                        role="alert"
                        class="rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                    >
                        {{ item.recent_runs[0].error }}
                    </p>

                    <!-- Collapsible Recent 5 Runs Strip -->
                    <div :data-tabula-alert-runs="item.id" class="border-t border-tabula-border pt-2">
                        <button
                            type="button"
                            :aria-expanded="expandedRunsAlertId === item.id"
                            :data-tabula-alert-runs-toggle="item.id"
                            class="inline-flex items-center gap-1 text-xs font-medium text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="toggleRuns(item.id)"
                        >
                            <component
                                :is="chevronDownIcon"
                                class="h-3.5 w-3.5 transition-transform"
                                :class="expandedRunsAlertId === item.id ? 'rotate-180' : ''"
                            />
                            <span>
                                {{ translate(props.table.schema.value, plugin.t, 'alerts.recent_runs') }}
                                ({{ item.recent_runs?.length ?? 0 }})
                            </span>
                        </button>

                        <div v-if="expandedRunsAlertId === item.id" class="mt-2 space-y-1">
                            <p
                                v-if="!item.recent_runs || item.recent_runs.length === 0"
                                class="text-[11px] text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'alerts.no_runs') }}
                            </p>
                            <ul v-else class="space-y-1">
                                <li
                                    v-for="run in item.recent_runs.slice(0, 5)"
                                    :key="run.id"
                                    class="flex flex-wrap items-center justify-between gap-2 rounded bg-tabula-surface-subtle px-2.5 py-1 text-[11px]"
                                >
                                    <span class="font-medium text-tabula-text">{{ run.outcome }}</span>
                                    <span class="text-tabula-muted">
                                        Value: {{ run.value ?? '—' }}
                                        <template v-if="run.previous_value !== null">
                                            (prev {{ run.previous_value }})
                                        </template>
                                    </span>
                                    <span class="text-tabula-muted">
                                        {{
                                            formatDate(run.evaluated_at, {
                                                locale: props.table.schema.value.locale,
                                                timezone: item.timezone,
                                                format: 'datetime',
                                            })
                                        }}
                                    </span>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab 2: Create / Edit Alert Form -->
            <form
                v-else
                :id="formPanelId"
                role="tabpanel"
                :aria-labelledby="formTabId"
                data-tabula-alert-form
                novalidate
                class="mt-4 space-y-4"
                @submit.prevent="onSubmit"
            >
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
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div class="flex flex-col gap-1">
                        <label
                            :for="nameInputId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'alerts.name') }}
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
                                translate(props.table.schema.value, plugin.t, 'alerts.name_placeholder')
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
                            {{ translate(props.table.schema.value, plugin.t, 'alerts.scope') }}
                        </label>
                        <select
                            :id="viewSelectId"
                            v-model="formSavedViewId"
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            <option value="">
                                {{ translate(props.table.schema.value, plugin.t, 'alerts.scope_current') }}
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
                </div>

                <!-- Condition Builder -->
                <div class="space-y-3 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-3">
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <div class="flex flex-col gap-1">
                            <label
                                :for="metricSelectId"
                                class="text-xs font-medium text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'alerts.metric') }}
                            </label>
                            <select
                                :id="metricSelectId"
                                v-model="formMetric"
                                data-tabula-alert-metric
                                class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            >
                                <option
                                    v-for="metric in alertConfig.metrics"
                                    :key="metric.key"
                                    :value="metric.key"
                                >
                                    {{ metric.label }}
                                </option>
                            </select>
                        </div>

                        <div class="flex flex-col gap-1">
                            <label
                                :for="operatorSelectId"
                                class="text-xs font-medium text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'alerts.operator') }}
                            </label>
                            <select
                                :id="operatorSelectId"
                                v-model="formOperator"
                                data-tabula-alert-operator
                                class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            >
                                <optgroup label="Threshold">
                                    <option
                                        v-for="op in scalarOperators"
                                        :key="op"
                                        :value="op"
                                    >
                                        {{ operatorLabel(op) }}
                                    </option>
                                </optgroup>
                                <optgroup
                                    v-if="deltaOperators.length > 0"
                                    label="Change vs. previous check"
                                >
                                    <option
                                        v-for="op in deltaOperators"
                                        :key="op"
                                        :value="op"
                                    >
                                        {{ operatorLabel(op) }}
                                    </option>
                                </optgroup>
                            </select>
                        </div>

                        <div class="flex flex-col gap-1">
                            <label
                                :for="thresholdInputId"
                                class="text-xs font-medium text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'alerts.threshold') }}
                                <span v-if="thresholdUnitHint">({{ thresholdUnitHint }})</span>
                            </label>
                            <input
                                :id="thresholdInputId"
                                v-model.number="formThreshold"
                                type="number"
                                step="any"
                                required
                                data-tabula-alert-threshold
                                :aria-invalid="Boolean(localThresholdError || automations.fieldErrors.value['condition.threshold']?.[0])"
                                :aria-describedby="
                                    localThresholdError || automations.fieldErrors.value['condition.threshold']?.[0]
                                        ? thresholdErrId
                                        : undefined
                                "
                                class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                            <p
                                v-if="localThresholdError || automations.fieldErrors.value['condition.threshold']?.[0]"
                                :id="thresholdErrId"
                                role="alert"
                                class="text-xs text-tabula-danger"
                            >
                                {{ localThresholdError ?? automations.fieldErrors.value['condition.threshold']?.[0] }}
                            </p>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <button
                            type="button"
                            data-tabula-alert-test-btn
                            :disabled="automations.isTestingAlert.value || !hasValidThreshold"
                            class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onTestCondition"
                        >
                            {{
                                automations.isTestingAlert.value
                                    ? translate(props.table.schema.value, plugin.t, 'alerts.testing')
                                    : translate(props.table.schema.value, plugin.t, 'alerts.test_condition')
                            }}
                        </button>
                    </div>

                    <div
                        v-if="automations.lastTestResult.value !== null && testResultBannerText"
                        data-tabula-alert-test-result
                        role="status"
                        class="rounded-md border px-3 py-2 text-xs"
                        :class="
                            automations.lastTestResult.value.requires_baseline
                                ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100'
                                : automations.lastTestResult.value.would_trigger
                                  ? 'border-rose-300 bg-rose-50 text-rose-900 dark:border-rose-700 dark:bg-rose-950/40 dark:text-rose-100'
                                  : 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-100'
                        "
                    >
                        {{ testResultBannerText }}
                    </div>
                </div>

                <!-- Anti-Spam & Cadence -->
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div class="flex flex-col gap-1">
                        <label
                            :for="presetSelectId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'alerts.cadence') }}
                        </label>
                        <select
                            :id="presetSelectId"
                            :value="formCadence.preset"
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onPresetChange"
                        >
                            <option
                                v-for="preset in alertConfig.presets"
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
                            {{ translate(props.table.schema.value, plugin.t, 'alerts.timezone') }}
                        </label>
                        <select
                            :id="timezoneSelectId"
                            v-model="formTimezone"
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            <option v-for="tz in availableTimezones" :key="tz" :value="tz">
                                {{ tz }}
                            </option>
                        </select>
                    </div>

                    <div class="flex flex-col gap-1">
                        <label
                            :for="cooldownInputId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'alerts.cooldown_minutes') }}
                        </label>
                        <input
                            :id="cooldownInputId"
                            v-model.number="formCooldownMinutes"
                            type="number"
                            :min="alertConfig.min_cooldown_minutes"
                            max="10080"
                            data-tabula-alert-cooldown
                            :aria-invalid="Boolean(automations.fieldErrors.value['condition.cooldown_minutes']?.[0])"
                            :aria-describedby="
                                automations.fieldErrors.value['condition.cooldown_minutes']?.[0]
                                    ? cooldownErrId
                                    : undefined
                            "
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                        <p
                            v-if="automations.fieldErrors.value['condition.cooldown_minutes']?.[0]"
                            :id="cooldownErrId"
                            role="alert"
                            class="text-xs text-tabula-danger"
                        >
                            {{ automations.fieldErrors.value['condition.cooldown_minutes']?.[0] }}
                        </p>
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
                            class="min-h-9 w-24 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                    </div>

                    <div v-if="formCadence.preset !== 'hourly'" class="flex flex-col gap-1">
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
                            class="min-h-9 w-20 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                    </div>

                    <div class="flex flex-col gap-1">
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
                            class="min-h-9 w-20 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                    </div>
                </div>

                <div class="flex flex-col gap-2">
                    <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-medium text-tabula-text">
                        <input
                            :id="stateChangeId"
                            v-model="formOnlyOnStateChange"
                            type="checkbox"
                            data-tabula-alert-state-change
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'alerts.only_on_state_change') }}</span>
                    </label>

                    <label
                        v-if="alertConfig.allow_recovery_notification"
                        class="inline-flex cursor-pointer items-center gap-2 text-xs font-medium text-tabula-text"
                    >
                        <input
                            :id="recoveryId"
                            v-model="formNotifyOnRecovery"
                            type="checkbox"
                            data-tabula-alert-recovery
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'alerts.notify_on_recovery') }}</span>
                    </label>
                </div>

                <!-- Delivery Channel & Recipients -->
                <div class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-3">
                    <div class="flex flex-col gap-1">
                        <label
                            :for="channelSelectId"
                            class="text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'alerts.channel') }}
                        </label>
                        <select
                            :id="channelSelectId"
                            v-model="formChannel"
                            data-tabula-alert-channel
                            :aria-describedby="activeEnterpriseChannelMeta ? channelHintId : undefined"
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onChannelChange"
                        >
                            <option
                                v-for="ch in alertConfig.channels"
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

                    <div v-if="effectiveTargetMode === 'self_only'">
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
                            <span>{{ translate(props.table.schema.value, plugin.t, 'alerts.recipients') }}</span>
                            <span>{{ formRecipients.length }} / {{ alertConfig.max_recipients }}</span>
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
                            :aria-label="translate(props.table.schema.value, plugin.t, 'alerts.recipients')"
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
                                {{ translate(props.table.schema.value, plugin.t, 'alerts.recipients') }}
                            </label>
                            <span>{{ formRecipients.length }} / {{ alertConfig.max_recipients }}</span>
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
                                class="min-h-9 flex-1 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @keydown="onRecipientKeydown"
                            />
                            <button
                                type="button"
                                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="addRecipientChip"
                            >
                                Add
                            </button>
                        </div>

                        <p
                            v-if="alertConfig.allowed_recipient_domains.length > 0"
                            class="text-[11px] text-tabula-muted"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'scheduled_reports.allowed_domains', {
                                    domains: alertConfig.allowed_recipient_domains.map((d) => `@${d}`).join(', '),
                                })
                            }}
                        </p>

                        <div v-if="formRecipients.length > 0" class="flex flex-wrap gap-1.5">
                            <span
                                v-for="entry in formRecipients"
                                :key="entry"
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

                <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="showListTab"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                    </button>
                    <button
                        type="submit"
                        data-tabula-alert-submit
                        :disabled="automations.isSubmitting.value"
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                    >
                        {{
                            automations.isSubmitting.value
                                ? translate(props.table.schema.value, plugin.t, 'actions.processing')
                                : editingAlertId !== null
                                  ? translate(props.table.schema.value, plugin.t, 'alerts.update')
                                  : translate(props.table.schema.value, plugin.t, 'alerts.save')
                        }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
