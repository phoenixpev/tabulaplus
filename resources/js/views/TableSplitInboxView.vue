<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef, useTemplateRef, watch } from 'vue'
import TableExpandableRow from '../components/TableExpandableRow.vue'
import {
    ACTION_VARIANT_CLASSES,
    buildRowCellProps,
    isInteractiveRowClickTarget,
} from '../components/rowHelpers'
import { translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type { ActionSchema, ColumnSchema, EmptyStateSchema } from '../types/schema'
import type { RowDetailPayload, TableRow } from '../types/wire'

interface SplitInboxViewProps {
    list_width?: string | undefined
    title_column?: string | undefined
    subtitle_column?: string | undefined
    badge_columns?: readonly string[] | undefined
    timestamp_column?: string | undefined
}

const LIST_WIDTH_PRESETS: Record<string, string> = {
    sm: 'md:w-72',
    md: 'md:w-88',
    lg: 'md:w-96',
}

const props = defineProps<ViewModeComponentProps<TCells, SplitInboxViewProps>>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
}>()

const slots = defineSlots<{
    empty?: (props: {
        hasActiveFilters: boolean
        emptyState: EmptyStateSchema
        clearFilters: () => void
    }) => unknown
    'row-detail'?: (props: {
        row: TableRow<TCells>
        detail: RowDetailPayload | null
        isLoading: boolean
        error: string | null
        retry: () => Promise<void>
    }) => unknown
    'row-actions'?: (props: {
        row: TableRow<TCells>
        actions: readonly ActionSchema[]
        trigger: (action: ActionSchema, row: TableRow<TCells>) => Promise<void>
    }) => unknown
}>()

const plugin = useTabulaContext()
const listEl = useTemplateRef<HTMLElement>('listEl')
const selectedRowKey = shallowRef<string | null>(null)

const selectionEnabled = computed(
    () => props.schema.capabilities.row_selection || props.schema.selection.enabled,
)

const visibleColumns = computed<readonly ColumnSchema[]>(() =>
    props.schema.columns.filter((col) => props.table.columnVisibility.value[col.key] !== false),
)

function findCol(key: string | undefined): ColumnSchema | null {
    if (!key) {
        return null
    }
    return props.schema.columns.find((col) => col.key === key) ?? null
}

const titleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.title_column)
    if (explicit) {
        return explicit
    }
    return (
        visibleColumns.value.find((col) => col.mobile_primary === true) ??
        visibleColumns.value[0] ??
        null
    )
})

const timestampColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.timestamp_column)
    if (explicit) {
        return explicit
    }
    return (
        visibleColumns.value.find(
            (col) =>
                (col.component.name === 'tabula:date' ||
                    col.component.name === 'tabula:editable-date') &&
                col.key !== titleColumn.value?.key,
        ) ?? null
    )
})

const badgeColumns = computed<readonly ColumnSchema[]>(() => {
    if (Array.isArray(props.viewProps?.badge_columns) && props.viewProps.badge_columns.length > 0) {
        return props.viewProps.badge_columns
            .map((key) => findCol(key))
            .filter((col): col is ColumnSchema => col !== null)
    }
    return visibleColumns.value
        .filter(
            (col) =>
                col.key !== titleColumn.value?.key &&
                col.key !== timestampColumn.value?.key &&
                (col.mobile_badge === true ||
                    col.component.name === 'tabula:badge' ||
                    col.component.name === 'tabula:status-dot'),
        )
        .slice(0, 2)
})

const subtitleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.subtitle_column)
    if (explicit) {
        return explicit
    }
    const excluded = new Set<string>([
        ...(titleColumn.value ? [titleColumn.value.key] : []),
        ...(timestampColumn.value ? [timestampColumn.value.key] : []),
        ...badgeColumns.value.map((col) => col.key),
    ])
    return visibleColumns.value.find((col) => !excluded.has(col.key)) ?? null
})

const listWidthClass = computed(() => {
    const raw = props.viewProps?.list_width
    if (raw && LIST_WIDTH_PRESETS[raw]) {
        return LIST_WIDTH_PRESETS[raw]
    }
    return 'md:w-88'
})

const listWidthStyle = computed<Record<string, string> | undefined>(() => {
    const raw = props.viewProps?.list_width
    if (!raw || LIST_WIDTH_PRESETS[raw]) {
        return undefined
    }
    if (/^\d+(?:\.\d+)?(?:px|rem|%)$/.test(raw.trim())) {
        return { flexBasis: raw.trim() }
    }
    return undefined
})

const selectedRow = computed<TableRow<TCells> | null>(() => {
    if (!selectedRowKey.value) {
        return props.rows[0] ?? null
    }
    return props.rows.find((row) => row._key === selectedRowKey.value) ?? props.rows[0] ?? null
})

const hasDetailCapabilities = computed(
    () =>
        props.schema.row_component !== null ||
        props.schema.capabilities.row_expanding ||
        (selectedRow.value !== null &&
            (props.table.rowDetailsCache.value[selectedRow.value._key] !== undefined ||
                props.table.loadingDetailKeys.value.has(selectedRow.value._key) ||
                props.table.detailErrors.value[selectedRow.value._key] !== undefined)),
)

function selectRow(row: TableRow<TCells>, loadDetail = true): void {
    selectedRowKey.value = row._key
    props.table.setFocusedRow(row._key)
    if (loadDetail) {
        void props.table.loadRowDetails(row._key)
    }
}

watch(
    () => props.rows,
    (nextRows) => {
        if (nextRows.length === 0) {
            selectedRowKey.value = null
            return
        }
        const stillExists =
            selectedRowKey.value !== null &&
            nextRows.some((row) => row._key === selectedRowKey.value)
        if (!stillExists && nextRows[0]) {
            selectRow(nextRows[0], true)
        }
    },
    { immediate: true },
)

function buildCellProps(row: TableRow<TCells>, col: ColumnSchema) {
    return buildRowCellProps(props.table, row, col)
}

function getVisibleRowActions(row: TableRow<TCells>): ActionSchema[] {
    const allowed = row._actions
    const visible: ActionSchema[] = []
    for (const item of props.schema.row_actions) {
        if (item.type === 'group') {
            visible.push(
                ...item.actions.filter(
                    (child) => allowed === undefined || allowed.includes(child.key),
                ),
            )
            continue
        }
        if (allowed === undefined || allowed.includes(item.key)) {
            visible.push(item)
        }
    }
    return visible
}

function onItemClick(row: TableRow<TCells>, event: MouseEvent): void {
    if (isInteractiveRowClickTarget(event.target)) {
        return
    }
    selectRow(row, true)
    emit('row-click', row, event)
}

function escapeSelectorAttr(value: string): string {
    return typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
        ? CSS.escape(value)
        : value.replace(/["\\]/g, '\\$&')
}

function onSplitKeydown(event: KeyboardEvent): void {
    const target = event.target
    if (
        target instanceof HTMLElement &&
        (target.tagName === 'INPUT' ||
            target.tagName === 'TEXTAREA' ||
            target.tagName === 'SELECT' ||
            target.isContentEditable)
    ) {
        return
    }

    if (props.rows.length === 0) {
        return
    }

    if (event.key === 'j' || event.key === 'ArrowDown') {
        event.preventDefault()
        event.stopPropagation()
        const currentIdx = selectedRow.value
            ? props.rows.findIndex((row) => row._key === selectedRow.value?._key)
            : -1
        const nextIdx = currentIdx < props.rows.length - 1 ? currentIdx + 1 : 0
        const nextRow = props.rows[nextIdx]
        if (nextRow) {
            selectRow(nextRow, true)
            const targetBtn = listEl.value?.querySelector<HTMLElement>(
                `[data-tabula-split-item="${escapeSelectorAttr(nextRow._key)}"]`,
            )
            targetBtn?.focus()
        }
        return
    }

    if (event.key === 'k' || event.key === 'ArrowUp') {
        event.preventDefault()
        event.stopPropagation()
        const currentIdx = selectedRow.value
            ? props.rows.findIndex((row) => row._key === selectedRow.value?._key)
            : props.rows.length
        const prevIdx = currentIdx > 0 ? currentIdx - 1 : props.rows.length - 1
        const prevRow = props.rows[prevIdx]
        if (prevRow) {
            selectRow(prevRow, true)
            const targetBtn = listEl.value?.querySelector<HTMLElement>(
                `[data-tabula-split-item="${escapeSelectorAttr(prevRow._key)}"]`,
            )
            targetBtn?.focus()
        }
    }
}
</script>

<template>
    <div data-tabula-view="split" class="bg-tabula-surface" @keydown="onSplitKeydown">
        <div v-if="rows.length === 0" class="px-6 py-12 text-center" data-tabula-empty>
            <slot
                v-if="slots.empty"
                name="empty"
                :has-active-filters="table.hasActiveFilters.value"
                :empty-state="schema.empty_state"
                :clear-filters="table.clearAllFilters"
            />
            <div v-else class="mx-auto max-w-md space-y-2">
                <p class="text-sm font-semibold text-tabula-text">
                    {{
                        table.hasActiveFilters.value
                            ? schema.empty_state.filtered_heading
                            : schema.empty_state.heading
                    }}
                </p>
                <p class="text-xs text-tabula-muted">
                    {{
                        table.hasActiveFilters.value
                            ? schema.empty_state.filtered_description
                            : schema.empty_state.description
                    }}
                </p>
            </div>
        </div>

        <div v-else class="flex min-h-[26rem] flex-col md:flex-row">
            <div
                ref="listEl"
                role="listbox"
                aria-label="Records list"
                class="max-h-[38rem] w-full shrink-0 divide-y divide-tabula-border overflow-y-auto border-b border-tabula-border md:border-b-0 md:border-e"
                :class="listWidthClass"
                :style="listWidthStyle"
            >
                <div
                    v-for="row in rows"
                    :key="row._key"
                    :data-tabula-row="row._key"
                    :data-tabula-split-item="row._key"
                    role="option"
                    tabindex="0"
                    :aria-selected="selectedRow?._key === row._key"
                    class="flex cursor-pointer flex-col gap-1 px-4 py-3 text-start transition-colors hover:bg-tabula-surface-subtle/70 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-[-2px]"
                    :class="
                        selectedRow?._key === row._key
                            ? 'bg-tabula-accent/10 border-s-2 border-s-tabula-accent'
                            : ''
                    "
                    @click="onItemClick(row, $event)"
                    @keydown.enter.prevent="selectRow(row, true)"
                    @keydown.space.prevent="selectRow(row, true)"
                >
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex min-w-0 flex-1 items-center gap-2">
                            <input
                                v-if="selectionEnabled"
                                type="checkbox"
                                data-tabula-stop-row-click
                                :checked="table.isRowSelected(row)"
                                :disabled="!table.isRowSelectable(row)"
                                :aria-label="
                                    translate(schema, plugin.t, 'accessibility.select_row', {
                                        key: row._key,
                                    })
                                "
                                class="h-4 w-4 shrink-0 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click.stop
                                @change="table.toggleRowSelection(row)"
                            />
                            <div v-if="titleColumn" class="min-w-0 flex-1 font-medium text-tabula-text">
                                <component
                                    :is="resolveCellComponent(titleColumn)"
                                    v-bind="buildCellProps(row, titleColumn)"
                                />
                            </div>
                        </div>
                        <div v-if="timestampColumn" class="shrink-0 text-xs text-tabula-muted">
                            <component
                                :is="resolveCellComponent(timestampColumn)"
                                v-bind="buildCellProps(row, timestampColumn)"
                            />
                        </div>
                    </div>

                    <div v-if="subtitleColumn" class="min-w-0 text-xs text-tabula-muted">
                        <component
                            :is="resolveCellComponent(subtitleColumn)"
                            v-bind="buildCellProps(row, subtitleColumn)"
                        />
                    </div>

                    <div v-if="badgeColumns.length > 0" class="mt-1 flex flex-wrap items-center gap-1.5">
                        <component
                            :is="resolveCellComponent(badgeCol)"
                            v-for="badgeCol in badgeColumns"
                            :key="badgeCol.key"
                            v-bind="buildCellProps(row, badgeCol)"
                        />
                    </div>
                </div>
            </div>

            <div data-tabula-split-detail class="min-w-0 flex-1 overflow-y-auto p-4 sm:p-5">
                <template v-if="selectedRow !== null">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3 border-b border-tabula-border pb-3">
                        <div class="min-w-0">
                            <div v-if="titleColumn" class="text-base font-semibold text-tabula-text">
                                <component
                                    :is="resolveCellComponent(titleColumn)"
                                    v-bind="buildCellProps(selectedRow, titleColumn)"
                                />
                            </div>
                            <p v-if="subtitleColumn" class="mt-0.5 text-xs text-tabula-muted">
                                <component
                                    :is="resolveCellComponent(subtitleColumn)"
                                    v-bind="buildCellProps(selectedRow, subtitleColumn)"
                                />
                            </p>
                        </div>

                        <div
                            v-if="getVisibleRowActions(selectedRow).length > 0"
                            class="ms-auto flex flex-wrap items-center gap-1.5"
                        >
                            <slot
                                v-if="slots['row-actions']"
                                name="row-actions"
                                :row="selectedRow"
                                :actions="getVisibleRowActions(selectedRow)"
                                :trigger="triggerRowAction"
                            />
                            <template v-else>
                                <button
                                    v-for="action in getVisibleRowActions(selectedRow)"
                                    :key="action.key"
                                    type="button"
                                    :data-tabula-action="action.key"
                                    class="inline-flex min-h-8 items-center rounded border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    :class="ACTION_VARIANT_CLASSES[action.variant]"
                                    @click="triggerRowAction(action, selectedRow)"
                                >
                                    {{ selectedRow._action_meta?.[action.key]?.label ?? action.label }}
                                </button>
                            </template>
                        </div>
                    </div>

                    <TableExpandableRow
                        v-if="hasDetailCapabilities"
                        :table="table"
                        :row="selectedRow"
                    >
                        <template v-if="slots['row-detail']" #row-detail="slotProps">
                            <slot name="row-detail" v-bind="slotProps" />
                        </template>
                    </TableExpandableRow>

                    <dl
                        v-else
                        class="grid grid-cols-1 gap-4 rounded-md border border-tabula-border bg-tabula-surface-subtle/40 p-4 sm:grid-cols-2"
                    >
                        <div v-for="col in visibleColumns" :key="col.key" class="space-y-1">
                            <dt class="text-xs font-medium text-tabula-muted">{{ col.label }}</dt>
                            <dd class="text-sm text-tabula-text">
                                <component
                                    :is="resolveCellComponent(col)"
                                    v-bind="buildCellProps(selectedRow, col)"
                                />
                            </dd>
                        </div>
                    </dl>
                </template>
            </div>
        </div>
    </div>
</template>
