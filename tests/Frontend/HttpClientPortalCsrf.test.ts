import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createDefaultHttpClient } from '../../resources/js/transports/httpClient'

function jsonResponse(body: unknown = { ok: true }, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    })
}

function getHeaders(fetchSpy: ReturnType<typeof vi.fn<typeof fetch>>, callIndex = 0): Record<string, string> {
    const init = fetchSpy.mock.calls[callIndex]?.[1]
    return (init?.headers as Record<string, string> | undefined) ?? {}
}

describe('createDefaultHttpClient portal CSRF mode', () => {
    beforeEach(() => {
        document.cookie = 'XSRF-TOKEN=host-xsrf-cookie%3D123; path=/'
        window.history.replaceState(null, '', '/')
    })

    afterEach(() => {
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'
        vi.unstubAllGlobals()
    })

    it('attaches X-Tabula-Portal-Csrf and omits host X-XSRF-TOKEN on non-GET portal requests', async () => {
        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async () => jsonResponse())
        vi.stubGlobal('fetch', fetchSpy)

        const client = createDefaultHttpClient({ portalCsrfToken: 'portal-hmac-token-abc' })

        for (const method of ['POST', 'PUT', 'PATCH', 'DELETE'] as const) {
            await client.request({
                url: '/orders/portal/tb_pt_123/set',
                method,
                body: { operation: 'component_interaction' },
            })
        }

        expect(fetchSpy).toHaveBeenCalledTimes(4)
        for (let i = 0; i < 4; i++) {
            const headers = getHeaders(fetchSpy, i)
            expect(headers['X-Tabula-Portal-Csrf']).toBe('portal-hmac-token-abc')
            expect(headers['X-XSRF-TOKEN']).toBeUndefined()
            expect(headers['X-Tabula-Contract']).toBe('1')
        }
    })

    it('reads dynamic portalCsrfToken getter per request and still omits host X-XSRF-TOKEN when empty', async () => {
        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async () => jsonResponse())
        vi.stubGlobal('fetch', fetchSpy)

        let token: string | null = null
        const client = createDefaultHttpClient({ portalCsrfToken: () => token })

        await client.request({ url: '/orders/portal/tb_pt_123/otp/request', method: 'POST' })
        let headers = getHeaders(fetchSpy, 0)
        expect(headers['X-Tabula-Portal-Csrf']).toBeUndefined()
        expect(headers['X-XSRF-TOKEN']).toBeUndefined()

        token = 'rotated-csrf-1'
        await client.request({ url: '/orders/portal/tb_pt_123/set', method: 'POST', body: {} })
        headers = getHeaders(fetchSpy, 1)
        expect(headers['X-Tabula-Portal-Csrf']).toBe('rotated-csrf-1')
        expect(headers['X-XSRF-TOKEN']).toBeUndefined()

        token = ''
        await client.request({ url: '/orders/portal/tb_pt_123/logout', method: 'POST' })
        headers = getHeaders(fetchSpy, 2)
        expect(headers['X-Tabula-Portal-Csrf']).toBeUndefined()
        expect(headers['X-XSRF-TOKEN']).toBeUndefined()
    })

    it('does not leak X-Tabula-Portal-Csrf or X-XSRF-TOKEN to cross-origin or protocol-relative URLs', async () => {
        const fetchSpy = vi.fn<typeof fetch>().mockImplementation(async () => jsonResponse())
        vi.stubGlobal('fetch', fetchSpy)

        const client = createDefaultHttpClient({ portalCsrfToken: 'portal-secret' })

        await client.request({ url: 'https://evil.example/collect', method: 'POST', body: {} })
        await client.request({ url: '//evil.example/collect', method: 'POST', body: {} })

        for (let i = 0; i < 2; i++) {
            const headers = getHeaders(fetchSpy, i)
            expect(headers['X-Tabula-Portal-Csrf']).toBeUndefined()
            expect(headers['X-XSRF-TOKEN']).toBeUndefined()
        }
    })

    it('respects an explicit per-request X-Tabula-Portal-Csrf header override', async () => {
        const fetchSpy = vi.fn<typeof fetch>().mockResolvedValue(jsonResponse())
        vi.stubGlobal('fetch', fetchSpy)

        const client = createDefaultHttpClient({ portalCsrfToken: 'default-portal-token' })
        await client.request({
            url: '/orders/portal/tb_pt_123/set',
            method: 'POST',
            headers: { 'X-Tabula-Portal-Csrf': 'override-token' },
            body: {},
        })

        const headers = getHeaders(fetchSpy, 0)
        expect(headers['X-Tabula-Portal-Csrf']).toBe('override-token')
        expect(headers['X-XSRF-TOKEN']).toBeUndefined()
    })

    it('preserves default host X-XSRF-TOKEN behavior when portalCsrfToken is undefined', async () => {
        const fetchSpy = vi.fn<typeof fetch>().mockResolvedValue(jsonResponse())
        vi.stubGlobal('fetch', fetchSpy)

        const client = createDefaultHttpClient()
        await client.request({
            url: '/tabula/orders/set',
            method: 'POST',
            body: { operation: 'reset_state' },
        })

        const headers = getHeaders(fetchSpy, 0)
        expect(headers['X-XSRF-TOKEN']).toBe('host-xsrf-cookie=123')
        expect(headers['X-Tabula-Portal-Csrf']).toBeUndefined()
    })
})
