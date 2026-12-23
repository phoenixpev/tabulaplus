import { formatMoney, formatNumber, translate } from '../formatters'
import type { TabulaFormatters, TabulaTranslator } from '../types/components'
import type {
    PivotCalculation,
    PivotDimensionSchema,
    PivotMeasureSchema,
    PivotViewModeProps,
    TableSchema,
} from '../types/schema'
import type { FilterValue, ViewOptionValue } from '../types/state'
import type {
    PivotCellValue,
    PivotColumnNode,
    PivotLeafColumn,
    PivotPayload,
    PivotRowNode,
} from '../types/wire'
import { dateBucketKeyToRange, parseCrossFilterBoolean } from './chartCrossFilter'

export const PIVOT_ALL_ROWS_KEY = '__all__'
export const PIVOT_TOTAL_COL_KEY = '__total__'
export const PIVOT_UNASSIGNED_KEY = ''
export const PIVOT_NULL_SEGMENT = '__null__'

export interface PivotHeaderCell {
    node: PivotColumnNode
    colSpan: number
    rowSpan: number
}

export interface FlattenedPivotRow {
    node: PivotRowNode
    hasChildren: boolean
    isCollapsed: boolean
}

export interface PivotTotalsSummary {
    grandTotal: PivotCellValue | null
    rowTotalCount: number
    colTotalCount: number
}

export interface PivotDrillThroughResult {
    filters: Record<string, FilterValue>
    queryParams: Record<string, string | string[]>
    rowKeys: readonly string[]
    colKeys: readonly string[]
}

export interface PivotOptionsPatch {
    rows?: readonly string[] | undefined
    cols?: readonly string[] | undefined
    measures?: readonly string[] | undefined
    calc?: PivotCalculation | undefined
    sort_by?: string | null | undefined
    sort_dir?: 'asc' | 'desc' | undefined
}

const CALC_I18N_KEYS: Record<PivotCalculation, string> = {
    value: 'pivot.calc.value',
    pct_row: 'pivot.calc.pct_row',
    pct_col: 'pivot.calc.pct_col',
    pct_grand_total: 'pivot.calc.pct_grand_total',
}

/** Returns true when any row, column, or cell truncation flag is set on the pivot payload. */
export function isPivotTruncationActive(
    pivot:
        | Pick<PivotPayload, 'truncated_rows' | 'truncated_columns' | 'truncated_cells'>
        | null
        | undefined,
): boolean {
    return Boolean(
        pivot && (pivot.truncated_rows || pivot.truncated_columns || pivot.truncated_cells),
    )
}

/** Returns localized truncation warning messages for all active truncation flags. */
export function getPivotTruncationMessages(
    pivot: PivotPayload | null | undefined,
    schema: TableSchema | null | undefined,
    pluginTranslator?: TabulaTranslator,
): string[] {
    if (!pivot) {
        return []
    }
    const messages: string[] = []
    if (pivot.truncated_rows) {
        messages.push(translate(schema, pluginTranslator, 'pivot.truncated_rows'))
    }
    if (pivot.truncated_columns) {
        messages.push(translate(schema, pluginTranslator, 'pivot.truncated_columns'))
    }
    if (pivot.truncated_cells) {
        messages.push(translate(schema, pluginTranslator, 'pivot.truncated_cells'))
    }
    return messages
}

/** Returns the localized label for a pivot calculation mode. */
export function getPivotCalculationLabel(
    calc: PivotCalculation,
    schema: TableSchema | null | undefined,
    pluginTranslator?: TabulaTranslator,
): string {
    return translate(schema, pluginTranslator, CALC_I18N_KEYS[calc])
}

/**
 * Formats a pivot cell value according to the active calculation mode and measure
 * format. Preserves segregated multi-currency maps without summing across currencies.
 */
export function formatPivotCellValue(
    cell: PivotCellValue | null | undefined,
    measure: PivotMeasureSchema,
    calculation: PivotCalculation,
    locale = 'en',
    overrides?: TabulaFormatters,
): string {
    if (!cell) {
        return '—'
    }

    if (calculation !== 'value') {
        if (cell.display_value === null || !Number.isFinite(cell.display_value)) {
            return '—'
        }
        return formatNumber(cell.display_value, { locale, decimals: 2, suffix: '%' }, overrides)
    }

    const raw = cell.value
    if (raw !== null && typeof raw === 'object' && !Array.isArray(raw)) {
        const entries = Object.entries(raw)
        if (entries.length === 0) {
            return '—'
        }
        return entries
            .map(([currency, amount]) =>
                formatMoney(
                    amount,
                    currency,
                    {
                        locale,
                        inCents: measure.in_cents ?? true,
                    },
                    overrides,
                ),
            )
            .join(' · ')
    }

    const effective =
        cell.display_value !== null && Number.isFinite(cell.display_value)
            ? cell.display_value
            : typeof raw === 'number' && Number.isFinite(raw)
              ? raw
              : null

    if (effective === null) {
        return '—'
    }

    if (measure.format === 'money') {
        const currency =
            typeof measure.currency === 'string' && measure.currency.trim() !== ''
                ? measure.currency.trim().toUpperCase()
                : 'USD'
        return formatMoney(
            effective,
            currency,
            {
                locale,
                inCents: measure.in_cents ?? true,
            },
            overrides,
        )
    }

    if (measure.format === 'percent') {
        return formatNumber(
            effective,
            {
                locale,
                decimals: measure.decimals ?? 2,
                suffix: '%',
            },
            overrides,
        )
    }

    const decimals =
        measure.aggregate === 'count' ? 0 : measure.decimals !== undefined ? measure.decimals : undefined

    return formatNumber(
        effective,
        {
            locale,
            ...(decimals !== undefined ? { decimals } : {}),
        },
        overrides,
    )
}

function resolveMaxHeaderDepth(nodes: readonly PivotColumnNode[], current = 0): number {
    let max = current
    for (const node of nodes) {
        const nodeDepth = node.depth
        if (nodeDepth > max) {
            max = nodeDepth
        }
        if (node.children && node.children.length > 0) {
            const childMax = resolveMaxHeaderDepth(node.children, max)
            if (childMax > max) {
                max = childMax
            }
        }
    }
    return max
}

/**
 * Converts a nested pivot column header tree into depth-indexed `<thead>` rows
 * with accurate `colSpan` and `rowSpan` spans.
 */
export function buildPivotHeaderRows(
    headers: readonly PivotColumnNode[],
): PivotHeaderCell[][] {
    if (headers.length === 0) {
        return []
    }
    const maxDepth = resolveMaxHeaderDepth(headers, 0)
    const rows: PivotHeaderCell[][] = Array.from({ length: maxDepth + 1 }, () => [])

    const visit = (nodes: readonly PivotColumnNode[]): void => {
        for (const node of nodes) {
            const hasChildren = Boolean(node.children && node.children.length > 0)
            const rowSpan = hasChildren ? 1 : Math.max(1, maxDepth - node.depth + 1)
            const targetRow = rows[node.depth]
            if (targetRow) {
                targetRow.push({
                    node,
                    colSpan: Math.max(1, node.col_span),
                    rowSpan,
                })
            }
            if (hasChildren && node.children) {
                visit(node.children)
            }
        }
    }

    visit(headers)
    return rows.filter((row) => row.length > 0)
}

/**
 * Flattens a nested pivot row tree in a single O(N) pass, hiding descendants of
 * collapsed ancestors without mutating inner collapse state.
 */
export function flattenPivotRows(
    rows: readonly PivotRowNode[],
    collapsedPaths: ReadonlySet<string>,
): FlattenedPivotRow[] {
    const out: FlattenedPivotRow[] = []

    const visit = (nodes: readonly PivotRowNode[]): void => {
        for (const node of nodes) {
            const hasChildren = Boolean(node.children && node.children.length > 0)
            const isCollapsed = hasChildren && collapsedPaths.has(node.path)
            out.push({ node, hasChildren, isCollapsed })
            if (hasChildren && !isCollapsed && node.children) {
                visit(node.children)
            }
        }
    }

    visit(rows)
    return out
}

/** Summarizes grand total and row/column total counts for a specific measure. */
export function computePivotTotalsSummary(
    pivot: PivotPayload | null | undefined,
    measureKey: string,
): PivotTotalsSummary {
    if (!pivot) {
        return { grandTotal: null, rowTotalCount: 0, colTotalCount: 0 }
    }
    const grandTotal = pivot.grand_total?.[measureKey] ?? null
    let rowTotalCount = 0
    const countRows = (nodes: readonly PivotRowNode[]): void => {
        for (const node of nodes) {
            if (node.totals?.[measureKey]) {
                rowTotalCount += 1
            }
            if (node.children && node.children.length > 0) {
                countRows(node.children)
            }
        }
    }
    countRows(pivot.rows)

    const colTotals = pivot.column_totals ?? {}
    let colTotalCount = 0
    for (const colPath of Object.keys(colTotals)) {
        if (colTotals[colPath]?.[measureKey]) {
            colTotalCount += 1
        }
    }

    return { grandTotal, rowTotalCount, colTotalCount }
}

/** Finds a declared pivot dimension schema by key. */
export function resolvePivotDimensionByKey(
    dimensions: readonly PivotDimensionSchema[],
    key: string,
): PivotDimensionSchema | undefined {
    return dimensions.find((dim) => dim.key === key)
}

function appendBindingFilter(
    dim: PivotDimensionSchema | undefined,
    rawSegment: string | undefined,
    filters: Record<string, FilterValue>,
): 'added' | 'unassigned' | 'unbound' {
    const binding = dim?.drill_through
    if (!binding) {
        return 'unbound'
    }
    if (
        rawSegment === undefined ||
        rawSegment === PIVOT_UNASSIGNED_KEY ||
        rawSegment === PIVOT_NULL_SEGMENT
    ) {
        return 'unassigned'
    }

    switch (binding.filter_type) {
        case 'date_range': {
            if (!binding.date_bucket) {
                return 'unassigned'
            }
            const range = dateBucketKeyToRange(rawSegment, binding.date_bucket)
            if (!range) {
                return 'unassigned'
            }
            filters[binding.filter_key] = range
            return 'added'
        }
        case 'boolean': {
            const parsed = parseCrossFilterBoolean(rawSegment)
            if (parsed === null) {
                return 'unassigned'
            }
            filters[binding.filter_key] = parsed
            return 'added'
        }
        case 'multi_select': {
            const existing = filters[binding.filter_key]
            if (Array.isArray(existing)) {
                const next = existing.map(String)
                if (!next.includes(rawSegment)) {
                    next.push(rawSegment)
                }
                filters[binding.filter_key] = next
            } else {
                filters[binding.filter_key] = [rawSegment]
            }
            return 'added'
        }
        case 'select':
            filters[binding.filter_key] = rawSegment
            return 'added'
    }
}

function collectDrillThroughFilters(
    rowNode: PivotRowNode,
    leafCol: PivotLeafColumn,
    activeRows: readonly string[],
    activeCols: readonly string[],
    dimensions: readonly PivotDimensionSchema[],
    allowDrillThrough: boolean,
): Record<string, FilterValue> | null {
    if (!allowDrillThrough) {
        return null
    }

    const filters: Record<string, FilterValue> = {}
    let addedCount = 0

    if (rowNode.key !== PIVOT_ALL_ROWS_KEY && rowNode.path !== PIVOT_ALL_ROWS_KEY) {
        const rowDepthLimit = Math.min(activeRows.length, rowNode.path_keys.length)
        for (let i = 0; i < rowDepthLimit; i += 1) {
            const dimKey = activeRows[i]
            if (!dimKey) continue
            const dim = resolvePivotDimensionByKey(dimensions, dimKey)
            const status = appendBindingFilter(dim, rowNode.path_keys[i], filters)
            if (status === 'unassigned') {
                return null
            }
            if (status === 'added') {
                addedCount += 1
            }
        }
    }

    if (leafCol.path !== PIVOT_TOTAL_COL_KEY && activeCols.length > 0) {
        const colDepthLimit = Math.min(activeCols.length, leafCol.path_keys.length)
        for (let i = 0; i < colDepthLimit; i += 1) {
            const dimKey = activeCols[i]
            if (!dimKey) continue
            const dim = resolvePivotDimensionByKey(dimensions, dimKey)
            const status = appendBindingFilter(dim, leafCol.path_keys[i], filters)
            if (status === 'unassigned') {
                return null
            }
            if (status === 'added') {
                addedCount += 1
            }
        }
    }

    return addedCount > 0 ? filters : null
}

/**
 * Returns `true` when clicking the cell can safely drill through to table mode
 * with exact filters for every bound dimension along the row and column paths.
 */
export function isPivotCellDrillable(
    rowNode: PivotRowNode,
    leafCol: PivotLeafColumn,
    activeRows: readonly string[],
    activeCols: readonly string[],
    dimensions: readonly PivotDimensionSchema[],
    allowDrillThrough: boolean,
): boolean {
    return (
        collectDrillThroughFilters(
            rowNode,
            leafCol,
            activeRows,
            activeCols,
            dimensions,
            allowDrillThrough,
        ) !== null
    )
}

/** Serializes drill-through filters (merged with optional existing filters) into table-mode query params. */
export function buildPivotDrillThroughQueryParams(
    filters: Record<string, FilterValue>,
    existingFilters?: Record<string, FilterValue>,
): Record<string, string | string[]> {
    const merged: Record<string, FilterValue> = {
        ...(existingFilters ?? {}),
        ...filters,
    }
    const params: Record<string, string | string[]> = {
        mode: 'table',
        page: '1',
    }

    for (const [key, value] of Object.entries(merged)) {
        if (value === undefined || value === null || value === '') {
            continue
        }
        if (Array.isArray(value)) {
            const items = value.map(String).filter((entry) => entry !== '')
            if (items.length > 0) {
                params[`filters[${key}][]`] = items
            }
            continue
        }
        if (typeof value === 'boolean') {
            params[`filters[${key}]`] = value ? '1' : '0'
            continue
        }
        if (typeof value === 'object') {
            const record = value as Record<string, unknown>
            if (typeof record['from'] === 'string' && record['from'] !== '') {
                params[`filters[${key}][from]`] = record['from']
            }
            if (typeof record['to'] === 'string' && record['to'] !== '') {
                params[`filters[${key}][to]`] = record['to']
            }
            if (typeof record['preset'] === 'string' && record['preset'] !== '') {
                params[`filters[${key}][preset]`] = record['preset']
            }
            continue
        }
        params[`filters[${key}]`] = String(value)
    }

    return params
}

/**
 * Builds both the structured filter patch and flat URL query params for drilling
 * through from a pivot cell to `table` mode. Returns `null` when non-drillable.
 */
export function buildPivotDrillThrough(
    rowNode: PivotRowNode,
    leafCol: PivotLeafColumn,
    activeRows: readonly string[],
    activeCols: readonly string[],
    dimensions: readonly PivotDimensionSchema[],
    allowDrillThrough: boolean,
    existingFilters?: Record<string, FilterValue>,
): PivotDrillThroughResult | null {
    const filters = collectDrillThroughFilters(
        rowNode,
        leafCol,
        activeRows,
        activeCols,
        dimensions,
        allowDrillThrough,
    )
    if (!filters) {
        return null
    }
    return {
        filters,
        queryParams: buildPivotDrillThroughQueryParams(filters, existingFilters),
        rowKeys: [...rowNode.path_keys],
        colKeys: [...leafCol.path_keys],
    }
}

/** Safely extracts a string array from a `view_options` entry (supports array or CSV string). */
export function extractStringArrayOption(
    value: ViewOptionValue | undefined,
    fallback: readonly string[],
): string[] {
    if (Array.isArray(value)) {
        return value.filter((item): item is string => typeof item === 'string' && item !== '')
    }
    if (typeof value === 'string') {
        const trimmed = value.trim()
        if (trimmed === '') {
            return []
        }
        return trimmed
            .split(',')
            .map((item) => item.trim())
            .filter((item) => item !== '')
    }
    return [...fallback]
}

/** Moves an element one step up (`-1`) or down (`1`) without mutating the source array. */
export function moveArrayItem<T>(
    items: readonly T[],
    index: number,
    direction: -1 | 1,
): T[] {
    const target = index + direction
    if (index < 0 || index >= items.length || target < 0 || target >= items.length) {
        return [...items]
    }
    const next = [...items]
    const currentItem = next[index]
    const swapItem = next[target]
    if (currentItem === undefined || swapItem === undefined) {
        return next
    }
    next[index] = swapItem
    next[target] = currentItem
    return next
}

/**
 * Produces normalized `view_options` for `PivotView`, enforcing axis authorization,
 * disjoint rows & columns, configured max limits, and at least one active measure.
 */
export function buildNormalizedPivotViewOptions(
    current: Record<string, ViewOptionValue> | undefined,
    viewProps: PivotViewModeProps,
    patch: PivotOptionsPatch,
): Record<string, ViewOptionValue> {
    const allowedRowDims = new Set(
        viewProps.dimensions.filter((d) => d.axes.includes('row')).map((d) => d.key),
    )
    const allowedColDims = new Set(
        viewProps.dimensions.filter((d) => d.axes.includes('col')).map((d) => d.key),
    )
    const allowedMeasures = new Set(viewProps.measures.map((m) => m.key))

    const dedupeFilter = (
        keys: readonly string[],
        allowed: ReadonlySet<string>,
        limit: number,
    ): string[] => {
        const out: string[] = []
        for (const key of keys) {
            if (allowed.has(key) && !out.includes(key)) {
                out.push(key)
                if (out.length >= limit) {
                    break
                }
            }
        }
        return out
    }

    const baseRows = extractStringArrayOption(current?.['rows'], viewProps.default_rows)
    const baseCols = extractStringArrayOption(current?.['cols'], viewProps.default_cols)
    const baseMeasures = extractStringArrayOption(current?.['measures'], viewProps.default_measures)

    let nextRows = dedupeFilter(
        patch.rows ?? baseRows,
        allowedRowDims,
        Math.max(0, viewProps.max_row_dimensions),
    )
    let nextCols = dedupeFilter(
        patch.cols ?? baseCols,
        allowedColDims,
        Math.max(0, viewProps.max_col_dimensions),
    )

    // Keep row and column axes strictly disjoint.
    if (patch.rows !== undefined) {
        nextCols = nextCols.filter((key) => !nextRows.includes(key))
    } else if (patch.cols !== undefined) {
        nextRows = nextRows.filter((key) => !nextCols.includes(key))
    } else {
        nextCols = nextCols.filter((key) => !nextRows.includes(key))
    }

    let nextMeasures = dedupeFilter(
        patch.measures ?? baseMeasures,
        allowedMeasures,
        Math.max(1, viewProps.max_measures),
    )
    if (nextMeasures.length === 0) {
        const fallback = dedupeFilter(
            baseMeasures.length > 0 ? baseMeasures : viewProps.default_measures,
            allowedMeasures,
            Math.max(1, viewProps.max_measures),
        )
        const firstAllowed = viewProps.measures[0]?.key
        nextMeasures = fallback.length > 0 ? fallback : firstAllowed ? [firstAllowed] : []
    }

    const rawCalc = patch.calc ?? current?.['calc'] ?? viewProps.default_calculation
    const nextCalc: PivotCalculation =
        typeof rawCalc === 'string' &&
        viewProps.allowed_calculations.includes(rawCalc as PivotCalculation)
            ? (rawCalc as PivotCalculation)
            : viewProps.default_calculation

    const sortByRaw = patch.sort_by !== undefined ? patch.sort_by : current?.['sort_by']
    const sortBy = typeof sortByRaw === 'string' && sortByRaw !== '' ? sortByRaw : null

    const sortDirRaw = patch.sort_dir !== undefined ? patch.sort_dir : current?.['sort_dir']
    const sortDir: 'asc' | 'desc' = sortDirRaw === 'desc' ? 'desc' : 'asc'

    return {
        rows: nextRows,
        cols: nextCols,
        measures: nextMeasures,
        calc: nextCalc,
        ...(sortBy !== null ? { sort_by: sortBy, sort_dir: sortDir } : {}),
    }
}
