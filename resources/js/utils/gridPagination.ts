import type { TableSchema, TableViewModeSchema } from '../types/schema'
import type { PaginationMeta } from '../types/wire'

export interface ModePerPageConfig {
    isGrid: boolean
    allowed: readonly number[]
    defaultPerPage: number
}

const DEFAULT_ROWS_PER_PAGE_OPTIONS: readonly number[] = [2, 3, 4, 6]

function isRecord(value: unknown): value is Record<string, unknown> {
    return value !== null && typeof value === 'object' && !Array.isArray(value)
}

function isPositiveFiniteNumber(value: unknown): value is number {
    return typeof value === 'number' && Number.isFinite(value) && value > 0
}

/**
 * Clamp a grid column count into the supported 1..6 range.
 */
export function clampGridColumns(value: unknown, fallback: number): number {
    if (typeof value !== 'number' || !Number.isFinite(value)) {
        return fallback
    }
    return Math.min(6, Math.max(1, Math.round(value)))
}

/**
 * Resolve the default view mode key from schema view modes.
 */
export function resolveDefaultViewModeKey(schema: TableSchema): string {
    return (
        schema.view_modes.find((mode) => mode.default)?.key ??
        schema.view_modes[0]?.key ??
        'table'
    )
}

function findTargetViewMode(
    schema: TableSchema,
    modeKey: string,
): TableViewModeSchema | undefined {
    if (modeKey !== '') {
        return schema.view_modes.find((mode) => mode.key === modeKey)
    }
    return schema.view_modes.find((mode) => mode.default) ?? schema.view_modes[0]
}

function resolveColumnsLg(props: Record<string, unknown>): number | undefined {
    const columnsProp = props['columns']
    if (isPositiveFiniteNumber(columnsProp)) {
        return columnsProp
    }
    if (isRecord(columnsProp) && isPositiveFiniteNumber(columnsProp['lg'])) {
        return columnsProp['lg']
    }
    if (isPositiveFiniteNumber(props['lg'])) {
        return props['lg']
    }
    return undefined
}

/**
 * Resolve allowed and default item-count `per_page` values for the given view mode.
 */
export function resolveModePerPageConfig(
    schema: TableSchema,
    modeKey: string,
    meta?: PaginationMeta | null,
): ModePerPageConfig {
    const fallback: ModePerPageConfig = {
        isGrid: false,
        allowed: schema.per_page_options,
        defaultPerPage: schema.default_per_page,
    }

    const matchedMode = findTargetViewMode(schema, modeKey)
    if (!matchedMode || matchedMode.component !== 'tabula:view-grid') {
        return fallback
    }

    const viewProps = isRecord(matchedMode.props) ? matchedMode.props : {}
    const propRowOptions = Array.isArray(viewProps['rows_per_page_options'])
        ? viewProps['rows_per_page_options'].filter(isPositiveFiniteNumber)
        : []
    const rawDefaultRows = viewProps['default_rows_per_page']
    const hasExplicitDefaultRows = isPositiveFiniteNumber(rawDefaultRows)
    const gridMeta = meta?.grid_pagination ?? null

    if (propRowOptions.length === 0 && !hasExplicitDefaultRows && gridMeta === null) {
        return fallback
    }

    const rawItemsPerRow =
        (isPositiveFiniteNumber(viewProps['items_per_row'])
            ? viewProps['items_per_row']
            : undefined) ??
        resolveColumnsLg(viewProps) ??
        (gridMeta !== null && isPositiveFiniteNumber(gridMeta.items_per_row)
            ? gridMeta.items_per_row
            : undefined) ??
        3
    const itemsPerRow = clampGridColumns(rawItemsPerRow, 3)

    const metaRowOptions =
        gridMeta !== null
            ? gridMeta.rows_per_page_options.filter(isPositiveFiniteNumber)
            : []
    const rowOptions =
        propRowOptions.length > 0
            ? propRowOptions
            : metaRowOptions.length > 0
              ? metaRowOptions
              : DEFAULT_ROWS_PER_PAGE_OPTIONS

    const allowed = rowOptions.map((rows) => Math.max(1, Math.round(rows)) * itemsPerRow)

    const defaultRows = isPositiveFiniteNumber(rawDefaultRows)
        ? Math.max(1, Math.round(rawDefaultRows))
        : gridMeta !== null && isPositiveFiniteNumber(gridMeta.rows_per_page)
          ? Math.max(1, Math.round(gridMeta.rows_per_page))
          : Math.max(1, Math.round(rowOptions[0] ?? 3))

    return {
        isGrid: true,
        allowed,
        defaultPerPage: defaultRows * itemsPerRow,
    }
}
