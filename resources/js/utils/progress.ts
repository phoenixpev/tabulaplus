/**
 * Computes clamped integer progress percentage `[0, 100]` from `processed` and `total`.
 */
export function computeProgressPercent(
    processed: number,
    total: number | null | undefined,
): number {
    if (total === null || total === undefined || !Number.isFinite(total) || total <= 0) {
        return 0
    }
    const safeProcessed = Number.isFinite(processed) ? processed : 0
    return Math.min(100, Math.max(0, Math.round((safeProcessed / total) * 100)))
}
