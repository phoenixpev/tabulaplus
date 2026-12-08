export interface ExtractXsrfTokenOptions {
    checkMetaTag?: boolean | undefined
}

/**
 * Reads the Laravel CSRF/XSRF token from `<meta name="csrf-token">` (when requested)
 * and/or the `XSRF-TOKEN` cookie.
 */
export function extractXsrfToken(options?: ExtractXsrfTokenOptions): string | null {
    if (typeof document === 'undefined') {
        return null
    }

    if (options?.checkMetaTag === true) {
        const meta = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        if (meta && meta.trim() !== '') {
            return meta.trim()
        }
    }

    if (typeof document.cookie !== 'string') {
        return null
    }

    const cookies = document.cookie.split(';')
    for (const cookie of cookies) {
        const separatorIdx = cookie.indexOf('=')
        if (separatorIdx === -1) {
            continue
        }

        const name = cookie.slice(0, separatorIdx).trim()
        if (name !== 'XSRF-TOKEN') {
            continue
        }

        const rawValue = cookie.slice(separatorIdx + 1).trim()
        if (rawValue === '') {
            return null
        }

        try {
            return decodeURIComponent(rawValue)
        } catch {
            return rawValue
        }
    }

    return null
}

/**
 * Returns true when an error represents an aborted fetch/DOM request (`AbortError`).
 */
export function isAbortError(error: unknown): boolean {
    if (error instanceof DOMException && error.name === 'AbortError') {
        return true
    }
    return error instanceof Error && error.name === 'AbortError'
}
