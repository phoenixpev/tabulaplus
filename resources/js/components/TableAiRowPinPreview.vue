<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { AiRowPinProposalPayload } from '../types/wire'

const props = defineProps<{
    proposal: AiRowPinProposalPayload<TCells>
    excludedRowKeys: ReadonlySet<string>
    schema: TableSchema
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    toggleRow: [rowKey: string]
    toggleAll: [included: boolean]
}>()

const plugin = useTabulaContext()
const pinIcon = computed(() => resolveIcon('pin', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))
const xIcon = computed(() => resolveIcon('x', plugin.icons))

const totalCount = computed<number>(() => props.proposal.rows.length)

const selectedCount = computed<number>(() =>
    props.proposal.rows.reduce(
        (acc, row) => (props.excludedRowKeys.has(row.key) ? acc : acc + 1),
        0,
    ),
)

const allSelected = computed<boolean>(
    () => totalCount.value > 0 && selectedCount.value === totalCount.value,
)

const headingText = computed<string>(() => {
    const params = { count: selectedCount.value, total: totalCount.value }
    if (props.proposal.action === 'unpin') {
        return translate(props.schema, plugin.t, 'ai.unpin_rows_heading', params)
    }
    if (props.proposal.position === 'bottom') {
        return translate(props.schema, plugin.t, 'ai.pin_rows_bottom_heading', params)
    }
    return translate(props.schema, plugin.t, 'ai.pin_rows_top_heading', params)
})

const actionIcon = computed(() => {
    if (props.proposal.action === 'unpin') {
        return xIcon.value
    }
    if (props.proposal.position === 'bottom') {
        return arrowDownIcon.value
    }
    return arrowUpIcon.value
})

const badgeClasses = computed<string>(() =>
    props.proposal.action === 'unpin'
        ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300'
        : 'bg-tabula-accent/15 text-tabula-accent',
)

const showCapNotice = computed<boolean>(
    () => props.proposal.has_more_matches || props.proposal.rule.clamped,
)

const capNoticeText = computed<string>(() =>
    translate(props.schema, plugin.t, 'ai.pin_rows_cap_notice', {
        limit: props.proposal.rule.limit,
        max: props.proposal.max_rows,
    }),
)

function isRowExcluded(rowKey: string): boolean {
    return props.excludedRowKeys.has(rowKey)
}
</script>

<template>
    <div
        data-tabula-ai-pin-preview
        class="mt-2.5 rounded-tabula border border-tabula-border bg-tabula-surface-subtle/50 p-2.5 text-start"
        :class="props.ui?.aiPinPreview"
    >
        <div
            data-tabula-ai-pin-header
            class="flex flex-wrap items-center justify-between gap-2"
        >
            <span
                class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[11px] font-medium"
                :class="badgeClasses"
            >
                <component
                    :is="pinIcon"
                    v-if="props.proposal.action === 'pin'"
                    class="h-3 w-3 shrink-0"
                />
                <component :is="actionIcon" class="h-3 w-3 shrink-0" />
                <span>{{ headingText }}</span>
            </span>

            <div class="flex flex-wrap items-center gap-2">
                <span
                    v-if="showCapNotice"
                    data-tabula-ai-pin-cap-notice
                    class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] text-tabula-muted"
                >
                    {{ capNoticeText }}
                </span>

                <button
                    v-if="totalCount > 1"
                    type="button"
                    data-tabula-ai-pin-toggle-all
                    class="inline-flex min-h-7 items-center rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('toggleAll', !allSelected)"
                >
                    {{
                        translate(
                            props.schema,
                            plugin.t,
                            allSelected ? 'ai.pin_rows_deselect_all' : 'ai.pin_rows_select_all',
                        )
                    }}
                </button>
            </div>
        </div>

        <div
            v-if="props.proposal.rule.rule_chips.length > 0"
            data-tabula-ai-pin-rule-chips
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <span
                v-for="chip in props.proposal.rule.rule_chips"
                :key="`${chip.type}:${chip.key}:${chip.value_label}`"
                class="inline-flex items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] text-tabula-muted"
            >
                <span class="font-medium">{{ chip.label }}:</span>{{ ' ' }}<span>{{ chip.value_label }}</span>
            </span>
        </div>

        <p
            v-if="totalCount === 0"
            data-tabula-ai-pin-empty
            class="mt-2 rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs text-tabula-muted"
        >
            {{ translate(props.schema, plugin.t, 'ai.pin_rows_empty') }}
        </p>

        <ul
            v-else
            data-tabula-ai-pin-list
            role="list"
            class="mt-2 max-h-56 list-none space-y-1 overflow-y-auto p-0"
        >
            <li
                v-for="item in props.proposal.rows"
                :key="item.key"
                role="listitem"
                :data-tabula-ai-pin-row="item.key"
            >
                <label
                    class="flex min-h-9 cursor-pointer items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs transition-colors hover:bg-tabula-surface-subtle"
                    :class="isRowExcluded(item.key) ? 'opacity-60' : ''"
                >
                    <span class="flex min-w-0 flex-1 items-center gap-2.5">
                        <input
                            type="checkbox"
                            :checked="!isRowExcluded(item.key)"
                            class="h-4 w-4 shrink-0 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="emit('toggleRow', item.key)"
                        />
                        <span class="flex min-w-0 flex-wrap items-baseline gap-x-2 gap-y-0.5">
                            <span
                                class="truncate font-medium text-tabula-text"
                                :class="isRowExcluded(item.key) ? 'line-through' : ''"
                            >
                                {{ item.primary_label }}
                            </span>
                            <span
                                v-if="item.summary_cells.length > 0"
                                class="flex flex-wrap items-center gap-x-1.5 text-[11px] text-tabula-muted"
                            >
                                <template
                                    v-for="(cell, idx) in item.summary_cells"
                                    :key="cell.key"
                                >
                                    <span v-if="idx > 0" aria-hidden="true">·</span>
                                    <span>{{ cell.label }}: {{ cell.value }}</span>
                                </template>
                            </span>
                        </span>
                    </span>

                    <span
                        v-if="item.current_pin !== null"
                        class="shrink-0 rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[10px] font-medium text-tabula-muted"
                    >
                        {{
                            translate(
                                props.schema,
                                plugin.t,
                                item.current_pin === 'top'
                                    ? 'ai.pin_rows_currently_top'
                                    : 'ai.pin_rows_currently_bottom',
                            )
                        }}
                    </span>
                </label>
            </li>
        </ul>
    </div>
</template>
