const CSS_LENGTH_RE = /^\d+(?:\.\d+)?(px|rem|em|vh|dvh|svh|lvh|%|ch)$/

/**
 * Normalizes a numeric or CSS-length `maxHeight` input into a safe CSS length
 * string, returning `null` when unset or invalid.
 */
export function normalizeMaxHeight(value: string | number | null | undefined): string | null {
    if (value === null || value === undefined) {
        return null
    }
    if (typeof value === 'number') {
        return Number.isFinite(value) && value > 0 ? `${value}px` : null
    }
    const trimmed = value.trim()
    return CSS_LENGTH_RE.test(trimmed) ? trimmed : null
}
