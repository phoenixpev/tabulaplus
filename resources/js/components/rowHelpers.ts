import { router } from '@inertiajs/vue3'
import type {
    CellComponentProps,
    InvokeInteractionOptions,
    UseServerTableReturn,
} from '../types/components'
import type { ActionSchema, ColumnSchema, TableSchema, TransportMode } from '../types/schema'
import type { TableRow } from '../types/wire'
import { ACTION_VARIANT_CLASSES, ROW_TONE_CLASSES } from '../utils/styles'
import { sanitizeSafeUrl } from '../utils/url'

export { ACTION_VARIANT_CLASSES, ROW_TONE_CLASSES }

const INTERACTIVE_ROW_CLICK_SELECTOR =
    '[data-tabula-stop-row-click], a, button, input, select, textarea, label, [role="switch"]'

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

/** Builds standardized cell component props for grid cells and mobile card cells. */
export function buildRowCellProps<
    TCells extends Record<string, unknown> = Record<string, unknown>,
>(
    table: UseServerTableReturn<TCells>,
    row: TableRow<TCells>,
    column: ColumnSchema,
    value: unknown = row.cells[column.key],
): CellComponentProps<unknown, Record<string, unknown>, TCells> {
    const rowSpecificProps = row._component_props?.[column.key]
    const mergedProps: Record<string, unknown> = {
        ...column.component.props,
        ...(rowSpecificProps ?? {}),
    }
    const cellId = `${row._key}:${column.key}`

    return {
        value,
        row,
        column,
        componentProps: mergedProps,
        rowProps: rowSpecificProps,
        allowedInteractions: row._interactions?.[column.key] ?? [],
        isBusy: table.busyCells.value.has(cellId),
        error: table.cellErrors.value[cellId] ?? null,
        invoke: makeCellInvoker(table, row._key, column.key),
        validate: (interaction, payload, validateOnly) =>
            table.validateCellInteraction(
                row._key,
                column.key,
                interaction,
                payload,
                validateOnly,
            ),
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
