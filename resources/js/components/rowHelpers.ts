import { router } from '@inertiajs/vue3'
import type {
    CellComponentProps,
    InvokeInteractionOptions,
    UseServerTableReturn,
} from '../types/components'
import type { ActionVariant, ColumnSchema, SemanticTone, TransportMode } from '../types/schema'
import type { TableRow } from '../types/wire'
import { sanitizeSafeUrl } from '../utils/url'

const INTERACTIVE_ROW_CLICK_SELECTOR =
    '[data-tabula-stop-row-click], a, button, input, select, textarea, label, [role="switch"]'
const EMPTY_INTERACTIONS: readonly string[] = Object.freeze([])

interface CachedCellHandlers<
    TCells extends Record<string, unknown> = Record<string, unknown>,
> {
    invoke: CellComponentProps<unknown, Record<string, unknown>, TCells>['invoke']
    validate: NonNullable<CellComponentProps<unknown, Record<string, unknown>, TCells>['validate']>
    lastColProps?: Record<string, unknown> | undefined
    lastRowSpecificProps?: Record<string, unknown> | undefined
    mergedProps?: Record<string, unknown> | undefined
}

const cellHandlerCache = new WeakMap<
    object,
    WeakMap<TableRow<Record<string, unknown>>, Map<string, CachedCellHandlers<Record<string, unknown>>>>
>()

function getOrCreateCellHandlers<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    table: UseServerTableReturn<TCells>,
    row: TableRow<TCells>,
    colKey: string,
): CachedCellHandlers<TCells> {
    let rowMap = cellHandlerCache.get(table)
    if (!rowMap) {
        rowMap = new WeakMap()
        cellHandlerCache.set(table, rowMap)
    }
    const rowKeyed = row as TableRow<Record<string, unknown>>
    let colMap = rowMap.get(rowKeyed)
    if (!colMap) {
        colMap = new Map()
        rowMap.set(rowKeyed, colMap)
    }
    let entry = colMap.get(colKey) as CachedCellHandlers<TCells> | undefined
    if (!entry) {
        const rowKey = row._key
        entry = {
            invoke: makeCellInvoker(table, rowKey, colKey),
            validate: (interaction, payload, validateOnly) =>
                table.validateCellInteraction(
                    rowKey,
                    colKey,
                    interaction,
                    payload,
                    validateOnly,
                ),
        }
        colMap.set(colKey, entry as CachedCellHandlers<Record<string, unknown>>)
    }
    return entry
}

/** Semantic tone background/opacity utility classes shared across grid rows and mobile cards. */
export const ROW_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: '',
    info: 'bg-sky-50/50 dark:bg-sky-950/20',
    success: 'bg-emerald-50/50 dark:bg-emerald-950/20',
    warning: 'bg-amber-50/60 dark:bg-amber-950/20',
    danger: 'bg-rose-50/60 dark:bg-rose-950/20',
    muted: 'opacity-75',
}

/** Button variant classes shared across row actions, mobile card actions, and detail actions. */
export const ACTION_VARIANT_CLASSES: Record<ActionVariant, string> = {
    default: 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    secondary: 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    primary: 'border-transparent bg-tabula-accent text-white hover:opacity-90',
    danger: 'border-tabula-border bg-tabula-surface text-tabula-danger hover:bg-rose-50 dark:hover:bg-rose-950/40',
}

/**
 * Returns true when a click originated from an interactive child control inside a row/card
 * so row-level selection/navigation handlers should ignore it.
 */
export function isInteractiveRowClickTarget(target: EventTarget | null): boolean {
    return target instanceof Element && target.closest(INTERACTIVE_ROW_CLICK_SELECTOR) !== null
}

/** Creates an interaction invoker bound to a specific row key and column key. */
export function makeCellInvoker<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    table: UseServerTableReturn<TCells>,
    rowKey: string,
    colKey: string,
): CellComponentProps<unknown, Record<string, unknown>, TCells>['invoke'] {
    return (
        interaction: string,
        payload?: Record<string, unknown>,
        options?: InvokeInteractionOptions,
    ) => table.invokeCellInteraction(rowKey, colKey, interaction, payload, options)
}

/** Returns a WeakMap-cached interaction invoker bound to a specific table, row object, and column key. */
export function getRowCellInvoker<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    table: UseServerTableReturn<TCells>,
    row: TableRow<TCells>,
    colKey: string,
): CellComponentProps<unknown, Record<string, unknown>, TCells>['invoke'] {
    return getOrCreateCellHandlers(table, row, colKey).invoke
}

/** Builds standardized cell component props for grid cells and mobile card cells. */
export function buildRowCellProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    table: UseServerTableReturn<TCells>,
    row: TableRow<TCells>,
    column: ColumnSchema,
    value: unknown = row.cells[column.key],
): CellComponentProps<unknown, Record<string, unknown>, TCells> {
    const handlers = getOrCreateCellHandlers(table, row, column.key)
    const rowSpecificProps = row._component_props?.[column.key]
    const colProps = column.component.props
    let componentProps: Record<string, unknown>
    if (rowSpecificProps === undefined) {
        componentProps = colProps
    } else if (
        handlers.mergedProps !== undefined &&
        handlers.lastColProps === colProps &&
        handlers.lastRowSpecificProps === rowSpecificProps
    ) {
        componentProps = handlers.mergedProps
    } else {
        componentProps = {
            ...colProps,
            ...rowSpecificProps,
        }
        handlers.lastColProps = colProps
        handlers.lastRowSpecificProps = rowSpecificProps
        handlers.mergedProps = componentProps
    }
    const cellId = `${row._key}:${column.key}`

    return {
        value,
        row,
        column,
        componentProps,
        rowProps: rowSpecificProps,
        allowedInteractions: row._interactions?.[column.key] ?? EMPTY_INTERACTIONS,
        isBusy: table.busyCells.value.has(cellId),
        error: table.cellErrors.value[cellId] ?? null,
        invoke: handlers.invoke,
        validate: handlers.validate,
    }
}

/** Navigates to a sanitized row `_url` via Inertia visit (when internal & inertia transport) or full location assign. */
export function navigateToRowUrl(
    row: Pick<TableRow, '_url' | 'meta'>,
    transport: TransportMode | (string & {}),
): void {
    const safeUrl = sanitizeSafeUrl(row._url)
    if (!safeUrl) {
        return
    }
    const isExternal = row.meta?.['url_external'] === true
    if (!isExternal && transport === 'inertia' && typeof router?.visit === 'function') {
        router.visit(safeUrl)
    } else if (typeof window !== 'undefined') {
        window.location.assign(safeUrl)
    }
}
