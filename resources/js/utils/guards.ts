/**
 * Returns true when `value` is a non-null, non-array object suitable for
 * string-keyed property lookup.
 */
export function isPlainRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
}
