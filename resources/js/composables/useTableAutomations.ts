import { shallowRef, toValue, type MaybeRefOrGetter, type Ref } from 'vue'
import { resolveHttpErrorMessage } from '../formatters'
import { generateIdempotencyKey, TableHttpError } from '../transports/types'
import { cleanFilterMap } from '../utils/queryState'
import type {
    AlertConditionInput,
    AlertMetricSchema,
    AlertMutationResponse,
    AlertOperator,
    AutomationQuota,
    AutomationStatus,
    CreateAlertInput,
    CreateScheduleInput,
    DeleteAutomationResponse,
    DeliveryChannelSchema,
    ListAlertsResponse,
    ListSchedulesResponse,
    RunScheduleNowResponse,
    ScheduleCadenceConfig,
    ScheduleCadencePreset,
    ScheduledReportRecordSchema,
    ScheduleMutationResponse,
    TableAlertRecordSchema,
    TestAlertInput,
    TestAlertResult,
    UpdateAlertInput,
    UpdateScheduleInput,
} from '../types/automations'
import type { TabulaTranslator, UseServerTableReturn } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { TableTransport, WriteRequestOptions } from '../types/transport'
import type { SavedViewStateSchema, SetOperationPayload, TableEndpoints } from '../types/wire'

export interface UseTableAutomationsOptions {
    endpoints: MaybeRefOrGetter<TableEndpoints>
    schema?: MaybeRefOrGetter<TableSchema> | undefined
    pluginTranslator?: TabulaTranslator | undefined
    mutateSet?:
        | (<TResponse = unknown>(
              payload: SetOperationPayload,
              options?: WriteRequestOptions,
          ) => Promise<TResponse>)
        | undefined
    transport?: TableTransport | undefined
    onError?: ((error: Error) => void) | undefined
}

export interface UseTableAutomationsReturn {
    schedules: Readonly<Ref<readonly ScheduledReportRecordSchema[]>>
    alerts: Readonly<Ref<readonly TableAlertRecordSchema[]>>
    scheduleQuota: Readonly<Ref<AutomationQuota | null>>
    alertQuota: Readonly<Ref<AutomationQuota | null>>
    isLoadingSchedules: Readonly<Ref<boolean>>
    isLoadingAlerts: Readonly<Ref<boolean>>
    isSubmitting: Readonly<Ref<boolean>>
    isTestingAlert: Readonly<Ref<boolean>>
    error: Readonly<Ref<string | null>>
    fieldErrors: Readonly<Ref<Record<string, string[]>>>
    lastTestResult: Readonly<Ref<TestAlertResult | null>>
    clearErrors: () => void
    fetchSchedules: () => Promise<readonly ScheduledReportRecordSchema[] | null>
    createSchedule: (input: CreateScheduleInput) => Promise<ScheduledReportRecordSchema | null>
    updateSchedule: (
        scheduleId: string,
        input: UpdateScheduleInput,
    ) => Promise<ScheduledReportRecordSchema | null>
    deleteSchedule: (scheduleId: string) => Promise<boolean>
    toggleSchedule: (
        scheduleId: string,
        isEnabled: boolean,
    ) => Promise<ScheduledReportRecordSchema | null>
    runScheduleNow: (scheduleId: string) => Promise<RunScheduleNowResponse | null>
    fetchAlerts: () => Promise<readonly TableAlertRecordSchema[] | null>
    createAlert: (input: CreateAlertInput) => Promise<TableAlertRecordSchema | null>
    updateAlert: (
        alertId: string,
        input: UpdateAlertInput,
    ) => Promise<TableAlertRecordSchema | null>
    deleteAlert: (alertId: string) => Promise<boolean>
    toggleAlert: (alertId: string, isEnabled: boolean) => Promise<TableAlertRecordSchema | null>
    testAlert: (input: TestAlertInput) => Promise<TestAlertResult | null>
}

export function useTableAutomations(
    options: UseTableAutomationsOptions,
): UseTableAutomationsReturn {
    const schedules = shallowRef<readonly ScheduledReportRecordSchema[]>([])
    const alerts = shallowRef<readonly TableAlertRecordSchema[]>([])
    const scheduleQuota = shallowRef<AutomationQuota | null>(null)
    const alertQuota = shallowRef<AutomationQuota | null>(null)
    const isLoadingSchedules = shallowRef(false)
    const isLoadingAlerts = shallowRef(false)
    const isSubmitting = shallowRef(false)
    const isTestingAlert = shallowRef(false)
    const error = shallowRef<string | null>(null)
    const fieldErrors = shallowRef<Record<string, string[]>>({})
    const lastTestResult = shallowRef<TestAlertResult | null>(null)

    let schedulesSeq = 0
    let alertsSeq = 0
    let testSeq = 0
    let pendingSubmits = 0

    function clearErrors(): void {
        error.value = null
        fieldErrors.value = {}
    }

    function captureError(err: unknown): Error {
        const errObj = err instanceof Error ? err : new Error(String(err))
        error.value = resolveHttpErrorMessage(
            err,
            options.schema ? toValue(options.schema) : null,
            options.pluginTranslator,
            'errors.generic',
        )
        fieldErrors.value =
            err instanceof TableHttpError && err.status === 422 ? { ...err.errors } : {}
        options.onError?.(errObj)
        return errObj
    }

    async function dispatchSet<TResponse>(
        payload: SetOperationPayload,
        writeOptions?: WriteRequestOptions,
    ): Promise<TResponse> {
        const setEndpoint = toValue(options.endpoints).set
        if (!setEndpoint) {
            throw new Error('Table set endpoint is not configured.')
        }
        if (options.mutateSet) {
            return await options.mutateSet<TResponse>(payload, writeOptions)
        }
        if (options.transport) {
            return await options.transport.mutateSet<TResponse>(setEndpoint, payload, writeOptions)
        }
        throw new Error('useTableAutomations requires mutateSet or transport.')
    }

    async function runMutation<TResult>(fn: () => Promise<TResult>): Promise<TResult | null> {
        clearErrors()
        pendingSubmits++
        isSubmitting.value = true
        try {
            return await fn()
        } catch (err) {
            captureError(err)
            return null
        } finally {
            pendingSubmits--
            if (pendingSubmits === 0) {
                isSubmitting.value = false
            }
        }
    }

    async function fetchSchedules(): Promise<readonly ScheduledReportRecordSchema[] | null> {
        const seq = ++schedulesSeq
        clearErrors()
        isLoadingSchedules.value = true
        try {
            const response = await dispatchSet<ListSchedulesResponse>({
                operation: 'list_schedules',
            })
            if (seq !== schedulesSeq) {
                return response.schedules
            }
            schedules.value = response.schedules
            scheduleQuota.value = response.quota
            return response.schedules
        } catch (err) {
            if (seq === schedulesSeq) {
                captureError(err)
            }
            return null
        } finally {
            if (seq === schedulesSeq) {
                isLoadingSchedules.value = false
            }
        }
    }

    async function createSchedule(
        input: CreateScheduleInput,
    ): Promise<ScheduledReportRecordSchema | null> {
        return await runMutation(async () => {
            const response = await dispatchSet<ScheduleMutationResponse>(
                {
                    operation: 'create_schedule',
                    ...input,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            schedules.value = [response.schedule, ...schedules.value]
            if (scheduleQuota.value) {
                scheduleQuota.value = {
                    used: scheduleQuota.value.used + 1,
                    max: scheduleQuota.value.max,
                }
            }
            return response.schedule
        })
    }

    async function updateSchedule(
        scheduleId: string,
        input: UpdateScheduleInput,
    ): Promise<ScheduledReportRecordSchema | null> {
        return await runMutation(async () => {
            const response = await dispatchSet<ScheduleMutationResponse>(
                {
                    operation: 'update_schedule',
                    schedule_id: scheduleId,
                    ...input,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            schedules.value = schedules.value.map((item) =>
                item.id === scheduleId ? response.schedule : item,
            )
            return response.schedule
        })
    }

    async function deleteSchedule(scheduleId: string): Promise<boolean> {
        const res = await runMutation(async () => {
            await dispatchSet<DeleteAutomationResponse>(
                {
                    operation: 'delete_schedule',
                    schedule_id: scheduleId,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            const prevCount = schedules.value.length
            schedules.value = schedules.value.filter((item) => item.id !== scheduleId)
            if (scheduleQuota.value && schedules.value.length < prevCount) {
                scheduleQuota.value = {
                    used: Math.max(0, scheduleQuota.value.used - 1),
                    max: scheduleQuota.value.max,
                }
            }
            return true
        })
        return res === true
    }

    async function toggleSchedule(
        scheduleId: string,
        isEnabled: boolean,
    ): Promise<ScheduledReportRecordSchema | null> {
        return await runMutation(async () => {
            const response = await dispatchSet<ScheduleMutationResponse>(
                {
                    operation: 'toggle_schedule',
                    schedule_id: scheduleId,
                    is_enabled: isEnabled,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            schedules.value = schedules.value.map((item) =>
                item.id === scheduleId ? response.schedule : item,
            )
            return response.schedule
        })
    }

    async function runScheduleNow(scheduleId: string): Promise<RunScheduleNowResponse | null> {
        return await runMutation(async () => {
            return await dispatchSet<RunScheduleNowResponse>(
                {
                    operation: 'run_schedule_now',
                    schedule_id: scheduleId,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
        })
    }

    async function fetchAlerts(): Promise<readonly TableAlertRecordSchema[] | null> {
        const seq = ++alertsSeq
        clearErrors()
        isLoadingAlerts.value = true
        try {
            const response = await dispatchSet<ListAlertsResponse>({
                operation: 'list_alerts',
            })
            if (seq !== alertsSeq) {
                return response.alerts
            }
            alerts.value = response.alerts
            alertQuota.value = response.quota
            return response.alerts
        } catch (err) {
            if (seq === alertsSeq) {
                captureError(err)
            }
            return null
        } finally {
            if (seq === alertsSeq) {
                isLoadingAlerts.value = false
            }
        }
    }

    async function createAlert(input: CreateAlertInput): Promise<TableAlertRecordSchema | null> {
        return await runMutation(async () => {
            const response = await dispatchSet<AlertMutationResponse>(
                {
                    operation: 'create_alert',
                    ...input,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            alerts.value = [response.alert, ...alerts.value]
            if (alertQuota.value) {
                alertQuota.value = {
                    used: alertQuota.value.used + 1,
                    max: alertQuota.value.max,
                }
            }
            return response.alert
        })
    }

    async function updateAlert(
        alertId: string,
        input: UpdateAlertInput,
    ): Promise<TableAlertRecordSchema | null> {
        return await runMutation(async () => {
            const response = await dispatchSet<AlertMutationResponse>(
                {
                    operation: 'update_alert',
                    alert_id: alertId,
                    ...input,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            alerts.value = alerts.value.map((item) =>
                item.id === alertId ? response.alert : item,
            )
            return response.alert
        })
    }

    async function deleteAlert(alertId: string): Promise<boolean> {
        const res = await runMutation(async () => {
            await dispatchSet<DeleteAutomationResponse>(
                {
                    operation: 'delete_alert',
                    alert_id: alertId,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            const prevCount = alerts.value.length
            alerts.value = alerts.value.filter((item) => item.id !== alertId)
            if (alertQuota.value && alerts.value.length < prevCount) {
                alertQuota.value = {
                    used: Math.max(0, alertQuota.value.used - 1),
                    max: alertQuota.value.max,
                }
            }
            return true
        })
        return res === true
    }

    async function toggleAlert(
        alertId: string,
        isEnabled: boolean,
    ): Promise<TableAlertRecordSchema | null> {
        return await runMutation(async () => {
            const response = await dispatchSet<AlertMutationResponse>(
                {
                    operation: 'toggle_alert',
                    alert_id: alertId,
                    is_enabled: isEnabled,
                },
                { idempotencyKey: generateIdempotencyKey() },
            )
            alerts.value = alerts.value.map((item) =>
                item.id === alertId ? response.alert : item,
            )
            return response.alert
        })
    }

    async function testAlert(input: TestAlertInput): Promise<TestAlertResult | null> {
        const seq = ++testSeq
        clearErrors()
        lastTestResult.value = null
        isTestingAlert.value = true
        try {
            const response = await dispatchSet<TestAlertResult>({
                operation: 'test_alert',
                ...input,
            })
            if (seq === testSeq) {
                lastTestResult.value = response
            }
            return response
        } catch (err) {
            if (seq === testSeq) {
                captureError(err)
            }
            return null
        } finally {
            if (seq === testSeq) {
                isTestingAlert.value = false
            }
        }
    }

    return {
        schedules: schedules as Readonly<Ref<readonly ScheduledReportRecordSchema[]>>,
        alerts: alerts as Readonly<Ref<readonly TableAlertRecordSchema[]>>,
        scheduleQuota: scheduleQuota as Readonly<Ref<AutomationQuota | null>>,
        alertQuota: alertQuota as Readonly<Ref<AutomationQuota | null>>,
        isLoadingSchedules: isLoadingSchedules as Readonly<Ref<boolean>>,
        isLoadingAlerts: isLoadingAlerts as Readonly<Ref<boolean>>,
        isSubmitting: isSubmitting as Readonly<Ref<boolean>>,
        isTestingAlert: isTestingAlert as Readonly<Ref<boolean>>,
        error: error as Readonly<Ref<string | null>>,
        fieldErrors: fieldErrors as Readonly<Ref<Record<string, string[]>>>,
        lastTestResult: lastTestResult as Readonly<Ref<TestAlertResult | null>>,
        clearErrors,
        fetchSchedules,
        createSchedule,
        updateSchedule,
        deleteSchedule,
        toggleSchedule,
        runScheduleNow,
        fetchAlerts,
        createAlert,
        updateAlert,
        deleteAlert,
        toggleAlert,
        testAlert,
    }
}

export function buildAutomationViewState<TCells extends Record<string, unknown>>(
    tableState: UseServerTableReturn<TCells>,
    savedViewId?: string | null,
): SavedViewStateSchema {
    if (savedViewId !== undefined && savedViewId !== null && savedViewId !== '') {
        const matched = tableState.views.value.find((view) => view.id === savedViewId)
        if (matched) {
            return { ...matched.state }
        }
    }

    const qs = tableState.queryState.value
    const visible = tableState.schema.value.columns
        .filter((col) => tableState.columnVisibility.value[col.key] !== false)
        .map((col) => col.key)

    return {
        filters: cleanFilterMap(qs.filters),
        search: qs.search,
        sort: qs.sort.map((clause) => ({ ...clause })),
        per_page: qs.per_page,
        tab: qs.tab,
        filter_presets: [...qs.filter_presets],
        group_by: qs.group_by,
        mode: qs.mode,
        columns: {
            visible,
            order: [...tableState.columnOrder.value],
            pinned: {
                left: [...tableState.columnPinning.value.start],
                right: [...tableState.columnPinning.value.end],
            },
        },
    }
}

export function buildDefaultCadence(
    presets: readonly ScheduleCadencePreset[],
): ScheduleCadenceConfig {
    const preset: ScheduleCadencePreset = presets.includes('daily')
        ? 'daily'
        : (presets[0] ?? 'daily')

    return {
        preset,
        hour: preset === 'hourly' ? null : 9,
        minute: 0,
        day_of_week: preset === 'weekly' ? 1 : null,
        day_of_month: preset === 'monthly' ? 1 : null,
    }
}

export function normalizeCadenceForSubmit(
    cadence: ScheduleCadenceConfig,
    allowCustomTime: boolean,
): ScheduleCadenceConfig {
    const minute = allowCustomTime
        ? Math.min(59, Math.max(0, Math.trunc(Number(cadence.minute) || 0)))
        : 0
    const hour =
        cadence.preset === 'hourly'
            ? null
            : allowCustomTime
              ? Math.min(23, Math.max(0, Math.trunc(Number(cadence.hour ?? 9) || 0)))
              : 0

    if (cadence.preset === 'hourly') {
        return {
            preset: 'hourly',
            hour: null,
            minute,
        }
    }

    if (cadence.preset === 'weekly') {
        const rawDow = Math.trunc(Number(cadence.day_of_week ?? 1))
        return {
            preset: 'weekly',
            hour,
            minute,
            day_of_week: Math.min(6, Math.max(0, Number.isFinite(rawDow) ? rawDow : 1)),
        }
    }

    if (cadence.preset === 'monthly') {
        const rawDom = Math.trunc(Number(cadence.day_of_month ?? 1))
        return {
            preset: 'monthly',
            hour,
            minute,
            day_of_month: Math.min(28, Math.max(1, Number.isFinite(rawDom) ? rawDom : 1)),
        }
    }

    return {
        preset: cadence.preset,
        hour,
        minute,
    }
}

export const WEEKDAY_OPTIONS = [
    { value: 0, label: 'Sunday' },
    { value: 1, label: 'Monday' },
    { value: 2, label: 'Tuesday' },
    { value: 3, label: 'Wednesday' },
    { value: 4, label: 'Thursday' },
    { value: 5, label: 'Friday' },
    { value: 6, label: 'Saturday' },
] as const

const WEEKDAY_NAMES = [
    'Sundays',
    'Mondays',
    'Tuesdays',
    'Wednesdays',
    'Thursdays',
    'Fridays',
    'Saturdays',
] as const

export function resolveEffectiveTargetMode(
    channel: DeliveryChannelSchema | undefined,
    allowTeamRecipients: boolean,
): DeliveryChannelSchema['target_mode'] {
    if (!channel) {
        return 'self_only'
    }
    if (
        !allowTeamRecipients &&
        (channel.target_mode === 'emails' || channel.target_mode === 'users_or_emails')
    ) {
        return 'self_only'
    }
    return channel.target_mode
}

export function parseRecipientDraftTokens(draft: string): string[] {
    return draft
        .split(',')
        .map((part) => part.trim())
        .filter((part) => part !== '')
}

export function applyCadencePresetChange(
    current: ScheduleCadenceConfig,
    nextPreset: ScheduleCadencePreset,
): ScheduleCadenceConfig {
    return {
        ...current,
        preset: nextPreset,
        hour: nextPreset === 'hourly' ? null : (current.hour ?? 9),
        day_of_week: nextPreset === 'weekly' ? (current.day_of_week ?? 1) : null,
        day_of_month: nextPreset === 'monthly' ? (current.day_of_month ?? 1) : null,
    }
}

export function collectRemainingFieldErrors(
    fieldErrors: Readonly<Record<string, readonly string[]>>,
    handledKeys: readonly string[],
): string[] {
    const handled = new Set(handledKeys)
    const messages: string[] = []
    for (const [key, errs] of Object.entries(fieldErrors)) {
        if (handled.has(key)) {
            continue
        }
        for (const msg of errs) {
            if (msg) {
                messages.push(msg)
            }
        }
    }
    return messages
}

export function formatCadenceSummary(
    cadence: ScheduleCadenceConfig,
    timezone: string,
): string {
    const minuteStr = String(Math.min(59, Math.max(0, cadence.minute ?? 0))).padStart(2, '0')
    const hourStr = String(Math.min(23, Math.max(0, cadence.hour ?? 0))).padStart(2, '0')

    if (cadence.preset === 'hourly') {
        return `Hourly at :${minuteStr} (${timezone})`
    }
    if (cadence.preset === 'daily') {
        return `Daily at ${hourStr}:${minuteStr} (${timezone})`
    }
    if (cadence.preset === 'weekdays') {
        return `Weekdays at ${hourStr}:${minuteStr} (${timezone})`
    }
    if (cadence.preset === 'weekly') {
        const dayLabel = WEEKDAY_NAMES[cadence.day_of_week ?? 1] ?? 'Weekly'
        return `${dayLabel} at ${hourStr}:${minuteStr} (${timezone})`
    }
    return `Day ${cadence.day_of_month ?? 1} monthly at ${hourStr}:${minuteStr} (${timezone})`
}

const FALLBACK_TIMEZONES = [
    'UTC',
    'America/New_York',
    'America/Chicago',
    'America/Denver',
    'America/Los_Angeles',
    'Europe/London',
    'Europe/Berlin',
    'Europe/Paris',
    'Asia/Tokyo',
    'Asia/Singapore',
    'Australia/Sydney',
] as const

let cachedSystemTimezones: readonly string[] | null = null

function resolveSystemTimezones(): readonly string[] {
    if (cachedSystemTimezones !== null) {
        return cachedSystemTimezones
    }
    let zones: string[] = []
    try {
        const intlWithSupported = Intl as unknown as {
            supportedValuesOf?: (key: string) => string[]
        }
        if (typeof intlWithSupported.supportedValuesOf === 'function') {
            zones = intlWithSupported.supportedValuesOf('timeZone')
        }
    } catch {
        zones = []
    }
    cachedSystemTimezones = zones.length > 0 ? zones : [...FALLBACK_TIMEZONES]
    return cachedSystemTimezones
}

export function getAvailableTimezones(
    defaultTimezone?: string,
    selectedTimezone?: string,
): string[] {
    const result = new Set<string>(resolveSystemTimezones())
    if (defaultTimezone && defaultTimezone.trim() !== '') {
        result.add(defaultTimezone)
    }
    if (selectedTimezone && selectedTimezone.trim() !== '') {
        result.add(selectedTimezone)
    }
    result.add('UTC')
    return Array.from(result)
}

export function validateRecipientsLocally(
    channel: DeliveryChannelSchema | undefined,
    recipients: readonly string[],
    allowedDomains: readonly string[],
    maxRecipients: number,
): { recipients: string[]; error: string | null } {
    if (!channel || channel.target_mode === 'self_only') {
        return { recipients: ['self'], error: null }
    }

    const deduped = Array.from(
        new Set(recipients.map((entry) => entry.trim()).filter((entry) => entry !== '')),
    )

    if (deduped.length > maxRecipients) {
        return {
            recipients: deduped,
            error: `Maximum ${maxRecipients} recipients allowed.`,
        }
    }

    if (channel.target_mode === 'select_targets') {
        const allowedKeys = new Set((channel.targets ?? []).map((t) => t.key))
        const invalid = deduped.find((entry) => !allowedKeys.has(entry))
        if (invalid !== undefined) {
            return {
                recipients: deduped,
                error: `Target "${invalid}" is not in the allowlisted channel targets.`,
            }
        }
        return { recipients: deduped, error: null }
    }

    const normalizedDomains = allowedDomains
        .map((domain) => domain.trim().toLowerCase())
        .filter((domain) => domain !== '')

    for (const entry of deduped) {
        if (entry === 'self') {
            continue
        }
        if (channel.target_mode === 'users_or_emails' && entry.startsWith('user:')) {
            if (entry.slice(5).trim() === '') {
                return { recipients: deduped, error: 'Invalid user recipient identifier.' }
            }
            continue
        }

        const emailMatch = /^[^\s@]+@([^\s@]+\.[^\s@]+)$/.exec(entry)
        if (!emailMatch) {
            return {
                recipients: deduped,
                error: `"${entry}" is not a valid email address.`,
            }
        }

        if (normalizedDomains.length > 0) {
            const domain = (emailMatch[1] ?? '').toLowerCase()
            if (!normalizedDomains.includes(domain)) {
                return {
                    recipients: deduped,
                    error: `Email domain "${domain}" is not allowed (${normalizedDomains.join(', ')}).`,
                }
            }
        }
    }

    return { recipients: deduped, error: null }
}

export function getAutomationStatusTone(status: AutomationStatus): string {
    if (status === 'active') {
        return 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-200'
    }
    if (status === 'paused_unauthorized') {
        return 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200'
    }
    if (status === 'paused_failed') {
        return 'border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-700 dark:bg-rose-950/40 dark:text-rose-200'
    }
    return 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted'
}

const OPERATOR_SYMBOLS: Record<AlertOperator, string> = {
    gt: '>',
    gte: '>=',
    lt: '<',
    lte: '<=',
    eq: '==',
    neq: '!=',
    delta_gt: '+ >',
    delta_lt: '- <',
    delta_pct_gt: '+% >',
    delta_pct_lt: '-% <',
}

export function formatAlertConditionSummary(
    condition: AlertConditionInput,
    metrics: readonly AlertMetricSchema[],
): string {
    const metric = metrics.find((m) => m.key === condition.metric)
    const metricLabel = metric?.label ?? condition.metric
    const opSymbol = OPERATOR_SYMBOLS[condition.operator] ?? condition.operator
    return `${metricLabel} ${opSymbol} ${condition.threshold}`
}
