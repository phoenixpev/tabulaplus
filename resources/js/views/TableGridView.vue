<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import {
    ACTION_VARIANT_CLASSES,
    ROW_TONE_CLASSES,
    buildRowCellProps,
    isInteractiveRowClickTarget,
    navigateToRowUrl,
} from '../components/rowHelpers'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type { ActionSchema, ColumnSchema, EmptyStateSchema } from '../types/schema'
import type { TableRow } from '../types/wire'
import { sanitizeSafeUrl } from '../utils/url'

interface GridColumnsConfig {
    sm?: number | undefined
    md?: number | undefined
    lg?: number | undefined
}

interface GridViewProps {
    columns?: GridColumnsConfig | number | undefined
    sm?: number | undefined
    md?: number | undefined
    lg?: number | undefined
    cover_column?: string | undefined
    title_column?: string | undefined
    subtitle_column?: string | undefined
    badge_column?: string | undefined
    meta_columns?: readonly string[] | undefined
}

const SM_COLS_CLASS: Record<number, string> = {
    1: 'grid-cols-1',
    2: 'sm:grid-cols-2',
    3: 'sm:grid-cols-3',
    4: 'sm:grid-cols-4',
}

const MD_COLS_CLASS: Record<number, string> = {
    1: 'md:grid-cols-1',
    2: 'md:grid-cols-2',
    3: 'md:grid-cols-3',
    4: 'md:grid-cols-4',
}

const LG_COLS_CLASS: Record<number, string> = {
    1: 'lg:grid-cols-1',
    2: 'lg:grid-cols-2',
    3: 'lg:grid-cols-3',
    4: 'lg:grid-cols-4',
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

const isSlideOverDetail = computed(
    () => props.schema.row_component?.presentation === 'slide_over',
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

function clampCols(value: number | undefined, fallback: number): number {
    if (typeof value !== 'number' || !Number.isFinite(value)) {
        return fallback
    }
    return Math.min(4, Math.max(1, Math.round(value)))
}

const gridClass = computed(() => {
    const colCfg = props.viewProps?.columns
    const smVal = typeof colCfg === 'object' ? colCfg.sm : props.viewProps?.sm
    const mdVal = typeof colCfg === 'object' ? colCfg.md : props.viewProps?.md
    const lgVal =
        typeof colCfg === 'number'
            ? colCfg
            : typeof colCfg === 'object'
              ? colCfg.lg
              : props.viewProps?.lg

    const sm = clampCols(smVal, 1)
    const md = clampCols(mdVal, 2)
    const lg = clampCols(lgVal, 3)

    return [
        'grid grid-cols-1 gap-4 p-4 sm:p-5',
        SM_COLS_CLASS[sm] ?? 'sm:grid-cols-1',
        MD_COLS_CLASS[md] ?? 'md:grid-cols-2',
        LG_COLS_CLASS[lg] ?? 'lg:grid-cols-3',
    ]
})

const coverColumn = computed<ColumnSchema | null>(() =>
    findCol(props.viewProps?.cover_column),
)

const titleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.title_column)
    if (explicit) {
        return explicit
    }
    return (
        visibleColumns.value.find((col) => col.mobile_primary === true) ??
        visibleColumns.value.find((col) => col.key !== coverColumn.value?.key) ??
        visibleColumns.value[0] ??
        null
    )
})

const badgeColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.badge_column)
    if (explicit) {
        return explicit
    }
    return (
        visibleColumns.value.find(
            (col) =>
                col.key !== titleColumn.value?.key &&
                col.key !== coverColumn.value?.key &&
                (col.mobile_badge === true ||
                    col.component.name === 'tabula:badge' ||
                    col.component.name === 'tabula:status-dot'),
        ) ?? null
    )
})

const subtitleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.subtitle_column)
    if (explicit) {
        return explicit
    }
    return (
        visibleColumns.value.find(
            (col) =>
                col.key !== titleColumn.value?.key &&
                col.key !== badgeColumn.value?.key &&
                col.key !== coverColumn.value?.key,
        ) ?? null
    )
})

const metaColumns = computed<readonly ColumnSchema[]>(() => {
    if (Array.isArray(props.viewProps?.meta_columns) && props.viewProps.meta_columns.length > 0) {
        return props.viewProps.meta_columns
            .map((key) => findCol(key))
            .filter((col): col is ColumnSchema => col !== null)
    }
    const excluded = new Set<string>([
        ...(coverColumn.value ? [coverColumn.value.key] : []),
        ...(titleColumn.value ? [titleColumn.value.key] : []),
        ...(badgeColumn.value ? [badgeColumn.value.key] : []),
        ...(subtitleColumn.value ? [subtitleColumn.value.key] : []),
    ])
    return visibleColumns.value.filter((col) => !excluded.has(col.key))
})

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

async function openDetail(row: TableRow<TCells>): Promise<void> {
    if (row._expandable === false) {
        return
    }
    if (isSlideOverDetail.value) {
        await props.table.openRowDrawer(row._key)
    } else {
        await props.table.toggleRowExpanded(row._key)
    }
}

function onCardClick(row: TableRow<TCells>, event: MouseEvent): void {
    if (isInteractiveRowClickTarget(event.target)) {
        return
    }
    props.table.setFocusedRow(row._key)
    emit('row-click', row, event)
    if (!event.defaultPrevented && row._url) {
        navigateToRowUrl(row, props.schema.transport)
    }
}
</script>

<template>
    <div data-tabula-view="grid" class="bg-tabula-surface-subtle/30">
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
                                        key: row._key,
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
                                    class="inline-flex min-h-7 items-center rounded border px-2 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    :class="ACTION_VARIANT_CLASSES[action.variant]"
                                    @click.stop="triggerRowAction(action, row)"
                                >
                                    {{ row._action_meta?.[action.key]?.label ?? action.label }}
                                </button>
                            </template>
                        </div>
                    </div>
                </div>
            </article>
        </div>
    </div>
</template>
