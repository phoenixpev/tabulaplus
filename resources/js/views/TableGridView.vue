<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import TableEmptyState from '@tabula/components/TableEmptyState.vue'
import { computed } from 'vue'
import {
    ACTION_VARIANT_CLASSES,
    ROW_TONE_CLASSES,
    buildRowCellProps,
    getVisibleRowActions as filterVisibleRowActions,
    handleRowSurfaceClick,
    openRowDetail,
    resolveRowActionDisabledReason,
    resolveRowActionLabel,
} from '../components/rowHelpers'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type { ActionSchema, ColumnSchema, EmptyStateSchema, GridViewModeProps } from '../types/schema'
import type { TableRow } from '../types/wire'
import { resolveRowDisplayLabel } from '../utils/cellValues'
import { clampGridColumns } from '../utils/gridPagination'
import { sanitizeSafeUrl } from '../utils/url'
import {
    filterVisibleColumns,
    findColumnByKey,
    resolveMetaColumns,
    resolvePrimaryBadgeColumn,
    resolveSubtitleColumn,
    resolveTitleColumn,
} from '../utils/viewColumns'

type GridViewProps = GridViewModeProps

const SM_COLS_CLASS: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'sm:grid-cols-2',
    3: 'sm:grid-cols-3',
    4: 'sm:grid-cols-4',
    5: 'sm:grid-cols-5',
    6: 'sm:grid-cols-6',
}

const MD_COLS_CLASS: Record<number, string> = {
    1: 'md:grid-cols-1',
    2: 'md:grid-cols-2',
    3: 'md:grid-cols-3',
    4: 'md:grid-cols-4',
    5: 'md:grid-cols-5',
    6: 'md:grid-cols-6',
}

const LG_COLS_CLASS: Record<number, string> = {
    1: 'lg:grid-cols-1',
    2: 'lg:grid-cols-2',
    3: 'lg:grid-cols-3',
    4: 'lg:grid-cols-4',
    5: 'lg:grid-cols-5',
    6: 'lg:grid-cols-6',
}

const props = defineProps<ViewModeComponentProps<TCells, GridViewProps>>()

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

function clampCols(value: number | undefined, fallback: number): number {
    return clampGridColumns(value, fallback)
}

const gridClass = computed(() => {
    const colCfg = props.viewProps?.columns
    const colObj = colCfg !== null && typeof colCfg === 'object' ? colCfg : undefined
    const smVal = colObj ? colObj.sm : props.viewProps?.sm
    const mdVal = colObj ? colObj.md : props.viewProps?.md
    const rawLgVal =
        typeof colCfg === 'number'
            ? colCfg
            : colObj
              ? colObj.lg
              : props.viewProps?.lg
    const itemsPerRow = props.viewProps?.items_per_row
    const lgVal = itemsPerRow ?? rawLgVal

    const sm = clampCols(smVal, 1)
    const mdFallback =
        typeof itemsPerRow === 'number' && Number.isFinite(itemsPerRow)
            ? Math.min(2, clampCols(itemsPerRow, 2))
            : 2
    const md = clampCols(mdVal, mdFallback)
    const lg = clampCols(lgVal, 3)

    return [
        'grid grid-cols-1 gap-4 p-4 sm:p-5',
        SM_COLS_CLASS[sm] ?? 'sm:grid-cols-1',
        MD_COLS_CLASS[md] ?? 'md:grid-cols-2',
        LG_COLS_CLASS[lg] ?? 'lg:grid-cols-3',
    ]
})

const coverColumn = computed<ColumnSchema | null>(() =>
    findColumnByKey(props.schema.columns, props.viewProps?.cover_column),
)

const titleColumn = computed<ColumnSchema | null>(() =>
    resolveTitleColumn(visibleColumns.value, {
        allColumns: props.schema.columns,
        explicitKey: props.viewProps?.title_column,
        excludedKeys: [coverColumn.value?.key],
        preferMobilePrimaryBeforeExclusions: true,
    }),
)

const badgeColumn = computed<ColumnSchema | null>(() =>
    resolvePrimaryBadgeColumn(visibleColumns.value, {
        allColumns: props.schema.columns,
        explicitKey: props.viewProps?.badge_column,
        excludedKeys: [titleColumn.value?.key, coverColumn.value?.key],
        matchBadgeComponents: true,
    }),
)

const subtitleColumn = computed<ColumnSchema | null>(() =>
    resolveSubtitleColumn(visibleColumns.value, {
        allColumns: props.schema.columns,
        explicitKey: props.viewProps?.subtitle_column,
        excludedKeys: [
            titleColumn.value?.key,
            badgeColumn.value?.key,
            coverColumn.value?.key,
        ],
    }),
)

const metaColumns = computed<readonly ColumnSchema[]>(() =>
    resolveMetaColumns(visibleColumns.value, {
        allColumns: props.schema.columns,
        explicitKeys: props.viewProps?.meta_columns,
        excludedKeys: [
            coverColumn.value?.key,
            titleColumn.value?.key,
            badgeColumn.value?.key,
            subtitleColumn.value?.key,
        ],
    }),
)

function resolveCoverUrl(row: TableRow<TCells>): string {
    if (!coverColumn.value) {
        return ''
    }
    const raw = row.cells[coverColumn.value.key]
    return typeof raw === 'string' ? sanitizeSafeUrl(raw) : ''
}

function buildCellProps(row: TableRow<TCells>, col: ColumnSchema) {
    return buildRowCellProps(props.table, row, col)
}

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    return filterVisibleRowActions(props.schema.row_actions, row)
}

async function openDetail(row: TableRow<TCells>): Promise<void> {
    await openRowDetail(props.table, props.schema, row)
}

function onCardClick(row: TableRow<TCells>, event: MouseEvent): void {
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
    <div data-tabula-view="grid" class="bg-tabula-surface-subtle/30">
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

        <div v-else :class="gridClass">
            <article
                v-for="row in rows"
                :key="row._key"
                :data-tabula-row="row._key"
                :data-tabula-highlighted="table.highlightedRowKey.value === row._key ? 'true' : undefined"
                class="flex flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start shadow-2xs transition-colors hover:border-tabula-accent/50"
                :class="[
                    row._tone ? ROW_TONE_CLASSES[row._tone] ?? '' : '',
                    row._url ? 'cursor-pointer' : '',
                    table.highlightedRowKey.value === row._key
                        ? 'animate-pulse ring-2 ring-tabula-accent motion-reduce:animate-none'
                        : '',
                ]"
                @click="onCardClick(row, $event)"
            >
                <div
                    v-if="resolveCoverUrl(row) !== ''"
                    class="aspect-video w-full overflow-hidden border-b border-tabula-border bg-tabula-surface-subtle"
                >
                    <img
                        :src="resolveCoverUrl(row)"
                        :alt="titleColumn ? String(row.cells[titleColumn.key] ?? row._key) : row._key"
                        loading="lazy"
                        class="h-full w-full object-cover"
                    />
                </div>

                <div class="flex flex-1 flex-col gap-3 p-4">
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex min-w-0 flex-1 items-start gap-2.5">
                            <input
                                v-if="selectionEnabled"
                                type="checkbox"
                                data-tabula-stop-row-click
                                :checked="table.isRowSelected(row)"
                                :disabled="!table.isRowSelectable(row)"
                                :aria-label="
                                    translate(schema, plugin.t, 'accessibility.select_row', {
                                        key: resolveRowDisplayLabel(
                                            row,
                                            titleColumn ? [titleColumn, ...schema.columns] : schema.columns,
                                        ),
                                    })
                                "
                                class="mt-0.5 h-4 w-4 shrink-0 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click.stop
                                @change="table.toggleRowSelection(row)"
                            />

                            <div class="min-w-0 flex-1">
                                <div v-if="titleColumn" class="font-semibold text-tabula-text">
                                    <component
                                        :is="resolveCellComponent(titleColumn)"
                                        v-bind="buildCellProps(row, titleColumn)"
                                    />
                                </div>
                                <div v-if="subtitleColumn" class="mt-0.5 text-xs text-tabula-muted">
                                    <component
                                        :is="resolveCellComponent(subtitleColumn)"
                                        v-bind="buildCellProps(row, subtitleColumn)"
                                    />
                                </div>
                            </div>
                        </div>

                        <div v-if="badgeColumn" class="shrink-0">
                            <component
                                :is="resolveCellComponent(badgeColumn)"
                                v-bind="buildCellProps(row, badgeColumn)"
                            />
                        </div>
                    </div>

                    <dl
                        v-if="metaColumns.length > 0"
                        class="grid grid-cols-1 gap-2 border-t border-tabula-border pt-2.5 text-xs"
                    >
                        <div
                            v-for="metaCol in metaColumns"
                            :key="metaCol.key"
                            class="flex items-baseline justify-between gap-2"
                        >
                            <dt class="shrink-0 font-medium text-tabula-muted">{{ metaCol.label }}</dt>
                            <dd class="min-w-0 text-end text-tabula-text">
                                <component
                                    :is="resolveCellComponent(metaCol)"
                                    v-bind="buildCellProps(row, metaCol)"
                                />
                            </dd>
                        </div>
                    </dl>

                    <div
                        v-if="
                            getVisibleRowActions(row).length > 0 ||
                            (expandingEnabled && row._expandable !== false)
                        "
                        class="mt-auto flex flex-wrap items-center justify-between gap-2 border-t border-tabula-border pt-2.5"
                    >
                        <button
                            v-if="expandingEnabled && row._expandable !== false"
                            type="button"
                            data-tabula-stop-row-click
                            :data-tabula-expand-btn="row._key"
                            class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface-subtle px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click.stop="openDetail(row)"
                        >
                            <span>Details</span>
                            <component :is="chevronRightIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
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
                                    class="inline-flex min-h-7 items-center rounded border px-2 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                                    :class="ACTION_VARIANT_CLASSES[action.variant]"
                                    @click.stop="triggerRowAction(action, row)"
                                >
                                    {{ resolveRowActionLabel(action, row) }}
                                </button>
                            </template>
                        </div>
                    </div>
                </div>
            </article>
        </div>
    </div>
</template>
