import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import { createColumnSchema, createTablePayload, createTableRow } from '@tabula/testing'
import TablePortalShell from '../../resources/js/components/TablePortalShell.vue'
import { usePartnerPortal } from '../../resources/js/composables/usePartnerPortal'
import { TabulaPlugin } from '../../resources/js/plugin'
import { TableHttpError } from '../../resources/js/transports/types'
import type {
    PortalBootstrapOtpRequiredResponse,
    PortalBootstrapReadyResponse,
    PortalOtpRequestResponse,
    PortalOtpVerifyResponse,
} from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

vi.mock('@inertiajs/vue3', () => ({
    router: {
        get: vi.fn(),
        reload: vi.fn(),
        prefetch: vi.fn(),
        visit: vi.fn(),
    },
}))

const PORTAL_BOOTSTRAP_URL = '/orders/portal/tb_pt_0123456789abcdef0123456789abcdef0123456789abcdef'

function jsonRes(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json', ...headers },
    })
}

function makeOtpBootstrap(): PortalBootstrapOtpRequiredResponse {
    return {
        mode: 'otp_required',
        portal: {
            grant_id: '01JGRANT1',
            label: 'Acme Corp — Q4 PO Portal',
            masked_email: 'j***@acme.example',
            expires_at: '2027-01-06T19:00:00Z',
            otp_ttl_seconds: 600,
            resend_cooldown_seconds: 60,
        },
        endpoints: {
            otp_request: `${PORTAL_BOOTSTRAP_URL}/otp/request`,
            otp_verify: `${PORTAL_BOOTSTRAP_URL}/otp/verify`,
        },
    }
}

function makeReadyBootstrap(csrfToken = 'portal-csrf-xyz'): PortalBootstrapReadyResponse {
    const table = createTablePayload({
        schema: {
            name: 'vendor_orders',
            capabilities: {
                exports: false,
                feeds: false,
                partner_portal: true,
                search: false,
            },
            partner_portal: {
                enabled: true,
                label: 'Acme Corp — Q4 PO Portal',
                expires_at: '2027-01-06T19:00:00Z',
                scope_summary: 'Vendor: Acme Corp',
                require_otp: true,
                allow_comments: false,
                allow_attachments: false,
                allow_exports: false,
            },
        },
        columns: [
            createColumnSchema({ key: 'po_number', label: 'PO #' }),
            createColumnSchema({ key: 'status', label: 'Status' }),
        ],
        rows: [
            createTableRow({
                _key: 'tb1_portal_row_1',
                cells: { po_number: 'PO-100', status: 'open' },
            }),
        ],
        endpoints: {
            page: null,
            get: `${PORTAL_BOOTSTRAP_URL}/data`,
            set: `${PORTAL_BOOTSTRAP_URL}/set`,
            action: null,
            action_modal: null,
            action_status: null,
            export: null,
            import_template: null,
            import_preview: null,
            import: null,
            filter_options: null,
            row_details: null,
            scoped: null,
            portal_logout: `${PORTAL_BOOTSTRAP_URL}/logout`,
        },
    })

    return {
        mode: 'ready',
        portal: {
            grant_id: '01JGRANT1',
            label: 'Acme Corp — Q4 PO Portal',
            scope_summary: 'Vendor: Acme Corp',
            expires_at: '2027-01-06T19:00:00Z',
            session_expires_at: '2026-12-23T20:00:00Z',
            require_otp: true,
            csrf_token: csrfToken,
            logout_url: `${PORTAL_BOOTSTRAP_URL}/logout`,
        },
        table,
    }
}

describe('TablePortalShell & usePartnerPortal', () => {
    const activeScopes: EffectScope[] = []

    beforeEach(() => {
        document.cookie = 'XSRF-TOKEN=host-xsrf-must-never-leak; path=/'
        window.history.replaceState(null, '', '/')
        document.body.innerHTML = ''
    })

    afterEach(() => {
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.unstubAllGlobals()
    })

    it('renders loading skeleton with aria-busy while bootstrapping and transitions to otp_required', async () => {
        let resolveBootstrap!: (res: Response) => void
        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(
            () =>
                new Promise<Response>((resolve) => {
                    resolveBootstrap = resolve
                }),
        )
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(TablePortalShell, {
            props: { bootstrapUrl: PORTAL_BOOTSTRAP_URL },
            global: { plugins: [TabulaPlugin] },
        })

        expect(wrapper.find('[data-tabula-portal-shell]').attributes('aria-busy')).toBe('true')
        expect(wrapper.find('[data-tabula-portal-loading]').exists()).toBe(true)

        resolveBootstrap(jsonRes(makeOtpBootstrap()))
        await flushPromises()

        expect(wrapper.find('[data-tabula-portal-shell]').attributes('aria-busy')).toBeUndefined()
        expect(wrapper.find('[data-tabula-portal-otp]').exists()).toBe(true)
        expect(wrapper.text()).toContain('j***@acme.example')
        expect(wrapper.find('[data-tabula-portal-ready]').exists()).toBe(false)

        // Ensure host X-XSRF-TOKEN was never sent on bootstrap
        const bootstrapHeaders = fetchSpy.mock.calls[0]?.[1]?.headers as Record<string, string>
        expect(bootstrapHeaders['X-XSRF-TOKEN']).toBeUndefined()

        wrapper.unmount()
    })

    it('runs OTP send cooldown timer, handles invalid/locked errors, verifies 6-digit code, and signs out with portal CSRF', async () => {
        vi.useFakeTimers()

        let bootstrapCount = 0
        let verifyAttempts = 0
        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async (input) => {
            const url = String(input)
            if (url === PORTAL_BOOTSTRAP_URL) {
                bootstrapCount++
                return jsonRes(bootstrapCount === 1 ? makeOtpBootstrap() : makeReadyBootstrap('csrf-after-otp'))
            }
            if (url.endsWith('/otp/request')) {
                const body: PortalOtpRequestResponse = {
                    ok: true,
                    resend_cooldown_seconds: 60,
                }
                return jsonRes(body)
            }
            if (url.endsWith('/otp/verify')) {
                verifyAttempts++
                if (verifyAttempts === 1) {
                    return jsonRes(
                        { message: 'Invalid verification code.', code: 'portal_otp_invalid' },
                        422,
                    )
                }
                const body: PortalOtpVerifyResponse = {
                    ok: true,
                    csrf_token: 'csrf-after-otp',
                    session_expires_at: '2026-12-23T20:00:00Z',
                }
                return jsonRes(body)
            }
            if (url.endsWith('/logout')) {
                return jsonRes({ ok: true })
            }
            return jsonRes(makeReadyBootstrap('csrf-after-otp').table)
        })
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(TablePortalShell, {
            props: { bootstrapUrl: PORTAL_BOOTSTRAP_URL },
            attachTo: document.body,
            global: { plugins: [TabulaPlugin] },
        })
        await flushPromises()

        // Request OTP -> starts 60s cooldown and focuses input
        const sendBtn = wrapper.find('[data-tabula-portal-otp-send]')
        await sendBtn.trigger('click')
        await flushPromises()

        const otpInput = wrapper.find('[data-tabula-portal-otp-input]')
        expect(document.activeElement).toBe(otpInput.element)
        expect(sendBtn.attributes('disabled')).toBeDefined()
        expect(sendBtn.text()).toContain('60')

        vi.advanceTimersByTime(5000)
        await flushPromises()
        expect(sendBtn.text()).toContain('55')

        // Non-digit characters stripped on input/paste
        await otpInput.setValue('12ab34cd56')
        expect((otpInput.element as HTMLInputElement).value).toBe('123456')

        // First attempt returns 422 portal_otp_invalid
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        const otpError = wrapper.find('[data-tabula-portal-otp-error]')
        expect(otpError.text()).toContain('Invalid verification code')
        const otpErrorId = otpError.attributes('id')
        expect(otpErrorId).toBeTruthy()
        expect(otpInput.attributes('aria-invalid')).toBe('true')
        expect(otpInput.attributes('aria-describedby')).toBe(otpErrorId)
        expect(document.activeElement).toBe(otpInput.element)

        // Second attempt succeeds -> bootstraps ready DataTable
        await otpInput.setValue('654321')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        expect(wrapper.find('[data-tabula-portal-ready]').exists()).toBe(true)
        expect(wrapper.text()).toContain('Vendor: Acme Corp')
        expect(wrapper.text()).toContain('PO-100')

        // Sign out sends X-Tabula-Portal-Csrf and omits host X-XSRF-TOKEN
        await wrapper.find('[data-tabula-portal-sign-out]').trigger('click')
        await flushPromises()

        const logoutCall = fetchSpy.mock.calls.find(([url]) => String(url).endsWith('/logout'))
        const logoutHeaders = logoutCall?.[1]?.headers as Record<string, string> | undefined
        expect(logoutHeaders?.['X-Tabula-Portal-Csrf']).toBe('csrf-after-otp')
        expect(logoutHeaders?.['X-XSRF-TOKEN']).toBeUndefined()

        expect(wrapper.find('[data-tabula-portal-signed-out]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-portal-session-expired]').exists()).toBe(false)
        expect(wrapper.emitted('session-terminated')?.[0]).toEqual(['logout'])

        // Ensure cooldown timer cleaned up properly
        expect(vi.getTimerCount()).toBe(0)
        wrapper.unmount()
    })

    it('displays lockout notice on 429 portal_otp_locked and disables input until resent', async () => {
        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async (input) => {
            if (String(input).endsWith('/otp/verify')) {
                return jsonRes(
                    { message: 'Too many attempts.', code: 'portal_otp_locked' },
                    429,
                )
            }
            return jsonRes(makeOtpBootstrap())
        })
        vi.stubGlobal('fetch', fetchSpy)

        const wrapper = mount(TablePortalShell, {
            props: {
                bootstrapUrl: PORTAL_BOOTSTRAP_URL,
                initialBootstrap: makeOtpBootstrap(),
            },
            attachTo: document.body,
            global: { plugins: [TabulaPlugin] },
        })
        await flushPromises()

        const otpInput = wrapper.find('[data-tabula-portal-otp-input]')
        await otpInput.setValue('111111')
        await wrapper.find('form').trigger('submit')
        await flushPromises()

        const errEl = wrapper.find('[data-tabula-portal-otp-error]')
        expect(errEl.attributes('data-tabula-portal-otp-locked')).toBe('true')
        expect(errEl.text()).toContain('Too many attempts')
        expect(otpInput.attributes('disabled')).toBeDefined()
        expect(wrapper.find('[data-tabula-portal-otp-verify]').attributes('disabled')).toBeDefined()
        expect(document.activeElement).toBe(wrapper.find('[data-tabula-portal-otp-send]').element)

        wrapper.unmount()
    })

    it('renders revoked, expired, not_found, and retryable error terminal states cleanly', async () => {
        const cases: Array<{
            status: number
            code: string
            selector: string
            hasRetry: boolean
        }> = [
            { status: 410, code: 'portal_revoked', selector: '[data-tabula-portal-terminal="revoked"]', hasRetry: false },
            { status: 410, code: 'portal_expired', selector: '[data-tabula-portal-terminal="expired"]', hasRetry: false },
            { status: 410, code: 'portal_max_uses_exceeded', selector: '[data-tabula-portal-terminal="expired"]', hasRetry: false },
            { status: 404, code: 'portal_not_found', selector: '[data-tabula-portal-terminal="not_found"]', hasRetry: false },
            { status: 500, code: 'server_error', selector: '[data-tabula-portal-terminal="error"]', hasRetry: true },
        ]

        for (const testCase of cases) {
            vi.stubGlobal(
                'fetch',
                vi.fn<typeof fetch>().mockResolvedValue(
                    jsonRes({ message: `Error ${testCase.code}`, code: testCase.code }, testCase.status),
                ),
            )

            const wrapper = mount(TablePortalShell, {
                props: { bootstrapUrl: PORTAL_BOOTSTRAP_URL },
                global: { plugins: [TabulaPlugin] },
            })
            await flushPromises()

            expect(wrapper.find(testCase.selector).exists()).toBe(true)
            expect(wrapper.find('[data-tabula-portal-retry]').exists()).toBe(testCase.hasRetry)
            wrapper.unmount()
        }
    })

    it('transitions immediately to revoked or session_expired on runtime table errors and clears CSRF token', async () => {
        const terminated: string[] = []
        const scope = effectScope()
        activeScopes.push(scope)

        const fetchSpy = vi.fn<typeof fetch>().mockResolvedValue(jsonRes({ ok: true }))
        vi.stubGlobal('fetch', fetchSpy)

        const portal = scope.run(() =>
            usePartnerPortal({
                bootstrapUrl: PORTAL_BOOTSTRAP_URL,
                initialBootstrap: makeReadyBootstrap('live-csrf'),
                onSessionTerminated: (reason) => terminated.push(reason),
            }),
        )!

        expect(portal.status.value).toBe('ready')

        portal.handleTableError(
            new TableHttpError({
                message: 'Session expired',
                status: 401,
                code: 'portal_session_expired',
            }),
        )
        expect(portal.status.value).toBe('session_expired')
        expect(portal.tablePayload.value).toBeNull()
        expect(terminated).toEqual(['session_expired'])

        // Calling a request after termination must not send the cleared CSRF token
        await portal.httpClient.request({ url: `${PORTAL_BOOTSTRAP_URL}/set`, method: 'POST', body: {} })
        const headers = fetchSpy.mock.calls[0]?.[1]?.headers as Record<string, string>
        expect(headers['X-Tabula-Portal-Csrf']).toBeUndefined()
        expect(headers['X-XSRF-TOKEN']).toBeUndefined()

        portal.handleTableError(
            new TableHttpError({
                message: 'Revoked',
                status: 410,
                code: 'portal_revoked',
            }),
        )
        expect(portal.status.value).toBe('revoked')
        expect(terminated).toEqual(['session_expired', 'revoked'])
    })

    it('fails closed on cross-origin bootstrap URLs and cleans up cooldown timer on scope dispose', async () => {
        vi.useFakeTimers()
        const fetchSpy = vi.fn<typeof fetch>()
        vi.stubGlobal('fetch', fetchSpy)

        const scope1 = effectScope()
        const crossOriginPortal = scope1.run(() =>
            usePartnerPortal({
                bootstrapUrl: 'https://evil.example/portal/tb_pt_fake',
            }),
        )!
        await flushPromises()
        expect(fetchSpy).not.toHaveBeenCalled()
        expect(crossOriginPortal.status.value).toBe('not_found')
        scope1.stop()

        fetchSpy.mockResolvedValueOnce(
            jsonRes({ ok: true, resend_cooldown_seconds: 60 } satisfies PortalOtpRequestResponse),
        )
        const scope2 = effectScope()
        const otpPortal = scope2.run(() =>
            usePartnerPortal({
                bootstrapUrl: PORTAL_BOOTSTRAP_URL,
                initialBootstrap: makeOtpBootstrap(),
            }),
        )!
        await otpPortal.requestOtp()
        expect(vi.getTimerCount()).toBe(1)
        scope2.stop()
        expect(vi.getTimerCount()).toBe(0)
    })

    it('rejects non-6-digit OTP codes client-side without hitting verify endpoint', async () => {
        const fetchSpy = vi.fn<typeof fetch>()
        vi.stubGlobal('fetch', fetchSpy)

        const scope = effectScope()
        activeScopes.push(scope)
        const portal = scope.run(() =>
            usePartnerPortal({
                bootstrapUrl: PORTAL_BOOTSTRAP_URL,
                initialBootstrap: makeOtpBootstrap(),
            }),
        )!

        const ok = await portal.verifyOtp('12345')
        expect(ok).toBe(false)
        expect(fetchSpy).not.toHaveBeenCalled()
        expect(portal.otpError.value).toContain('Invalid or expired')
    })

    it('starts cooldown timer from retry_after when OTP request hits 429 portal_otp_cooldown', async () => {
        vi.useFakeTimers()
        const fetchSpy = vi.fn<typeof fetch>().mockResolvedValueOnce(
            jsonRes(
                { message: 'Please wait.', code: 'portal_otp_cooldown', retry_after: 45 },
                429,
            ),
        )
        vi.stubGlobal('fetch', fetchSpy)

        const scope = effectScope()
        activeScopes.push(scope)
        const portal = scope.run(() =>
            usePartnerPortal({
                bootstrapUrl: PORTAL_BOOTSTRAP_URL,
                initialBootstrap: makeOtpBootstrap(),
            }),
        )!

        const ok = await portal.requestOtp()
        expect(ok).toBe(false)
        expect(portal.otpCooldownSeconds.value).toBe(45)
        expect(portal.otpError.value).toContain('Please wait')

        vi.advanceTimersByTime(10000)
        expect(portal.otpCooldownSeconds.value).toBe(35)
    })
})
