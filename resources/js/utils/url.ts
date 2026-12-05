export interface SanitizeSafeUrlOptions {
    allowMailtoTel?: boolean | undefined
}

const ASCII_CONTROL_CHARS = /[\u0000-\u001F\u007F]/g

/**
 * Sanitizes a user- or server-supplied URL against XSS schemes (`javascript:`,
 * `vbscript:`, `data:`, etc.), returning `''` when unsafe or empty.
 */
export function sanitizeSafeUrl(
    url: string | null | undefined,
    options?: SanitizeSafeUrlOptions,
): string {
    if (typeof url !== 'string') {
        return ''
    }

    const cleaned = url.replace(ASCII_CONTROL_CHARS, '').trim()
    if (cleaned === '') {
        return ''
    }

    if (
        cleaned.startsWith('/') ||
        cleaned.startsWith('./') ||
        cleaned.startsWith('../') ||
        cleaned.startsWith('?') ||
        cleaned.startsWith('#')
    ) {
        return cleaned
    }

    const colonIndex = cleaned.indexOf(':')
    if (colonIndex === -1) {
        return cleaned
    }

    const firstDelimiter = cleaned.search(/[/?#]/)
    if (firstDelimiter !== -1 && firstDelimiter < colonIndex) {
        return cleaned
    }

    const scheme = cleaned.slice(0, colonIndex + 1).toLowerCase()
    if (scheme === 'http:' || scheme === 'https:') {
        return cleaned
    }

    if (options?.allowMailtoTel === true && (scheme === 'mailto:' || scheme === 'tel:')) {
        return cleaned
    }

    return ''
}
