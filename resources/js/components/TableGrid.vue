<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import type { Cell, Column, Header } from '@tanstack/vue-table'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    CellComponentProps,
    CellSlotProps,
    DataTableUiClasses,
    HeaderSlotProps,
    ServerTableFeatures,
    UseServerTableReturn,
} from '../types/components'
import type {
    ColumnAlignment,
    ColumnSchema,
    EmptyStateSchema,
    SemanticTone,
} from '../types/schema'
import type { TableRow } from '../types/wire'

const {
    table: tableController,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
}>()

const slots = defineSlots<{
    empty?: (props: {
        hasActiveFilters: boolean
        emptyState: EmptyStateSchema
        clearFilters: () => void
    }) => unknown
    [key: `cell-${string}`]: ((props: CellSlotProps<TCells>) => unknown) | undefined
    [key: `header-${string}`]: ((props: HeaderSlotProps<TCells>) => unknown) | undefined
}>()

const plugin = useTabulaContext()

const sortAscIcon = computed(() => resolveIcon('sortAsc', plugin.icons))
const sortDescIcon = computed(() => resolveIcon('sortDesc', plugin.icons))
const sortNeutralIcon = computed(() => resolveIcon('sortNeutral', plugin.icons))

const headerGroups = computed(() => tableController.table.getHeaderGroups())
const bodyRows = computed(() => tableController.table.getRowModel().rows)
const visibleColumnCount = computed(() =>
    Math.max(1, tableController.table.getVisibleLeafColumns().length),
)

const densityCellPadding = computed(() => {
    switch (tableController.density.value) {
        case 'compact':
            return 'px-3 py-1.5'
        case 'spacious':
            return 'px-5 py-4'
        case 'comfortable':
        default:
            return 'px-4 py-3'
    }
})

const ROW_TONE_CLASSES: Record<SemanticTone, string> = {
    neutral: '',
    info: 'bg-sky-50/50 dark:bg-sky-950/20',
    success: 'bg-emerald-50/50 dark:bg-emerald-950/20',
    warning: 'bg-amber-50/60 dark:bg-amber-950/20',
    danger: 'bg-rose-50/60 dark:bg-rose-950/20',
    muted: 'opacity-75',
}

function getHeaderSlot(key: string) {
    return slots[`header-${key}`]
}

function getCellSlot(key: string) {
    return slots[`cell-${key}`]
}

function alignmentClass(align: ColumnAlignment | undefined): string {
    if (align === 'center') {
        return 'text-center'
    }
    if (align === 'right') {
        return 'text-end'
    }
    return 'text-start'
}

function fallbackColumnSchema(id: string): ColumnSchema {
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

function resolveColumnSchema(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): ColumnSchema {
    return column.columnDef.meta?.schema ?? fallbackColumnSchema(column.id)
}

function getAriaSort(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): 'ascending' | 'descending' | 'none' | undefined {
    if (!column.getCanSort()) {
        return undefined
    }
    const sorted = column.getIsSorted()
    if (sorted === 'asc') {
        return 'ascending'
    }
    if (sorted === 'desc') {
        return 'descending'
    }
    return 'none'
}

function getPinnedClass(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
    isHeader: boolean,
): string {
    const pinned = column.getIsPinned()
    if (pinned === 'start') {
        return isHeader
            ? 'sticky start-0 z-20 bg-tabula-surface-subtle shadow-[1px_0_0_0_var(--color-tabula-border)]'
            : 'sticky start-0 z-10 bg-tabula-surface shadow-[1px_0_0_0_var(--color-tabula-border)]'
    }
    if (pinned === 'end') {
        return isHeader
            ? 'sticky end-0 z-20 bg-tabula-surface-subtle shadow-[-1px_0_0_0_var(--color-tabula-border)]'
            : 'sticky end-0 z-10 bg-tabula-surface shadow-[-1px_0_0_0_var(--color-tabula-border)]'
    }
    return ''
}

function onHeaderSortClick(
    header: Header<ServerTableFeatures, TableRow<TCells>, unknown>,
    event: MouseEvent,
): void {
    tableController.toggleSort(header.column.id, event.shiftKey)
}

function getSortPriorityBadge(
    column: Column<ServerTableFeatures, TableRow<TCells>, unknown>,
): number | null {
    if (tableController.queryState.value.sort.length <= 1) {
        return null
    }
    const index = column.getSortIndex()
    return index >= 0 ? index + 1 : null
}

function makeCellInvoker(rowKey: string, colKey: string) {
    return (interaction: string, payload?: Record<string, unknown>) =>
        tableController.invokeCellInteraction(rowKey, colKey, interaction, payload)
}

function buildCellProps(
    cell: Cell<ServerTableFeatures, TableRow<TCells>, unknown>,
): CellComponentProps<unknown, Record<string, unknown>, TCells> {
    const colSchema = resolveColumnSchema(cell.column)
    const row = cell.row.original
    const mergedProps: Record<string, unknown> = {
        ...colSchema.component.props,
        ...(row._component_props?.[colSchema.key] ?? {}),
    }
    const cellId = `${row._key}:${colSchema.key}`

    return {
        value: cell.getValue(),
        row,
        column: colSchema,
        componentProps: mergedProps,
        allowedInteractions: row._interactions?.[colSchema.key] ?? [],
        isBusy: tableController.busyCells.value.has(cellId),
        error: tableController.cellErrors.value[cellId] ?? null,
        invoke: makeCellInvoker(row._key, colSchema.key),
    }
}

function getRowToneClass(row: TableRow<TCells>): string {
    return row._tone ? ROW_TONE_CLASSES[row._tone] ?? '' : ''
}

function onRowClick(row: TableRow<TCells>, event: MouseEvent): void {
    const target = event.target
    if (
        target instanceof Element &&
        target.closest('[data-tabula-stop-row-click], a, button, input, select, textarea, label')
    ) {
        return
    }
    emit('row-click', row, event)
}
</script>

<template>
    <div class="overflow-x-auto" :class="ui?.tableWrapper">
        <table
            class="w-full border-collapse text-start text-sm text-tabula-text"
            :class="ui?.table"
        >
            <thead
                class="border-b border-tabula-border bg-tabula-surface-subtle text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                :class="ui?.thead"
            >
                <tr v-for="headerGroup in headerGroups" :key="headerGroup.id">
                    <th
                        v-for="header in headerGroup.headers"
                        :key="header.id"
                        scope="col"
                        :colspan="header.colSpan > 1 ? header.colSpan : undefined"
                        :aria-sort="getAriaSort(header.column)"
                        class="whitespace-nowrap px-4 py-3 font-semibold"
                        :class="[
                            alignmentClass(header.column.columnDef.meta?.align),
                            getPinnedClass(header.column, true),
                            ui?.th,
                        ]"
                    >
                        <template v-if="!header.isPlaceholder">
                            <slot
                                v-if="getHeaderSlot(header.column.id)"
                                :name="`header-${header.column.id}`"
                                :header="header"
                                :column="resolveColumnSchema(header.column)"
                                :table="tableController"
                            />
                            <button
                                v-else-if="header.column.getCanSort()"
                                type="button"
                                class="inline-flex min-h-9 items-center gap-1.5 rounded px-1 -ms-1 text-tabula-text transition-colors hover:text-tabula-accent"
                                @click="onHeaderSortClick(header, $event)"
                            >
                                <span>{{ resolveColumnSchema(header.column).label }}</span>
                                <span
                                    v-if="resolveColumnSchema(header.column).unit"
                                    class="text-[11px] font-normal text-tabula-muted"
                                >
                                    ({{ resolveColumnSchema(header.column).unit }})
                                </span>
                                <component
                                    :is="
                                        header.column.getIsSorted() === 'asc'
                                            ? sortAscIcon
                                            : header.column.getIsSorted() === 'desc'
                                              ? sortDescIcon
                                              : sortNeutralIcon
                                    "
                                    class="h-3.5 w-3.5"
                                    :class="
                                        header.column.getIsSorted()
                                            ? 'text-tabula-accent'
                                            : 'text-tabula-muted/60'
                                    "
                                />
                                <span
                                    v-if="getSortPriorityBadge(header.column) !== null"
                                    class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-tabula-accent/15 px-1 text-[10px] font-bold text-tabula-accent"
                                >
                                    {{ getSortPriorityBadge(header.column) }}
                                </span>
                            </button>
                            <span v-else class="inline-flex items-center gap-1">
                                <span>{{ resolveColumnSchema(header.column).label }}</span>
                                <span
                                    v-if="resolveColumnSchema(header.column).unit"
                                    class="text-[11px] font-normal text-tabula-muted"
                                >
                                    ({{ resolveColumnSchema(header.column).unit }})
                                </span>
                            </span>
                        </template>
                    </th>
                </tr>
            </thead>

            <tbody class="divide-y divide-tabula-border bg-tabula-surface" :class="ui?.tbody">
                <tr v-if="bodyRows.length === 0">
                    <td :colspan="visibleColumnCount" class="px-6 py-12 text-center" :class="ui?.empty">
                        <slot
                            v-if="slots.empty"
                            name="empty"
                            :has-active-filters="tableController.hasActiveFilters.value"
                            :empty-state="tableController.schema.value.empty_state"
                            :clear-filters="tableController.clearAllFilters"
                        />
                        <div v-else class="mx-auto max-w-md space-y-2">
                            <p class="text-sm font-semibold text-tabula-text">
                                {{
                                    tableController.hasActiveFilters.value
                                        ? tableController.schema.value.empty_state.filtered_heading
                                        : tableController.schema.value.empty_state.heading
                                }}
                            </p>
                            <p class="text-xs text-tabula-muted">
                                {{
                                    tableController.hasActiveFilters.value
                                        ? tableController.schema.value.empty_state
                                              .filtered_description
                                        : tableController.schema.value.empty_state.description
                                }}
                            </p>
                            <div v-if="tableController.hasActiveFilters.value" class="pt-2">
                                <button
                                    type="button"
                                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle"
                                    @click="tableController.clearAllFilters()"
                                >
                                    {{
                                        translate(
                                            tableController.schema.value,
                                            plugin.t,
                                            'empty.clear_filters',
                                        )
                                    }}
                                </button>
                            </div>
                        </div>
                    </td>
                </tr>

                <tr
                    v-for="row in bodyRows"
                    v-else
                    :key="row.id"
                    :data-tabula-row="row.original._key"
                    class="transition-colors hover:bg-tabula-surface-subtle/60"
                    :class="[
                        getRowToneClass(row.original),
                        row.original._url ? 'cursor-pointer' : '',
                        ui?.tr,
                    ]"
                    @click="onRowClick(row.original, $event)"
                >
                    <td
                        v-for="cell in row.getVisibleCells()"
                        :key="cell.id"
                        :data-tabula-cell="cell.column.id"
                        :title="row.original._cell_meta?.[cell.column.id]?.tooltip ?? undefined"
                        class="align-middle"
                        :class="[
                            densityCellPadding,
                            alignmentClass(cell.column.columnDef.meta?.align),
                            getPinnedClass(cell.column, false),
                            ui?.td,
                        ]"
                    >
                        <slot
                            v-if="getCellSlot(cell.column.id)"
                            :name="`cell-${cell.column.id}`"
                            :row="row.original"
                            :value="cell.getValue()"
                            :cell="cell"
                            :column="resolveColumnSchema(cell.column)"
                            :invoke="makeCellInvoker(row.original._key, cell.column.id)"
                        />
                        <component
                            :is="tableController.resolveCellComponent(resolveColumnSchema(cell.column))"
                            v-else
                            v-bind="buildCellProps(cell)"
                        />
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
