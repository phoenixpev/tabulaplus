<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { normalizeSelectOptions, resolveOptionLabel } from '../utils/cellOptions'
import { formatCellDisplayValue } from '../utils/clipboard'
import type { DataTableUiClasses, DirtyCellChange, UseServerTableReturn } from '../types/components'
import type { ColumnSchema } from '../types/schema'
import type { AiBatchEditValidationSkippedItem, TableRow } from '../types/wire'

interface DiffReviewRow {
    key: string
    rowKey: string
    column: string
    rowLabel: string
    columnLabel: string
    beforeDisplay: string
    afterDisplay: string
    isAi: boolean
    requiresConfirm: boolean
    changedSrText: string
    revertLabel: string
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const revertIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const columnMap = computed(() => {
    const map = new Map<string, ColumnSchema>()
    for (const col of props.table.schema.value.columns) {
        map.set(col.key, col)
    }
    return map
})

const rowMap = computed(() => {
    const map = new Map<string, TableRow<TCells>>()
    for (const row of props.table.rows.value) {
        map.set(row._key, row)
    }
    return map
})

function formatFallbackValue(entry: DirtyCellChange, val: unknown): string {
    if (val === undefined) {
        return '—'
    }
    const column = columnMap.value.get(entry.column)
    if (!column) {
        return val === null || val === '' ? '—' : String(val)
    }
    const matchedRow = rowMap.value.get(entry.rowKey)
    const mergedProps: Record<string, unknown> = {
        ...column.component.props,
        ...(matchedRow?._component_props?.[column.key] ?? {}),
    }

    if (column.component.name === 'tabula:select' && mergedProps['multiple'] === true) {
        const hasRowOptions =
            matchedRow?._component_props?.[column.key]?.['options'] !== undefined
        const optionsList = normalizeSelectOptions(
            hasRowOptions
                ? matchedRow?._component_props?.[column.key]?.['options']
                : mergedProps['options'],
        )
        const optionMap = new Map(optionsList.map((opt) => [opt.value, opt]))
        const labels =
            mergedProps['labels'] !== null &&
            typeof mergedProps['labels'] === 'object' &&
            !Array.isArray(mergedProps['labels'])
                ? (mergedProps['labels'] as Record<string, string>)
                : undefined
        const items = Array.isArray(val) ? val : val === null ? [] : [val]
        const formatted = items
            .filter((v) => v !== null && v !== undefined && String(v) !== '')
            .map((v) => resolveOptionLabel(String(v), optionMap, hasRowOptions, labels))
        return formatted.length > 0
            ? formatted.join(', ')
            : typeof mergedProps['placeholder'] === 'string'
              ? mergedProps['placeholder']
              : '—'
    }

    const syntheticRow: TableRow = {
        ...(matchedRow ?? { _key: entry.rowKey, meta: {} }),
        cells: {
            ...(matchedRow?.cells ?? {}),
            [entry.column]: val,
        },
    }
    return formatCellDisplayValue(
        syntheticRow,
        column,
        props.table.schema.value,
        plugin.formatters,
    )
}

const reviewRows = computed<DiffReviewRow[]>(() => {
    const schema = props.table.schema.value
    const list: DiffReviewRow[] = []
    for (const entry of props.table.dirtyCells.value.values()) {
        const column = columnMap.value.get(entry.column)
        const columnLabel = entry.columnLabel || column?.label || entry.column
        const rowLabel = entry.rowLabel || entry.rowKey
        const beforeDisplay =
            entry.currentDisplay ?? formatFallbackValue(entry, entry.originalValue)
        const afterDisplay = entry.proposedDisplay ?? formatFallbackValue(entry, entry.value)
        list.push({
            key: `${entry.rowKey}:${entry.column}`,
            rowKey: entry.rowKey,
            column: entry.column,
            rowLabel,
            columnLabel,
            beforeDisplay,
            afterDisplay,
            isAi: entry.source === 'ai',
            requiresConfirm: entry.requiresConfirm === true,
            changedSrText: translate(schema, plugin.t, 'ai.batch_edit_changed_sr', {
                before: beforeDisplay,
                after: afterDisplay,
            }),
            revertLabel: translate(schema, plugin.t, 'ai.batch_edit_revert_cell', {
                column: columnLabel,
            }),
        })
    }
    return list
})

const validationSkipped = computed<readonly AiBatchEditValidationSkippedItem[]>(
    () => props.table.ai.batchEditResult.value?.validation_skipped ?? [],
)
</script>

<template>
    <div
        data-tabula-batch-diff-panel
        class="mt-2.5 overflow-hidden rounded-md border border-tabula-border bg-tabula-surface text-start text-xs text-tabula-text shadow-2xs"
        :class="props.ui?.batchDiffPanel"
    >
        <div class="max-h-60 overflow-auto">
            <table data-tabula-batch-diff-list class="w-full border-collapse text-start">
                <thead class="sticky top-0 border-b border-tabula-border bg-tabula-surface-subtle text-[11px] font-semibold text-tabula-muted">
                    <tr>
                        <th scope="col" class="px-3 py-1.5 text-start">Row</th>
                        <th scope="col" class="px-3 py-1.5 text-start">Column</th>
                        <th scope="col" class="px-3 py-1.5 text-start">Before → After</th>
                        <th scope="col" class="px-3 py-1.5 text-start">Source</th>
                        <th scope="col" class="px-3 py-1.5 text-end">Revert</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-tabula-border/70">
                    <tr
                        v-for="item in reviewRows"
                        :key="item.key"
                        :data-tabula-batch-diff-item="item.key"
                        class="hover:bg-tabula-surface-subtle/50"
                    >
                        <td class="px-3 py-1.5 font-medium text-tabula-text">
                            {{ item.rowLabel }}
                        </td>
                        <td class="px-3 py-1.5 text-tabula-text">
                            <span class="inline-flex items-center gap-1">
                                <span>{{ item.columnLabel }}</span>
                                <span
                                    v-if="item.requiresConfirm"
                                    data-tabula-batch-confirm-warning
                                    title="Requires confirmation"
                                    class="inline-flex items-center text-amber-600 dark:text-amber-400"
                                >
                                    <component :is="alertIcon" class="h-3.5 w-3.5" />
                                    <span class="sr-only">Requires confirmation</span>
                                </span>
                            </span>
                        </td>
                        <td class="px-3 py-1.5">
                            <span class="sr-only">{{ item.changedSrText }}</span>
                            <span aria-hidden="true" class="line-through text-tabula-muted">{{
                                item.beforeDisplay
                            }}</span>
                            <span
                                aria-hidden="true"
                                class="mx-1 inline-block text-tabula-muted rtl:rotate-180"
                            >→</span>
                            <span
                                aria-hidden="true"
                                class="font-medium text-amber-900 dark:text-amber-200"
                            >{{ item.afterDisplay }}</span>
                        </td>
                        <td class="px-3 py-1.5">
                            <span
                                data-tabula-batch-diff-source
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold"
                                :class="
                                    item.isAi
                                        ? 'bg-tabula-accent/15 text-tabula-accent'
                                        : 'bg-tabula-surface-subtle text-tabula-muted'
                                "
                            >
                                {{
                                    item.isAi
                                        ? translate(
                                              props.table.schema.value,
                                              plugin.t,
                                              'ai.batch_edit_source_ai',
                                          )
                                        : translate(
                                              props.table.schema.value,
                                              plugin.t,
                                              'ai.batch_edit_source_manual',
                                          )
                                }}
                            </span>
                        </td>
                        <td class="px-3 py-1.5 text-end">
                            <button
                                type="button"
                                data-tabula-batch-revert-cell
                                :data-tabula-batch-revert-key="item.key"
                                :aria-label="item.revertLabel"
                                :title="item.revertLabel"
                                class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border bg-tabula-surface px-1.5 text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="props.table.revertCellChange(item.rowKey, item.column)"
                            >
                                <component :is="revertIcon" class="h-3.5 w-3.5" />
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <details
            v-if="validationSkipped.length > 0"
            data-tabula-batch-validation-skipped
            class="border-t border-tabula-border bg-amber-50/60 px-3 py-2 text-amber-950 dark:bg-amber-950/30 dark:text-amber-100"
        >
            <summary class="cursor-pointer font-medium">
                Validation skipped ({{ validationSkipped.length }})
            </summary>
            <ul class="mt-1.5 space-y-1 ps-4 list-disc text-[11px]">
                <li
                    v-for="(skipped, idx) in validationSkipped"
                    :key="`${skipped.row_key}:${skipped.column}:${idx}`"
                >
                    <span class="font-medium">{{ skipped.row_label || skipped.row_key }}</span>
                    <span> · {{ skipped.column_label || skipped.column }}: </span>
                    <span>{{ skipped.messages.join(', ') }}</span>
                </li>
            </ul>
        </details>
    </div>
</template>
