import type { ComputedRef, Ref } from 'vue'
import type { TableDensity } from '../types/schema'
import type { TableRow } from '../types/wire'
import type { UseServerTableReturn } from '../types/components'

/**
 * Browsers cap single-element CSS heights (~33.5M px in Chromium/Blink and
 * ~17.8M px / ~8.9M px depending on Firefox version/zoom). At 1,050,012 rows
 * x 44px (~46.2M px), an unscaled tbody collapses or clamps scrollTop.
 * We cap the physical scroll height at 10,000,000px and map physical scrollTop
 * proportionally across [0, maxLogicalScrollTop] so every row 0..total-1 is
 * reachable while keeping topSpacer + renderedRows + bottomSpacer == physicalHeight.
 */
export const MAX_VIRTUAL_SCROLL_HEIGHT = 10_000_000
export const DEFAULT_VIRTUAL_OVERSCAN = 10

export const VIRTUAL_ROW_HEIGHT_BY_DENSITY: Record<TableDensity, number> = {
    compact: 36,
    comfortable: 44,
    spacious: 56,
}

export interface ComputeVirtualMetricsInput {
    total: number
    rowHeight: number
    viewportHeight: number
    scrollTop: number
    overscan?: number | undefined
}

export interface VirtualMetrics {
    totalLogicalHeight: number
    physicalHeight: number
    scaleFactor: number
    visibleStart: number
    visibleEnd: number
    renderStart: number
    renderEnd: number
    topSpacerHeight: number
    bottomSpacerHeight: number
    logicalScrollTop: number
}

export interface ComputeScrollTopForRowInput {
    index: number
    total: number
    rowHeight: number
    viewportHeight: number
}

function sanitizePositiveInt(value: number): number {
    if (!Number.isFinite(value) || value <= 0) {
        return 0
    }
    return Math.floor(value)
}

function sanitizeRowHeight(rowHeight: number): number {
    return Number.isFinite(rowHeight) && rowHeight > 0
        ? rowHeight
        : VIRTUAL_ROW_HEIGHT_BY_DENSITY.comfortable
}

function sanitizeViewportHeight(viewportHeight: number): number {
    return Number.isFinite(viewportHeight) && viewportHeight > 0 ? viewportHeight : 0
}

/**
 * Computes the visible/overscan row window and scaled physical spacer heights
 * for fixed-height row virtualization.
 */
export function computeVirtualMetrics(input: ComputeVirtualMetricsInput): VirtualMetrics {
    const safeTotal = sanitizePositiveInt(input.total)
    const safeRowHeight = sanitizeRowHeight(input.rowHeight)
    const safeViewportHeight = sanitizeViewportHeight(input.viewportHeight)
    const safeOverscan = Math.max(0, Math.floor(input.overscan ?? DEFAULT_VIRTUAL_OVERSCAN))

    if (safeTotal === 0) {
        return {
            totalLogicalHeight: 0,
            physicalHeight: 0,
            scaleFactor: 1,
            visibleStart: 0,
            visibleEnd: 0,
            renderStart: 0,
            renderEnd: 0,
            topSpacerHeight: 0,
            bottomSpacerHeight: 0,
            logicalScrollTop: 0,
        }
    }

    const totalLogicalHeight = safeTotal * safeRowHeight
    const isScaled = totalLogicalHeight > MAX_VIRTUAL_SCROLL_HEIGHT
    const physicalHeight = isScaled ? MAX_VIRTUAL_SCROLL_HEIGHT : totalLogicalHeight
    const scaleFactor = physicalHeight > 0 ? totalLogicalHeight / physicalHeight : 1

    const maxLogicalScrollTop = Math.max(0, totalLogicalHeight - safeViewportHeight)
    const maxPhysicalScrollTop = Math.max(0, physicalHeight - safeViewportHeight)
    const rawScrollTop = Number.isFinite(input.scrollTop) ? input.scrollTop : 0
    const safeScrollTop = Math.min(maxPhysicalScrollTop, Math.max(0, rawScrollTop))

    const logicalScrollTop =
        maxPhysicalScrollTop > 0
            ? isScaled
                ? (safeScrollTop / maxPhysicalScrollTop) * maxLogicalScrollTop
                : safeScrollTop
            : 0

    let visibleStart = 0
    let visibleEnd = 0
    if (safeViewportHeight > 0) {
        visibleStart = Math.min(
            safeTotal - 1,
            Math.max(0, Math.floor((logicalScrollTop + 1e-6) / safeRowHeight)),
        )
        visibleEnd = Math.min(
            safeTotal,
            Math.max(
                visibleStart + 1,
                Math.ceil((logicalScrollTop + safeViewportHeight - 1e-6) / safeRowHeight),
            ),
        )
    }

    // Anchor row `anchorRow` (the logical first visible row) at physical y `anchorTop`, then clamp so
    // that rows [anchorRow, logicalVisibleEnd) still fit inside [0, physicalHeight]. The rows reported as visible
    // are re-derived from physical positions so they always match what is inside the viewport.
    const anchorRow = visibleStart
    const logicalVisibleEnd = Math.max(visibleEnd, anchorRow + 1)
    const rawAnchorTop = safeScrollTop - (logicalScrollTop - anchorRow * safeRowHeight)
    const anchorTop = Math.round(
        Math.max(
            0,
            Math.min(rawAnchorTop, physicalHeight - (logicalVisibleEnd - anchorRow) * safeRowHeight),
        ),
    )
    if (safeViewportHeight > 0) {
        const skipped = Math.max(0, Math.floor((safeScrollTop - anchorTop + 1e-6) / safeRowHeight))
        visibleStart = Math.min(safeTotal - 1, anchorRow + skipped)
        visibleEnd = Math.min(
            safeTotal,
            Math.max(
                visibleStart + 1,
                anchorRow +
                    Math.ceil((safeScrollTop + safeViewportHeight - anchorTop - 1e-6) / safeRowHeight),
            ),
        )
    }
    const visibleTop = anchorTop + (visibleStart - anchorRow) * safeRowHeight
    const visibleBottom = anchorTop + (visibleEnd - anchorRow) * safeRowHeight

    // Cap overscan to rows that physically fit in [0, visibleTop] and [visibleBottom, physicalHeight].
    const fitsAbove = Math.max(0, Math.floor((visibleTop + 1e-6) / safeRowHeight))
    const fitsBelow = Math.max(0, Math.floor((physicalHeight - visibleBottom + 1e-6) / safeRowHeight))
    const overscanTop = Math.min(safeOverscan, visibleStart, fitsAbove)
    const overscanBottom = Math.min(safeOverscan, Math.max(0, safeTotal - visibleEnd), fitsBelow)

    const renderStart = visibleStart - overscanTop
    const renderEnd = Math.min(safeTotal, (visibleEnd > 0 ? visibleEnd : 0) + overscanBottom)
    const renderedRowsHeight = Math.max(0, renderEnd - renderStart) * safeRowHeight

    const rawTopSpacer = visibleTop - overscanTop * safeRowHeight
    const maxTopSpacer = Math.max(0, physicalHeight - renderedRowsHeight)
    const topSpacerHeight = Math.min(maxTopSpacer, Math.max(0, Math.round(rawTopSpacer)))
    const bottomSpacerHeight = Math.max(0, physicalHeight - topSpacerHeight - renderedRowsHeight)

    return {
        totalLogicalHeight,
        physicalHeight,
        scaleFactor,
        visibleStart,
        visibleEnd,
        renderStart,
        renderEnd,
        topSpacerHeight,
        bottomSpacerHeight,
        logicalScrollTop,
    }
}

/**
 * Maps a 0-based logical row index to the physical scrollTop needed to bring
 * that row into view within the (potentially scaled) scroll container.
 */
export function computeScrollTopForRow(input: ComputeScrollTopForRowInput): number {
    const safeTotal = sanitizePositiveInt(input.total)
    if (safeTotal === 0) {
        return 0
    }
    const safeRowHeight = sanitizeRowHeight(input.rowHeight)
    const safeViewportHeight = sanitizeViewportHeight(input.viewportHeight)
    const rawIndex = Number.isFinite(input.index) ? Math.floor(input.index) : 0
    const safeIndex = Math.min(safeTotal - 1, Math.max(0, rawIndex))

    const totalLogicalHeight = safeTotal * safeRowHeight
    const physicalHeight = Math.min(totalLogicalHeight, MAX_VIRTUAL_SCROLL_HEIGHT)
    const maxLogicalScrollTop = Math.max(0, totalLogicalHeight - safeViewportHeight)
    const maxPhysicalScrollTop = Math.max(0, physicalHeight - safeViewportHeight)

    if (maxLogicalScrollTop <= 0 || maxPhysicalScrollTop <= 0) {
        return 0
    }

    const targetLogicalTop = Math.min(maxLogicalScrollTop, safeIndex * safeRowHeight)
    if (totalLogicalHeight <= MAX_VIRTUAL_SCROLL_HEIGHT) {
        return targetLogicalTop
    }

    const proportional = (targetLogicalTop / maxLogicalScrollTop) * maxPhysicalScrollTop

    // In scaled mode the proportional mapping can place rows near the ends outside the physical
    // viewport; bisect on physical scrollTop until row `safeIndex` is fully visible.
    const rowFullyVisibleAt = (scrollTop: number): -1 | 0 | 1 => {
        const m = computeVirtualMetrics({
            total: safeTotal,
            rowHeight: safeRowHeight,
            viewportHeight: safeViewportHeight,
            scrollTop,
            overscan: 0,
        })
        if (safeIndex < m.renderStart) {
            return -1
        }
        if (safeIndex >= m.renderEnd) {
            return 1
        }
        const top = m.topSpacerHeight + (safeIndex - m.renderStart) * safeRowHeight
        if (top < scrollTop - 1) {
            return -1
        }
        if (top + safeRowHeight > scrollTop + safeViewportHeight + 1) {
            return 1
        }
        return 0
    }

    const initial = rowFullyVisibleAt(proportional)
    if (initial === 0) {
        return proportional
    }
    let low = initial === 1 ? proportional : 0
    let high = initial === 1 ? maxPhysicalScrollTop : proportional
    for (let step = 0; step < 64; step++) {
        const mid = (low + high) / 2
        const verdict = rowFullyVisibleAt(mid)
        if (verdict === 0) {
            return mid
        }
        if (verdict === 1) {
            low = mid
        } else {
            high = mid
        }
    }
    return initial === 1 ? maxPhysicalScrollTop : 0
}

export interface VirtualRenderRange {
    visibleStart: number
    visibleEnd: number
    renderStart: number
    renderEnd: number
}

export interface VirtualGridScroller {
    scrollToRow: (index: number) => void
    resetScroll: () => void
}

export interface VirtualGridBridge<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    readonly isVirtualized: ComputedRef<boolean>
    readonly chunkSize: ComputedRef<number>
    readonly total: ComputedRef<number>
    readonly renderRange: Readonly<Ref<VirtualRenderRange>>
    readonly cacheVersion: Readonly<Ref<number>>
    getLoadedRow: (rowIndex: number) => TableRow<TCells> | undefined
    syncRange: (range: VirtualRenderRange) => void
    registerScroller: (scroller: VirtualGridScroller) => () => void
}

const virtualGridBridgeRegistry = new WeakMap<object, VirtualGridBridge<Record<string, unknown>>>()

export function registerVirtualGridBridge<TCells extends Record<string, unknown>>(
    controller: UseServerTableReturn<TCells>,
    bridge: VirtualGridBridge<TCells>,
): void {
    virtualGridBridgeRegistry.set(
        controller,
        bridge as unknown as VirtualGridBridge<Record<string, unknown>>,
    )
}

export function getVirtualGridBridge<TCells extends Record<string, unknown>>(
    controller: UseServerTableReturn<TCells>,
): VirtualGridBridge<TCells> | undefined {
    return virtualGridBridgeRegistry.get(controller) as VirtualGridBridge<TCells> | undefined
}
