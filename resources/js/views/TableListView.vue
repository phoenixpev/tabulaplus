<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import TableEmptyState from '@tabula/components/TableEmptyState.vue'
import { computed } from 'vue'
import {
    ACTION_VARIANT_CLASSES,
    ROW_TONE_CLASSES,
    buildRowCellProps,
    getVisibleRowActions as filterVisibleRowActions,
    handleRowSurfaceClick,
    openRowDetail as openDetail,
    resolveRowActionDisabledReason,
    resolveRowActionLabel,
} from '../components/rowHelpers'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type { ActionSchema, ColumnSchema, EmptyStateSchema } from '../types/schema'
import type { RowLockInfo, TableRow } from '../types/wire'
import { resolveRowDisplayLabel } from '../utils/cellValues'
import {
    filterVisibleColumns,
    resolveAvatarColumn,
    resolveBadgeColumns,
    resolveSubtitleColumn,
    resolveTimestampColumn,
    resolveTitleColumn,
} from '../utils/viewColumns'

interface ListViewProps {
    title_column?: string | undefined
    subtitle_column?: string | undefined
    avatar_column?: string | undefined
    badge_columns?: readonly string[] | undefined
    timestamp_column?: string | undefined
}

const props = defineProps<ViewModeComponentProps<TCells, ListViewProps>>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
}>()

const slots = defineSlots<{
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
}>()

const plugin = useTabulaContext()
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))

const selectionEnabled = computed(
    () => props.schema.capabilities.row_selection || props.schema.selection.enabled,
)

const expandingEnabled = computed(
    () => props.schema.capabilities.row_expanding || props.schema.row_component !== null,
)

const visibleColumns = computed<readonly ColumnSchema[]>(() =>
    filterVisibleColumns(props.schema.columns, props.table.columnVisibility.value),
)

const avatarColumn = computed<ColumnSchema | null>(() =>
    resolveAvatarColumn(
        visibleColumns.value,
        props.schema.columns,
        props.viewProps?.avatar_column,
    ),
)

const titleColumn = computed<ColumnSchema | null>(() =>
    resolveTitleColumn(visibleColumns.value, {
        allColumns: props.schema.columns,
        explicitKey: props.viewProps?.title_column,
        excludedKeys: [avatarColumn.value?.key],
        preferMobilePrimaryBeforeExclusions: true,
    }),
)

const timestampColumn = computed<ColumnSchema | null>(() =>
    resolveTimestampColumn(
        visibleColumns.value,
        props.schema.columns,
        props.viewProps?.timestamp_column,
        [titleColumn.value?.key],
    ),
)

const badgeColumns = computed<readonly ColumnSchema[]>(() =>
    resolveBadgeColumns(visibleColumns.value, {
        allColumns: props.schema.columns,
        explicitKeys: props.viewProps?.badge_columns,
        excludedKeys: [
            titleColumn.value?.key,
            avatarColumn.value?.key,
            timestampColumn.value?.key,
        ],
        limit: 3,
    }),
)

const subtitleColumn = computed<ColumnSchema | null>(() =>
    resolveSubtitleColumn(visibleColumns.value, {
        allColumns: props.schema.columns,
        explicitKey: props.viewProps?.subtitle_column,
        excludedKeys: [
            titleColumn.value?.key,
            avatarColumn.value?.key,
            timestampColumn.value?.key,
            ...badgeColumns.value.map((col) => col.key),
        ],
    }),
)

const EMPTY_ROW_LOCK_MAP: ReadonlyMap<string, RowLockInfo> = new Map()

const rowLockByKey = computed<ReadonlyMap<string, RowLockInfo>>(() => {
    if (!props.schema.lock_config && !props.rows.some((row) => Boolean(row._locked_by))) {
        return EMPTY_ROW_LOCK_MAP
    }
    const map = new Map<string, RowLockInfo>()
    for (const row of props.rows) {
        const lock = props.table.getRowLock(row._key)
        if (lock) {
            map.set(row._key, lock)
        }
    }
    return map
})

function buildCellProps(row: TableRow<TCells>, col: ColumnSchema) {
    return buildRowCellProps(props.table, row, col)
}

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    return filterVisibleRowActions(props.schema.row_actions, row)
}

async function openRowDetail(row: TableRow<TCells>): Promise<void> {
    await openDetail(props.table, props.schema, row)
}

function onRowClick(row: TableRow<TCells>, event: MouseEvent): void {
    handleRowSurfaceClick({
        row,
        event,
        table: props.table,
        schema: props.schema,
        onRowClick: (clickedRow, clickedEvent) => emit('row-click', clickedRow, clickedEvent),
    })
}
</script>

<template>
    <div data-tabula-view="list" class="divide-y divide-tabula-border bg-tabula-surface">
        <div v-if="rows.length === 0" class="px-6 py-12 text-center" data-tabula-empty>
            <TableEmptyState
                :schema="schema"
                :has-active-filters="table.hasActiveFilters.value"
                :empty-state="schema.empty_state"
                :on-clear-filters="table.clearAllFilters"
            >
                <template v-if="slots.empty" #empty="slotProps">
                    <slot name="empty" v-bind="slotProps" />
                </template>
            </TableEmptyState>
        </div>

        <ul v-else role="list" class="divide-y divide-tabula-border">
            <li
                v-for="row in rows"
                :key="row._key"
                :data-tabula-row="row._key"
                :data-tabula-highlighted="table.highlightedRowKey.value === row._key ? 'true' : undefined"
                class="group flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-start transition-colors hover:bg-tabula-surface-subtle/60 sm:px-5"
                :class="[
                    row._tone ? ROW_TONE_CLASSES[row._tone] ?? '' : '',
                    row._url ? 'cursor-pointer' : '',
                    table.focusedRowKey.value === row._key
                        ? 'bg-tabula-accent/5 ring-1 ring-inset ring-tabula-accent/40'
                        : '',
                    table.highlightedRowKey.value === row._key
                        ? 'animate-pulse bg-tabula-accent/10 ring-2 ring-inset ring-tabula-accent motion-reduce:animate-none'
                        : '',
                ]"
                @click="onRowClick(row, $event)"
            >
                <div class="flex min-w-0 flex-1 items-center gap-3">
                    <input
                        v-if="selectionEnabled"
                        type="checkbox"
                        data-tabula-stop-row-click
                        :checked="table.isRowSelected(row)"
                        :disabled="!table.isRowSelectable(row)"
                        :title="table.getRowDisabledReason(row) ?? undefined"
                        :aria-label="
                            translate(schema, plugin.t, 'accessibility.select_row', {
                                key: resolveRowDisplayLabel(
                                    row,
                                    titleColumn ? [titleColumn, ...schema.columns] : schema.columns,
                                ),
                            })
                        "
                        class="h-4 w-4 shrink-0 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click.stop
                        @change="table.toggleRowSelection(row)"
                    />

                    <div v-if="avatarColumn" class="shrink-0">
                        <component
                            :is="resolveCellComponent(avatarColumn)"
                            v-bind="buildCellProps(row, avatarColumn)"
                        />
                    </div>

                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <div v-if="titleColumn" class="min-w-0 font-medium text-tabula-text">
                                <component
                                    :is="resolveCellComponent(titleColumn)"
                                    v-bind="buildCellProps(row, titleColumn)"
                                />
                            </div>
                            <span
                                v-if="rowLockByKey.has(row._key)"
                                :data-tabula-row-lock="row._key"
                                class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-900 dark:bg-amber-900/40 dark:text-amber-200"
                            >
                                Editing: {{ rowLockByKey.get(row._key)?.name }}
                            </span>
                        </div>
                        <div v-if="subtitleColumn" class="mt-0.5 min-w-0 text-xs text-tabula-muted">
                            <component
                                :is="resolveCellComponent(subtitleColumn)"
                                v-bind="buildCellProps(row, subtitleColumn)"
                            />
                        </div>
                    </div>
                </div>

                <div class="ms-auto flex flex-wrap items-center gap-2">
                    <div
                        v-for="badgeCol in badgeColumns"
                        :key="badgeCol.key"
                        class="shrink-0"
                    >
                        <component
                            :is="resolveCellComponent(badgeCol)"
                            v-bind="buildCellProps(row, badgeCol)"
                        />
                    </div>

                    <div v-if="timestampColumn" class="shrink-0 text-xs text-tabula-muted">
                        <component
                            :is="resolveCellComponent(timestampColumn)"
                            v-bind="buildCellProps(row, timestampColumn)"
                        />
                    </div>

                    <div
                        v-if="getVisibleRowActions(row).length > 0 || (expandingEnabled && row._expandable !== false)"
                        class="flex items-center gap-1.5 opacity-95 transition-opacity group-hover:opacity-100"
                    >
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
                                class="inline-flex min-h-7 items-center rounded border px-2 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                                :class="ACTION_VARIANT_CLASSES[action.variant]"
                                @click.stop="triggerRowAction(action, row)"
                            >
                                {{ resolveRowActionLabel(action, row) }}
                            </button>
                        </template>

                        <button
                            v-if="expandingEnabled && row._expandable !== false"
                            type="button"
                            data-tabula-stop-row-click
                            :data-tabula-expand-btn="row._key"
                            :aria-label="translate(schema, plugin.t, 'accessibility.expand_row')"
                            class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click.stop="openRowDetail(row)"
                        >
                            <component :is="chevronRightIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                        </button>
                    </div>
                </div>
            </li>
        </ul>
    </div>
</template>
