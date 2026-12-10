import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, effectScope, ref, type EffectScope } from 'vue'
import { useBreakGlassReveal } from '../../resources/js/composables/useBreakGlassReveal'
import { useServerTable } from '../../resources/js/composables/useServerTable'
import {
    TableHttpError,
    createColumnSchema,
    createMockTransport,
    createTablePayload,
    createTableRow,
} from '../../resources/js/testing'
import type { BreakGlassRevealSchema, TableSchema } from '../../resources/js/types/schema'
import type { TableHttpClient, TableHttpRequest, TableHttpResponse } from '../../resources/js/types/transport'
import type { BreakGlassRevealResponse, TableEndpoints, TableRow } from '../../resources/js/types/wire'

vi.mock('virtual:tabula-env', () => ({
    hasTanStackQuery: false,
    createTanStackQueryTransport: undefined,
}))

function createBreakGlassConfig(
    overrides: Partial<BreakGlassRevealSchema> = {},
): BreakGlassRevealSchema {
    return {
        ttl_seconds: 10,
        reason_required: true,
        reason_min_length: 10,
        reason_max_length: 250,
        reason_codes: [
            { code: 'support_ticket', label: 'Customer support ticket', requires_note: true },
            { code: 'fraud_review', label: 'Fraud investigation', requires_note: false },
        ],
        allow_custom_note: true,
        allow_copy: true,
        audit_copy: true,
        require_recent_auth: false,
        rate_limit: { max: 5, decay_seconds: 60, scope: 'actor' },
        blur_on_window_lose_focus: true,
        remask_on_print: true,
        ...overrides,
    }
}

function createHarness(options: {
    config?: Partial<BreakGlassRevealSchema>
    revealUrl?: string | null
    revealCopyUrl?: string | null
    interactions?: string[]
    capabilities?: Record<string, unknown>
    requestImpl?: (req: TableHttpRequest) => Promise<TableHttpResponse<unknown>>
} = {}) {
    const config = createBreakGlassConfig(options.config)
    const payload = createTablePayload({
        schema: {
            name: 'employees',
            capabilities: {
                break_glass_reveal: true,
                precognition: true,
                ...(options.capabilities ?? {}),
            },
        },
        columns: [
            createColumnSchema({ key: 'id', label: 'ID' }),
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
        rows: [
            createTableRow({
                _key: 'tb1_emp_1',
                _interactions: {
                    ssn: options.interactions ?? ['break_glass_reveal'],
                },
                cells: {
                    id: 1,
                    ssn: '•••-••-6789',
                },
            }),
        ],
        endpoints: {
            reveal: options.revealUrl !== undefined ? options.revealUrl : '/tabula/employees/reveal',
            reveal_copy:
                options.revealCopyUrl !== undefined
                    ? options.revealCopyUrl
                    : '/tabula/employees/reveal/copy',
        },
    })

    const schemaRef = ref<TableSchema>(payload.schema)
    const endpointsRef = ref<TableEndpoints>(payload.endpoints)
    const rowsRef = ref<TableRow[]>(payload.data)
    const requests: TableHttpRequest[] = []

    const httpClient: TableHttpClient = {
        async request<TResponse = unknown>(req: TableHttpRequest): Promise<TableHttpResponse<TResponse>> {
            requests.push(req)
            if (options.requestImpl) {
                return (await options.requestImpl(req)) as TableHttpResponse<TResponse>
            }
            const data: BreakGlassRevealResponse = {
                ok: true,
                audit_id: '01JEXAMP1EAUDITULID000001',
                column: 'ssn',
                row_key: 'tb1_emp_1',
                value: '123-45-6789',
                ttl_seconds: config.ttl_seconds,
                expires_at: new Date(Date.now() + config.ttl_seconds * 1000).toISOString(),
                allow_copy: config.allow_copy,
                quota: {
                    limit: 5,
                    remaining: 4,
                    reset_at: '2026-12-09T18:00:00Z',
                    scope: 'actor',
                },
            }
            return {
                status: 200,
                headers: {},
                data: data as TResponse,
            }
        },
    }

    const scope = effectScope()
    const api = scope.run(() =>
        useBreakGlassReveal({
            schema: computed(() => schemaRef.value),
            endpoints: computed(() => endpointsRef.value),
            rows: computed(() => rowsRef.value),
            httpClient,
        }),
    )

    if (!api) {
        throw new Error('Failed to create useBreakGlassReveal scope.')
    }

    return {
        scope,
        api,
        config,
        schemaRef,
        endpointsRef,
        rowsRef,
        requests,
    }
}

describe('useBreakGlassReveal composable', () => {
    const activeScopes: EffectScope[] = []

    beforeEach(() => {
        localStorage.clear()
        sessionStorage.clear()
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        while (activeScopes.length > 0) {
            activeScopes.pop()?.stop()
        }
        vi.useRealTimers()
        vi.restoreAllMocks()
    })

    it('stores plaintext exclusively in RAM, omits Idempotency-Key, and preserves row.cells & Web Storage', async () => {
        const h = createHarness()
        activeScopes.push(h.scope)

        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            maskedValue: '•••-••-6789',
            config: h.config,
        })

        const entry = await h.api.submitReveal({
            reasonCode: 'fraud_review',
            reasonNote: null,
        })

        expect(entry).not.toBeNull()
        expect(entry?.value).toBe('123-45-6789')
        expect(entry?.auditId).toBe('01JEXAMP1EAUDITULID000001')
        expect(h.api.getReveal('tb1_emp_1', 'ssn')?.value).toBe('123-45-6789')
        expect(h.api.lastQuota.value).toEqual({
            limit: 5,
            remaining: 4,
            reset_at: '2026-12-09T18:00:00Z',
            scope: 'actor',
        })
        expect(h.api.pendingRequest.value).toBeNull()

        // Zero-leak checks
        expect(h.rowsRef.value[0]?.cells['ssn']).toBe('•••-••-6789')
        expect(localStorage.length).toBe(0)
        expect(sessionStorage.length).toBe(0)
        expect(window.location.search).toBe('')

        // Request contract: POST without Idempotency-Key
        expect(h.requests).toHaveLength(1)
        expect(h.requests[0]).toMatchObject({
            url: '/tabula/employees/reveal',
            method: 'POST',
            body: {
                row_key: 'tb1_emp_1',
                column: 'ssn',
                reason_code: 'fraud_review',
                reason_note: null,
            },
        })
        expect(h.requests[0]?.idempotencyKey).toBeUndefined()
    })

    it('validates justification rules client-side for reason_codes, min/max length, and allow_custom_note', async () => {
        const h = createHarness()
        activeScopes.push(h.scope)

        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })

        // Missing required reason_code
        expect(await h.api.submitReveal({ reasonCode: '', reasonNote: '' })).toBeNull()
        expect(h.api.validationErrors.value['reason_code']).toBeTruthy()
        expect(h.requests).toHaveLength(0)

        // Preset with requires_note: true rejects empty & short note
        expect(
            await h.api.submitReveal({ reasonCode: 'support_ticket', reasonNote: 'short' }),
        ).toBeNull()
        expect(h.api.validationErrors.value['reason_note']).toBeTruthy()
        expect(h.requests).toHaveLength(0)

        // Exceeding max length rejected
        expect(
            await h.api.submitReveal({
                reasonCode: 'support_ticket',
                reasonNote: 'x'.repeat(251),
            }),
        ).toBeNull()
        expect(h.api.validationErrors.value['reason_note']).toBeTruthy()
        expect(h.requests).toHaveLength(0)

        // Custom note disallowed when allow_custom_note === false
        const noCustom = createHarness({
            config: {
                allow_custom_note: false,
                reason_codes: [{ code: 'audit', label: 'Routine Audit', requires_note: false }],
            },
        })
        activeScopes.push(noCustom.scope)
        noCustom.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: noCustom.config,
        })
        expect(
            await noCustom.api.submitReveal({ reasonCode: 'audit', reasonNote: 'Disallowed note' }),
        ).toBeNull()
        expect(noCustom.api.validationErrors.value['reason_note']).toBeTruthy()
        expect(noCustom.requests).toHaveLength(0)
        expect(
            await noCustom.api.submitReveal({ reasonCode: 'audit', reasonNote: null }),
        ).not.toBeNull()
        expect(noCustom.requests).toHaveLength(1)
    })

    it('supports Precognition validateReveal without consuming quota or disclosing plaintext', async () => {
        let shouldFail = true
        const h = createHarness({
            requestImpl: async () => {
                if (shouldFail) {
                    throw new TableHttpError({
                        message: 'Validation failed',
                        status: 422,
                        code: 'validation_failed',
                        errors: {
                            reason_note: ['The reason note must be at least 10 characters.'],
                        },
                    })
                }
                return { status: 204, headers: {}, data: undefined }
            },
        })
        activeScopes.push(h.scope)

        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })

        const firstOk = await h.api.validateReveal({
            reasonCode: 'support_ticket',
            reasonNote: 'short',
            validateOnly: ['reason_note'],
        })
        expect(firstOk).toBe(false)
        expect(h.api.validationErrors.value['reason_note']).toEqual([
            'The reason note must be at least 10 characters.',
        ])
        expect(h.requests[0]?.precognition).toEqual({ validateOnly: ['reason_note'] })
        expect(h.requests[0]?.idempotencyKey).toBeUndefined()
        expect(h.api.activeReveals.value.size).toBe(0)

        shouldFail = false
        const secondOk = await h.api.validateReveal({
            reasonCode: 'support_ticket',
            reasonNote: 'Investigating support ticket #8812',
            validateOnly: ['reason_note'],
        })
        expect(secondOk).toBe(true)
        expect(h.api.validationErrors.value['reason_note']).toBeUndefined()
    })

    it('maps 403 step_up_auth_required (with safe URL sanitization), 422, 429, and 503 fail-closed errors', async () => {
        let nextError: TableHttpError | null = null
        const h = createHarness({
            requestImpl: async () => {
                if (nextError) {
                    throw nextError
                }
                return {
                    status: 200,
                    headers: {},
                    data: {
                        ok: true,
                        audit_id: '01JEXAMP1EAUDITULID000002',
                        column: 'ssn',
                        row_key: 'tb1_emp_1',
                        value: '123-45-6789',
                        ttl_seconds: 15,
                        expires_at: new Date(Date.now() + 15000).toISOString(),
                        allow_copy: true,
                        quota: null,
                    } satisfies BreakGlassRevealResponse,
                }
            },
        })
        activeScopes.push(h.scope)

        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })

        // 403 step-up auth with unsafe javascript: URL -> sanitized to null
        nextError = new TableHttpError({
            message: 'Please confirm your password.',
            status: 403,
            code: 'step_up_auth_required',
            data: { code: 'step_up_auth_required', reauth_url: 'javascript:alert(1)' },
        })
        expect(await h.api.submitReveal({ reasonCode: 'fraud_review' })).toBeNull()
        expect(h.api.stepUpRequired.value).toBe(true)
        expect(h.api.reauthUrl.value).toBeNull()
        expect(h.api.submitError.value).toBe('Please confirm your password.')

        // 403 step-up auth with protocol-relative //evil.test -> sanitized to null
        nextError = new TableHttpError({
            message: 'Reauth required.',
            status: 403,
            code: 'step_up_auth_required',
            data: { code: 'step_up_auth_required', reauth_url: '//evil.test/login' },
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        expect(h.api.reauthUrl.value).toBeNull()

        // 403 step-up auth with valid relative URL -> preserved
        nextError = new TableHttpError({
            message: 'Confirm password.',
            status: 403,
            code: 'step_up_auth_required',
            data: { code: 'step_up_auth_required', reauth_url: '/confirm-password' },
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        expect(h.api.stepUpRequired.value).toBe(true)
        expect(h.api.reauthUrl.value).toBe('/confirm-password')

        // 429 rate limited -> updates lastQuota & submitError, clears stepUpRequired
        nextError = new TableHttpError({
            message: 'Rate limit exceeded.',
            status: 429,
            code: 'pii_reveal_rate_limited',
            retryAfter: 45,
            resetAt: '2026-12-09T18:10:00Z',
            data: {
                message: 'Rate limit exceeded.',
                code: 'pii_reveal_rate_limited',
                limit: 5,
                remaining: 0,
                retry_after: 45,
                reset_at: '2026-12-09T18:10:00Z',
                scope: 'actor',
            },
        })
        expect(await h.api.submitReveal({ reasonCode: 'fraud_review' })).toBeNull()
        expect(h.api.stepUpRequired.value).toBe(false)
        expect(h.api.submitError.value).toBe('Rate limit exceeded.')
        expect(h.api.lastQuota.value).toEqual({
            limit: 5,
            remaining: 0,
            reset_at: '2026-12-09T18:10:00Z',
            scope: 'actor',
        })

        // 503 audit_store_unavailable -> fail closed
        nextError = new TableHttpError({
            message: '',
            status: 503,
            code: 'audit_store_unavailable',
            data: { code: 'audit_store_unavailable' },
        })
        expect(await h.api.submitReveal({ reasonCode: 'fraud_review' })).toBeNull()
        expect(h.api.submitError.value).toContain('Audit logging is temporarily unavailable')
        expect(h.api.activeReveals.value.size).toBe(0)

        // 503 pii_reveal_quota_unavailable -> fail closed
        nextError = new TableHttpError({
            message: '',
            status: 503,
            code: 'pii_reveal_quota_unavailable',
            data: { code: 'pii_reveal_quota_unavailable' },
        })
        expect(await h.api.submitReveal({ reasonCode: 'fraud_review' })).toBeNull()
        expect(h.api.submitError.value).toContain('Reveal quota service is temporarily unavailable')

        // 422 server validation errors
        nextError = new TableHttpError({
            message: 'Invalid data.',
            status: 422,
            code: 'validation_failed',
            errors: { reason_note: ['Include incident ID.'] },
        })
        expect(
            await h.api.submitReveal({
                reasonCode: 'support_ticket',
                reasonNote: 'Long enough note without ID',
            }),
        ).toBeNull()
        expect(h.api.validationErrors.value).toEqual({ reason_note: ['Include incident ID.'] })
    })

    it('ticks every 250ms, auto-remasks on TTL expiry, and detaches timers when empty', async () => {
        vi.useFakeTimers()
        const h = createHarness({ config: { ttl_seconds: 3 } })
        activeScopes.push(h.scope)

        expect(vi.getTimerCount()).toBe(0)
        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        expect(h.api.activeReveals.value.size).toBe(1)
        expect(vi.getTimerCount()).toBe(1)

        vi.advanceTimersByTime(2750)
        expect(h.api.getReveal('tb1_emp_1', 'ssn')).not.toBeNull()

        vi.advanceTimersByTime(250)
        expect(h.api.getReveal('tb1_emp_1', 'ssn')).toBeNull()
        expect(h.api.activeReveals.value.size).toBe(0)
        expect(vi.getTimerCount()).toBe(0)
    })

    it('remasks on blur, visibilitychange hidden, and beforeprint according to column flags', async () => {
        vi.useFakeTimers()
        const h = createHarness({
            config: {
                ttl_seconds: 30,
                blur_on_window_lose_focus: true,
                remask_on_print: true,
            },
        })
        activeScopes.push(h.scope)

        // Window blur wipes blur_on_window_lose_focus entries
        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        expect(h.api.getReveal('tb1_emp_1', 'ssn')).not.toBeNull()

        window.dispatchEvent(new Event('blur'))
        expect(h.api.activeReveals.value.size).toBe(0)
        expect(vi.getTimerCount()).toBe(0)

        // Document visibilitychange hidden wipes blur_on_window_lose_focus entries
        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        Object.defineProperty(document, 'visibilityState', {
            value: 'hidden',
            configurable: true,
        })
        document.dispatchEvent(new Event('visibilitychange'))
        expect(h.api.activeReveals.value.size).toBe(0)

        Object.defineProperty(document, 'visibilityState', {
            value: 'visible',
            configurable: true,
        })

        // beforeprint wipes remask_on_print entries
        const printOnlyConfig = createBreakGlassConfig({
            blur_on_window_lose_focus: false,
            remask_on_print: true,
        })
        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: printOnlyConfig,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        window.dispatchEvent(new Event('blur'))
        expect(h.api.activeReveals.value.size).toBe(1)

        window.dispatchEvent(new Event('beforeprint'))
        expect(h.api.activeReveals.value.size).toBe(0)
    })

    it('auto-remasks on row removal, _interactions revocation, capability disable, and scope dispose', async () => {
        vi.useFakeTimers()
        const h = createHarness()
        activeScopes.push(h.scope)

        // 1. Revoking _interactions removes active reveal
        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        expect(h.api.activeReveals.value.size).toBe(1)

        h.rowsRef.value = [
            createTableRow({
                _key: 'tb1_emp_1',
                _interactions: { ssn: [] },
                cells: { id: 1, ssn: '•••-••-6789' },
            }),
        ]
        expect(h.api.activeReveals.value.size).toBe(0)

        // 2. Row disappearing from rows removes active reveal
        h.rowsRef.value = [
            createTableRow({
                _key: 'tb1_emp_1',
                _interactions: { ssn: ['break_glass_reveal'] },
                cells: { id: 1, ssn: '•••-••-6789' },
            }),
        ]
        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        expect(h.api.activeReveals.value.size).toBe(1)

        h.rowsRef.value = []
        expect(h.api.activeReveals.value.size).toBe(0)

        // 3. Disabling capability calls remaskAll
        h.rowsRef.value = [
            createTableRow({
                _key: 'tb1_emp_1',
                _interactions: { ssn: ['break_glass_reveal'] },
                cells: { id: 1, ssn: '•••-••-6789' },
            }),
        ]
        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        expect(h.api.activeReveals.value.size).toBe(1)

        h.schemaRef.value = {
            ...h.schemaRef.value,
            capabilities: { ...h.schemaRef.value.capabilities, break_glass_reveal: false },
        }
        expect(h.api.activeReveals.value.size).toBe(0)

        // 4. Stopping scope wipes RAM and clears timers
        h.schemaRef.value = {
            ...h.schemaRef.value,
            capabilities: { ...h.schemaRef.value.capabilities, break_glass_reveal: true },
        }
        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })
        expect(h.api.activeReveals.value.size).toBe(1)
        expect(vi.getTimerCount()).toBe(1)

        h.scope.stop()
        expect(h.api.activeReveals.value.size).toBe(0)
        expect(vi.getTimerCount()).toBe(0)
    })

    it('sends POST /reveal/copy audit without throwing on error and clears copiedCellKey', async () => {
        vi.useFakeTimers()
        let failCopy = false
        const h = createHarness({
            requestImpl: async (req) => {
                if (req.url === '/tabula/employees/reveal/copy') {
                    if (failCopy) {
                        throw new Error('Network unavailable')
                    }
                    return { status: 204, headers: {}, data: undefined }
                }
                return {
                    status: 200,
                    headers: {},
                    data: {
                        ok: true,
                        audit_id: '01JEXAMP1EAUDITULID000099',
                        column: 'ssn',
                        row_key: 'tb1_emp_1',
                        value: '123-45-6789',
                        ttl_seconds: 20,
                        expires_at: new Date(Date.now() + 20000).toISOString(),
                        allow_copy: true,
                        quota: null,
                    } satisfies BreakGlassRevealResponse,
                }
            },
        })
        activeScopes.push(h.scope)

        h.api.openRevealPrompt({
            rowKey: 'tb1_emp_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config: h.config,
        })
        await h.api.submitReveal({ reasonCode: 'fraud_review' })

        await h.api.auditCopy('tb1_emp_1', 'ssn')
        expect(h.requests).toHaveLength(2)
        expect(h.requests[1]).toMatchObject({
            url: '/tabula/employees/reveal/copy',
            method: 'POST',
            body: {
                row_key: 'tb1_emp_1',
                column: 'ssn',
                audit_id: '01JEXAMP1EAUDITULID000099',
            },
        })
        expect(h.api.copiedCellKey.value).toBe('tb1_emp_1\0ssn')

        vi.advanceTimersByTime(1500)
        expect(h.api.copiedCellKey.value).toBeNull()

        // Network errors are swallowed gracefully
        failCopy = true
        await expect(h.api.auditCopy('tb1_emp_1', 'ssn')).resolves.toBeUndefined()
    })

    it('wires breakGlass into useServerTable', async () => {
        const transport = createMockTransport()
        const httpRequests: TableHttpRequest[] = []
        const httpClient: TableHttpClient = {
            async request<TResponse = unknown>(
                req: TableHttpRequest,
            ): Promise<TableHttpResponse<TResponse>> {
                httpRequests.push(req)
                return {
                    status: 200,
                    headers: {},
                    data: {
                        ok: true,
                        audit_id: '01JEXAMP1EAUDITULID000777',
                        column: 'ssn',
                        row_key: 'tb1_1',
                        value: '555-66-7777',
                        ttl_seconds: 30,
                        expires_at: new Date(Date.now() + 30000).toISOString(),
                        allow_copy: false,
                        quota: null,
                    } as TResponse,
                }
            },
        }
        const config = createBreakGlassConfig({ allow_copy: false })
        const payload = createTablePayload({
            schema: {
                name: 'users',
                capabilities: { break_glass_reveal: true },
            },
            columns: [
                createColumnSchema({
                    key: 'ssn',
                    label: 'SSN',
                    component: {
                        name: 'tabula:masked-text',
                        props: { break_glass: config, revealable: false, copyable: false },
                        interactions: [],
                    },
                }),
            ],
            rows: [
                createTableRow({
                    _key: 'tb1_1',
                    _interactions: { ssn: ['break_glass_reveal'] },
                    cells: { ssn: '•••-••-7777' },
                }),
            ],
            endpoints: {
                reveal: '/tabula/users/reveal',
                reveal_copy: null,
            },
        })

        const scope = effectScope()
        activeScopes.push(scope)
        const table = scope.run(() =>
            useServerTable(payload, { transport, httpClient, syncUrl: false }),
        )
        expect(table?.breakGlass).toBeDefined()

        table!.breakGlass.openRevealPrompt({
            rowKey: 'tb1_1',
            columnKey: 'ssn',
            columnLabel: 'SSN',
            config,
        })
        await table!.breakGlass.submitReveal({ reasonCode: 'fraud_review' })
        expect(table!.breakGlass.getReveal('tb1_1', 'ssn')?.value).toBe('555-66-7777')
        expect(httpRequests).toHaveLength(1)
    })
})
