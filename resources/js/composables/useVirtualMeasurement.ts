import { computed, shallowRef } from 'vue'
import type { ComputedRef, ShallowRef } from 'vue'

const MAX_CACHED_HEIGHTS = 3000
const CACHE_KEEP_RADIUS = 1000
const HEIGHT_EPSILON = 0.5

export interface UseVirtualMeasurementOptions {
    /** Whether virtualization is currently active for this grid. */
    isActive: () => boolean
    /** The grid's <table> element (rows are read from its tbody). */
    getTable: () => HTMLElement | null
    /** Estimate used until real rows have been measured (configured row_height hint, else density default). */
    fallbackEstimate: () => number
}

export interface UseVirtualMeasurementReturn {
    /** Estimated row height: average of the first measured rows, else the fallback hint. */
    estimate: ComputedRef<number>
    /** Bumped whenever a measured height changed; layout computeds depend on it. */
    version: ShallowRef<number>
    heightOf: (index: number) => number | undefined
    /** Reads the rendered rows once and updates the bounded height cache. Safe to call at any time. */
    measure: () => void
    /**
     * Drops cached heights so the next measurement re-reads every rendered row (or drops a single
     * row index when `index` is provided). Pass `resetEstimate` when row geometry changed globally
     * (density / wrap mode / hint).
     */
    invalidate: (options?: { resetEstimate?: boolean; index?: number }) => void
    /**
     * Escape hatch for row growth the table cannot observe (late-loading images, web-font swaps,
     * external CSS): drop cached heights and re-measure the rendered rows immediately.
     */
    remeasure: () => void
}

/**
 * Measures rendered virtual rows into a bounded index -> height cache.
 *
 * Re-measuring strategy (deliberately one place so it can be swapped): the grid calls `measure()` after
 * every render (onUpdated), and `invalidate()` + re-measure on the explicit triggers it knows about
 * (density, wrap mode, column sizing/visibility/pinning/order, data refresh, expanded-row toggle, window
 * resize). There are NO per-row, container or tbody ResizeObservers.
 *
 * KNOWN LIMITATION: row growth with no Vue re-render (images or web fonts finishing, external CSS, a
 * child component changing its own height) is not seen until the next render/scroll; the layout then
 * self-heals with the anchor row preserved. Call `remeasure()` (also on the table handle) to correct it
 * immediately.
 */
export function useVirtualMeasurement(
    options: UseVirtualMeasurementOptions,
): UseVirtualMeasurementReturn {
    const heights = new Map<number, number>()
    const expandedIndices = new Set<number>()
    const lockedEstimate = shallowRef<number | null>(null)
    const version = shallowRef(0)

    const estimate = computed<number>(() => {
        const locked = lockedEstimate.value
        if (locked !== null && locked > 0) {
            return locked
        }
        const fallback = options.fallbackEstimate()
        return Number.isFinite(fallback) && fallback > 0 ? fallback : 44
    })

    function heightOf(index: number): number | undefined {
        return heights.get(index)
    }

    function elementHeight(el: HTMLElement): number {
        const rectHeight = typeof el.getBoundingClientRect === 'function' ? el.getBoundingClientRect().height : 0
        return rectHeight > 0 ? rectHeight : el.offsetHeight
    }

    function prune(minIndex: number, maxIndex: number): void {
        if (heights.size <= MAX_CACHED_HEIGHTS) {
            return
        }
        for (const key of heights.keys()) {
            if (key < minIndex - CACHE_KEEP_RADIUS || key > maxIndex + CACHE_KEEP_RADIUS) {
                heights.delete(key)
                expandedIndices.delete(key)
            }
        }
    }

    function measure(): void {
        if (!options.isActive()) {
            return
        }
        const table = options.getTable()
        if (!table) {
            return
        }

        let changed = false
        let sum = 0
        let count = 0
        let minIndex = Number.POSITIVE_INFINITY
        let maxIndex = Number.NEGATIVE_INFINITY

        const rows = table.querySelectorAll<HTMLElement>('tbody tr[data-tabula-virtual-index]')
        for (const tr of rows) {
            const index = Number(tr.getAttribute('data-tabula-virtual-index'))
            if (!Number.isFinite(index)) {
                continue
            }
            minIndex = Math.min(minIndex, index)
            maxIndex = Math.max(maxIndex, index)

            if (!tr.hasAttribute('data-tabula-row')) {
                // Skeleton rows render at the estimate; forget any stale measured height for that index.
                expandedIndices.delete(index)
                changed = heights.delete(index) || changed
                continue
            }

            const firstSibling = tr.nextElementSibling
            const hasExpandedSibling =
                firstSibling instanceof HTMLElement &&
                firstSibling.hasAttribute('data-tabula-expanded-row')

            if (
                heights.has(index) &&
                lockedEstimate.value !== null &&
                !hasExpandedSibling &&
                !expandedIndices.has(index)
            ) {
                continue
            }

            const rowHeight = elementHeight(tr)
            if (!(rowHeight > 0)) {
                continue
            }
            if (lockedEstimate.value === null) {
                sum += rowHeight
                count++
            }

            let unit = rowHeight
            let sibling = firstSibling
            while (sibling instanceof HTMLElement && sibling.hasAttribute('data-tabula-expanded-row')) {
                unit += elementHeight(sibling)
                sibling = sibling.nextElementSibling
            }

            if (hasExpandedSibling) {
                expandedIndices.add(index)
            } else {
                expandedIndices.delete(index)
            }

            const previous = heights.get(index)
            if (previous === undefined || Math.abs(previous - unit) > HEIGHT_EPSILON) {
                heights.set(index, unit)
                changed = true
            }
        }

        if (count > 0 && lockedEstimate.value === null) {
            lockedEstimate.value = Math.max(1, Math.round(sum / count))
        }
        if (Number.isFinite(minIndex)) {
            prune(minIndex, maxIndex)
        }
        if (changed) {
            version.value++
        }
    }

    function invalidate(invalidateOptions: { resetEstimate?: boolean; index?: number } = {}): void {
        if (invalidateOptions.index !== undefined) {
            expandedIndices.delete(invalidateOptions.index)
            if (heights.delete(invalidateOptions.index)) {
                version.value++
            }
            return
        }
        heights.clear()
        expandedIndices.clear()
        if (invalidateOptions.resetEstimate === true) {
            lockedEstimate.value = null
        }
        version.value++
    }

    function remeasure(): void {
        invalidate()
        measure()
    }

    return { estimate, version, heightOf, measure, invalidate, remeasure }
}
