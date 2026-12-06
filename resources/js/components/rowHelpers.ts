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
