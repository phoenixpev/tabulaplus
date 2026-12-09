const BCP47_REGEX =
    /^[a-zA-Z]{2,3}(?:-[a-zA-Z]{4})?(?:-(?:[a-zA-Z]{2}|\d{3}))?(?:-(?:[a-zA-Z0-9]{5,8}|\d[a-zA-Z0-9]{3}))*$/

const RTL_LANGUAGES = new Set([
    'ar',
    'he',
    'iw',
    'fa',
    'ur',
    'ps',
    'yi',
    'ji',
    'dv',
    'ug',
    'ckb',
    'syr',
    'nqo',
])

const RTL_SCRIPTS = new Set(['Arab', 'Hebr', 'Syrc', 'Thaa', 'Nkoo', 'Adlm'])

export interface ResolvedAiTextDirection {
    lang: string
    dir: 'ltr' | 'rtl'
}

/**
 * Validate and canonicalize a BCP-47 locale tag, returning null for invalid or unsafe inputs.
 */
export function normalizeBcp47Locale(raw: string | null | undefined): string | null {
    if (typeof raw !== 'string') {
        return null
    }

    const clean = raw.trim().replaceAll('_', '-')
    if (clean === '' || clean.length > 35 || !BCP47_REGEX.test(clean)) {
        return null
    }

    return clean
        .split('-')
        .map((part, idx) => {
            if (idx === 0) {
                return part.toLowerCase()
            }
            if (part.length === 4 && /^[a-zA-Z]{4}$/.test(part)) {
                return part.charAt(0).toUpperCase() + part.slice(1).toLowerCase()
            }
            if (part.length === 2 && /^[a-zA-Z]{2}$/.test(part)) {
                return part.toUpperCase()
            }
            return part.toLowerCase()
        })
        .join('-')
}

/**
 * Extract the lowercase primary language subtag from a valid BCP-47 locale tag.
 */
export function primaryLanguageSubtag(locale: string | null | undefined): string | null {
    const normalized = normalizeBcp47Locale(locale)
    if (normalized === null) {
        return null
    }

    const [primary] = normalized.split('-')
    return primary !== undefined && primary !== '' ? primary.toLowerCase() : null
}

/**
 * Determine whether a BCP-47 locale tag uses a right-to-left script or language.
 */
export function isRtlLocale(locale: string | null | undefined): boolean {
    const normalized = normalizeBcp47Locale(locale)
    if (normalized === null) {
        return false
    }

    const parts = normalized.split('-')
    const primary = parts[0]
    const second = parts[1]

    if (second !== undefined && second.length === 4 && /^[a-zA-Z]{4}$/.test(second)) {
        return RTL_SCRIPTS.has(second)
    }

    return primary !== undefined && RTL_LANGUAGES.has(primary.toLowerCase())
}

/**
 * Resolve HTML lang and dir attributes for an AI response with server-side direction precedence.
 */
export function resolveAiTextDirection(
    responseDir: 'ltr' | 'rtl' | null | undefined,
    responseLocale: string | null | undefined,
    fallbackSchemaDir: 'ltr' | 'rtl',
    fallbackSchemaLocale: string,
): ResolvedAiTextDirection {
    const safeSchemaLocale = normalizeBcp47Locale(fallbackSchemaLocale) ?? 'en'
    const safeResponseLocale = normalizeBcp47Locale(responseLocale)
    const lang = safeResponseLocale ?? safeSchemaLocale

    if (responseDir === 'rtl' || responseDir === 'ltr') {
        return { lang, dir: responseDir }
    }

    if (
        safeResponseLocale !== null &&
        safeResponseLocale.toLowerCase() !== safeSchemaLocale.toLowerCase()
    ) {
        return { lang, dir: isRtlLocale(safeResponseLocale) ? 'rtl' : 'ltr' }
    }

    return { lang, dir: fallbackSchemaDir }
}
