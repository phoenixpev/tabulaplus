<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef } from 'vue'
import {
    ACTION_VARIANT_CLASSES,
    ROW_TONE_CLASSES,
    buildRowCellProps,
    isInteractiveRowClickTarget,
    navigateToRowUrl,
} from '../components/rowHelpers'
import { formatMoney, formatNumber } from '../formatters'
import { useTabulaContext } from '../plugin'
import type { ViewModeComponentProps } from '../types/components'
import type { ActionSchema, ColumnSchema, SemanticTone } from '../types/schema'
import type { TableRow } from '../types/wire'

interface KanbanColumnSpec {
    key: string
    label: string
    tone?: SemanticTone | undefined
}

interface KanbanViewProps {
    group_by?: string | undefined
    columns?: readonly KanbanColumnSpec[] | undefined
    card_title?: string | undefined
    card_subtitle?: string | undefined
    card_meta?: readonly string[] | undefined
    subtotal_column?: string | undefined
    interaction?: string | undefined
    can_move?: boolean | undefined
}

const props = defineProps<ViewModeComponentProps<TCells, KanbanViewProps>>()

const emit = defineEmits<{
    'row-click': [row: TableRow<TCells>, event: MouseEvent]
}>()

const plugin = useTabulaContext()
const draggedRowKey = shallowRef<string | null>(null)
const dragOverColumnKey = shallowRef<string | null>(null)
const moveError = shallowRef<string | null>(null)

function findCol(key: string | undefined): ColumnSchema | null {
    if (!key) {
        return null
    }
    return props.schema.columns.find((col) => col.key === key) ?? null
}

const groupColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.group_by)
    if (explicit) {
        return explicit
    }
    return (
        props.schema.columns.find(
            (col) =>
                col.component.name === 'tabula:select' ||
                col.component.name === 'tabula:badge' ||
                col.component.name === 'tabula:status-dot',
        ) ??
        props.schema.columns[0] ??
        null
    )
})

const groupByKey = computed<string>(
    () => props.viewProps?.group_by ?? groupColumn.value?.key ?? 'status',
)

const titleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.card_title)
    if (explicit) {
        return explicit
    }
    return (
        props.schema.columns.find((col) => col.key !== groupByKey.value && col.mobile_primary) ??
        props.schema.columns.find((col) => col.key !== groupByKey.value) ??
        props.schema.columns[0] ??
        null
    )
})

const subtitleColumn = computed<ColumnSchema | null>(() => {
    const explicit = findCol(props.viewProps?.card_subtitle)
    if (explicit) {
        return explicit
    }
    return (
        props.schema.columns.find(
            (col) => col.key !== groupByKey.value && col.key !== titleColumn.value?.key,
        ) ?? null
    )
})

const metaColumns = computed<readonly ColumnSchema[]>(() => {
    if (Array.isArray(props.viewProps?.card_meta) && props.viewProps.card_meta.length > 0) {
        return props.viewProps.card_meta
            .map((key) => findCol(key))
            .filter((col): col is ColumnSchema => col !== null)
    }
    const excluded = new Set([
        groupByKey.value,
        titleColumn.value?.key ?? '',
        subtitleColumn.value?.key ?? '',
    ])
    return props.schema.columns.filter((col) => !excluded.has(col.key)).slice(0, 3)
})

const subtotalColumn = computed<ColumnSchema | null>(() =>
    findCol(props.viewProps?.subtotal_column),
)

const interactionName = computed<string>(() => props.viewProps?.interaction ?? 'update')

const boardColumns = computed<readonly KanbanColumnSpec[]>(() => {
    if (Array.isArray(props.viewProps?.columns) && props.viewProps.columns.length > 0) {
        return props.viewProps.columns
    }

    const colProps = groupColumn.value?.component.props ?? {}
    const options = colProps['options']
    if (Array.isArray(options) && options.length > 0) {
        return options
            .filter(
                (entry): entry is { value: unknown; label?: unknown; tone?: SemanticTone } =>
                    entry !== null && typeof entry === 'object' && 'value' in entry,
            )
            .map((entry) => ({
                key: String(entry.value),
                label: String(entry.label ?? entry.value),
                tone: entry.tone,
            }))
    }

    const labels = colProps['labels']
    if (labels !== null && typeof labels === 'object' && !Array.isArray(labels)) {
        const entries = Object.entries(labels as Record<string, unknown>)
        if (entries.length > 0) {
            return entries.map(([key, label]) => ({
                key,
                label: String(label ?? key),
            }))
        }
    }

    const seen = new Map<string, KanbanColumnSpec>()
    for (const row of props.rows) {
        const raw = row.cells[groupByKey.value]
        const key = raw === null || raw === undefined ? '' : String(raw)
        if (!seen.has(key)) {
            seen.set(key, { key, label: key || 'Unassigned' })
        }
    }
    return Array.from(seen.values())
})

const groupedRows = computed<Map<string, TableRow<TCells>[]>>(() => {
    const map = new Map<string, TableRow<TCells>[]>()
    for (const col of boardColumns.value) {
        map.set(col.key, [])
    }
    for (const row of props.rows) {
        const raw = row.cells[groupByKey.value]
        const key = raw === null || raw === undefined ? '' : String(raw)
        const bucket = map.get(key)
        if (bucket) {
            bucket.push(row)
        } else {
            map.set(key, [row])
        }
    }
    return map
})

const columnSubtotals = computed<Map<string, string>>(() => {
    const map = new Map<string, string>()
    const subCol = subtotalColumn.value
    if (!subCol) {
        return map
    }
    const isMoney =
        subCol.component.name === 'tabula:money' ||
        subCol.component.name === 'tabula:editable-money'
    const currency =
        isMoney && typeof subCol.component.props['currency'] === 'string'
            ? subCol.component.props['currency']
            : 'USD'
    const inCents =
        isMoney && typeof subCol.component.props['in_cents'] === 'boolean'
            ? subCol.component.props['in_cents']
            : true

    for (const [colKey, items] of groupedRows.value.entries()) {
        let total = 0
        let hasValue = false
        for (const row of items) {
            const raw = row.cells[subCol.key]
            const num = typeof raw === 'number' ? raw : Number(raw)
            if (raw !== null && raw !== undefined && raw !== '' && Number.isFinite(num)) {
                total += num
                hasValue = true
            }
        }
        if (!hasValue) {
            continue
        }
        const formatted = isMoney
            ? formatMoney(
                  total,
                  currency,
                  { locale: props.schema.locale, timezone: props.schema.timezone, inCents },
                  plugin.formatters,
              )
            : formatNumber(total, { locale: props.schema.locale }, plugin.formatters)
        map.set(colKey, formatted)
    }
    return map
})

function canMoveCard(row: TableRow<TCells>): boolean {
    if (props.viewProps?.can_move === false) {
        return false
    }
    const allowed = row._interactions?.[groupByKey.value]
    if (allowed !== undefined) {
        return allowed.includes(interactionName.value)
    }
    return props.schema.capabilities.component_interactions
}

function getCurrentColumnKey(row: TableRow<TCells>): string {
    const raw = row.cells[groupByKey.value]
    return raw === null || raw === undefined ? '' : String(raw)
}

async function moveCard(row: TableRow<TCells>, targetColumnKey: string): Promise<void> {
    if (!canMoveCard(row) || targetColumnKey === getCurrentColumnKey(row)) {
        return
    }
    moveError.value = null
    try {
        await props.invokeCellInteraction(
            row._key,
            groupByKey.value,
            interactionName.value,
            { value: targetColumnKey },
            { optimisticValue: targetColumnKey },
        )
    } catch (err) {
        moveError.value = err instanceof Error ? err.message : String(err)
    }
}

function onDragStart(row: TableRow<TCells>, event: DragEvent): void {
    if (!canMoveCard(row)) {
        event.preventDefault()
        return
    }
    draggedRowKey.value = row._key
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData('text/plain', row._key)
    }
}

function onDragEnd(): void {
    draggedRowKey.value = null
    dragOverColumnKey.value = null
}

function onDragOverColumn(columnKey: string, event: DragEvent): void {
    event.preventDefault()
    dragOverColumnKey.value = columnKey
}

async function onDropColumn(columnKey: string, event: DragEvent): Promise<void> {
    event.preventDefault()
    dragOverColumnKey.value = null
    const rowKey = draggedRowKey.value ?? event.dataTransfer?.getData('text/plain') ?? ''
    draggedRowKey.value = null
    if (!rowKey) {
        return
    }
    const row = props.rows.find((entry) => entry._key === rowKey)
    if (row) {
        await moveCard(row, columnKey)
    }
}

async function onMoveSelectChange(row: TableRow<TCells>, event: Event): Promise<void> {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const nextKey = target.value
    await moveCard(row, nextKey)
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
    <div data-tabula-view="kanban" class="space-y-3 bg-tabula-surface-subtle/30 p-4 sm:p-5">
        <div
            v-if="moveError"
            role="alert"
            data-tabula-kanban-error
            class="flex items-center justify-between gap-3 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/60 dark:bg-rose-950/40"
        >
            <span>{{ moveError }}</span>
            <button
                type="button"
                class="rounded border border-current px-2 py-0.5 font-medium"
                @click="moveError = null"
            >
                Dismiss
            </button>
        </div>

        <div class="flex gap-4 overflow-x-auto pb-2">
            <section
                v-for="column in boardColumns"
                :key="column.key"
                :data-tabula-kanban-column="column.key"
                :aria-label="column.label"
                class="flex w-72 shrink-0 flex-col rounded-tabula border bg-tabula-surface-subtle/70 p-3 transition-colors"
                :class="
                    dragOverColumnKey === column.key
                        ? 'border-tabula-accent bg-tabula-accent/5'
                        : 'border-tabula-border'
                "
                @dragover="onDragOverColumn(column.key, $event)"
                @dragleave="dragOverColumnKey = null"
                @drop="onDropColumn(column.key, $event)"
            >
                <header class="mb-3 flex items-center justify-between gap-2 border-b border-tabula-border pb-2">
                    <div class="flex min-w-0 items-center gap-2">
                        <h3 class="truncate text-xs font-semibold uppercase tracking-wide text-tabula-text">
                            {{ column.label }}
                        </h3>
                        <span
                            data-tabula-kanban-count
                            class="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-tabula-surface px-1.5 text-[11px] font-semibold tabular-nums text-tabula-muted ring-1 ring-tabula-border"
                        >
                            {{ groupedRows.get(column.key)?.length ?? 0 }}
                        </span>
                    </div>
                    <span
                        v-if="columnSubtotals.has(column.key)"
                        data-tabula-kanban-subtotal
                        class="font-mono text-xs font-semibold tabular-nums text-tabula-text"
                    >
                        {{ columnSubtotals.get(column.key) }}
                    </span>
                </header>

                <div class="flex flex-1 flex-col gap-2.5">
                    <article
                        v-for="row in groupedRows.get(column.key) ?? []"
                        :key="row._key"
                        :data-tabula-row="row._key"
                        :data-tabula-kanban-card="row._key"
                        :draggable="canMoveCard(row)"
                        class="rounded-md border border-tabula-border bg-tabula-surface p-3 text-start shadow-2xs transition-colors hover:border-tabula-accent/50"
                        :class="[
                            row._tone ? ROW_TONE_CLASSES[row._tone] ?? '' : '',
                            canMoveCard(row) ? 'cursor-grab' : '',
                        ]"
                        @dragstart="onDragStart(row, $event)"
                        @dragend="onDragEnd"
                        @click="onCardClick(row, $event)"
                    >
                        <div v-if="titleColumn" class="font-medium text-tabula-text">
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

                        <dl v-if="metaColumns.length > 0" class="mt-2.5 space-y-1 border-t border-tabula-border pt-2 text-xs">
                            <div
                                v-for="metaCol in metaColumns"
                                :key="metaCol.key"
                                class="flex items-baseline justify-between gap-2"
                            >
                                <dt class="text-tabula-muted">{{ metaCol.label }}</dt>
                                <dd class="min-w-0 text-end text-tabula-text">
                                    <component
                                        :is="resolveCellComponent(metaCol)"
                                        v-bind="buildCellProps(row, metaCol)"
                                    />
                                </dd>
                            </div>
                        </dl>

                        <div
                            v-if="canMoveCard(row) || getVisibleRowActions(row).length > 0"
                            class="mt-2.5 flex flex-wrap items-center justify-between gap-2 border-t border-tabula-border pt-2"
                        >
                            <label
                                v-if="canMoveCard(row)"
                                data-tabula-stop-row-click
                                class="inline-flex items-center gap-1 text-[11px] text-tabula-muted"
                            >
                                <span class="sr-only">Move to column</span>
                                <select
                                    :data-tabula-kanban-move="row._key"
                                    :aria-label="`Move ${row._key} to`"
                                    :value="getCurrentColumnKey(row)"
                                    class="min-h-7 rounded border border-tabula-border bg-tabula-surface px-1.5 py-0.5 text-[11px] text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click.stop
                                    @change="onMoveSelectChange(row, $event)"
                                >
                                    <option
                                        v-for="targetCol in boardColumns"
                                        :key="targetCol.key"
                                        :value="targetCol.key"
                                    >
                                        Move to {{ targetCol.label }}
                                    </option>
                                </select>
                            </label>

                            <div class="ms-auto flex flex-wrap items-center gap-1">
                                <button
                                    v-for="action in getVisibleRowActions(row)"
                                    :key="action.key"
                                    type="button"
                                    data-tabula-stop-row-click
                                    :data-tabula-action="action.key"
                                    class="inline-flex min-h-7 items-center rounded border px-2 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    :class="ACTION_VARIANT_CLASSES[action.variant]"
                                    @click.stop="triggerRowAction(action, row)"
                                >
                                    {{ row._action_meta?.[action.key]?.label ?? action.label }}
                                </button>
                            </div>
                        </div>
                    </article>

                    <p
                        v-if="(groupedRows.get(column.key)?.length ?? 0) === 0"
                        class="rounded border border-dashed border-tabula-border px-3 py-6 text-center text-xs text-tabula-muted"
                    >
                        No items
                    </p>
                </div>
            </section>
        </div>
    </div>
</template>
