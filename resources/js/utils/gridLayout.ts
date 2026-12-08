import type { ColumnAlignment, ColumnSchema, TableDensity, WrapMode } from '../types/schema'
import { parseNumericPx } from './layout'

export type DensityVariant = 'minimal' | TableDensity

export interface DensityTokens {
    readonly cellPadding: string
    readonly headerPadding: string
    readonly resizableHeaderEndPadding: string
    readonly utilityHeaderPadding: string
    readonly selectionHeaderPadding: string
    readonly sortButtonHeight: string
    readonly headerFilterPadding: string
    readonly utilityHeaderFilterPadding: string
    readonly selectionHeaderFilterPadding: string
    readonly unmappedHeaderFilterPadding: string
    readonly groupHeaderPadding: string
    readonly groupUtilityHeaderPadding: string
    readonly groupSelectionHeaderPadding: string
    readonly utilityCellPadding: string
    readonly selectionCellPadding: string
    readonly utilityButtonSize: string
    readonly dragHandleSize: string
    readonly rowActionButton: string
    readonly rowActionGroupGap: string
    readonly rowActionMenuItemPadding: string
    readonly expandedRowPadding: string
    readonly summaryPadding: string
    readonly utilitySummaryPadding: string
    readonly selectionSummaryPadding: string
}

export const DENSITY_TOKENS: Record<DensityVariant, DensityTokens> = {
    minimal: {
        cellPadding: 'px-1.5 py-0.5 text-xs leading-tight',
        headerPadding: 'px-1.5 py-1 text-[11px]',
        resizableHeaderEndPadding: 'pe-4',
        utilityHeaderPadding: 'px-1 py-1 text-[11px]',
        selectionHeaderPadding: 'px-1.5 py-1 text-[11px]',
        sortButtonHeight: 'min-h-6',
        headerFilterPadding: 'px-1.5 py-1',
        utilityHeaderFilterPadding: 'px-1 py-1',
        selectionHeaderFilterPadding: 'px-1.5 py-1',
        unmappedHeaderFilterPadding: 'px-1.5 py-1',
        groupHeaderPadding: 'px-1.5 py-1',
        groupUtilityHeaderPadding: 'px-1 py-1',
        groupSelectionHeaderPadding: 'px-1.5 py-1',
        utilityCellPadding: 'px-1 py-0.5 text-xs leading-tight',
        selectionCellPadding: 'px-1.5 py-0.5 text-xs leading-tight',
        utilityButtonSize: 'min-h-6 min-w-6',
        dragHandleSize: 'min-h-6 min-w-6',
        rowActionButton: 'min-h-6 min-w-6 px-1.5 py-0.5 text-xs',
        rowActionGroupGap: 'gap-1',
        rowActionMenuItemPadding: 'px-2 py-1',
        expandedRowPadding: 'p-2.5 sm:p-3',
        summaryPadding: 'px-1.5 py-1',
        utilitySummaryPadding: 'px-1 py-1',
        selectionSummaryPadding: 'px-1.5 py-1',
    },
    compact: {
        cellPadding: 'px-3 py-1.5',
        headerPadding: 'px-3 py-1.5 text-[11px]',
        resizableHeaderEndPadding: 'pe-4',
        utilityHeaderPadding: 'px-1.5 py-1.5 text-[11px]',
        selectionHeaderPadding: 'px-2 py-1.5 text-[11px]',
        sortButtonHeight: 'min-h-6',
        headerFilterPadding: 'px-3 py-1',
        utilityHeaderFilterPadding: 'px-1.5 py-1',
        selectionHeaderFilterPadding: 'px-2 py-1',
        unmappedHeaderFilterPadding: 'px-3 py-1',
        groupHeaderPadding: 'px-3 py-1',
        groupUtilityHeaderPadding: 'px-1.5 py-1',
        groupSelectionHeaderPadding: 'px-2 py-1',
        utilityCellPadding: 'px-1.5 py-1.5',
        selectionCellPadding: 'px-2 py-1.5',
        utilityButtonSize: 'min-h-6 min-w-6',
        dragHandleSize: 'min-h-6 min-w-6',
        rowActionButton: 'min-h-6 min-w-6 px-1.5 py-0.5 text-xs',
        rowActionGroupGap: 'gap-1',
        rowActionMenuItemPadding: 'px-2 py-1',
        expandedRowPadding: 'p-2.5 sm:p-3',
        summaryPadding: 'px-3 py-1.5',
        utilitySummaryPadding: 'px-1.5 py-1.5',
        selectionSummaryPadding: 'px-2 py-1.5',
    },
    comfortable: {
        cellPadding: 'px-4 py-3',
        headerPadding: 'px-4 py-3',
        resizableHeaderEndPadding: 'pe-5',
        utilityHeaderPadding: 'px-2 py-3',
        selectionHeaderPadding: 'px-3 py-3',
        sortButtonHeight: 'min-h-9',
        headerFilterPadding: 'px-3 py-2',
        utilityHeaderFilterPadding: 'px-2 py-2',
        selectionHeaderFilterPadding: 'px-3 py-2',
        unmappedHeaderFilterPadding: 'px-4 py-2',
        groupHeaderPadding: 'px-4 py-2',
        groupUtilityHeaderPadding: 'px-2 py-2',
        groupSelectionHeaderPadding: 'px-3 py-2',
        utilityCellPadding: 'px-2 py-3',
        selectionCellPadding: 'px-3 py-3',
        utilityButtonSize: 'min-h-7 min-w-7',
        dragHandleSize: 'min-h-7 min-w-6',
        rowActionButton: 'min-h-7 min-w-7 px-2 py-1 text-xs',
        rowActionGroupGap: 'gap-1.5',
        rowActionMenuItemPadding: 'px-3 py-1.5',
        expandedRowPadding: 'p-4 sm:p-5',
        summaryPadding: 'px-4 py-2.5',
        utilitySummaryPadding: 'px-2 py-2.5',
        selectionSummaryPadding: 'px-3 py-2.5',
    },
    spacious: {
        cellPadding: 'px-5 py-4',
        headerPadding: 'px-5 py-4',
        resizableHeaderEndPadding: 'pe-5',
        utilityHeaderPadding: 'px-3 py-4',
        selectionHeaderPadding: 'px-4 py-4',
        sortButtonHeight: 'min-h-10',
        headerFilterPadding: 'px-5 py-3',
        utilityHeaderFilterPadding: 'px-3 py-3',
        selectionHeaderFilterPadding: 'px-4 py-3',
        unmappedHeaderFilterPadding: 'px-5 py-3',
        groupHeaderPadding: 'px-5 py-3',
        groupUtilityHeaderPadding: 'px-3 py-3',
        groupSelectionHeaderPadding: 'px-4 py-3',
        utilityCellPadding: 'px-3 py-4',
        selectionCellPadding: 'px-4 py-4',
        utilityButtonSize: 'min-h-8 min-w-8',
        dragHandleSize: 'min-h-8 min-w-6',
        rowActionButton: 'min-h-8 min-w-8 px-2.5 py-1.5 text-xs',
        rowActionGroupGap: 'gap-2',
        rowActionMenuItemPadding: 'px-3.5 py-2',
        expandedRowPadding: 'p-5 sm:p-6',
        summaryPadding: 'px-5 py-3.5',
        utilitySummaryPadding: 'px-3 py-3.5',
        selectionSummaryPadding: 'px-4 py-3.5',
    },
}

/** Resolves the Tailwind token table for the active density and minimal theme state. */
export function resolveDensityTokens(density: TableDensity, isMinimal: boolean): DensityTokens {
    if (isMinimal) {
        return DENSITY_TOKENS.minimal
    }
    return DENSITY_TOKENS[density] ?? DENSITY_TOKENS.comfortable
}

/** Resolves text wrap Tailwind utility classes for a table cell wrap mode. */
export function resolveWrapModeClass(wrapMode: WrapMode): string {
    switch (wrapMode) {
        case 'wrap':
            return 'whitespace-normal break-words'
        case 'nowrap':
            return 'whitespace-nowrap'
        case 'truncate':
        default:
            return ''
    }
}

/** Maps a column alignment to a logical CSS text-alignment Tailwind class. */
export function alignmentClass(align: ColumnAlignment | undefined): string {
    if (align === 'center') {
        return 'text-center'
    }
    if (align === 'right') {
        return 'text-end'
    }
    return 'text-start'
}

/** Maps a column alignment to a flexbox justify-* Tailwind class for headers. */
export function headerAlignmentFlexClass(align: ColumnAlignment | undefined): string {
    if (align === 'center') {
        return 'justify-center'
    }
    if (align === 'right') {
        return 'justify-end'
    }
    return 'justify-start'
}

/** Builds a safe fallback ColumnSchema when a TanStack column lacks `meta.schema`. */
export function fallbackColumnSchema(id: string): ColumnSchema {
    return {
        key: id,
        label: id,
        description: null,
        unit: null,
        dynamic: false,
        align: 'left',
        sortable: false,
        nulls: null,
        searchable: false,
        toggleable: false,
        hidden_by_default: false,
        pinnable: false,
        default_pin: null,
        width: null,
        min_width: null,
        component: { name: 'tabula:text', props: {}, interactions: [] },
        meta: {},
    }
}

/** Computes inline width/minWidth styles for a column across explicit sizing, high-water locked width, and schema bounds. */
export function resolveColumnWidthStyle(
    schema: ColumnSchema | undefined,
    options: {
        sizedWidth?: number | undefined
        lockedWidth?: number | undefined
        shouldPreserveWidths?: boolean | undefined
    } = {},
): Record<string, string> | undefined {
    if (options.sizedWidth !== undefined) {
        return { width: `${options.sizedWidth}px`, minWidth: `${options.sizedWidth}px` }
    }
    if (
        options.shouldPreserveWidths &&
        typeof options.lockedWidth === 'number' &&
        options.lockedWidth > 0
    ) {
        const schemaMinPx = parseNumericPx(schema?.min_width)
        const effectiveWidth =
            schemaMinPx !== null && schemaMinPx > options.lockedWidth
                ? schemaMinPx
                : options.lockedWidth
        return { width: `${effectiveWidth}px`, minWidth: `${effectiveWidth}px` }
    }
    if (schema?.width) {
        return {
            width: schema.width,
            ...(schema.min_width ? { minWidth: schema.min_width } : {}),
        }
    }
    if (schema?.min_width) {
        return { minWidth: schema.min_width }
    }
    return undefined
}
