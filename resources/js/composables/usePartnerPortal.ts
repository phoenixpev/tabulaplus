import { onScopeDispose, shallowRef, toValue, watch, type MaybeRefOrGetter, type Ref } from 'vue'
import { resolveHttpErrorMessage, translate } from '../formatters'
import { createDefaultHttpClient } from '../transports/httpClient'
import { TableHttpError } from '../transports/types'
import { isAbortError } from '../utils/http'
import { isSameOriginSafeUrl } from '../utils/url'
import type { TabulaTranslator } from '../types/components'
import type { DefaultHttpClientOptions, TableHttpClient } from '../types/transport'
import type {
    PortalBootstrapResponse,
    PortalOtpChallengeMeta,
    PortalOtpRequestResponse,
    PortalOtpVerifyPayload,
    PortalOtpVerifyResponse,
    PortalSessionMeta,
    TableInitialPayload,
} from '../types/wire'

export type PartnerPortalStatus =
    | 'loading'
    | 'otp_required'
    | 'ready'
    | 'signed_out'
    | 'session_expired'
    | 'revoked'
    | 'expired'
    | 'not_found'
    | 'error'

export type PortalTerminationReason = 'logout' | 'session_expired' | 'revoked' | 'expired'

export interface UsePartnerPortalOptions<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    bootstrapUrl: MaybeRefOrGetter<string>
    initialBootstrap?: PortalBootstrapResponse<TCells> | null | undefined
    immediate?: boolean | undefined
    httpClientFactory?: ((options: DefaultHttpClientOptions) => TableHttpClient) | undefined
    pluginTranslator?: TabulaTranslator | undefined
    onSessionTerminated?: ((reason: PortalTerminationReason) => void) | undefined
}

export interface UsePartnerPortalReturn<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    status: Readonly<Ref<PartnerPortalStatus>>
    otpMeta: Readonly<Ref<PortalOtpChallengeMeta | null>>
    sessionMeta: Readonly<Ref<PortalSessionMeta | null>>
    tablePayload: Readonly<Ref<TableInitialPayload<TCells> | null>>
    httpClient: TableHttpClient
    isSendingOtp: Readonly<Ref<boolean>>
    isVerifyingOtp: Readonly<Ref<boolean>>
    isSigningOut: Readonly<Ref<boolean>>
    otpCodeSent: Readonly<Ref<boolean>>
    otpLocked: Readonly<Ref<boolean>>
    otpCooldownSeconds: Readonly<Ref<number>>
    otpError: Readonly<Ref<string | null>>
    errorMessage: Readonly<Ref<string | null>>
    errorCode: Readonly<Ref<string | null>>
    bootstrap: () => Promise<void>
    requestOtp: () => Promise<boolean>
    verifyOtp: (code: string) => Promise<boolean>
    signOut: () => Promise<void>
    handleTableError: (error: Error) => void
}

const SIX_DIGIT_OTP_RE = /^\d{6}$/

export function usePartnerPortal<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: UsePartnerPortalOptions<TCells>): UsePartnerPortalReturn<TCells> {
    const status = shallowRef<PartnerPortalStatus>('loading')
    const otpMeta = shallowRef<PortalOtpChallengeMeta | null>(null)
    const otpEndpoints = shallowRef<{ otp_request: string; otp_verify: string } | null>(null)
    const sessionMeta = shallowRef<PortalSessionMeta | null>(null)
    const tablePayload = shallowRef<TableInitialPayload<TCells> | null>(null)
    const csrfToken = shallowRef<string | null>(null)

    const isSendingOtp = shallowRef(false)
    const isVerifyingOtp = shallowRef(false)
    const isSigningOut = shallowRef(false)
    const otpCodeSent = shallowRef(false)
    const otpLocked = shallowRef(false)
    const otpCooldownSeconds = shallowRef(0)
    const otpError = shallowRef<string | null>(null)
    const errorMessage = shallowRef<string | null>(null)
    const errorCode = shallowRef<string | null>(null)

    const portalHttpClient = (options.httpClientFactory ?? createDefaultHttpClient)({
        portalCsrfToken: () => csrfToken.value,
    })

    let disposed = false
    let requestEpoch = 0
    let activeBootstrapController: AbortController | null = null
    const actionControllers = new Set<AbortController>()
    let cooldownTimer: ReturnType<typeof setInterval> | undefined
    let cooldownEndsAtMs = 0

    function stopCooldownTimer(): void {
        if (cooldownTimer !== undefined) {
            clearInterval(cooldownTimer)
            cooldownTimer = undefined
        }
        cooldownEndsAtMs = 0
        otpCooldownSeconds.value = 0
    }

    function startCooldownTimer(seconds: number): void {
        stopCooldownTimer()
        const normalized = Math.max(0, Math.ceil(seconds))
        if (normalized <= 0 || disposed) {
            return
        }
        cooldownEndsAtMs = Date.now() + normalized * 1000
        otpCooldownSeconds.value = normalized
        cooldownTimer = setInterval(() => {
            if (disposed) {
                stopCooldownTimer()
                return
            }
            const remaining = Math.max(0, Math.ceil((cooldownEndsAtMs - Date.now()) / 1000))
            otpCooldownSeconds.value = remaining
            if (remaining <= 0) {
                stopCooldownTimer()
            }
        }, 1000)
    }

    function clearSessionState(): void {
        csrfToken.value = null
        sessionMeta.value = null
        tablePayload.value = null
    }

    function resolveError(err: unknown, fallbackKey = 'errors.generic'): string {
        return resolveHttpErrorMessage(
            err,
            tablePayload.value?.schema ?? null,
            options.pluginTranslator,
            fallbackKey,
        )
    }

    function transitionTerminal(
        nextStatus: 'signed_out' | 'session_expired' | 'revoked' | 'expired' | 'not_found' | 'error',
        code: string | null,
        message: string,
        terminationReason?: PortalTerminationReason,
    ): void {
        clearSessionState()
        otpCodeSent.value = false
        otpLocked.value = false
        otpError.value = null
        stopCooldownTimer()
        errorCode.value = code
        errorMessage.value = message
        status.value = nextStatus
        if (terminationReason) {
            options.onSessionTerminated?.(terminationReason)
        }
    }

    function applyBootstrap(response: PortalBootstrapResponse<TCells>): void {
        errorCode.value = null
        errorMessage.value = null
        otpError.value = null

        if (response.mode === 'otp_required') {
            clearSessionState()
            otpMeta.value = response.portal
            otpEndpoints.value = response.endpoints
            otpLocked.value = false
            status.value = 'otp_required'
            return
        }

        stopCooldownTimer()
        otpMeta.value = null
        otpEndpoints.value = null
        otpCodeSent.value = false
        otpLocked.value = false
        sessionMeta.value = response.portal
        csrfToken.value = response.portal.csrf_token
        tablePayload.value = response.table
        status.value = 'ready'
    }

    function handlePortalHttpError(err: unknown, phase: 'bootstrap' | 'otp' | 'runtime'): void {
        if (err instanceof TableHttpError) {
            const code = err.code
            if (code === 'portal_revoked') {
                transitionTerminal(
                    'revoked',
                    code,
                    resolveError(err, 'portal.revoked_description'),
                    'revoked',
                )
                return
            }

            if (code === 'portal_expired' || code === 'portal_max_uses_exceeded') {
                transitionTerminal(
                    'expired',
                    code,
                    resolveError(err, 'portal.expired_description'),
                    'expired',
                )
                return
            }

            if (
                code === 'portal_session_expired' ||
                code === 'portal_session_required' ||
                err.status === 401
            ) {
                transitionTerminal(
                    'session_expired',
                    code,
                    resolveError(err, 'portal.session_expired_description'),
                    'session_expired',
                )
                return
            }

            if (code === 'portal_not_found' || (phase !== 'runtime' && err.status === 404)) {
                transitionTerminal(
                    'not_found',
                    code ?? 'portal_not_found',
                    resolveError(err, 'portal.not_found_description'),
                )
                return
            }

            if (phase === 'otp') {
                if (code === 'portal_otp_locked') {
                    otpLocked.value = true
                    otpError.value = resolveError(err, 'portal.otp_locked')
                    if (err.retryAfter !== null) {
                        startCooldownTimer(err.retryAfter)
                    }
                    return
                }

                if (code === 'portal_otp_cooldown') {
                    otpError.value = resolveError(err, 'portal.otp_cooldown')
                    startCooldownTimer(
                        err.retryAfter ?? otpMeta.value?.resend_cooldown_seconds ?? 60,
                    )
                    return
                }

                if (code === 'portal_otp_invalid') {
                    const firstFieldError = err.errors['code']?.[0]
                    otpError.value =
                        firstFieldError ?? resolveError(err, 'portal.otp_invalid')
                    return
                }

                otpError.value = resolveError(err, 'portal.otp_invalid')
                return
            }

            if (phase === 'bootstrap' && err.status === 410) {
                transitionTerminal(
                    'expired',
                    code ?? 'portal_expired',
                    resolveError(err, 'portal.expired_description'),
                    'expired',
                )
                return
            }
        }

        if (phase === 'otp') {
            otpError.value = resolveError(err, 'errors.generic')
            return
        }

        if (phase === 'bootstrap') {
            transitionTerminal('error', null, resolveError(err, 'errors.generic'))
        }
    }

    async function bootstrap(): Promise<void> {
        const url = toValue(options.bootstrapUrl)
        if (!isSameOriginSafeUrl(url)) {
            transitionTerminal(
                'not_found',
                'portal_not_found',
                translate(null, options.pluginTranslator, 'portal.not_found_description'),
            )
            return
        }

        if (activeBootstrapController !== null) {
            activeBootstrapController.abort()
            activeBootstrapController = null
        }

        const controller = new AbortController()
        activeBootstrapController = controller
        const epoch = ++requestEpoch

        status.value = 'loading'
        errorMessage.value = null
        errorCode.value = null
        otpError.value = null

        try {
            const response = await portalHttpClient.request<PortalBootstrapResponse<TCells>>({
                url,
                method: 'GET',
                signal: controller.signal,
            })

            if (disposed || epoch !== requestEpoch) {
                return
            }

            applyBootstrap(response.data)
        } catch (err) {
            if (disposed || epoch !== requestEpoch || isAbortError(err)) {
                return
            }
            handlePortalHttpError(err, 'bootstrap')
        } finally {
            if (activeBootstrapController === controller) {
                activeBootstrapController = null
            }
        }
    }

    async function requestOtp(): Promise<boolean> {
        const endpoint = otpEndpoints.value?.otp_request
        if (!endpoint || !isSameOriginSafeUrl(endpoint)) {
            otpError.value = translate(
                null,
                options.pluginTranslator,
                'portal.not_found_description',
            )
            return false
        }
        if (isSendingOtp.value || otpCooldownSeconds.value > 0) {
            return false
        }

        const controller = new AbortController()
        actionControllers.add(controller)
        isSendingOtp.value = true
        otpError.value = null

        try {
            const response = await portalHttpClient.request<PortalOtpRequestResponse>({
                url: endpoint,
                method: 'POST',
                signal: controller.signal,
            })

            if (disposed) {
                return false
            }

            const data = response.data
            if (otpMeta.value) {
                otpMeta.value = {
                    ...otpMeta.value,
                    ...(data.masked_email !== undefined
                        ? { masked_email: data.masked_email }
                        : {}),
                    ...(data.expires_at !== undefined ? { expires_at: data.expires_at } : {}),
                    ...(data.otp_ttl_seconds !== undefined
                        ? { otp_ttl_seconds: data.otp_ttl_seconds }
                        : {}),
                    ...(data.resend_cooldown_seconds !== undefined
                        ? { resend_cooldown_seconds: data.resend_cooldown_seconds }
                        : {}),
                }
            }

            otpCodeSent.value = true
            otpLocked.value = false
            startCooldownTimer(
                data.resend_cooldown_seconds ?? otpMeta.value?.resend_cooldown_seconds ?? 60,
            )
            return true
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return false
            }
            handlePortalHttpError(err, 'otp')
            return false
        } finally {
            actionControllers.delete(controller)
            if (!disposed) {
                isSendingOtp.value = false
            }
        }
    }

    async function verifyOtp(rawCode: string): Promise<boolean> {
        const normalized = rawCode.replace(/\s+/g, '')
        if (!SIX_DIGIT_OTP_RE.test(normalized)) {
            otpError.value = translate(null, options.pluginTranslator, 'portal.otp_invalid')
            return false
        }

        const endpoint = otpEndpoints.value?.otp_verify
        if (!endpoint || !isSameOriginSafeUrl(endpoint)) {
            otpError.value = translate(
                null,
                options.pluginTranslator,
                'portal.not_found_description',
            )
            return false
        }
        if (isVerifyingOtp.value || otpLocked.value) {
            return false
        }

        const controller = new AbortController()
        actionControllers.add(controller)
        isVerifyingOtp.value = true
        otpError.value = null

        try {
            const payload: PortalOtpVerifyPayload = { code: normalized }
            const response = await portalHttpClient.request<PortalOtpVerifyResponse>({
                url: endpoint,
                method: 'POST',
                body: payload,
                signal: controller.signal,
            })

            if (disposed) {
                return false
            }

            csrfToken.value = response.data.csrf_token
            stopCooldownTimer()
            await bootstrap()
            return status.value === 'ready'
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return false
            }
            handlePortalHttpError(err, 'otp')
            return false
        } finally {
            actionControllers.delete(controller)
            if (!disposed) {
                isVerifyingOtp.value = false
            }
        }
    }

    async function signOut(): Promise<void> {
        if (isSigningOut.value) {
            return
        }

        const logoutUrl = sessionMeta.value?.logout_url ?? null
        isSigningOut.value = true

        const controller = new AbortController()
        actionControllers.add(controller)

        try {
            if (logoutUrl && isSameOriginSafeUrl(logoutUrl)) {
                await portalHttpClient.request({
                    url: logoutUrl,
                    method: 'POST',
                    signal: controller.signal,
                })
            }
        } catch {
            // Always clear client-side portal session state even if server logout fails.
        } finally {
            actionControllers.delete(controller)
            if (!disposed && !controller.signal.aborted) {
                isSigningOut.value = false
                const translated = translate(
                    null,
                    options.pluginTranslator,
                    'portal.signed_out_description',
                )
                const message =
                    translated === 'portal.signed_out_description'
                        ? 'You have been signed out of this portal.'
                        : translated
                transitionTerminal('signed_out', null, message, 'logout')
            }
        }
    }

    function handleTableError(error: Error): void {
        if (disposed) {
            return
        }
        handlePortalHttpError(error, 'runtime')
    }

    if (options.initialBootstrap != null) {
        applyBootstrap(options.initialBootstrap)
    } else if (options.immediate !== false) {
        void bootstrap()
    }

    watch(
        () => toValue(options.bootstrapUrl),
        (nextUrl, prevUrl) => {
            if (nextUrl === prevUrl) {
                return
            }
            requestEpoch++
            if (activeBootstrapController !== null) {
                activeBootstrapController.abort()
                activeBootstrapController = null
            }
            for (const controller of actionControllers) {
                controller.abort()
            }
            actionControllers.clear()
            stopCooldownTimer()
            clearSessionState()
            otpMeta.value = null
            otpEndpoints.value = null
            otpCodeSent.value = false
            otpLocked.value = false
            otpError.value = null
            isSendingOtp.value = false
            isVerifyingOtp.value = false
            isSigningOut.value = false
            errorMessage.value = null
            errorCode.value = null
            void bootstrap()
        },
    )

    onScopeDispose(() => {
        disposed = true
        requestEpoch++
        if (activeBootstrapController !== null) {
            activeBootstrapController.abort()
            activeBootstrapController = null
        }
        for (const controller of actionControllers) {
            controller.abort()
        }
        actionControllers.clear()
        stopCooldownTimer()
        csrfToken.value = null
    })

    return {
        status: status as Readonly<Ref<PartnerPortalStatus>>,
        otpMeta: otpMeta as Readonly<Ref<PortalOtpChallengeMeta | null>>,
        sessionMeta: sessionMeta as Readonly<Ref<PortalSessionMeta | null>>,
        tablePayload: tablePayload as Readonly<Ref<TableInitialPayload<TCells> | null>>,
        httpClient: portalHttpClient,
        isSendingOtp: isSendingOtp as Readonly<Ref<boolean>>,
        isVerifyingOtp: isVerifyingOtp as Readonly<Ref<boolean>>,
        isSigningOut: isSigningOut as Readonly<Ref<boolean>>,
        otpCodeSent: otpCodeSent as Readonly<Ref<boolean>>,
        otpLocked: otpLocked as Readonly<Ref<boolean>>,
        otpCooldownSeconds: otpCooldownSeconds as Readonly<Ref<number>>,
        otpError: otpError as Readonly<Ref<string | null>>,
        errorMessage: errorMessage as Readonly<Ref<string | null>>,
        errorCode: errorCode as Readonly<Ref<string | null>>,
        bootstrap,
        requestOtp,
        verifyOtp,
        signOut,
        handleTableError,
    }
}
