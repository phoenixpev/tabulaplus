<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent } from 'vue'
import { translate } from '../formatters'
import { resolveRowDisplayLabel } from '../utils/cellValues'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    DataTableUiClasses,
    TableComponentEntry,
    UseServerTableReturn,
} from '../types/components'
import type { ActionSchema, ColumnSchema, EmptyStateSchema } from '../types/schema'
import type { RowDetailPayload, TableRow } from '../types/wire'
import {
    resolveCellFormattingPresentation,
    resolveFormattingBadgeClasses,
    resolveFormattingDotClasses,
    resolveFormattingSurfaceClasses,
    type CellFormattingPresentation,
} from '../utils/styles'
import type { ResolvedFormattingStyle } from '../utils/conditionalFormatting'
import {
    resolveMetaColumns,
    resolvePrimaryBadgeColumn,
    resolveTitleColumn,
} from '../utils/viewColumns'
import TableEmptyState from '@tabula/components/TableEmptyState.vue'
import {
    ACTION_VARIANT_CLASSES,
    ROW_TONE_CLASSES,
    buildRowCellProps,
    getVisibleRowActions as filterVisibleRowActions,
    handleRowSurfaceClick,
    isRowHistoryActionVisible,
    openRowDetail,
    resolveRowActionDisabledReason,
    resolveRowActionLabel,
} from './rowHelpers'

const TableExpandableRow = defineAsyncComponent(() => import('@tabula/components/TableExpandableRow.vue'))

const {
    table: tableState,
    components,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
    'open-ai-diagnostics': []
}>()

const slots = defineSlots<{
    'mobile-card'?: (props: {
        row: TableRow<TCells>
        columns: readonly ColumnSchema[]
        table: UseServerTableReturn<TCells>
    }) => unknown
    empty?: (props: {
        hasActiveFilters: boolean
        emptyState: EmptyStateSchema
        clearFilters: () => void
    }) => unknown
    'row-actions'?: (props: {
        row: TableRow<TCells>
        actions: readonly ActionSchema[]
        trigger: (action: ActionSchema, row: TableRow<TCells>) => Promise<void>
    }) => unknown
    'row-detail'?: (props: {
        row: TableRow<TCells>
        detail: RowDetailPayload | null
        isLoading: boolean
        error: string | null
        retry: () => Promise<void>
    }) => unknown
}>()

const plugin = useTabulaContext()
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))

const selectionEnabled = computed(
    () =>
        tableState.schema.value.capabilities.row_selection ||
        tableState.schema.value.selection.enabled,
)

const expandingEnabled = computed(
    () =>
        tableState.schema.value.capabilities.row_expanding ||
        tableState.schema.value.row_component !== null,
)

const isSlideOverDetail = computed(
    () => tableState.schema.value.row_component?.presentation === 'slide_over',
)

const rowHistoryActionEnabled = computed(() =>
    isRowHistoryActionVisible(
        tableState.schema.value,
        tableState.endpoints.value,
        'row_actions',
    ),
)

const orderedVisibleColumns = computed<readonly ColumnSchema[]>(() => {
    const columns: ColumnSchema[] = []
    for (const leaf of tableState.table.getVisibleLeafColumns()) {
        const schemaCol = leaf.columnDef.meta?.schema
        if (schemaCol) {
            columns.push(schemaCol)
        }
    }
    return columns
})

const primaryColumn = computed<ColumnSchema | null>(() =>
    resolveTitleColumn(orderedVisibleColumns.value, {
        preferMobilePrimaryBeforeExclusions: true,
    }),
)

const badgeColumn = computed<ColumnSchema | null>(() =>
    resolvePrimaryBadgeColumn(orderedVisibleColumns.value, {
        excludedKeys: [primaryColumn.value?.key],
    }),
)

const detailColumns = computed<readonly ColumnSchema[]>(() =>
    resolveMetaColumns(orderedVisibleColumns.value, {
        excludedKeys: [primaryColumn.value?.key, badgeColumn.value?.key],
    })
        .filter((col) => col.mobile_hidden !== true)
        .slice()
        .sort((a, b) => (a.priority ?? Number.MAX_SAFE_INTEGER) - (b.priority ?? Number.MAX_SAFE_INTEGER)),
)

function getRowToneClass(row: TableRow<TCells>): string {
    return row._tone ? ROW_TONE_CLASSES[row._tone] ?? '' : ''
}

function getRowFormatting(rowKey: string): ResolvedFormattingStyle | null {
    return tableState.evaluatedFormatting.value.get(rowKey)?.row ?? null
}

function getRowFormatRulesAttr(rowKey: string): string | undefined {
    const matched = getRowFormatting(rowKey)?.matchedRuleIds
    return matched && matched.length > 0 ? matched.join(',') : undefined
}

function getRowSurfaceClass(row: TableRow<TCells>): string {
    const rowFmt = getRowFormatting(row._key)
    if (rowFmt !== null) {
        return resolveFormattingSurfaceClasses(rowFmt, 'row')
    }
    return getRowToneClass(row)
}

function hasRowSurfaceBackground(row: TableRow<TCells>): boolean {
    const rowFmt = getRowFormatting(row._key)
    if (rowFmt !== null) {
        return rowFmt.tone !== null || rowFmt.palette !== null
    }
    return Boolean(row._tone && row._tone !== 'neutral' && row._tone !== 'muted')
}

function getCellFormatting(rowKey: string, columnKey: string): ResolvedFormattingStyle | null {
    return tableState.evaluatedFormatting.value.get(rowKey)?.cells.get(columnKey) ?? null
}

function getCellFormatRulesAttr(rowKey: string, columnKey: string): string | undefined {
    const matched = getCellFormatting(rowKey, columnKey)?.matchedRuleIds
    return matched && matched.length > 0 ? matched.join(',') : undefined
}

function getCellSurfaceClass(row: TableRow<TCells>, columnKey: string): string {
    const cellFmt = getCellFormatting(row._key, columnKey)
    if (cellFmt !== null) {
        return resolveFormattingSurfaceClasses(cellFmt, 'cell')
    }
    return ''
}

function getCellPresentation(row: TableRow<TCells>, columnKey: string): CellFormattingPresentation {
    return resolveCellFormattingPresentation(
        getRowFormatting(row._key),
        getCellFormatting(row._key, columnKey),
    )
}

function getCellTooltip(row: TableRow<TCells>, columnKey: string): string | undefined {
    const cellFmt = getCellFormatting(row._key, columnKey)
    if (cellFmt !== null) {
        return cellFmt.tooltip ?? undefined
    }
    return row._cell_meta?.[columnKey]?.tooltip ?? undefined
}

function getFieldIndicators(
    rowKey: string,
    columnKey: string,
    includeRowIndicator = false,
): Array<{
    key: string
    style: ResolvedFormattingStyle
    indicator: NonNullable<ResolvedFormattingStyle['indicator']>
}> {
    const list: Array<{
        key: string
        style: ResolvedFormattingStyle
        indicator: NonNullable<ResolvedFormattingStyle['indicator']>
    }> = []
    if (includeRowIndicator) {
        const rowFmt = getRowFormatting(rowKey)
        if (rowFmt?.indicator) {
            list.push({ key: 'row', style: rowFmt, indicator: rowFmt.indicator })
        }
    }
    const cellFmt = getCellFormatting(rowKey, columnKey)
    if (cellFmt?.indicator) {
        list.push({ key: `cell-${columnKey}`, style: cellFmt, indicator: cellFmt.indicator })
    }
    return list
}

function buildCellProps(row: TableRow<TCells>, colSchema: ColumnSchema) {
    return buildRowCellProps(tableState, row, colSchema)
}

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    return filterVisibleRowActions(tableState.schema.value.row_actions, row)
}

async function triggerRowAction(action: ActionSchema, row: TableRow<TCells>): Promise<void> {
    await tableState.triggerAction(action, 'row', row)
}

function isExpanded(rowKey: string): boolean {
    if (isSlideOverDetail.value) {
        return tableState.activeDrawerRowKey.value === rowKey
    }
    return tableState.expandedRowKeys.value.includes(rowKey)
}

async function toggleExpand(row: TableRow<TCells>): Promise<void> {
    await openRowDetail(tableState, tableState.schema.value, row)
}

function onCardClick(row: TableRow<TCells>, event: MouseEvent): void {
    handleRowSurfaceClick({
        row,
        event,
        table: tableState,
        schema: tableState.schema.value,
        onRowClick: (clickedRow, clickedEvent) => emit('row-click', clickedRow, clickedEvent),
    })
}

function onDiagnoseRowSelection(row: TableRow<TCells>): void {
    const selectedForCohort = tableState.selectAllMatching.value
        ? tableState.selectedRowsOnPage.value.map((entry) => entry._key)
        : tableState.selectedKeys.value
    const rowKeys =
        row._selectable !== false && tableState.activeSelectionCohort.value !== null
            ? Array.from(new Set([row._key, ...selectedForCohort.slice(0, 5)]))
            : [row._key]
    void tableState.ai.diagnoseActionEligibility({
        rowKeys,
        actionScope: 'selection',
    })
}
</script>

<template>
    <div data-tabula-mobile-cards class="space-y-3 p-3 sm:p-4">
        <div
            v-if="tableState.rows.value.length === 0"
            class="rounded-tabula border border-tabula-border bg-tabula-surface px-6 py-10 text-center"
            :class="ui?.empty"
        >
            <TableEmptyState
                :schema="tableState.schema.value"
                :has-active-filters="tableState.hasActiveFilters.value"
                :empty-state="tableState.schema.value.empty_state"
                :on-clear-filters="tableState.clearAllFilters"
                :on-open-diagnostics="() => emit('open-ai-diagnostics')"
                :show-actions="Boolean(tableState.schema.value.capabilities.ai_diagnostics)"
                inner-class="space-y-2"
            >
                <template v-if="slots.empty" #empty="slotProps">
                    <slot name="empty" v-bind="slotProps" />
                </template>
            </TableEmptyState>
        </div>

        <article
            v-for="row in tableState.rows.value"
            v-else
            :key="row._key"
            :data-tabula-mobile-card="row._key"
            :data-tabula-row-format-rules="getRowFormatRulesAttr(row._key)"
            :title="getRowFormatting(row._key)?.tooltip ?? undefined"
            class="rounded-tabula border border-tabula-border p-3.5 text-start shadow-2xs transition-colors"
            :class="[
                !hasRowSurfaceBackground(row) ? 'bg-tabula-surface' : '',
                getRowSurfaceClass(row),
                row._url ? 'cursor-pointer' : '',
            ]"
            @click="onCardClick(row, $event)"
        >
            <slot
                v-if="slots['mobile-card']"
                name="mobile-card"
                :row="row"
                :columns="orderedVisibleColumns"
                :table="tableState"
            />

            <template v-else>
                <div class="flex items-start justify-between gap-2">
                    <div class="flex min-w-0 flex-1 items-start gap-2.5">
                        <div
                            v-if="selectionEnabled"
                            class="mt-0.5 flex shrink-0 items-center gap-1"
                        >
                            <input
                                type="checkbox"
                                data-tabula-stop-row-click
                                :checked="tableState.isRowSelected(row)"
                                :disabled="!tableState.isRowSelectable(row)"
                                :title="tableState.getRowDisabledReason(row) ?? undefined"
                                :aria-label="
                                    translate(tableState.schema.value, plugin.t, 'accessibility.select_row', {
                                        key: resolveRowDisplayLabel(row, orderedVisibleColumns),
                                    })
                                "
                                class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click.stop
                                @change="tableState.toggleRowSelection(row)"
                            />
                            <button
                                v-if="
                                    tableState.ai?.canDiagnose.value &&
                                    !tableState.isRowSelectable(row)
                                "
                                type="button"
                                data-tabula-stop-row-click
                                data-tabula-ai-diagnose-row-selection
                                :data-tabula-ai-row-key="row._key"
                                :aria-label="
                                    translate(
                                        tableState.schema.value,
                                        plugin.t,
                                        'ai.diagnose_row_selection_label',
                                    )
                                "
                                :title="
                                    translate(
                                        tableState.schema.value,
                                        plugin.t,
                                        'ai.diagnose_row_selection_label',
                                    )
                                "
                                class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full border border-tabula-border bg-tabula-surface text-[11px] font-semibold text-tabula-muted hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click.stop="onDiagnoseRowSelection(row)"
                            >
                                <span aria-hidden="true">?</span>
                            </button>
                        </div>

                        <div
                            v-if="primaryColumn"
                            :data-tabula-cell="primaryColumn.key"
                            :data-tabula-cell-format-rules="getCellFormatRulesAttr(row._key, primaryColumn.key)"
                            :title="getCellTooltip(row, primaryColumn.key)"
                            class="flex min-w-0 flex-1 flex-wrap items-center gap-1.5 rounded px-1 py-0.5"
                            :class="[
                                !getCellPresentation(row, primaryColumn.key).hasColor ? 'text-tabula-text' : '',
                                !getCellPresentation(row, primaryColumn.key).fontWeight ? 'font-medium' : '',
                                getCellSurfaceClass(row, primaryColumn.key),
                            ]"
                        >
                            <template
                                v-for="ind in getFieldIndicators(row._key, primaryColumn.key, true)"
                                :key="ind.key"
                            >
                                <span
                                    v-if="ind.indicator.type === 'dot'"
                                    data-tabula-format-indicator="dot"
                                    class="h-2 w-2 shrink-0 rounded-full"
                                    :class="resolveFormattingDotClasses(ind.style)"
                                    aria-hidden="true"
                                />
                                <span
                                    v-else-if="ind.indicator.type === 'icon'"
                                    data-tabula-format-indicator="icon"
                                    class="inline-flex shrink-0 items-center"
                                    aria-hidden="true"
                                >
                                    <component
                                        :is="resolveIcon(ind.indicator.icon ?? 'alertCircle', plugin.icons)"
                                        class="h-3.5 w-3.5 shrink-0"
                                    />
                                </span>
                                <span
                                    v-else-if="ind.indicator.type === 'badge'"
                                    data-tabula-format-indicator="badge"
                                    class="inline-flex shrink-0 items-center rounded-full px-1.5 py-0.5 text-[10px] font-medium ring-1 ring-inset"
                                    :class="resolveFormattingBadgeClasses(ind.style)"
                                >
                                    {{ ind.indicator.label }}
                                </span>
                            </template>
                            <div
                                data-tabula-cell-content
                                :data-tabula-format-color="getCellPresentation(row, primaryColumn.key).hasColor ? 'true' : undefined"
                                :data-tabula-format-weight="getCellPresentation(row, primaryColumn.key).fontWeight ?? undefined"
                                :data-tabula-format-decoration="getCellPresentation(row, primaryColumn.key).textDecoration ?? undefined"
                                class="min-w-0 flex-1"
                                :class="getCellPresentation(row, primaryColumn.key).contentClasses"
                            >
                                <component
                                    :is="tableState.resolveCellComponent(primaryColumn)"
                                    v-bind="buildCellProps(row, primaryColumn)"
                                />
                            </div>
                        </div>
                    </div>

                    <div
                        v-if="badgeColumn"
                        :data-tabula-cell="badgeColumn.key"
                        :data-tabula-cell-format-rules="getCellFormatRulesAttr(row._key, badgeColumn.key)"
                        :title="getCellTooltip(row, badgeColumn.key)"
                        class="flex shrink-0 items-center gap-1 rounded px-1 py-0.5"
                        :class="getCellSurfaceClass(row, badgeColumn.key)"
                    >
                        <template
                            v-for="ind in getFieldIndicators(row._key, badgeColumn.key)"
                            :key="ind.key"
                        >
                            <span
                                v-if="ind.indicator.type === 'dot'"
                                data-tabula-format-indicator="dot"
                                class="h-2 w-2 shrink-0 rounded-full"
                                :class="resolveFormattingDotClasses(ind.style)"
                                aria-hidden="true"
                            />
                            <span
                                v-else-if="ind.indicator.type === 'icon'"
                                data-tabula-format-indicator="icon"
                                class="inline-flex shrink-0 items-center"
                                aria-hidden="true"
                            >
                                <component
                                    :is="resolveIcon(ind.indicator.icon ?? 'alertCircle', plugin.icons)"
                                    class="h-3.5 w-3.5 shrink-0"
                                />
                            </span>
                            <span
                                v-else-if="ind.indicator.type === 'badge'"
                                data-tabula-format-indicator="badge"
                                class="inline-flex shrink-0 items-center rounded-full px-1.5 py-0.5 text-[10px] font-medium ring-1 ring-inset"
                                :class="resolveFormattingBadgeClasses(ind.style)"
                            >
                                {{ ind.indicator.label }}
                            </span>
                        </template>
                        <div
                            data-tabula-cell-content
                            :data-tabula-format-color="getCellPresentation(row, badgeColumn.key).hasColor ? 'true' : undefined"
                            :data-tabula-format-weight="getCellPresentation(row, badgeColumn.key).fontWeight ?? undefined"
                            :data-tabula-format-decoration="getCellPresentation(row, badgeColumn.key).textDecoration ?? undefined"
                            class="min-w-0"
                            :class="getCellPresentation(row, badgeColumn.key).contentClasses"
                        >
                            <component
                                :is="tableState.resolveCellComponent(badgeColumn)"
                                v-bind="buildCellProps(row, badgeColumn)"
                            />
                        </div>
                    </div>
                </div>

                <dl v-if="detailColumns.length > 0" class="mt-3 grid grid-cols-1 gap-2 border-t border-tabula-border pt-2.5 text-xs">
                    <div
                        v-for="col in detailColumns"
                        :key="col.key"
                        class="flex items-baseline justify-between gap-3"
                    >
                        <dt class="shrink-0 font-medium text-tabula-muted">{{ col.label }}</dt>
                        <dd
                            :data-tabula-cell="col.key"
                            :data-tabula-cell-format-rules="getCellFormatRulesAttr(row._key, col.key)"
                            :title="getCellTooltip(row, col.key)"
                            class="flex min-w-0 items-center justify-end gap-1 rounded px-1 py-0.5 text-end"
                            :class="[
                                !getCellPresentation(row, col.key).hasColor ? 'text-tabula-text' : '',
                                getCellSurfaceClass(row, col.key),
                            ]"
                        >
                            <template
                                v-for="ind in getFieldIndicators(row._key, col.key)"
                                :key="ind.key"
                            >
                                <span
                                    v-if="ind.indicator.type === 'dot'"
                                    data-tabula-format-indicator="dot"
                                    class="h-2 w-2 shrink-0 rounded-full"
                                    :class="resolveFormattingDotClasses(ind.style)"
                                    aria-hidden="true"
                                />
                                <span
                                    v-else-if="ind.indicator.type === 'icon'"
                                    data-tabula-format-indicator="icon"
                                    class="inline-flex shrink-0 items-center"
                                    aria-hidden="true"
                                >
                                    <component
                                        :is="resolveIcon(ind.indicator.icon ?? 'alertCircle', plugin.icons)"
                                        class="h-3.5 w-3.5 shrink-0"
                                    />
                                </span>
                                <span
                                    v-else-if="ind.indicator.type === 'badge'"
                                    data-tabula-format-indicator="badge"
                                    class="inline-flex shrink-0 items-center rounded-full px-1.5 py-0.5 text-[10px] font-medium ring-1 ring-inset"
                                    :class="resolveFormattingBadgeClasses(ind.style)"
                                >
                                    {{ ind.indicator.label }}
                                </span>
                            </template>
                            <div
                                data-tabula-cell-content
                                :data-tabula-format-color="getCellPresentation(row, col.key).hasColor ? 'true' : undefined"
                                :data-tabula-format-weight="getCellPresentation(row, col.key).fontWeight ?? undefined"
                                :data-tabula-format-decoration="getCellPresentation(row, col.key).textDecoration ?? undefined"
                                class="min-w-0"
                                :class="getCellPresentation(row, col.key).contentClasses"
                            >
                                <component
                                    :is="tableState.resolveCellComponent(col)"
                                    v-bind="buildCellProps(row, col)"
                                />
                            </div>
                        </dd>
                    </div>
                </dl>

                <div
                    v-if="
                        getVisibleRowActions(row).length > 0 ||
                        rowHistoryActionEnabled ||
                        (expandingEnabled && row._expandable !== false)
                    "
                    class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-tabula-border pt-2.5"
                >
                    <button
                        v-if="expandingEnabled && row._expandable !== false"
                        type="button"
                        data-tabula-stop-row-click
                        :data-tabula-mobile-expand="row._key"
                        :aria-expanded="isExpanded(row._key)"
                        class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface-subtle px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click.stop="toggleExpand(row)"
                    >
                        <component
                            :is="isExpanded(row._key) ? chevronDownIcon : chevronRightIcon"
                            class="h-3.5 w-3.5"
                            :class="!isExpanded(row._key) ? 'rtl:rotate-180' : ''"
                            aria-hidden="true"
                        />
                        <span>Details</span>
                    </button>

                    <div class="ms-auto flex flex-wrap items-center gap-1.5">
                        <slot
                            v-if="slots['row-actions']"
                            name="row-actions"
                            :row="row"
                            :actions="getVisibleRowActions(row)"
                            :trigger="triggerRowAction"
                        />
                        <template v-else>
                            <button
                                v-for="action in getVisibleRowActions(row)"
                                :key="action.key"
                                type="button"
                                data-tabula-stop-row-click
                                :data-tabula-action="action.key"
                                :disabled="resolveRowActionDisabledReason(action, row) !== null"
                                :title="
                                    resolveRowActionDisabledReason(action, row) ??
                                    (action.icon_only
                                        ? resolveRowActionLabel(action, row)
                                        : undefined)
                                "
                                :aria-label="
                                    action.icon_only
                                        ? resolveRowActionLabel(action, row)
                                        : undefined
                                "
                                class="inline-flex min-h-8 items-center rounded border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                                :class="ACTION_VARIANT_CLASSES[action.variant]"
                                @click.stop="triggerRowAction(action, row)"
                            >
                                {{ resolveRowActionLabel(action, row) }}
                            </button>
                            <button
                                v-if="rowHistoryActionEnabled"
                                type="button"
                                data-tabula-stop-row-click
                                data-tabula-row-history="true"
                                class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click.stop="void tableState.changeHistory.openDrawer(row._key)"
                            >
                                <component :is="clockIcon" class="h-3.5 w-3.5 shrink-0" />
                                <span>{{ translate(tableState.schema.value, plugin.t, 'history.view_history') }}</span>
                            </button>
                        </template>
                    </div>
                </div>
            </template>

            <div
                v-if="expandingEnabled && !isSlideOverDetail && isExpanded(row._key)"
                :data-tabula-expanded-row="row._key"
                data-tabula-stop-row-click
                class="mt-3 rounded-md border-t border-tabula-border bg-tabula-surface-subtle/50 p-3"
            >
                <TableExpandableRow
                    :table="tableState"
                    :row="row"
                    :components="components"
                    :ui="ui"
                >
                    <template v-if="slots['row-detail']" #row-detail="slotProps">
                        <slot name="row-detail" v-bind="slotProps" />
                    </template>
                </TableExpandableRow>
            </div>
        </article>
    </div>
</template>
