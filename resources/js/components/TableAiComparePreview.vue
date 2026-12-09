<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiCompareRowsProposalPayload } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    compare: AiCompareRowsProposalPayload<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const scaleIcon = computed(() => resolveIcon('scale', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const schema = computed(() => props.table.schema.value)
const excludedKeys = computed(() => props.table.ai.excludedCompareRowKeys.value)
const isReady = computed<boolean>(() => props.compare.status === 'ready')

const selectedCount = computed<number>(() => {
    if (!isReady.value) {
        return props.compare.matched_count
    }
    return props.compare.rows.filter((item) => !excludedKeys.value.has(item.key)).length
})

const canToggleRows = computed<boolean>(
    () => isReady.value && props.compare.rows.length > props.compare.rule.min_rows,
)

const isBelowMinRows = computed<boolean>(
    () => isReady.value && selectedCount.value < props.compare.rule.min_rows,
)

const focusColumnLabels = computed<string[]>(() => {
    const focusKeys = props.compare.rule.focus_columns
    if (focusKeys.length === 0) {
        return []
    }
    const labelByKey = new Map(schema.value.columns.map((col) => [col.key, col.label]))
    return focusKeys.map((key) => labelByKey.get(key) ?? key)
})

const showCapNotice = computed<boolean>(
    () => props.compare.has_more_matches || props.compare.rule.clamped,
)

function isRowSelected(rowKey: string): boolean {
    return !excludedKeys.value.has(rowKey)
}

function onToggleRow(rowKey: string): void {
    props.table.ai.toggleProposalCompareRow(rowKey)
}

function onToggleDifferencesOnly(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.setCompareDifferencesOnly(target.checked)
    }
}
</script>

<template>
    <div
        data-tabula-ai-compare-preview
        class="mt-3 space-y-2.5 rounded-tabula border border-tabula-border bg-tabula-surface-subtle/50 p-3 text-start text-xs"
        :class="props.ui?.aiComparePreview"
    >
        <div
            data-tabula-ai-compare-header
            class="flex flex-wrap items-center gap-2"
        >
            <span
                class="inline-flex items-center gap-1.5 rounded-full bg-tabula-accent/15 px-2.5 py-0.5 text-[11px] font-medium text-tabula-accent"
            >
                <component :is="scaleIcon" class="h-3.5 w-3.5 shrink-0" />
                <span>
                    {{
                        translate(schema, plugin.t, 'ai.compare_rows_heading', {
                            count: selectedCount,
                        })
                    }}
                </span>
            </span>

            <span
                v-if="focusColumnLabels.length > 0"
                data-tabula-ai-compare-focus-pill
                class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-[11px] font-medium text-tabula-muted"
            >
                {{
                    translate(schema, plugin.t, 'ai.compare_rows_focus_label', {
                        columns: focusColumnLabels.join(', '),
                    })
                }}
            </span>

            <span
                v-if="showCapNotice"
                data-tabula-ai-compare-cap-notice
                class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-[11px] text-tabula-muted"
            >
                {{
                    translate(schema, plugin.t, 'ai.compare_rows_cap_notice', {
                        limit: props.compare.rule.limit,
                        max: props.compare.rule.max_rows,
                    })
                }}
            </span>

            <label
                v-if="isReady"
                class="ms-auto inline-flex min-h-9 cursor-pointer items-center gap-2 text-xs font-medium text-tabula-text"
            >
                <input
                    type="checkbox"
                    data-tabula-ai-compare-diff-toggle
                    :checked="props.table.ai.compareDifferencesOnly.value"
                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @change="onToggleDifferencesOnly"
                />
                <span>
                    {{ translate(schema, plugin.t, 'ai.compare_rows_differences_only') }}
                </span>
            </label>
        </div>

        <div
            v-if="props.compare.rule.rule_chips.length > 0"
            data-tabula-ai-compare-rule-chips
            class="flex flex-wrap items-center gap-1.5"
        >
            <span
                v-for="(chip, idx) in props.compare.rule.rule_chips"
                :key="`${chip.type}:${chip.key}:${idx}`"
                class="inline-flex min-h-6 items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] text-tabula-text"
            >
                <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                <span>{{ chip.value_label }}</span>
            </span>
        </div>

        <div
            v-if="props.compare.status === 'insufficient_rows'"
            data-tabula-ai-compare-insufficient
            role="status"
            class="flex items-start gap-1.5 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
        >
            <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
            <span>
                {{
                    props.compare.error ||
                    translate(schema, plugin.t, 'ai.compare_rows_insufficient_generic')
                }}
            </span>
        </div>

        <div
            v-if="isReady && props.compare.rows.length > 0"
            data-tabula-ai-compare-list
            role="list"
            class="space-y-1.5"
        >
            <component
                :is="canToggleRows ? 'label' : 'div'"
                v-for="item in props.compare.rows"
                :key="item.key"
                :data-tabula-ai-compare-row="item.key"
                role="listitem"
                class="flex min-h-9 items-start gap-2.5 rounded-md border px-2.5 py-2 transition-colors"
                :class="
                    canToggleRows
                        ? isRowSelected(item.key)
                            ? 'cursor-pointer border-tabula-accent/50 bg-tabula-surface'
                            : 'cursor-pointer border-tabula-border bg-tabula-surface/60 opacity-65'
                        : 'border-tabula-border bg-tabula-surface'
                "
            >
                <input
                    v-if="canToggleRows"
                    type="checkbox"
                    :checked="isRowSelected(item.key)"
                    class="mt-0.5 h-4 w-4 shrink-0 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @change="onToggleRow(item.key)"
                />
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="font-medium text-tabula-text">
                            {{ item.primary_label }}
                        </span>
                        <span
                            v-if="item.matched_term"
                            class="inline-flex items-center rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[11px] text-tabula-muted"
                        >
                            {{ item.matched_term }}
                        </span>
                    </div>
                    <div
                        v-if="item.summary_cells.length > 0"
                        class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-tabula-muted"
                    >
                        <span v-for="cell in item.summary_cells" :key="cell.key">
                            <span class="font-medium">{{ cell.label }}:</span>
                            <span class="ms-1">{{ cell.value }}</span>
                        </span>
                    </div>
                </div>
            </component>
        </div>

        <p
            v-if="isBelowMinRows"
            data-tabula-ai-compare-min-helper
            role="status"
            class="text-xs font-medium text-amber-700 dark:text-amber-300"
        >
            {{
                translate(schema, plugin.t, 'ai.compare_rows_min_required', {
                    min: props.compare.rule.min_rows,
                })
            }}
        </p>

        <ul
            v-if="props.compare.resolution_notes.length > 0"
            data-tabula-ai-compare-notes
            class="list-disc space-y-0.5 ps-5 text-[11px] text-tabula-muted"
        >
            <li v-for="(note, idx) in props.compare.resolution_notes" :key="idx">
                {{ note }}
            </li>
        </ul>
    </div>
</template>
