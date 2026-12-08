import type { ColumnSchema } from '../types/schema'
import { parseNumericPx } from './layout'

export type ColumnPinZone = 'start' | 'end' | 'center'
export type LeadingUtilKey = 'reorder' | 'rowPinning' | 'selection' | 'expanding'
export type PinnedSection = 'thead' | 'thead-filter' | 'tbody-group' | 'tbody' | 'tfoot'

export interface PinnedColumnWidthSpec {
    id: string
    width: number
}

export interface PinnedLayoutOffsets {
    leadingOffsets: Partial<Record<LeadingUtilKey, number>>
    startColumnOffsets: Record<string, number>
    rowActionsOffset: number | null
    endColumnOffsets: Record<string, number>
    lastStartPinnedId: string | null
    firstEndPinnedId: string | null
}

export interface ComputePinnedLayoutOptions {
    startColumns: readonly PinnedColumnWidthSpec[]
    endColumns: readonly PinnedColumnWidthSpec[]
    isMinimal: boolean
    flags: {
        reorder: boolean
        rowPinning: boolean
        selection: boolean
        expanding: boolean
        rowActions: boolean
    }
    utilWidths?: Readonly<Partial<Record<LeadingUtilKey | 'rowActions', number>>> | undefined
}

/** Returns which pin zone (`start`, `end`, or `center`) a column key currently belongs to. */
export function getColumnPinZone(
    pinning: { start: readonly string[]; end: readonly string[] },
    columnKey: string,
): ColumnPinZone {
    if (pinning.start.includes(columnKey)) {
        return 'start'
    }
    if (pinning.end.includes(columnKey)) {
        return 'end'
    }
    return 'center'
}

/** Resolves the effective pixel width for a pinned column across measured, sized, schema, and TanStack fallback widths. */
export function resolvePinnedColumnWidthPx(
    schema: ColumnSchema | undefined,
    options: {
        measuredWidth?: number | undefined
        sizedWidth?: number | undefined
        tanstackSize?: number | undefined
    },
): number {
    if (typeof options.measuredWidth === 'number' && options.measuredWidth > 0) {
        return options.measuredWidth
    }
    if (
        typeof options.sizedWidth === 'number' &&
        Number.isFinite(options.sizedWidth) &&
        options.sizedWidth > 0
    ) {
        return options.sizedWidth
    }
    const schemaWidth = parseNumericPx(schema?.width)
    if (schemaWidth !== null) {
        return schemaWidth
    }
    const schemaMinWidth = parseNumericPx(schema?.min_width)
    if (schemaMinWidth !== null) {
        return schemaMinWidth
    }
    if (
        typeof options.tanstackSize === 'number' &&
        Number.isFinite(options.tanstackSize) &&
        options.tanstackSize > 0
    ) {
        return options.tanstackSize
    }
    return 150
}

function resolveUtilWidthPx(
    utilWidths: Readonly<Partial<Record<LeadingUtilKey | 'rowActions', number>>> | undefined,
    key: LeadingUtilKey | 'rowActions',
    fallbackPx: number,
): number {
    const measured = utilWidths?.[key]
    return typeof measured === 'number' && measured > 0 ? measured : fallbackPx
}

/** Computes cumulative logical start/end sticky offsets for pinned columns and utility columns. */
export function computePinnedLayout(options: ComputePinnedLayoutOptions): PinnedLayoutOffsets {
    const { startColumns, endColumns, isMinimal, flags, utilWidths } = options

    const leadingOffsets: Partial<Record<LeadingUtilKey, number>> = {}
    const startColumnOffsets: Record<string, number> = {}
    let startAcc = 0

    if (startColumns.length > 0) {
        if (flags.reorder) {
            leadingOffsets.reorder = startAcc
            startAcc += resolveUtilWidthPx(utilWidths, 'reorder', isMinimal ? 56 : 64)
        }
        if (flags.rowPinning) {
            leadingOffsets.rowPinning = startAcc
            startAcc += resolveUtilWidthPx(utilWidths, 'rowPinning', isMinimal ? 28 : 36)
        }
        if (flags.selection) {
            leadingOffsets.selection = startAcc
            startAcc += resolveUtilWidthPx(utilWidths, 'selection', isMinimal ? 32 : 40)
        }
        if (flags.expanding) {
            leadingOffsets.expanding = startAcc
            startAcc += resolveUtilWidthPx(utilWidths, 'expanding', isMinimal ? 32 : 40)
        }
    }

    for (const col of startColumns) {
        startColumnOffsets[col.id] = startAcc
        startAcc += col.width
    }

    let endAcc = 0
    let rowActionsOffset: number | null = null
    if (endColumns.length > 0 && flags.rowActions) {
        rowActionsOffset = 0
        endAcc += resolveUtilWidthPx(utilWidths, 'rowActions', 96)
    }

    const endColumnOffsets: Record<string, number> = {}
    for (let i = endColumns.length - 1; i >= 0; i--) {
        const col = endColumns[i]
        if (!col) {
            continue
        }
        endColumnOffsets[col.id] = endAcc
        endAcc += col.width
    }

    return {
        leadingOffsets,
        startColumnOffsets,
        rowActionsOffset,
        endColumnOffsets,
        lastStartPinnedId:
            startColumns.length > 0 ? (startColumns[startColumns.length - 1]?.id ?? null) : null,
        firstEndPinnedId: endColumns.length > 0 ? (endColumns[0]?.id ?? null) : null,
    }
}

/** Returns the background class for a sticky pinned cell based on table section and minimal theme mode. */
export function getPinnedSurfaceClass(section: PinnedSection, isMinimal: boolean): string {
    if (section === 'thead' || section === 'tbody-group' || section === 'tfoot') {
        return isMinimal ? 'bg-tabula-surface' : 'bg-tabula-surface-subtle'
    }
    return 'bg-tabula-surface'
}

/** Returns the z-index class for a sticky pinned cell based on section and vertical scroll container presence. */
export function getPinnedZClass(section: PinnedSection, hasMaxHeight: boolean): string {
    if (section === 'thead' || section === 'thead-filter') {
        return hasMaxHeight ? 'z-30' : 'z-20'
    }
    if (section === 'tfoot') {
        return hasMaxHeight ? 'z-30' : 'z-10'
    }
    return 'z-10'
}

/** Returns the pinned edge indicator value for `[data-tabula-pin-edge]` test/styling hooks. */
export function getPinEdgeAttr(
    columnId: string,
    layout: PinnedLayoutOffsets,
): 'start' | 'end' | undefined {
    if (columnId === layout.lastStartPinnedId) {
        return 'start'
    }
    if (columnId === layout.firstEndPinnedId) {
        return 'end'
    }
    return undefined
}

/** Builds Tailwind classes for a sticky pinned data column cell or header. */
export function getPinnedColumnClass(
    pinned: 'start' | 'end' | false,
    options: {
        isEdge: boolean
        section: PinnedSection
        isMinimal: boolean
        hasMaxHeight: boolean
    },
): string {
    if (pinned !== 'start' && pinned !== 'end') {
        return ''
    }
    const surfaceClass = getPinnedSurfaceClass(options.section, options.isMinimal)
    const zClass = getPinnedZClass(options.section, options.hasMaxHeight)

    if (pinned === 'start') {
        const edgeShadow = options.isEdge
            ? 'shadow-[4px_0_8px_-4px_rgba(15,23,42,0.12)] rtl:shadow-[-4px_0_8px_-4px_rgba(15,23,42,0.12)]'
            : ''
        return `sticky ${zClass} ${surfaceClass} border-e border-tabula-border ${edgeShadow}`.trim()
    }

    const edgeShadow = options.isEdge
        ? 'shadow-[-4px_0_8px_-4px_rgba(15,23,42,0.12)] rtl:shadow-[4px_0_8px_-4px_rgba(15,23,42,0.12)]'
        : ''
    return `sticky ${zClass} ${surfaceClass} border-s border-tabula-border ${edgeShadow}`.trim()
}

/** Builds the inline logical inset style for a sticky pinned column. */
export function getPinnedColumnOffsetStyle(
    pinned: 'start' | 'end' | false,
    columnId: string,
    layout: PinnedLayoutOffsets,
): Record<string, string> | undefined {
    if (pinned === 'start') {
        const offset = layout.startColumnOffsets[columnId]
        if (offset !== undefined) {
            return { insetInlineStart: `${offset}px` }
        }
    }
    if (pinned === 'end') {
        const offset = layout.endColumnOffsets[columnId]
        if (offset !== undefined) {
            return { insetInlineEnd: `${offset}px` }
        }
    }
    return undefined
}

/** Builds Tailwind classes for sticky leading utility columns (reorder, pin, checkbox, expand). */
export function getLeadingUtilityPinnedClass(
    layout: PinnedLayoutOffsets,
    key: LeadingUtilKey,
    section: PinnedSection,
    isMinimal: boolean,
    hasMaxHeight: boolean,
): string {
    if (layout.leadingOffsets[key] === undefined) {
        return ''
    }
    return `sticky ${getPinnedZClass(section, hasMaxHeight)} ${getPinnedSurfaceClass(section, isMinimal)} border-e border-tabula-border`
}

/** Builds Tailwind classes for the sticky trailing row-actions column. */
export function getRowActionsPinnedClass(
    layout: PinnedLayoutOffsets,
    section: PinnedSection,
    isMinimal: boolean,
    hasMaxHeight: boolean,
    isMenuOpen = false,
): string {
    if (layout.rowActionsOffset === null) {
        return ''
    }
    const zClass = isMenuOpen ? 'z-30' : getPinnedZClass(section, hasMaxHeight)
    return `sticky ${zClass} ${getPinnedSurfaceClass(section, isMinimal)} border-s border-tabula-border`
}
