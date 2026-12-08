const CSS_LENGTH_RE = /^\d+(?:\.\d+)?(px|rem|em|vh|dvh|svh|lvh|%|ch)$/
const NUMERIC_PX_RE = /^(\d+(?:\.\d+)?)(?:px)?$/

export const BREAKPOINT_MAX_WIDTH: Record<string, number> = {
    sm: 639,
    md: 767,
    lg: 1023,
    xl: 1279,
    '2xl': 1535,
}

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

/**
 * Parses a positive pixel width string (e.g. `'120px'` or `'120'`) into a finite
 * positive number, returning `null` when unset or invalid.
 */
export function parseNumericPx(value: string | null | undefined): number | null {
    if (!value) {
        return null
    }
    const match = NUMERIC_PX_RE.exec(value.trim())
    if (!match?.[1]) {
        return null
    }
    const parsed = Number(match[1])
    return Number.isFinite(parsed) && parsed > 0 ? parsed : null
}

/**
 * Performs a shallow key/value equality check between two numeric maps.
 */
export function shallowEqualNumberRecords(
    a: Record<string, number>,
    b: Record<string, number>,
): boolean {
    const keysA = Object.keys(a)
    const keysB = Object.keys(b)
    if (keysA.length !== keysB.length) {
        return false
    }
    for (const key of keysA) {
        if (a[key] !== b[key]) {
            return false
        }
    }
    return true
}

/**
 * Resolves a Tailwind breakpoint token (`sm`..`2xl`) or numeric px string into
 * the max-width pixel threshold used for responsive mobile card switching.
 */
export function resolveMobileBreakpointMaxPx(breakpoint: string | undefined): number {
    if (!breakpoint) {
        return 767
    }
    const mapped = BREAKPOINT_MAX_WIDTH[breakpoint]
    if (mapped !== undefined) {
        return mapped
    }
    const parsed = Number.parseInt(breakpoint, 10)
    return Number.isFinite(parsed) && parsed > 0 ? parsed : 767
}
