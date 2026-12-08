export interface BatchChangeTarget {
    row_key: string
    column?: string | null | undefined
}

const BATCH_CHANGE_ERROR_RE = /^changes\.(\d+)\.payload\./

/**
 * Parses a Laravel batch validation error key (`changes.<idx>.payload.<field>`)
 * and returns the 0-based change index, or `null` when it does not match.
 */
export function parseBatchChangeErrorKey(errorKey: string): number | null {
    const match = BATCH_CHANGE_ERROR_RE.exec(errorKey)
    if (!match?.[1]) {
        return null
    }
    const index = Number(match[1])
    return Number.isInteger(index) && index >= 0 ? index : null
}

/**
 * Maps Laravel `changes.<idx>.payload.*` error dictionaries onto `${row_key}:${column}`
 * cell IDs with their first error message.
 */
export function mapBatchErrorsToCellIds(
    errors: Record<string, readonly string[]>,
    changes: readonly BatchChangeTarget[],
): Record<string, string> {
    const mapped: Record<string, string> = {}
    for (const [errorKey, messages] of Object.entries(errors)) {
        const index = parseBatchChangeErrorKey(errorKey)
        if (index === null) {
            continue
        }
        const item = changes[index]
        const firstMessage = Array.isArray(messages) ? messages[0] : undefined
        if (item && firstMessage) {
            mapped[`${item.row_key}:${item.column ?? '_row'}`] = firstMessage
        }
    }
    return mapped
}
