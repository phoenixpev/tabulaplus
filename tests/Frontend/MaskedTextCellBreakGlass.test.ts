import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import DataTable from '../../resources/js/components/DataTable.vue'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { BreakGlassRevealSchema } from '../../resources/js/types/schema'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { BreakGlassRevealResponse } from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function buildBreakGlassConfig(
    overrides: Partial<BreakGlassRevealSchema> = {},
): BreakGlassRevealSchema {
    return {
        ttl_seconds: 10,
        reason_required: true,
        reason_min_length: 10,
        reason_max_length: 200,
        reason_codes: [
            { code: 'support_ticket', label: 'Customer support', requires_note: true },
            { code: 'compliance_audit', label: 'Compliance audit', requires_note: false },
        ],
        allow_custom_note: true,
        allow_copy: true,
        audit_copy: true,
        require_recent_auth: false,
        rate_limit: { max: 10, decay_seconds: 60, scope: 'actor' },
        blur_on_window_lose_focus: true,
        remask_on_print: true,
        ...overrides,
    }
}

describe('MaskedTextCell Break-Glass & TableBreakGlassRevealModal', () => {
    beforeEach(() => {
        localStorage.clear()
        sessionStorage.clear()
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    function createBreakGlassDataTable(opts: {
        config?: Partial<BreakGlassRevealSchema>
        precognition?: boolean
        allowRowReveal?: boolean
        i18n?: Record<string, unknown>
        rows?: ReturnType<typeof createTableRow>[]
        requestImpl?: (req: TableHttpRequest) => Promise<TableHttpResponse<unknown>>
    } = {}) {
        const config = buildBreakGlassConfig(opts.config)
        const requests: TableHttpRequest[] = []
        const transport = createMockTransport()
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                req: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                requests.push(req)
                if (opts.requestImpl) {
                    return (await opts.requestImpl(req)) as TableHttpResponse<TResponse>
                }
                if (req.url === '/tabula/customers/reveal/copy') {
                    return { status: 204, headers: {}, data: undefined as TResponse }
                }
                const reqBody = (req.body ?? {}) as { row_key?: string }
                const data: BreakGlassRevealResponse = {
                    ok: true,
                    audit_id: '01JEXAMP1EAUDITULID000101',
                    column: 'ssn',
                    row_key: reqBody.row_key ?? 'tb1_cust_1',
                    value: '999-88-7777',
                    ttl_seconds: config.ttl_seconds,
                    expires_at: new Date(Date.now() + config.ttl_seconds * 1000).toISOString(),
                    allow_copy: config.allow_copy,
                    quota: {
                        limit: 10,
                        remaining: 9,
                        reset_at: '2026-12-09T18:00:00Z',
                        scope: 'actor',
                    },
                }
                return { status: 200, headers: {}, data: data as TResponse }
            },
        }

        const payload = createTablePayload({
            schema: {
                name: 'customers',
                i18n: opts.i18n ?? {},
                capabilities: {
                    break_glass_reveal: true,
                    precognition: opts.precognition ?? false,
                },
            },
            columns: [
                createColumnSchema({ key: 'name', label: 'Customer' }),
                createColumnSchema({
                    key: 'ssn',
                    label: 'SSN',
                    component: {
                        name: 'tabula:masked-text',
                        props: {
                            monospace: true,
                            copyable: false,
                            revealable: false,
                            break_glass: config,
                        },
                        interactions: [],
                    },
                }),
            ],
            rows: opts.rows ?? [
                createTableRow({
                    _key: 'tb1_cust_1',
                    _interactions: {
                        ssn: opts.allowRowReveal === false ? [] : ['break_glass_reveal'],
                    },
                    cells: {
                        name: 'Alice Example',
                        ssn: '•••-••-7777',
                    },
                }),
            ],
            endpoints: {
                reveal: '/tabula/customers/reveal',
                reveal_copy: config.allow_copy && config.audit_copy ? '/tabula/customers/reveal/copy' : null,
            },
        })

        const wrapper = mount(DataTable, {
            props: {
                initial: payload,
                transport,
                options: {
                    httpClient,
                    syncUrl: false,
                },
            },
        })

        return { wrapper, requests, transport, payload }
    }

    it('keeps TableBreakGlassRevealModal unloaded until triggered (0 KB unused bundle) & keeps headless vue-free', async () => {
        const currentDir = path.dirname(fileURLToPath(import.meta.url))
        const jsDir = path.resolve(currentDir, '../../resources/js')
        expect(fs.readFileSync(path.join(jsDir, 'headless.ts'), 'utf8')).not.toContain('.vue')
        expect(
            fs.readFileSync(path.join(jsDir, 'composables', 'useServerTable.ts'), 'utf8'),
        ).not.toContain('.vue')
        expect(
            fs.readFileSync(path.join(jsDir, 'components', 'DataTableContent.vue'), 'utf8'),
        ).toContain('hasOpenedBreakGlassModal')

        const { wrapper } = createBreakGlassDataTable()
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(wrapper.find('[data-tabula-break-glass-modal]').exists()).toBe(false)
        expect(wrapper.find('[data-tabula-break-glass-trigger]').exists()).toBe(true)
        expect(wrapper.text()).toContain('•••-••-7777')
        expect(wrapper.text()).not.toContain('999-88-7777')
        wrapper.unmount()
    })

    it('completes break-glass justification, reveal, print fallback, countdown, copy audit, and remask flow', async () => {
        vi.useFakeTimers()
        const writeText = vi.fn(async () => {})
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText },
            configurable: true,
        })

        const { wrapper, requests } = createBreakGlassDataTable()
        await vi.dynamicImportSettled()
        await flushPromises()

        const trigger = wrapper.find('[data-tabula-break-glass-trigger]')
        expect(trigger.attributes('data-tabula-stop-row-click')).toBeDefined()
        await trigger.trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-break-glass-modal]')
        expect(modal.exists()).toBe(true)
        expect(modal.find('[data-tabula-break-glass-warning]').exists()).toBe(true)
        expect(modal.find('[data-tabula-break-glass-ttl-badge]').text()).toContain('10')

        // Submitting empty form triggers accessible inline validation with 0 HTTP requests
        await modal.find('form').trigger('submit')
        await flushPromises()
        expect(requests).toHaveLength(0)
        expect(
            modal.find('[data-tabula-break-glass-reason-code]').attributes('aria-invalid'),
        ).toBe('true')
        expect(modal.find('[data-tabula-break-glass-reason-code-error]').exists()).toBe(true)

        // Select support_ticket (requires_note: true) and enter valid justification
        await modal.find('[data-tabula-break-glass-reason-code]').setValue('support_ticket')
        await modal
            .find('[data-tabula-break-glass-reason-note]')
            .setValue('Verifying billing ticket #4419')
        await modal.find('form').trigger('submit')
        await flushPromises()

        expect(requests).toHaveLength(1)
        expect(requests[0]?.body).toEqual({
            row_key: 'tb1_cust_1',
            column: 'ssn',
            reason_code: 'support_ticket',
            reason_note: 'Verifying billing ticket #4419',
        })
        expect(requests[0]?.idempotencyKey).toBeUndefined()

        // Modal closes and plaintext is displayed with print-hide + masked fallback + countdown + copy
        expect(wrapper.find('[data-tabula-break-glass-modal]').exists()).toBe(false)
        const plaintextEl = wrapper.find('[data-tabula-break-glass-plaintext]')
        expect(plaintextEl.text()).toBe('999-88-7777')
        expect(plaintextEl.classes()).toContain('print:hidden')

        const printFallback = wrapper.find('[data-tabula-break-glass-print-fallback]')
        expect(printFallback.exists()).toBe(true)
        expect(printFallback.classes()).toContain('hidden')
        expect(printFallback.classes()).toContain('print:inline')
        expect(printFallback.text()).toBe('•••-••-7777')

        expect(wrapper.find('[data-tabula-break-glass-countdown]').text()).toBe('10s')

        // Copy writes clipboard and fires /reveal/copy audit
        await wrapper.find('[data-tabula-break-glass-copy]').trigger('click')
        await flushPromises()
        expect(writeText).toHaveBeenCalledWith('999-88-7777')
        expect(requests).toHaveLength(2)
        expect(requests[1]).toMatchObject({
            url: '/tabula/customers/reveal/copy',
            method: 'POST',
            body: {
                row_key: 'tb1_cust_1',
                column: 'ssn',
                audit_id: '01JEXAMP1EAUDITULID000101',
            },
        })

        // Countdown ticks down & auto-remasks at TTL
        vi.advanceTimersByTime(4000)
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-countdown]').text()).toBe('6s')

        vi.advanceTimersByTime(6000)
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-plaintext]').exists()).toBe(false)
        expect(wrapper.text()).toContain('•••-••-7777')
        expect(wrapper.text()).not.toContain('999-88-7777')

        // Re-open -> form inputs must have been wiped clean, reveal again, and test manual hide
        await wrapper.find('[data-tabula-break-glass-trigger]').trigger('click')
        await flushPromises()
        const reopened = wrapper.find('[data-tabula-break-glass-modal]')
        expect(
            (reopened.find('[data-tabula-break-glass-reason-code]').element as HTMLSelectElement)
                .value,
        ).toBe('')
        expect(
            (reopened.find('[data-tabula-break-glass-reason-note]').element as HTMLTextAreaElement)
                .value,
        ).toBe('')

        await reopened.find('[data-tabula-break-glass-reason-code]').setValue('compliance_audit')
        await reopened.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-plaintext]').text()).toBe('999-88-7777')

        await wrapper.find('[data-tabula-break-glass-hide]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-plaintext]').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('999-88-7777')

        wrapper.unmount()
    })

    it('renders Precognition blur errors, step-up auth prompt with safe URL, 429/503 alerts, and respects allow_custom_note/allow_copy flags', async () => {
        let mode: 'precog_422' | 'step_up_xss' | 'step_up_safe' | 'rate_limit' | 'audit_503' | 'ok' =
            'precog_422'

        const { wrapper, requests } = createBreakGlassDataTable({
            precognition: true,
            config: {
                allow_copy: false,
            },
            requestImpl: async () => {
                if (mode === 'precog_422') {
                    throw new TableHttpError({
                        message: 'Invalid',
                        status: 422,
                        code: 'validation_failed',
                        errors: { reason_note: ['Ticket ID format required.'] },
                    })
                }
                if (mode === 'step_up_xss') {
                    throw new TableHttpError({
                        message: 'Confirm identity.',
                        status: 403,
                        code: 'step_up_auth_required',
                        data: { code: 'step_up_auth_required', reauth_url: 'javascript:alert(1)' },
                    })
                }
                if (mode === 'step_up_safe') {
                    throw new TableHttpError({
                        message: 'Confirm identity.',
                        status: 403,
                        code: 'step_up_auth_required',
                        data: { code: 'step_up_auth_required', reauth_url: '/reauth' },
                    })
                }
                if (mode === 'rate_limit') {
                    throw new TableHttpError({
                        message: 'Quota exhausted.',
                        status: 429,
                        code: 'pii_reveal_rate_limited',
                        data: {
                            message: 'Quota exhausted.',
                            code: 'pii_reveal_rate_limited',
                            limit: 5,
                            remaining: 0,
                            reset_at: '2026-12-09T18:00:00Z',
                            scope: 'actor',
                        },
                    })
                }
                if (mode === 'audit_503') {
                    throw new TableHttpError({
                        message: 'Audit offline.',
                        status: 503,
                        code: 'audit_store_unavailable',
                    })
                }
                return {
                    status: 200,
                    headers: {},
                    data: {
                        ok: true,
                        audit_id: '01JEXAMP1EAUDITULID000202',
                        column: 'ssn',
                        row_key: 'tb1_cust_1',
                        value: '999-88-7777',
                        ttl_seconds: 10,
                        expires_at: new Date(Date.now() + 10000).toISOString(),
                        allow_copy: false,
                        quota: null,
                    } satisfies BreakGlassRevealResponse,
                }
            },
        })

        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-break-glass-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        // Precognition blur on reason_note
        await wrapper.find('[data-tabula-break-glass-reason-code]').setValue('support_ticket')
        await wrapper.find('[data-tabula-break-glass-reason-note]').setValue('missing ticket')
        await wrapper.find('[data-tabula-break-glass-reason-note]').trigger('blur')
        await flushPromises()
        expect(requests[0]?.precognition).toEqual({ validateOnly: ['reason_note'] })
        expect(wrapper.find('[data-tabula-break-glass-reason-note-error]').text()).toContain(
            'Ticket ID format required.',
        )

        // Step-up XSS reauth URL stripped
        mode = 'step_up_xss'
        await wrapper
            .find('[data-tabula-break-glass-reason-note]')
            .setValue('Valid note for ticket #991')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-step-up]').exists()).toBe(true)
        expect(wrapper.find('[data-tabula-break-glass-reauth-link]').exists()).toBe(false)

        // Step-up safe URL rendered + retry
        mode = 'step_up_safe'
        await wrapper.find('[data-tabula-break-glass-step-up-retry]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-reauth-link]').attributes('href')).toBe(
            '/reauth',
        )

        // 429 rate limit
        mode = 'rate_limit'
        await wrapper.find('[data-tabula-break-glass-step-up-retry]').trigger('click')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-error]').text()).toContain('Quota exhausted.')
        expect(wrapper.find('[data-tabula-break-glass-quota-badge]').exists()).toBe(true)

        // 503 audit store unavailable
        mode = 'audit_503'
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-error]').text()).toContain('Audit offline.')

        // Retry succeeds, allow_copy: false hides copy button
        mode = 'ok'
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-plaintext]').text()).toBe('999-88-7777')
        expect(wrapper.find('[data-tabula-break-glass-copy]').exists()).toBe(false)

        // Escape cancels open modal and unauthorized rows hide trigger
        wrapper.unmount()

        const { wrapper: unauthWrapper } = createBreakGlassDataTable({
            allowRowReveal: false,
            config: { allow_custom_note: false },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(unauthWrapper.find('[data-tabula-break-glass-trigger]').exists()).toBe(false)
        unauthWrapper.unmount()

        const { wrapper: noNoteWrapper } = createBreakGlassDataTable({
            config: {
                allow_custom_note: false,
                reason_codes: [{ code: 'audit', label: 'Audit', requires_note: false }],
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await noNoteWrapper.find('[data-tabula-break-glass-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        expect(noNoteWrapper.find('[data-tabula-break-glass-reason-note]').exists()).toBe(false)
        await noNoteWrapper.find('[data-tabula-break-glass-modal]').trigger('keydown', { key: 'Escape' })
        await flushPromises()
        expect(noNoteWrapper.find('[data-tabula-break-glass-modal]').exists()).toBe(false)
        noNoteWrapper.unmount()
    })

    it('wipes revealed DOM plaintext immediately on window blur and beforeprint and preserves legacy revealable BC', async () => {
        const { wrapper } = createBreakGlassDataTable()
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-break-glass-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()
        await wrapper.find('[data-tabula-break-glass-reason-code]').setValue('compliance_audit')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-plaintext]').text()).toBe('999-88-7777')

        window.dispatchEvent(new Event('blur'))
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-plaintext]').exists()).toBe(false)
        expect(wrapper.text()).not.toContain('999-88-7777')

        await wrapper.find('[data-tabula-break-glass-trigger]').trigger('click')
        await flushPromises()
        await wrapper.find('[data-tabula-break-glass-reason-code]').setValue('compliance_audit')
        await wrapper.find('form').trigger('submit')
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-plaintext]').text()).toBe('999-88-7777')

        window.dispatchEvent(new Event('beforeprint'))
        await flushPromises()
        expect(wrapper.find('[data-tabula-break-glass-plaintext]').exists()).toBe(false)
        wrapper.unmount()

        // Legacy MaskedTextCell (without break_glass) keeps POST /set revealable BC and 0 break-glass UI
        const legacyTransport = createMockTransport()
        legacyTransport.setSetHandler(async () => ({
            ok: true,
            row_key: 'tb1_legacy_1',
            meta: { revealed_value: '4242-LEGACY' },
        }))
        const legacyPayload = createTablePayload({
            schema: {
                name: 'legacy_secrets',
                capabilities: { break_glass_reveal: false },
            },
            columns: [
                createColumnSchema({
                    key: 'token',
                    label: 'Token',
                    component: {
                        name: 'tabula:masked-text',
                        props: {
                            monospace: true,
                            copyable: false,
                            revealable: true,
                            auto_hide_seconds: 15,
                        },
                        interactions: [{ name: 'reveal' }],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'tb1_legacy_1',
                    _interactions: { token: ['reveal'] },
                    cells: { token: '••••-LEGACY' },
                }),
            ],
            endpoints: {
                reveal: null,
                reveal_copy: null,
            },
        })

        const legacyWrapper = mount(DataTable, {
            props: {
                initial: legacyPayload,
                transport: legacyTransport,
                options: { syncUrl: false },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        expect(legacyWrapper.find('[data-tabula-break-glass-trigger]').exists()).toBe(false)
        await legacyWrapper.find('button[aria-label="Reveal Token"]').trigger('click')
        await flushPromises()
        expect(legacyTransport.setCalls).toHaveLength(1)
        expect(legacyWrapper.text()).toContain('4242-LEGACY')
        legacyWrapper.unmount()
    })

    it('interpolates break_glass.audit_notice and break_glass.submit placeholders without leaving literal tokens', async () => {
        const { wrapper } = createBreakGlassDataTable({
            config: { ttl_seconds: 25 },
            i18n: {
                break_glass: {
                    submit: 'Reveal for :seconds s',
                    audit_notice:
                        'Access to :column is audited. The value will automatically re-mask after :seconds seconds.',
                },
            },
        })
        await vi.dynamicImportSettled()
        await flushPromises()

        await wrapper.find('[data-tabula-break-glass-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const modal = wrapper.find('[data-tabula-break-glass-modal]')
        expect(modal.exists()).toBe(true)

        const warningText = modal.find('[data-tabula-break-glass-warning]').text()
        expect(warningText).toContain('Access to SSN is audited.')
        expect(warningText).toContain('25 seconds')
        expect(warningText).not.toContain(':column')
        expect(warningText).not.toContain(':seconds')

        const submitText = modal.find('[data-tabula-break-glass-submit]').text()
        expect(submitText).toBe('Reveal for 25 s')
        expect(submitText).not.toContain(':seconds')

        wrapper.unmount()

        // Default DEFAULT_I18N fallback also interpolates :column and :seconds cleanly
        const { wrapper: defaultI18nWrapper } = createBreakGlassDataTable({
            config: { ttl_seconds: 12 },
        })
        await vi.dynamicImportSettled()
        await flushPromises()
        await defaultI18nWrapper.find('[data-tabula-break-glass-trigger]').trigger('click')
        await vi.dynamicImportSettled()
        await flushPromises()

        const defaultModal = defaultI18nWrapper.find('[data-tabula-break-glass-modal]')
        expect(defaultModal.find('[data-tabula-break-glass-warning]').text()).toContain(
            'Access to SSN is audited. The value will automatically re-mask after 12 seconds.',
        )
        expect(defaultModal.find('[data-tabula-break-glass-submit]').text()).toBe('Reveal for 12 s')
        defaultI18nWrapper.unmount()
    })

    it('restores keyboard focus to [data-tabula-break-glass-hide] after reveal and [data-tabula-break-glass-trigger] after cancel or Escape', async () => {
        const host = document.createElement('div')
        document.body.appendChild(host)

        try {
            const config = buildBreakGlassConfig()
            const rows = [
                createTableRow({
                    _key: 'tb1_cust_1',
                    _interactions: { ssn: ['break_glass_reveal'] },
                    cells: { name: 'Alice Example', ssn: '•••-••-1111' },
                }),
                createTableRow({
                    _key: 'tb1_cust_2',
                    _interactions: { ssn: ['break_glass_reveal'] },
                    cells: { name: 'Bob Example', ssn: '•••-••-2222' },
                }),
            ]
            const transport = createMockTransport()
            const httpClient: TableHttpClient = {
                async request<TResponse = unknown>(
                    req: TableHttpRequest,
                ): Promise<TableHttpResponse<TResponse>> {
                    const reqBody = (req.body ?? {}) as { row_key?: string }
                    return {
                        status: 200,
                        headers: {},
                        data: {
                            ok: true,
                            audit_id: '01JEXAMP1EAUDITULID000303',
                            column: 'ssn',
                            row_key: reqBody.row_key ?? 'tb1_cust_2',
                            value: '222-33-4444',
                            ttl_seconds: config.ttl_seconds,
                            expires_at: new Date(Date.now() + config.ttl_seconds * 1000).toISOString(),
                            allow_copy: config.allow_copy,
                            quota: null,
                        } satisfies BreakGlassRevealResponse as TResponse,
                    }
                },
            }

            const payload = createTablePayload({
                schema: {
                    name: 'customers',
                    capabilities: { break_glass_reveal: true },
                },
                columns: [
                    createColumnSchema({ key: 'name', label: 'Customer' }),
                    createColumnSchema({
                        key: 'ssn',
                        label: 'SSN',
                        component: {
                            name: 'tabula:masked-text',
                            props: {
                                monospace: true,
                                copyable: false,
                                revealable: false,
                                break_glass: config,
                            },
                            interactions: [],
                        },
                    }),
                ],
                rows,
                endpoints: {
                    reveal: '/tabula/customers/reveal',
                    reveal_copy: null,
                },
            })

            const wrapper = mount(DataTable, {
                attachTo: host,
                props: {
                    initial: payload,
                    transport,
                    options: { httpClient, syncUrl: false },
                },
            })
            await vi.dynamicImportSettled()
            await flushPromises()

            const triggers = wrapper.findAll('[data-tabula-break-glass-trigger]')
            expect(triggers).toHaveLength(2)
            const row2Trigger = triggers[1]!

            // 1. Cancel button restores focus to the exact trigger button
            ;(row2Trigger.element as HTMLElement).focus()
            expect(document.activeElement).toBe(row2Trigger.element)
            await row2Trigger.trigger('click')
            await vi.dynamicImportSettled()
            await flushPromises()
            await nextTick()

            const modalOnCancel = wrapper.find('[data-tabula-break-glass-modal] [role="dialog"]')
            expect(modalOnCancel.exists()).toBe(true)
            expect(modalOnCancel.element.contains(document.activeElement)).toBe(true)

            await wrapper.find('[data-tabula-break-glass-cancel]').trigger('click')
            await flushPromises()
            await nextTick()
            expect(wrapper.find('[data-tabula-break-glass-modal]').exists()).toBe(false)
            expect(document.activeElement).toBe(row2Trigger.element)

            // 2. Escape key restores focus to the exact trigger button
            await row2Trigger.trigger('click')
            await flushPromises()
            await nextTick()
            document.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
            )
            await flushPromises()
            await nextTick()
            expect(wrapper.find('[data-tabula-break-glass-modal]').exists()).toBe(false)
            expect(document.activeElement).toBe(row2Trigger.element)

            // 3. Successful reveal moves focus to the matching row's [data-tabula-break-glass-hide] button (not document.body)
            await row2Trigger.trigger('click')
            await flushPromises()
            await nextTick()

            const modal = wrapper.find('[data-tabula-break-glass-modal]')
            await modal.find('[data-tabula-break-glass-reason-code]').setValue('compliance_audit')
            await modal.find('form').trigger('submit')
            await flushPromises()
            await nextTick()

            expect(wrapper.find('[data-tabula-break-glass-modal]').exists()).toBe(false)
            const row2HideBtn = wrapper.find(
                '[data-tabula-break-glass-row="tb1_cust_2"][data-tabula-break-glass-col="ssn"] [data-tabula-break-glass-hide]',
            )
            expect(row2HideBtn.exists()).toBe(true)
            expect(document.activeElement).toBe(row2HideBtn.element)
            expect(document.activeElement).not.toBe(document.body)

            wrapper.unmount()
        } finally {
            host.remove()
        }
    })
})
