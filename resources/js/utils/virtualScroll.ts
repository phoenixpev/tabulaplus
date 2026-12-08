import type { TableDensity } from '../types/schema'
import type { TableRow } from '../types/wire'
import type { UseServerTableReturn } from '../types/components'

/** Structural reactive value interface compatible with Vue `Ref<T>` and `ComputedRef<T>`. */
export interface ReadonlyReactiveValue<T> {
    readonly value: T
}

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
export const WHEEL_LINE_HEIGHT_PX = 40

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
    /** Re-reads rendered row heights now (see useVirtualMeasurement). */
    remeasure: () => void
    invalidateMeasurement?: ((options?: { resetEstimate?: boolean; index?: number }) => void) | undefined
    isRowFullyVisible?: ((index: number) => boolean) | undefined
    revealRow?: ((index: number) => void) | undefined
}

export interface VirtualGridBridge<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    readonly isVirtualized: ReadonlyReactiveValue<boolean>
    readonly chunkSize: ReadonlyReactiveValue<number>
    readonly total: ReadonlyReactiveValue<number>
    readonly renderRange: ReadonlyReactiveValue<VirtualRenderRange>
    readonly cacheVersion: ReadonlyReactiveValue<number>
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

/**
 * Maps a fractional logical row index (the row currently at the top of the viewport, e.g. 41.25 means
 * a quarter of row 41 is scrolled out) to the physical scrollTop that shows it there. Used to keep the
 * same first-visible row when the row-height estimate changes (density / wrap mode / re-measure).
 */
export function computeScrollTopForIndexFloat(input: {
    index: number
    total: number
    rowHeight: number
    viewportHeight: number
}): number {
    const safeTotal = sanitizePositiveInt(input.total)
    if (safeTotal === 0) {
        return 0
    }
    const safeRowHeight = sanitizeRowHeight(input.rowHeight)
    const safeViewportHeight = sanitizeViewportHeight(input.viewportHeight)
    const totalLogicalHeight = safeTotal * safeRowHeight
    const physicalHeight = Math.min(totalLogicalHeight, MAX_VIRTUAL_SCROLL_HEIGHT)
    const maxLogicalScrollTop = Math.max(0, totalLogicalHeight - safeViewportHeight)
    const maxPhysicalScrollTop = Math.max(0, physicalHeight - safeViewportHeight)
    if (maxLogicalScrollTop <= 0 || maxPhysicalScrollTop <= 0) {
        return 0
    }
    const rawIndex = Number.isFinite(input.index) ? input.index : 0
    const logical = Math.min(maxLogicalScrollTop, Math.max(0, rawIndex * safeRowHeight))
    return totalLogicalHeight <= MAX_VIRTUAL_SCROLL_HEIGHT
        ? logical
        : (logical / maxLogicalScrollTop) * maxPhysicalScrollTop
}

export interface VirtualAnchor {
    /** Row index of the anchor row. */
    index: number
    /** Physical (tbody-relative) y of the anchor row's top edge. */
    top: number
}

export interface ComputeVirtualLayoutInput {
    total: number
    /** Estimated row height used for unmeasured rows and for the scroll-position -> row mapping. */
    estimate: number
    viewportHeight: number
    scrollTop: number
    /** Extra pixels rendered above and below the viewport. Defaults to DEFAULT_VIRTUAL_OVERSCAN estimates. */
    overscanPx?: number | undefined
    /** Measured height (px) of a row, or undefined when it has not been measured yet. */
    heightOf: (index: number) => number | undefined
    /** Anchor of the previous layout; honoured only when rows are not scaled (1:1 scrolling). */
    stickyAnchor?: VirtualAnchor | null | undefined
    /** A row that must end up fully visible (scrollToRow target), even once real heights are known. */
    pinIndex?: number | null | undefined
}

export interface VirtualLayout {
    physicalHeight: number
    scaleFactor: number
    scrollScale: number
    logicalScrollTop: number
    visibleStart: number
    visibleEnd: number
    renderStart: number
    renderEnd: number
    topSpacerHeight: number
    bottomSpacerHeight: number
    anchor: VirtualAnchor
}

export interface ComputeVirtualScrollScaleInput {
    total: number
    estimate: number
    viewportHeight: number
}

/**
 * Exact scroll-range scale factor (`maxLogicalScrollTop / maxPhysicalScrollTop`) so a
 * normalized logical wheel delta advances `logicalScrollTop` by an exact 1x logical pixels.
 */
export function computeVirtualScrollScale(input: ComputeVirtualScrollScaleInput): number {
    const safeTotal = sanitizePositiveInt(input.total)
    const safeEstimate = sanitizeRowHeight(input.estimate)
    const safeViewport = sanitizeViewportHeight(input.viewportHeight)
    const totalLogicalHeight = safeTotal * safeEstimate

    if (safeTotal === 0 || totalLogicalHeight <= MAX_VIRTUAL_SCROLL_HEIGHT) {
        return 1
    }

    const maxLogicalScrollTop = Math.max(0, totalLogicalHeight - safeViewport)
    const maxPhysicalScrollTop = Math.max(0, MAX_VIRTUAL_SCROLL_HEIGHT - safeViewport)
    if (maxLogicalScrollTop <= 0 || maxPhysicalScrollTop <= 0) {
        return 1
    }

    return maxLogicalScrollTop / maxPhysicalScrollTop
}

/**
 * Normalizes a DOM WheelEvent deltaY across pixel (0), line (1), and page (2) modes into logical px.
 */
export function normalizeWheelDeltaY(
    deltaY: number,
    deltaMode: number,
    viewportHeight: number,
): number {
    if (!Number.isFinite(deltaY) || deltaY === 0 || !Number.isFinite(deltaMode)) {
        return 0
    }
    if (deltaMode === 1) {
        return deltaY * WHEEL_LINE_HEIGHT_PX
    }
    if (deltaMode === 2) {
        if (!Number.isFinite(viewportHeight)) {
            return 0
        }
        return deltaY * Math.max(1, viewportHeight)
    }
    return deltaY
}

export interface ComputeScaledWheelStepInput {
    currentScrollTop: number
    maxPhysicalScrollTop: number
    logicalDeltaY: number
    scaleFactor: number
    remainder: number
    directionReversed?: boolean | undefined
}

export interface ScaledWheelStepResult {
    handled: boolean
    nextScrollTop: number
    nextRemainder: number
}

/**
 * Converts a normalized logical wheel delta into a scaled physical scrollTop step while allowing
 * natural scroll chaining at scroll boundaries and in unscaled mode.
 */
export function computeScaledWheelStep(
    input: ComputeScaledWheelStepInput,
): ScaledWheelStepResult {
    const safeMax =
        Number.isFinite(input.maxPhysicalScrollTop) && input.maxPhysicalScrollTop > 0
            ? input.maxPhysicalScrollTop
            : 0
    const safeCurrent = Number.isFinite(input.currentScrollTop) ? input.currentScrollTop : 0
    const safeDeltaY = Number.isFinite(input.logicalDeltaY) ? input.logicalDeltaY : 0
    const safeScale = Number.isFinite(input.scaleFactor) ? input.scaleFactor : 1
    const safeRemainder = Number.isFinite(input.remainder) ? input.remainder : 0

    if (safeScale <= 1 || safeMax <= 0 || safeDeltaY === 0) {
        return { handled: false, nextScrollTop: safeCurrent, nextRemainder: 0 }
    }

    if (
        (safeDeltaY < 0 && safeCurrent <= 0.5) ||
        (safeDeltaY > 0 && safeCurrent >= safeMax - 0.5)
    ) {
        return { handled: false, nextScrollTop: safeCurrent, nextRemainder: 0 }
    }

    const isReversed =
        input.directionReversed !== undefined
            ? input.directionReversed
            : (safeDeltaY > 0 && safeRemainder < 0) || (safeDeltaY < 0 && safeRemainder > 0)
    const effectiveRemainder = isReversed ? 0 : safeRemainder
    const physicalDelta = safeDeltaY / safeScale
    const target = Math.min(safeMax, Math.max(0, safeCurrent + physicalDelta + effectiveRemainder))

    return {
        handled: true,
        nextScrollTop: target,
        nextRemainder: 0,
    }
}

/**
 * Variable-row-height window. The scroll position picks an anchor row (proportional mapping with the
 * estimate; sticky 1:1 when rows are not scaled), then rows are laid out by walking real heights
 * (measured, else estimate) from that anchor. Spacers are derived from the same heights, so when a
 * measurement changes the anchor row keeps its physical position: no scrollTop write, no feedback.
 */
export function computeVirtualLayout(input: ComputeVirtualLayoutInput): VirtualLayout {
    const total = sanitizePositiveInt(input.total)
    const estimate = sanitizeRowHeight(input.estimate)
    const viewport = sanitizeViewportHeight(input.viewportHeight)
    const scrollTop = Number.isFinite(input.scrollTop) ? Math.max(0, input.scrollTop) : 0
    const overscanPx = Math.max(0, input.overscanPx ?? DEFAULT_VIRTUAL_OVERSCAN * estimate)

    if (total === 0) {
        return {
            physicalHeight: 0,
            scaleFactor: 1,
            scrollScale: 1,
            logicalScrollTop: 0,
            visibleStart: 0,
            visibleEnd: 0,
            renderStart: 0,
            renderEnd: 0,
            topSpacerHeight: 0,
            bottomSpacerHeight: 0,
            anchor: { index: 0, top: 0 },
        }
    }

    const nominal = computeVirtualMetrics({
        total,
        rowHeight: estimate,
        viewportHeight: viewport,
        scrollTop,
        overscan: 0,
    })
    const physicalHeight = nominal.physicalHeight

    const heightOf = (index: number): number => {
        const measured = input.heightOf(index)
        return measured !== undefined && Number.isFinite(measured) && measured > 0 ? measured : estimate
    }

    let anchorIndex = 0
    let anchorTop = 0
    const sticky = input.stickyAnchor
    if (scrollTop <= 0.5) {
        anchorIndex = 0
        anchorTop = 0
    } else if (
        sticky !== null &&
        sticky !== undefined &&
        nominal.scaleFactor === 1 &&
        sticky.index >= 0 &&
        sticky.index < total &&
        sticky.top > scrollTop - 2 * viewport - estimate &&
        sticky.top < scrollTop + 2 * viewport + estimate
    ) {
        anchorIndex = sticky.index
        anchorTop = sticky.top
    } else {
        const baseIndex = Math.min(
            total - 1,
            Math.max(0, Math.floor((nominal.logicalScrollTop + 1e-6) / estimate)),
        )
        const frac = Math.max(
            0,
            Math.min(0.999999, (nominal.logicalScrollTop - baseIndex * estimate) / estimate),
        )
        anchorIndex = baseIndex
        anchorTop = scrollTop - frac * heightOf(baseIndex)
    }

    let renderStart = anchorIndex
    let topY = anchorTop
    while (renderStart > 0 && topY > scrollTop - overscanPx) {
        const above = heightOf(renderStart - 1)
        if (topY - above < 0) {
            if (topY > scrollTop + 0.5) {
                topY -= above
                renderStart--
            }
            break
        }
        topY -= above
        renderStart--
    }

    let renderEnd = anchorIndex
    let bottomY = anchorTop
    while (renderEnd < total && (renderEnd === anchorIndex || bottomY < scrollTop + viewport + overscanPx)) {
        bottomY += heightOf(renderEnd)
        renderEnd++
    }

    let shift = 0
    if (topY < 0 || (renderStart === 0 && topY > 0.5)) {
        // Row 0 always starts at y = 0 and topSpacerHeight can never be negative.
        shift = -topY
    } else if (renderEnd === total) {
        if (physicalHeight > viewport && bottomY < scrollTop + viewport - 0.5) {
            // The last row never leaves blank space under it while the table is scrollable.
            shift = scrollTop + viewport - bottomY
        } else if (bottomY > physicalHeight + 0.5) {
            // Taller-than-estimate tail rows must not push the final row past physicalHeight.
            shift = Math.max(physicalHeight - bottomY, -topY)
        }
    }
    topY += shift
    bottomY += shift
    anchorTop += shift

    if (shift > 0) {
        while (renderStart > 0 && topY > scrollTop - overscanPx) {
            const above = heightOf(renderStart - 1)
            if (topY - above < 0) {
                if (topY > scrollTop + 0.5) {
                    topY -= above
                    renderStart--
                }
                break
            }
            topY -= above
            renderStart--
        }
        if (topY < 0) {
            const clampShift = -topY
            topY += clampShift
            bottomY += clampShift
            anchorTop += clampShift
        }
    } else if (shift < 0) {
        while (renderEnd < total && bottomY < scrollTop + viewport + overscanPx) {
            bottomY += heightOf(renderEnd)
            renderEnd++
        }
    }

    const pin = input.pinIndex
    if (pin !== null && pin !== undefined && pin >= renderStart && pin < renderEnd) {
        let pinTop = topY
        for (let index = renderStart; index < pin; index++) {
            pinTop += heightOf(index)
        }
        const pinBottom = pinTop + heightOf(pin)
        let pinShift = 0
        if (pinTop < scrollTop - 0.5 && renderStart > 0) {
            pinShift = scrollTop - pinTop
        } else if (pinBottom > scrollTop + viewport + 0.5) {
            const minBottomShift =
                renderEnd === total && physicalHeight > viewport
                    ? scrollTop + viewport - bottomY
                    : -Infinity
            pinShift = Math.max(scrollTop + viewport - pinBottom, -topY, minBottomShift)
        }
        topY += pinShift
        bottomY += pinShift
        anchorTop += pinShift
    }

    let visibleStart = anchorIndex
    let visibleStartTop = anchorTop
    let visibleEnd = anchorIndex + 1
    let cursor = topY
    let foundStart = false
    for (let index = renderStart; index < renderEnd; index++) {
        const rowTop = cursor
        cursor += heightOf(index)
        if (!foundStart && cursor > scrollTop + 0.5) {
            visibleStart = index
            visibleStartTop = rowTop
            foundStart = true
        }
        if (rowTop < scrollTop + viewport - 0.5) {
            visibleEnd = index + 1
        }
    }
    visibleEnd = Math.max(visibleEnd, visibleStart + 1)

    return {
        physicalHeight,
        scaleFactor: nominal.scaleFactor,
        scrollScale: computeVirtualScrollScale({ total, estimate, viewportHeight: viewport }),
        logicalScrollTop: nominal.logicalScrollTop,
        visibleStart,
        visibleEnd: Math.min(total, visibleEnd),
        renderStart,
        renderEnd,
        topSpacerHeight: topY,
        bottomSpacerHeight: Math.max(0, physicalHeight - topY - (bottomY - topY)),
        anchor: { index: visibleStart, top: visibleStartTop },
    }
}
