import { onScopeDispose, shallowRef, watch, type Ref } from 'vue'
import { resolveHttpErrorMessage, translate } from '../formatters'
import { TableHttpError } from '../transports/types'
import type {
    ActiveBreakGlassReveal,
    BreakGlassQuotaInfo,
    BreakGlassRevealSubmitInput,
    PendingBreakGlassRevealRequest,
    UseBreakGlassRevealOptions,
    UseBreakGlassRevealReturn,
} from '../types/components'
import type { BreakGlassRevealSchema } from '../types/schema'
import type {
    BreakGlassAuditCopyRequestPayload,
    BreakGlassRevealRequestPayload,
    BreakGlassRevealResponse,
} from '../types/wire'
import { sanitizeSafeUrl } from '../utils/url'

export function buildBreakGlassCellKey(rowKey: string, columnKey: string): string {
    return `${rowKey}\0${columnKey}`
}

export function isBreakGlassNoteRequired(
    config: BreakGlassRevealSchema,
    reasonCode: string | null | undefined,
): boolean {
    if (!config.allow_custom_note) {
        return false
    }
    if (config.reason_codes.length === 0) {
        return config.reason_required
    }
    const normalizedCode = typeof reasonCode === 'string' ? reasonCode.trim() : ''
    const matchedPreset = config.reason_codes.find((preset) => preset.code === normalizedCode)
    return matchedPreset?.requires_note === true
}

export function validateBreakGlassJustification(
    config: BreakGlassRevealSchema,
    input?: BreakGlassRevealSubmitInput,
): Record<string, string[]> {
    const errors: Record<string, string[]> = {}
    const rawCode = typeof input?.reasonCode === 'string' ? input.reasonCode.trim() : ''
    const rawNote = typeof input?.reasonNote === 'string' ? input.reasonNote.trim() : ''

    if (config.reason_codes.length > 0) {
        if (rawCode === '') {
            errors['reason_code'] = ['Please select a reason for revealing this value.']
        } else if (!config.reason_codes.some((preset) => preset.code === rawCode)) {
            errors['reason_code'] = ['Selected reason is not valid.']
        }
    }

    if (!config.allow_custom_note) {
        if (rawNote !== '') {
            errors['reason_note'] = ['Custom justification notes are not allowed for this column.']
        }
        return errors
    }

    const noteRequired = isBreakGlassNoteRequired(config, rawCode)
    const minLength = Math.max(0, Math.floor(config.reason_min_length))
    const maxLength = Math.max(0, Math.floor(config.reason_max_length))

    if (noteRequired && rawNote === '') {
        errors['reason_note'] = ['Please provide a justification note.']
    } else if ((noteRequired || rawNote !== '') && minLength > 0 && rawNote.length < minLength) {
        errors['reason_note'] = [`Justification must be at least ${minLength} characters.`]
    } else if (maxLength > 0 && rawNote.length > maxLength) {
        errors['reason_note'] = [`Justification must not exceed ${maxLength} characters.`]
    }

    return errors
}

function sanitizeReauthUrl(rawUrl: string | null | undefined): string | null {
    const safe = sanitizeSafeUrl(rawUrl)
    if (safe === '' || safe.startsWith('//') || safe.startsWith('/\\')) {
        return null
    }
    return safe
}

function isGenericUnauthorizedText(value: string): boolean {
    const normalized = value.trim().toLowerCase()
    return normalized === 'forbidden' || normalized === 'unauthorized' || normalized === 'http 403'
}

function readServerErrorMessage(err: TableHttpError): string | null {
    const payloadMsg = err.payload?.message
    if (typeof payloadMsg === 'string' && payloadMsg.trim() !== '') {
        if (err.status === 403 && isGenericUnauthorizedText(payloadMsg)) {
            return null
        }
        return payloadMsg
    }
    const msg = err.message.trim()
    if (msg === '') {
        return null
    }
    if (err.status === 403 && isGenericUnauthorizedText(msg)) {
        return null
    }
    return err.message
}

/**
 * Ephemeral break-glass PII reveal state manager.
 *
 * ZERO-LEAK INVARIANT: revealed plaintext values are kept solely inside a component-scoped
 * `shallowRef<ReadonlyMap>` and are never written to `TableRow.cells`, QueryClient caches,
 * URL state, or Web Storage.
 */
export function useBreakGlassReveal<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UseBreakGlassRevealOptions<TCells>): UseBreakGlassRevealReturn {
    const pendingRequest = shallowRef<PendingBreakGlassRevealRequest | null>(null)
    const activeReveals = shallowRef<ReadonlyMap<string, ActiveBreakGlassReveal>>(new Map())
    const isSubmitting = shallowRef(false)
    const submitError = shallowRef<string | null>(null)
    const validationErrors = shallowRef<Record<string, string[]>>({})
    const stepUpRequired = shallowRef(false)
    const reauthUrl = shallowRef<string | null>(null)
    const lastQuota = shallowRef<BreakGlassQuotaInfo | null>(null)
    const copiedCellKey = shallowRef<string | null>(null)
    const nowMs = shallowRef<number>(Date.now())

    let disposed = false
    let submitEpoch = 0
    let hadCapabilityOnOpen = false
    let hadRowOnOpen = false
    let ticker: ReturnType<typeof setInterval> | undefined
    let listenersAttached = false
    let copiedTimer: ReturnType<typeof setTimeout> | undefined

    function tr(key: string, params?: Record<string, string | number>): string {
        return translate(options.schema.value, options.t, key, params)
    }

    function clearCopiedTimer(): void {
        if (copiedTimer !== undefined) {
            clearTimeout(copiedTimer)
            copiedTimer = undefined
        }
    }

    function stopTicker(): void {
        if (ticker !== undefined) {
            clearInterval(ticker)
            ticker = undefined
        }
    }

    function handleVisibilityChange(): void {
        if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
            remaskMatching((entry) => entry.blurOnWindowLoseFocus)
        }
    }

    function handleWindowBlur(): void {
        remaskMatching((entry) => entry.blurOnWindowLoseFocus)
    }

    function handleBeforePrint(): void {
        remaskMatching((entry) => entry.remaskOnPrint)
    }

    function attachWindowListeners(): void {
        if (listenersAttached) {
            return
        }
        if (typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', handleVisibilityChange)
        }
        if (typeof window !== 'undefined') {
            window.addEventListener('blur', handleWindowBlur)
            window.addEventListener('beforeprint', handleBeforePrint)
        }
        listenersAttached = true
    }

    function detachWindowListeners(): void {
        if (!listenersAttached) {
            return
        }
        if (typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', handleVisibilityChange)
        }
        if (typeof window !== 'undefined') {
            window.removeEventListener('blur', handleWindowBlur)
            window.removeEventListener('beforeprint', handleBeforePrint)
        }
        listenersAttached = false
    }

    function tick(): void {
        const currentNow = Date.now()
        nowMs.value = currentNow
        if (activeReveals.value.size === 0) {
            syncRuntimeLifecycle()
            return
        }

        let hasExpired = false
        for (const entry of activeReveals.value.values()) {
            if (entry.expiresAtMs <= currentNow) {
                hasExpired = true
                break
            }
        }
        if (hasExpired) {
            remaskMatching((entry) => entry.expiresAtMs <= currentNow)
        }
    }

    function syncRuntimeLifecycle(): void {
        if (activeReveals.value.size > 0 && !disposed) {
            if (ticker === undefined) {
                ticker = setInterval(tick, 250)
            }
            attachWindowListeners()
        } else {
            stopTicker()
            detachWindowListeners()
        }
    }

    function remaskMatching(predicate: (entry: ActiveBreakGlassReveal) => boolean): void {
        if (activeReveals.value.size === 0) {
            syncRuntimeLifecycle()
            return
        }

        const next = new Map<string, ActiveBreakGlassReveal>()
        let removedAny = false
        let clearedCopied = false

        for (const [key, entry] of activeReveals.value.entries()) {
            if (predicate(entry)) {
                removedAny = true
                if (copiedCellKey.value === key) {
                    clearedCopied = true
                }
            } else {
                next.set(key, entry)
            }
        }

        if (!removedAny) {
            return
        }

        activeReveals.value = next
        if (clearedCopied) {
            clearCopiedTimer()
            copiedCellKey.value = null
        }
        syncRuntimeLifecycle()
    }

    function remask(rowKey: string, columnKey: string): void {
        const key = buildBreakGlassCellKey(rowKey, columnKey)
        if (!activeReveals.value.has(key)) {
            return
        }
        remaskMatching((entry) => entry.rowKey === rowKey && entry.columnKey === columnKey)
    }

    function remaskAll(): void {
        clearCopiedTimer()
        copiedCellKey.value = null
        if (activeReveals.value.size > 0) {
            activeReveals.value = new Map()
        }
        syncRuntimeLifecycle()
    }

    function getReveal(rowKey: string, columnKey: string): ActiveBreakGlassReveal | null {
        const entry = activeReveals.value.get(buildBreakGlassCellKey(rowKey, columnKey))
        if (!entry) {
            return null
        }
        if (entry.expiresAtMs <= nowMs.value || entry.expiresAtMs <= Date.now()) {
            return null
        }
        return entry
    }

    function resetPromptFeedback(): void {
        submitError.value = null
        validationErrors.value = {}
        stepUpRequired.value = false
        reauthUrl.value = null
    }

    function openRevealPrompt(request: PendingBreakGlassRevealRequest): void {
        if (disposed) {
            return
        }
        submitEpoch++
        isSubmitting.value = false
        resetPromptFeedback()
        hadCapabilityOnOpen = options.schema.value.capabilities.break_glass_reveal === true
        hadRowOnOpen = options.rows.value.some((row) => row._key === request.rowKey)
        pendingRequest.value = request
    }

    function cancelRevealPrompt(): void {
        submitEpoch++
        pendingRequest.value = null
        isSubmitting.value = false
        hadCapabilityOnOpen = false
        hadRowOnOpen = false
        resetPromptFeedback()
    }

    function buildRequestPayload(
        target: PendingBreakGlassRevealRequest,
        input?: BreakGlassRevealSubmitInput,
    ): BreakGlassRevealRequestPayload {
        const rawCode = typeof input?.reasonCode === 'string' ? input.reasonCode.trim() : ''
        const rawNote = typeof input?.reasonNote === 'string' ? input.reasonNote.trim() : ''

        return {
            row_key: target.rowKey,
            column: target.columnKey,
            reason_code: rawCode !== '' ? rawCode : null,
            reason_note: rawNote !== '' ? rawNote : null,
        }
    }

    function mapHttpError(err: unknown, validateOnly?: string[]): void {
        if (!(err instanceof TableHttpError)) {
            stepUpRequired.value = false
            reauthUrl.value = null
            submitError.value = resolveHttpErrorMessage(
                err,
                options.schema.value,
                options.t,
                'errors.generic',
            )
            return
        }

        if (err.status === 403 && err.code === 'step_up_auth_required') {
            stepUpRequired.value = true
            reauthUrl.value = sanitizeReauthUrl(err.payload?.reauth_url)
            submitError.value = readServerErrorMessage(err) ?? tr('errors.step_up_auth_required')
            return
        }

        stepUpRequired.value = false
        reauthUrl.value = null

        if (err.status === 403) {
            submitError.value = resolveHttpErrorMessage(
                err,
                options.schema.value,
                options.t,
                'errors.unauthorized',
            )
            return
        }

        if (err.status === 422) {
            const incoming = err.errors
            if (validateOnly && validateOnly.length > 0) {
                const next = { ...validationErrors.value }
                for (const field of validateOnly) {
                    delete next[field]
                    const fieldErrors = incoming[field]
                    if (fieldErrors && fieldErrors.length > 0) {
                        next[field] = fieldErrors
                    }
                }
                validationErrors.value = next
            } else {
                validationErrors.value = incoming
            }

            const nonInputError =
                incoming['row_key']?.[0] ??
                incoming['column']?.[0] ??
                (Object.keys(incoming).length === 0 ? readServerErrorMessage(err) : null)
            submitError.value = nonInputError
            return
        }

        if (err.status === 429) {
            const payload = err.payload
            const limit = typeof payload?.limit === 'number' ? payload.limit : null
            const remaining = typeof payload?.remaining === 'number' ? payload.remaining : 0
            const resetAt =
                err.resetAt ?? (typeof payload?.reset_at === 'string' ? payload.reset_at : null)
            const scope = typeof payload?.scope === 'string' ? payload.scope : 'actor'
            if (limit !== null || resetAt !== null) {
                lastQuota.value = { limit, remaining, reset_at: resetAt, scope }
            }
            submitError.value =
                readServerErrorMessage(err) ??
                tr('errors.pii_reveal_rate_limited', {
                    seconds: err.retryAfter ?? 0,
                    retry_after: err.retryAfter ?? 0,
                })
            return
        }

        if (err.status === 503) {
            if (err.code === 'audit_store_unavailable') {
                submitError.value =
                    readServerErrorMessage(err) ?? tr('errors.audit_store_unavailable')
            } else if (err.code === 'pii_reveal_quota_unavailable') {
                submitError.value =
                    readServerErrorMessage(err) ?? tr('errors.pii_reveal_quota_unavailable')
            } else {
                submitError.value = readServerErrorMessage(err) ?? tr('errors.generic')
            }
            return
        }

        submitError.value = readServerErrorMessage(err) ?? tr('errors.generic')
    }

    function isTargetStillAuthorized(target: PendingBreakGlassRevealRequest): boolean {
        if (hadCapabilityOnOpen && options.schema.value.capabilities.break_glass_reveal !== true) {
            return false
        }
        if (hadRowOnOpen) {
            const matched = options.rows.value.find((row) => row._key === target.rowKey)
            if (!matched) {
                return false
            }
            if (matched._interactions?.[target.columnKey]?.includes('break_glass_reveal') !== true) {
                return false
            }
        }
        return true
    }

    async function validateReveal(
        input?: BreakGlassRevealSubmitInput & { validateOnly?: string[] | undefined },
    ): Promise<boolean> {
        const target = pendingRequest.value
        const endpoint = options.endpoints.value.reveal
        if (!target || typeof endpoint !== 'string' || endpoint.trim() === '') {
            return false
        }

        const seq = submitEpoch
        const validateOnly =
            input?.validateOnly && input.validateOnly.length > 0 ? input.validateOnly : undefined

        try {
            await options.httpClient.request<void>({
                url: endpoint,
                method: 'POST',
                body: buildRequestPayload(target, input),
                precognition: validateOnly !== undefined ? { validateOnly } : {},
            })

            if (disposed || seq !== submitEpoch) {
                return false
            }

            if (validateOnly !== undefined) {
                const next = { ...validationErrors.value }
                let changed = false
                for (const field of validateOnly) {
                    if (field in next) {
                        delete next[field]
                        changed = true
                    }
                }
                if (changed) {
                    validationErrors.value = next
                }
            } else {
                validationErrors.value = {}
            }
            submitError.value = null
            stepUpRequired.value = false
            reauthUrl.value = null
            return true
        } catch (err) {
            if (disposed || seq !== submitEpoch) {
                return false
            }
            mapHttpError(err, validateOnly)
            return false
        }
    }

    async function submitReveal(
        input?: BreakGlassRevealSubmitInput,
    ): Promise<ActiveBreakGlassReveal | null> {
        const target = pendingRequest.value
        if (!target || isSubmitting.value || disposed) {
            return null
        }

        const clientErrors = validateBreakGlassJustification(target.config, input)
        if (Object.keys(clientErrors).length > 0) {
            validationErrors.value = clientErrors
            submitError.value = null
            stepUpRequired.value = false
            reauthUrl.value = null
            return null
        }

        const endpoint = options.endpoints.value.reveal
        if (typeof endpoint !== 'string' || endpoint.trim() === '') {
            submitError.value = tr('errors.generic')
            return null
        }

        const seq = ++submitEpoch
        isSubmitting.value = true
        resetPromptFeedback()

        try {
            const response = await options.httpClient.request<BreakGlassRevealResponse>({
                url: endpoint,
                method: 'POST',
                body: buildRequestPayload(target, input),
            })

            if (
                disposed ||
                seq !== submitEpoch ||
                pendingRequest.value === null ||
                !isTargetStillAuthorized(target)
            ) {
                return null
            }

            const currentNow = Date.now()
            nowMs.value = currentNow
            const ttlSeconds = Math.max(
                1,
                Math.floor(response.data.ttl_seconds || target.config.ttl_seconds || 1),
            )
            const entry: ActiveBreakGlassReveal = {
                rowKey: target.rowKey,
                columnKey: target.columnKey,
                auditId: response.data.audit_id,
                value: response.data.value,
                ttlSeconds,
                expiresAt: response.data.expires_at,
                expiresAtMs: currentNow + ttlSeconds * 1000,
                allowCopy: response.data.allow_copy,
                auditCopy: target.config.audit_copy,
                blurOnWindowLoseFocus: target.config.blur_on_window_lose_focus,
                remaskOnPrint: target.config.remask_on_print,
            }

            const next = new Map(activeReveals.value)
            next.set(buildBreakGlassCellKey(target.rowKey, target.columnKey), entry)
            activeReveals.value = next
            syncRuntimeLifecycle()

            if (response.data.quota !== null && response.data.quota !== undefined) {
                lastQuota.value = response.data.quota
            }

            pendingRequest.value = null
            hadCapabilityOnOpen = false
            hadRowOnOpen = false
            resetPromptFeedback()
            return entry
        } catch (err) {
            if (disposed || seq !== submitEpoch) {
                return null
            }
            mapHttpError(err)
            return null
        } finally {
            if (!disposed && seq === submitEpoch) {
                isSubmitting.value = false
            }
        }
    }

    async function auditCopy(rowKey: string, columnKey: string): Promise<void> {
        const entry = getReveal(rowKey, columnKey)
        if (!entry || !entry.allowCopy) {
            return
        }

        const key = buildBreakGlassCellKey(rowKey, columnKey)
        copiedCellKey.value = key
        clearCopiedTimer()
        copiedTimer = setTimeout(() => {
            if (copiedCellKey.value === key) {
                copiedCellKey.value = null
            }
            copiedTimer = undefined
        }, 1500)

        const copyEndpoint = options.endpoints.value.reveal_copy
        if (!entry.auditCopy || typeof copyEndpoint !== 'string' || copyEndpoint.trim() === '') {
            return
        }

        try {
            await options.httpClient.request<void>({
                url: copyEndpoint,
                method: 'POST',
                body: {
                    row_key: rowKey,
                    column: columnKey,
                    audit_id: entry.auditId,
                } satisfies BreakGlassAuditCopyRequestPayload,
            })
        } catch {
            // Swallow audit copy errors gracefully so clipboard feedback remains resilient.
        }
    }

    watch(
        [() => options.schema.value.capabilities.break_glass_reveal, options.rows],
        ([enabled, currentRows]) => {
            const currentPending = pendingRequest.value
            if (currentPending !== null && !isTargetStillAuthorized(currentPending)) {
                cancelRevealPrompt()
            }

            if (activeReveals.value.size === 0) {
                return
            }

            if (enabled !== true) {
                remaskAll()
                return
            }

            const rowsByKey = new Map(currentRows.map((row) => [row._key, row]))
            remaskMatching((entry) => {
                const matched = rowsByKey.get(entry.rowKey)
                if (!matched) {
                    return true
                }
                return (
                    matched._interactions?.[entry.columnKey]?.includes('break_glass_reveal') !== true
                )
            })
        },
        { flush: 'sync' },
    )

    onScopeDispose(() => {
        disposed = true
        submitEpoch++
        pendingRequest.value = null
        isSubmitting.value = false
        resetPromptFeedback()
        remaskAll()
    })

    return {
        pendingRequest: pendingRequest as Readonly<Ref<PendingBreakGlassRevealRequest | null>>,
        activeReveals: activeReveals as Readonly<Ref<ReadonlyMap<string, ActiveBreakGlassReveal>>>,
        isSubmitting: isSubmitting as Readonly<Ref<boolean>>,
        submitError: submitError as Readonly<Ref<string | null>>,
        validationErrors: validationErrors as Readonly<Ref<Record<string, string[]>>>,
        stepUpRequired: stepUpRequired as Readonly<Ref<boolean>>,
        reauthUrl: reauthUrl as Readonly<Ref<string | null>>,
        lastQuota: lastQuota as Readonly<Ref<BreakGlassQuotaInfo | null>>,
        copiedCellKey: copiedCellKey as Readonly<Ref<string | null>>,
        nowMs: nowMs as Readonly<Ref<number>>,
        openRevealPrompt,
        cancelRevealPrompt,
        validateReveal,
        submitReveal,
        remask,
        remaskAll,
        getReveal,
        auditCopy,
    }
}
