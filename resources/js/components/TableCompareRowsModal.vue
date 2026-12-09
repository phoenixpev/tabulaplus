<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ColumnSchema } from '../types/schema'
import type { TableRow } from '../types/wire'
import { formatCellDisplayValue } from '../utils/clipboard'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const modalRef = useTemplateRef<HTMLElement>('modalEl')
const differencesOnly = shallowRef(false)
const showAllFocusedColumns = shallowRef(false)

const comparedRows = computed<readonly TableRow<TCells>[]>(
    () => props.table.compareModalRows.value ?? [],
)

const isOpen = computed<boolean>(() => comparedRows.value.length >= 2)

useDialogFocusTrap(
    isOpen,
    modalRef,
    () => props.table.closeCompareModal(),
)

watch(
    [isOpen, () => props.table.compareModalOptions.value] as const,
    ([open, modalOptions]) => {
        props.table.registerActiveOverlay('compare-modal', open)
        if (open) {
            differencesOnly.value = Boolean(modalOptions?.highlightDifferencesOnly ?? false)
            showAllFocusedColumns.value = false
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('compare-modal', false)
})

const visibleColumns = computed<ColumnSchema[]>(() =>
    props.table.schema.value.columns.filter(
        (col) => props.table.columnVisibility.value[col.key] !== false,
    ),
)

const baseColumns = computed<ColumnSchema[]>(() => {
    const allowed = props.table.compareModalOptions.value?.compareColumns
    if (!allowed || allowed.length === 0) {
        return visibleColumns.value
    }
    const allowedSet = new Set(allowed)
    const filtered = visibleColumns.value.filter((col) => allowedSet.has(col.key))
    return filtered.length > 0 ? filtered : visibleColumns.value
})

const activeFocusKeys = computed<readonly string[] | null>(() => {
    const focus = props.table.compareModalOptions.value?.focusColumns
    if (!focus || focus.length === 0) {
        return null
    }
    const baseKeySet = new Set(baseColumns.value.map((col) => col.key))
    const valid = focus.filter((key) => baseKeySet.has(key))
    return valid.length > 0 ? valid : null
})

const hiddenFocusedCount = computed<number>(() => {
    if (activeFocusKeys.value === null) {
        return 0
    }
    const focusSet = new Set(activeFocusKeys.value)
    return baseColumns.value.filter((col) => !focusSet.has(col.key)).length
})

const displayedColumns = computed<ColumnSchema[]>(() => {
    if (activeFocusKeys.value === null || showAllFocusedColumns.value) {
        return baseColumns.value
    }
    const focusSet = new Set(activeFocusKeys.value)
    return baseColumns.value.filter((col) => focusSet.has(col.key))
})

interface ComparisonRow {
    column: ColumnSchema
    values: string[]
    hasDifference: boolean
}

const comparisonRows = computed<ComparisonRow[]>(() => {
    const schema = props.table.schema.value
    const list: ComparisonRow[] = []

    for (const column of displayedColumns.value) {
        const values = comparedRows.value.map((row) =>
            formatCellDisplayValue(row, column, schema, plugin.formatters),
        )
        const hasDifference = new Set(values).size > 1
        list.push({ column, values, hasDifference })
    }

    if (differencesOnly.value) {
        return list.filter((entry) => entry.hasDifference)
    }
    return list
})

function resolveRowHeader(row: TableRow<TCells>): string {
    const firstCol = baseColumns.value[0] ?? visibleColumns.value[0]
    if (firstCol) {
        const formatted = formatCellDisplayValue(
            row,
            firstCol,
            props.table.schema.value,
            plugin.formatters,
        )
        if (formatted !== '' && formatted !== '—') {
            return formatted
        }
    }
    return row._key
}

function onToggleDifferences(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        differencesOnly.value = target.checked
    }
}
</script>

<template>
    <div
        v-if="isOpen"
        data-tabula-compare-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="props.table.closeCompareModal()"
        @keydown.escape.prevent.stop="props.table.closeCompareModal()"
    >
        <div
            ref="modalEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-compare-title"
            class="flex max-h-[85vh] w-full max-w-4xl flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-2xl"
            :class="props.ui?.compareModal"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <h3 id="tabula-compare-title" class="text-base font-semibold">
                    {{ translate(props.table.schema.value, plugin.t, 'compare.title') }}
                </h3>

                <div class="flex items-center gap-3">
                    <label class="inline-flex cursor-pointer items-center gap-2 text-xs font-medium text-tabula-text">
                        <input
                            type="checkbox"
                            data-tabula-compare-diff-toggle
                            :checked="differencesOnly"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent"
                            @change="onToggleDifferences"
                        />
                        <span>
                            {{
                                translate(
                                    props.table.schema.value,
                                    plugin.t,
                                    'compare.highlight_differences',
                                )
                            }}
                        </span>
                    </label>

                    <button
                        type="button"
                        data-tabula-compare-close
                        :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text"
                        @click="props.table.closeCompareModal()"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <div class="flex-1 overflow-auto p-4 sm:p-5">
                <div
                    v-if="hiddenFocusedCount > 0"
                    data-tabula-compare-focus-bar
                    class="mb-3 flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/60 px-3 py-2 text-xs"
                >
                    <span class="text-tabula-muted">
                        {{
                            showAllFocusedColumns
                                ? translate(props.table.schema.value, plugin.t, 'compare.show_all_fields', {
                                      total: baseColumns.length,
                                  })
                                : translate(props.table.schema.value, plugin.t, 'compare.focused_fields', {
                                      shown: activeFocusKeys?.length ?? baseColumns.length,
                                  })
                        }}
                    </span>
                    <button
                        type="button"
                        data-tabula-compare-show-all-cols
                        class="inline-flex min-h-7 items-center rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="showAllFocusedColumns = !showAllFocusedColumns"
                    >
                        {{
                            showAllFocusedColumns
                                ? translate(props.table.schema.value, plugin.t, 'compare.show_focused_fields')
                                : translate(props.table.schema.value, plugin.t, 'compare.show_all_fields', {
                                      total: baseColumns.length,
                                  })
                        }}
                    </button>
                </div>

                <p
                    v-if="comparisonRows.length === 0"
                    class="py-6 text-center text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'compare.no_differences') }}
                </p>

                <table
                    v-else
                    data-tabula-compare-table
                    class="w-full border-collapse text-start text-xs"
                >
                    <thead>
                        <tr class="border-b border-tabula-border bg-tabula-surface-subtle text-tabula-muted">
                            <th scope="col" class="px-3 py-2 font-semibold">Field</th>
                            <th
                                v-for="row in comparedRows"
                                :key="row._key"
                                scope="col"
                                class="px-3 py-2 font-semibold text-tabula-text"
                            >
                                {{ resolveRowHeader(row) }}
                            </th>
                        </tr>
                    </thead>

                    <tbody class="divide-y divide-tabula-border">
                        <tr
                            v-for="entry in comparisonRows"
                            :key="entry.column.key"
                            :data-tabula-compare-col="entry.column.key"
                            :data-tabula-compare-diff="entry.hasDifference ? 'true' : 'false'"
                            :class="
                                entry.hasDifference
                                    ? 'bg-amber-50/60 dark:bg-amber-950/20'
                                    : ''
                            "
                        >
                            <th scope="row" class="px-3 py-2 font-medium text-tabula-muted">
                                {{ entry.column.label }}
                            </th>
                            <td
                                v-for="(val, idx) in entry.values"
                                :key="`${entry.column.key}:${idx}`"
                                class="px-3 py-2 text-tabula-text"
                            >
                                {{ val }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>
