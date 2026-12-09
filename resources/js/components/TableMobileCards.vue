<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent } from 'vue'
import { translate } from '../formatters'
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
    openRowDetail,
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
            class="rounded-tabula border border-tabula-border bg-tabula-surface p-3.5 text-start shadow-2xs transition-colors"
            :class="[getRowToneClass(row), row._url ? 'cursor-pointer' : '']"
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
                                        key: row._key,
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

                        <div v-if="primaryColumn" class="min-w-0 flex-1 font-medium text-tabula-text">
                            <component
                                :is="tableState.resolveCellComponent(primaryColumn)"
                                v-bind="buildCellProps(row, primaryColumn)"
                            />
                        </div>
                    </div>

                    <div v-if="badgeColumn" class="shrink-0">
                        <component
                            :is="tableState.resolveCellComponent(badgeColumn)"
                            v-bind="buildCellProps(row, badgeColumn)"
                        />
                    </div>
                </div>

                <dl v-if="detailColumns.length > 0" class="mt-3 grid grid-cols-1 gap-2 border-t border-tabula-border pt-2.5 text-xs">
                    <div
                        v-for="col in detailColumns"
                        :key="col.key"
                        class="flex items-baseline justify-between gap-3"
                    >
                        <dt class="shrink-0 font-medium text-tabula-muted">{{ col.label }}</dt>
                        <dd class="min-w-0 text-end text-tabula-text">
                            <component
                                :is="tableState.resolveCellComponent(col)"
                                v-bind="buildCellProps(row, col)"
                            />
                        </dd>
                    </div>
                </dl>

                <div
                    v-if="
                        getVisibleRowActions(row).length > 0 ||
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
                            class="h-3.5 w-3.5 rtl:rotate-180"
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
                                class="inline-flex min-h-8 items-center rounded border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="ACTION_VARIANT_CLASSES[action.variant]"
                                @click.stop="triggerRowAction(action, row)"
                            >
                                {{ row._action_meta?.[action.key]?.label ?? action.label }}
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
