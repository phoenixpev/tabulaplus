import type {
    DefaultHttpClientOptions,
    TableHttpClient,
    TableHttpRequest,
    TableHttpResponse,
} from '../types/transport'
import type { ActionDownloadResponse, TabulaErrorPayload } from '../types/wire'
import { extractXsrfToken } from '../utils/http'
import { isSameOriginSafeUrl } from '../utils/url'
import {
    parseAiTokenBudgetScope,
    parsePositiveFiniteNumber,
    TableHttpError,
} from './types'

function extractDownloadFilename(disposition: string | null): string | null {
    if (!disposition) {
        return null
    }

    const utf8Match = /filename\*=UTF-8''([^;\r\n]+)/i.exec(disposition)
    if (utf8Match?.[1]) {
        try {
            return decodeURIComponent(utf8Match[1].trim())
        } catch {
            return utf8Match[1].trim()
        }
    }

    const quotedMatch = /filename="([^"]+)"/i.exec(disposition)
    if (quotedMatch?.[1]) {
        return quotedMatch[1]
    }

    const bareMatch = /filename=([^;\r\n]+)/i.exec(disposition)
    return bareMatch?.[1]?.trim() || null
}

function isErrorPayload(value: unknown): value is TabulaErrorPayload {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function readOptionalNonEmptyString(value: unknown): string | null {
    return typeof value === 'string' && value.trim() !== '' ? value : null
}

function parseRetryAfterHeader(headerValue: string | null): number | null {
    if (headerValue === null) {
        return null
    }
    const trimmed = headerValue.trim()
    if (!/^\d+(?:\.\d+)?$/.test(trimmed)) {
        return null
    }
    return parsePositiveFiniteNumber(Number(trimmed))
}

function normalizeErrorFieldMap(raw: unknown): Record<string, string[]> {
    if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) {
        return {}
    }

    const normalized: Record<string, string[]> = {}
    for (const [key, entry] of Object.entries(raw)) {
        if (Array.isArray(entry)) {
            normalized[key] = entry.map((item) => String(item))
        } else if (typeof entry === 'string') {
            normalized[key] = [entry]
        }
    }
    return normalized
}

async function parseErrorBody(response: Response): Promise<unknown> {
    const contentType = response.headers.get('content-type') ?? ''
    if (contentType.includes('application/json') || contentType.includes('+json')) {
        try {
            return (await response.json()) as unknown
        } catch {
            return null
        }
    }

    try {
        const text = await response.text()
        if (text.trim().startsWith('{')) {
            return JSON.parse(text) as unknown
        }
        return text !== '' ? { message: text } : null
    } catch {
        return null
    }
}

export function createDefaultHttpClient(options: DefaultHttpClientOptions = {}): TableHttpClient {
    const isPortalMode = options.portalCsrfToken !== undefined

    return {
        async request<TResponse = unknown>(
            input: TableHttpRequest,
        ): Promise<TableHttpResponse<TResponse>> {
            const headers: Record<string, string> = {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-Tabula-Contract': '1',
                ...(input.headers ?? {}),
            }

            if (isPortalMode) {
                const portalCsrfToken =
                    typeof options.portalCsrfToken === 'function'
                        ? options.portalCsrfToken()
                        : options.portalCsrfToken
                if (
                    typeof portalCsrfToken === 'string' &&
                    portalCsrfToken !== '' &&
                    headers['X-Tabula-Portal-Csrf'] === undefined &&
                    isSameOriginSafeUrl(input.url)
                ) {
                    headers['X-Tabula-Portal-Csrf'] = portalCsrfToken
                }
            } else {
                const xsrfToken = extractXsrfToken()
                if (
                    xsrfToken !== null &&
                    headers['X-XSRF-TOKEN'] === undefined &&
                    isSameOriginSafeUrl(input.url)
                ) {
                    headers['X-XSRF-TOKEN'] = xsrfToken
                }
            }

            if (input.forceWriteConnection === true) {
                headers['X-Tabula-Fresh'] = '1'
            }

            if (input.idempotencyKey !== undefined && input.idempotencyKey !== '') {
                headers['Idempotency-Key'] = input.idempotencyKey
            }

            if (input.precognition !== undefined) {
                headers['Precognition'] = 'true'
                const validateOnly = input.precognition.validateOnly
                if (validateOnly && validateOnly.length > 0) {
                    headers['Precognition-Validate-Only'] = validateOnly.join(',')
                }
            }

            let serializedBody: BodyInit | undefined
            if (input.method !== 'GET' && input.body !== undefined) {
                if (typeof FormData !== 'undefined' && input.body instanceof FormData) {
                    serializedBody = input.body
                } else {
                    if (headers['Content-Type'] === undefined) {
                        headers['Content-Type'] = 'application/json'
                    }
                    serializedBody = JSON.stringify(input.body)
                }
            }

            const init: RequestInit = {
                method: input.method,
                headers,
                credentials: 'same-origin',
                ...(serializedBody !== undefined ? { body: serializedBody } : {}),
                ...(input.signal !== undefined ? { signal: input.signal } : {}),
            }

            const response = await fetch(input.url, init)

            if (!response.ok) {
                const payload = await parseErrorBody(response)
                const typedPayload = isErrorPayload(payload) ? payload : null
                const code = typeof typedPayload?.code === 'string' ? typedPayload.code : null
                const errors = normalizeErrorFieldMap(typedPayload?.errors)
                const fallbackMessage =
                    response.status === 409 && code === 'contract_mismatch'
                        ? 'Table contract version mismatch. Please reload the page.'
                        : response.statusText || `HTTP ${response.status}`
                const message =
                    readOptionalNonEmptyString(typedPayload?.message) ??
                    readOptionalNonEmptyString(typedPayload?.error) ??
                    fallbackMessage
                const provider = readOptionalNonEmptyString(typedPayload?.provider)
                const model = readOptionalNonEmptyString(typedPayload?.model)
                const reason = readOptionalNonEmptyString(typedPayload?.reason)
                const detail = readOptionalNonEmptyString(typedPayload?.detail)
                const retryAfter =
                    parsePositiveFiniteNumber(typedPayload?.retry_after) ??
                    parseRetryAfterHeader(response.headers.get('retry-after'))
                const resetAt = readOptionalNonEmptyString(typedPayload?.reset_at)
                const budgetScope = parseAiTokenBudgetScope(typedPayload?.scope)

                throw new TableHttpError({
                    message,
                    status: response.status,
                    code,
                    errors,
                    data: payload,
                    provider,
                    model,
                    reason,
                    detail,
                    retryAfter,
                    resetAt,
                    budgetScope,
                })
            }

            if (response.status === 204) {
                return {
                    status: response.status,
                    headers: response.headers,
                    data: undefined as TResponse,
                }
            }

            if (input.responseType === 'blob') {
                const blob = (await response.blob()) as TResponse
                return {
                    status: response.status,
                    headers: response.headers,
                    data: blob,
                }
            }

            if (input.responseType === 'auto') {
                const contentType = response.headers.get('content-type') ?? ''
                const disposition = response.headers.get('content-disposition')
                const isJsonContent =
                    contentType.includes('application/json') || contentType.includes('+json')
                const isAttachment =
                    disposition !== null && disposition.toLowerCase().includes('attachment')

                if (isJsonContent && !isAttachment) {
                    const data = (await response.json()) as TResponse
                    return {
                        status: response.status,
                        headers: response.headers,
                        data,
                    }
                }

                if (!isAttachment && (contentType === '' || contentType.startsWith('text/plain'))) {
                    const text = await response.text()
                    const trimmed = text.trim()
                    if (trimmed.startsWith('{') || trimmed.startsWith('[')) {
                        try {
                            const parsed = JSON.parse(trimmed) as TResponse
                            return {
                                status: response.status,
                                headers: response.headers,
                                data: parsed,
                            }
                        } catch {
                            // Fall through to download blob response.
                        }
                    }

                    const downloadPayload: ActionDownloadResponse = {
                        mode: 'download',
                        filename: extractDownloadFilename(disposition),
                        blob: new Blob([text], {
                            type: contentType || 'application/octet-stream',
                        }),
                    }
                    return {
                        status: response.status,
                        headers: response.headers,
                        data: downloadPayload as TResponse,
                    }
                }

                const blob = await response.blob()
                const downloadPayload: ActionDownloadResponse = {
                    mode: 'download',
                    filename: extractDownloadFilename(disposition),
                    blob,
                }
                return {
                    status: response.status,
                    headers: response.headers,
                    data: downloadPayload as TResponse,
                }
            }

            const data = (await response.json()) as TResponse
            return {
                status: response.status,
                headers: response.headers,
                data,
            }
        },
    }
}
