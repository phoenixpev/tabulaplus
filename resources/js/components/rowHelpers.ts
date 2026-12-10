import { router } from '@inertiajs/vue3'
import type {
    CellComponentProps,
    InvokeInteractionOptions,
    UseServerTableReturn,
} from '../types/components'
import type { ActionSchema, ColumnSchema, TableSchema, TransportMode } from '../types/schema'
import type { TableEndpoints, TableRow } from '../types/wire'
import { ACTION_VARIANT_CLASSES, ROW_TONE_CLASSES } from '../utils/styles'
import { sanitizeSafeUrl } from '../utils/url'

export { ACTION_VARIANT_CLASSES, ROW_TONE_CLASSES }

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

/** Filters schema `row_actions` to those permitted by `row._actions`, optionally preserving action groups. */
export function getVisibleRowActions(
    rowActions: readonly ActionSchema[],
    row: Pick<TableRow, '_actions'>,
    options: { preserveGroups?: boolean | undefined } = {},
): ActionSchema[] {
    const allowed = row._actions
    const visible: ActionSchema[] = []

    for (const item of rowActions) {
        if (item.type === 'group') {
            const children = item.actions.filter(
                (child) => allowed === undefined || allowed.includes(child.key),
            )
            if (options.preserveGroups) {
                if (children.length > 0) {
                    visible.push({ ...item, actions: children })
                }
            } else {
                visible.push(...children)
            }
            continue
        }

        if (allowed === undefined || allowed.includes(item.key)) {
            visible.push(item)
        }
    }

    return visible
}

/** Returns a flat list of visible row actions alongside any parent group label for context menus. */
export function getVisibleRowActionEntries(
    rowActions: readonly ActionSchema[],
    row: Pick<TableRow, '_actions' | '_action_meta'>,
): Array<{
    action: ActionSchema
    label: string
    groupLabel?: string | undefined
}> {
    const allowed = row._actions
    const out: Array<{
        action: ActionSchema
        label: string
        groupLabel?: string | undefined
    }> = []

    for (const item of rowActions) {
        if (item.type === 'group') {
            for (const child of item.actions) {
                if (allowed === undefined || allowed.includes(child.key)) {
                    out.push({
                        action: child,
                        label: resolveRowActionLabel(child, row),
                        groupLabel: item.label,
                    })
                }
            }
            continue
        }
        if (allowed === undefined || allowed.includes(item.key)) {
            out.push({
                action: item,
                label: resolveRowActionLabel(item, row),
            })
        }
    }

    return out
}

/** Resolves an action's per-row dynamic label override or falls back to its static schema label. */
export function resolveRowActionLabel(
    action: Pick<ActionSchema, 'key' | 'label'>,
    row: Pick<TableRow, '_action_meta'>,
): string {
    return row._action_meta?.[action.key]?.label ?? action.label
}

/** Resolves an action's per-row `disabled_reason` from `row._action_meta`, or `null` when enabled. */
export function resolveRowActionDisabledReason(
    action: Pick<ActionSchema, 'key'>,
    row: Pick<TableRow, '_action_meta'> | undefined,
): string | null {
    const reason = row?._action_meta?.[action.key]?.disabled_reason
    return typeof reason === 'string' && reason.trim() !== '' ? reason : null
}

/** Returns true when the row change history trigger should be shown on the requested UI surface. */
export function isRowHistoryActionVisible(
    schema: Pick<TableSchema, 'capabilities' | 'change_history'>,
    endpoints: Pick<TableEndpoints, 'row_history'>,
    surface: 'row_actions' | 'context_menu',
): boolean {
    if (
        schema.capabilities.change_history !== true ||
        schema.change_history?.enabled !== true ||
        !endpoints.row_history
    ) {
        return false
    }
    return surface === 'row_actions'
        ? schema.change_history.show_in_row_actions_menu
        : schema.change_history.show_in_context_menu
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

/** Opens a row's slide-over detail drawer or toggles inline expansion when expandable. */
export async function openRowDetail<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    table: Pick<UseServerTableReturn<TCells>, 'openRowDrawer' | 'toggleRowExpanded'>,
    schema: Pick<TableSchema, 'row_component'>,
    row: Pick<TableRow<TCells>, '_key' | '_expandable'>,
): Promise<void> {
    if (row._expandable === false) {
        return
    }
    if (schema.row_component?.presentation === 'slide_over') {
        await table.openRowDrawer(row._key)
    } else {
        await table.toggleRowExpanded(row._key)
    }
}

/** Handles clicks on a row or card surface: focuses row, fires `row-click`, and navigates or opens detail. */
export function handleRowSurfaceClick<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(options: {
    row: TableRow<TCells>
    event: MouseEvent
    table: Pick<
        UseServerTableReturn<TCells>,
        'setFocusedRow' | 'openRowDrawer' | 'toggleRowExpanded'
    >
    schema: Pick<TableSchema, 'transport' | 'row_component' | 'capabilities'>
    onRowClick: (row: TableRow<TCells>, event: MouseEvent) => void
    openDetailOnClick?: boolean | undefined
    ignoreInteractiveTargets?: boolean | undefined
}): void {
    const { row, event, table, schema, onRowClick } = options
    if (options.ignoreInteractiveTargets !== false && isInteractiveRowClickTarget(event.target)) {
        return
    }
    table.setFocusedRow(row._key)
    onRowClick(row, event)
    if (event.defaultPrevented) {
        return
    }
    if (options.openDetailOnClick) {
        if (schema.row_component?.presentation === 'slide_over') {
            void table.openRowDrawer(row._key)
            return
        }
        if (
            (schema.capabilities.row_expanding || schema.row_component !== null) &&
            row._expandable !== false
        ) {
            void table.toggleRowExpanded(row._key)
            return
        }
    }
    if (row._url) {
        navigateToRowUrl(row, schema.transport)
    }
}
