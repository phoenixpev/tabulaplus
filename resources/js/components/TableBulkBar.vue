<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { formatNumber, formatSummaryItem, isMinimalTheme, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { flattenActions } from '../utils/actionFields'
import {
    handleMenuKeydown,
    handleMenuTriggerKeydown,
    isEllipsisGroup,
} from '../utils/menuKeyboard'
import { computeProgressPercent } from '../utils/progress'
import { SOLID_ACTION_VARIANT_CLASSES } from '../utils/styles'
import type { ClipboardFormat, DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ActionSchema, GroupActionSchema } from '../types/schema'
import type { TableSummaryItem } from '../types/wire'
import TableClipboardMenu from '@tabula/components/TableClipboardMenu.vue'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'open-ai-action': []
}>()

const plugin = useTabulaContext()
const openGroupKey = shallowRef<string | null>(null)
const isCopyMenuOpen = shallowRef(false)

const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const moreHorizontalIcon = computed(() => resolveIcon('moreHorizontal', plugin.icons))
const clearIcon = computed(() => resolveIcon('x', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const isMinimal = computed(() => isMinimalTheme(tableState.schema.value))

const isVisible = computed(
    () => tableState.selectedCount.value > 0 || tableState.bulkActionBatch.value !== null,
)

const canShowSelectAllMatchingBanner = computed(() => {
    const schema = tableState.schema.value
    if (
        !schema.capabilities.select_all_matching ||
        !schema.selection.select_all_matching ||
        tableState.selectAllMatching.value ||
        tableState.selectedCount.value === 0
    ) {
        return false
    }
    const total = tableState.meta.value.total
    return total === null || total > tableState.selectedCount.value
})

const selectAllMatchingLabel = computed(() => {
    const total = tableState.meta.value.total
    const countLabel =
        total !== null
            ? formatNumber(total, { locale: tableState.schema.value.locale }, plugin.formatters)
            : ''
    return translate(tableState.schema.value, plugin.t, 'selection.select_all_matching', {
        count: countLabel,
    })
})

const summaryEntries = computed(() => {
    const entries: Array<{ colKey: string; item: TableSummaryItem; formatted: string }> = []
    const schema = tableState.schema.value

    for (const [colKey, items] of Object.entries(tableState.selectedTotals.value)) {
        const colSchema = schema.columns.find((col) => col.key === colKey)
        for (const item of items) {
            entries.push({
                colKey,
                item,
                formatted: formatSummaryItem(item, colSchema, schema, plugin.formatters),
            })
        }
    }
    return entries
})

const batchProgressPercent = computed(() => {
    const batch = tableState.bulkActionBatch.value
    return batch ? computeProgressPercent(batch.processed_rows, batch.total_rows) : 0
})

function toggleGroupMenu(key: string): void {
    openGroupKey.value = openGroupKey.value === key ? null : key
}

async function onActionClick(action: ActionSchema): Promise<void> {
    openGroupKey.value = null
    await tableState.triggerAction(action, 'bulk')
}

async function onCopySelected(format: ClipboardFormat): Promise<void> {
    isCopyMenuOpen.value = false
    await tableState.copyRowsToClipboard(format, 'selected')
}

function resolveDiagnosableAction(action: ActionSchema): ActionSchema | null {
    if (action.type === 'group') {
        return flattenActions(action.actions)[0] ?? null
    }
    return action
}

function getGroupDiagnosticActionKey(action: GroupActionSchema): string {
    return resolveDiagnosableAction(action)?.key ?? action.key
}

function getGroupDiagnosticActionLabel(action: GroupActionSchema): string {
    return resolveDiagnosableAction(action)?.label ?? action.label
}

function canDiagnoseDisabledBulkAction(action: ActionSchema): boolean {
    return (
        Boolean(tableState.ai?.canDiagnose.value) &&
        !tableState.canRunBulkAction(action) &&
        tableState.selectedCount.value > 0 &&
        resolveDiagnosableAction(action) !== null
    )
}

function onDiagnoseBulkAction(actionKey: string): void {
    openGroupKey.value = null
    const rowKeys = tableState.selectAllMatching.value
        ? tableState.selectedRowsOnPage.value.map((row) => row._key)
        : tableState.selectedKeys.value
    void tableState.ai.diagnoseActionEligibility({
        rowKeys,
        actionKey,
        actionScope: 'bulk',
        selectAllMatching: tableState.selectAllMatching.value,
    })
}

useOutsideDismiss(
    () => openGroupKey.value !== null || isCopyMenuOpen.value,
    {
        isInside: (target) => {
            if (!(target instanceof Element)) {
                return false
            }
            if (openGroupKey.value !== null && !target.closest('[data-tabula-bulk-group]')) {
                return false
            }
            if (isCopyMenuOpen.value && !target.closest('[data-tabula-bulk-clipboard]')) {
                return false
            }
            return true
        },
        onDismiss: (reason, event) => {
            if (reason === 'escape') {
                openGroupKey.value = null
                isCopyMenuOpen.value = false
                return
            }
            const target = event.target
            if (
                openGroupKey.value !== null &&
                !(target instanceof Element && target.closest('[data-tabula-bulk-group]'))
            ) {
                openGroupKey.value = null
            }
            if (
                isCopyMenuOpen.value &&
                !(target instanceof Element && target.closest('[data-tabula-bulk-clipboard]'))
            ) {
                isCopyMenuOpen.value = false
            }
        },
    },
)
</script>

<template>
    <div
        v-if="isVisible"
        data-tabula-bulk-bar
        role="region"
        aria-label="Bulk actions"
        :class="[
            isMinimal
                ? 'flex flex-col gap-1 border-b border-tabula-border/50 bg-tabula-accent/5 px-1 py-1 text-xs'
                : 'flex flex-col gap-2.5 border-b border-tabula-border bg-tabula-accent/5 px-4 py-3 text-sm sm:px-5',
            ui?.bulkBar,
        ]"
    >
        <div
            v-if="tableState.selectedCount.value > 0"
            class="flex flex-wrap items-center justify-between"
            :class="isMinimal ? 'gap-1' : 'gap-3'"
        >
            <div class="flex flex-wrap items-center gap-2.5">
                <span class="font-semibold text-tabula-text">
                    {{
                        translate(tableState.schema.value, plugin.t, 'selection.selected_count', {
                            count: tableState.selectedCount.value,
                        })
                    }}
                </span>

                <span
                    v-if="tableState.selectAllMatching.value"
                    class="inline-flex items-center rounded-full bg-tabula-accent/15 px-2.5 py-0.5 text-xs font-medium text-tabula-accent"
                >
                    All matching selected
                    <template v-if="tableState.excludedKeys.value.length > 0">
                        ({{ tableState.excludedKeys.value.length }} excluded)
                    </template>
                </span>

                <button
                    v-else-if="canShowSelectAllMatchingBanner"
                    type="button"
                    data-tabula-select-all-matching
                    class="inline-flex min-h-7 items-center rounded-md px-2 text-xs font-medium text-tabula-accent underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    @click="tableState.enableSelectAllMatching()"
                >
                    {{ selectAllMatchingLabel }}
                </button>

                <div
                    v-if="summaryEntries.length > 0"
                    data-tabula-selection-totals
                    class="flex flex-wrap items-center gap-2 border-s border-tabula-border ps-3 text-xs text-tabula-muted"
                >
                    <span
                        v-for="entry in summaryEntries"
                        :key="`${entry.colKey}:${entry.item.key}`"
                        class="inline-flex items-center gap-1 rounded bg-tabula-surface px-2 py-0.5 ring-1 ring-tabula-border"
                    >
                        <span>{{ entry.item.label }}:</span>
                        <strong class="font-mono tabular-nums text-tabula-text">{{ entry.formatted }}</strong>
                    </span>
                </div>
            </div>

            <div class="flex flex-wrap items-center" :class="isMinimal ? 'gap-1' : 'gap-2'">
                <template v-for="action in tableState.schema.value.bulk_actions" :key="action.key">
                    <div
                        v-if="action.type === 'group'"
                        class="inline-flex items-center gap-1"
                    >
                        <div
                            data-tabula-bulk-group
                            class="relative inline-block"
                        >
                            <button
                                v-if="isEllipsisGroup(action)"
                                type="button"
                                data-tabula-action-menu
                                :disabled="!tableState.canRunBulkAction(action)"
                                :title="tableState.getBulkActionDisabledReason(action) ?? undefined"
                                aria-haspopup="menu"
                                :aria-expanded="openGroupKey === action.key"
                                :aria-label="action.label"
                                :data-tabula-action="action.key"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border px-2 py-1 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                                :class="SOLID_ACTION_VARIANT_CLASSES[action.variant]"
                                @click.stop="toggleGroupMenu(action.key)"
                                @keydown="
                                    handleMenuTriggerKeydown($event, {
                                        isOpen: openGroupKey === action.key,
                                        open: () => (openGroupKey = action.key),
                                        close: () => (openGroupKey = null),
                                        waitForRender: nextTick,
                                    })
                                "
                            >
                                <component :is="moreHorizontalIcon" class="h-4 w-4 shrink-0" />
                                <span class="sr-only">{{ action.label }}</span>
                            </button>

                            <button
                                v-else
                                type="button"
                                data-tabula-action-menu
                                :disabled="!tableState.canRunBulkAction(action)"
                                :title="tableState.getBulkActionDisabledReason(action) ?? undefined"
                                aria-haspopup="menu"
                                :aria-expanded="openGroupKey === action.key"
                                :data-tabula-action="action.key"
                                class="inline-flex min-h-8 items-center gap-1.5 rounded-md border px-3 py-1 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                                :class="SOLID_ACTION_VARIANT_CLASSES[action.variant]"
                                @click.stop="toggleGroupMenu(action.key)"
                                @keydown="
                                    handleMenuTriggerKeydown($event, {
                                        isOpen: openGroupKey === action.key,
                                        open: () => (openGroupKey = action.key),
                                        close: () => (openGroupKey = null),
                                        waitForRender: nextTick,
                                    })
                                "
                            >
                                <span>{{ action.label }}</span>
                                <component :is="chevronDownIcon" class="h-3.5 w-3.5" />
                            </button>

                            <div
                                v-if="openGroupKey === action.key"
                                role="menu"
                                class="absolute end-0 z-30 mt-1 min-w-44 rounded-md border border-tabula-border bg-tabula-surface py-1 shadow-lg"
                                @keydown="handleMenuKeydown($event, () => (openGroupKey = null))"
                            >
                                <div
                                    v-for="child in flattenActions(action.actions)"
                                    :key="child.key"
                                    :role="canDiagnoseDisabledBulkAction(child) ? 'group' : 'none'"
                                    :aria-label="
                                        canDiagnoseDisabledBulkAction(child)
                                            ? child.label
                                            : undefined
                                    "
                                    class="flex items-center gap-1 px-1"
                                >
                                    <button
                                        type="button"
                                        role="menuitem"
                                        :disabled="!tableState.canRunBulkAction(child)"
                                        :title="tableState.getBulkActionDisabledReason(child) ?? undefined"
                                        :data-tabula-action="child.key"
                                        class="flex flex-1 items-center justify-between rounded px-2 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                                        @click="onActionClick(child)"
                                    >
                                        <span>{{ child.label }}</span>
                                    </button>
                                    <button
                                        v-if="canDiagnoseDisabledBulkAction(child)"
                                        type="button"
                                        role="menuitem"
                                        data-tabula-ai-diagnose-action
                                        :data-tabula-ai-action="child.key"
                                        :aria-label="
                                            translate(
                                                tableState.schema.value,
                                                plugin.t,
                                                'ai.diagnose_action_label',
                                                { action: child.label },
                                            )
                                        "
                                        :title="
                                            translate(
                                                tableState.schema.value,
                                                plugin.t,
                                                'ai.diagnose_action_label',
                                                { action: child.label },
                                            )
                                        "
                                        class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-[11px] font-semibold text-tabula-muted hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click.stop="onDiagnoseBulkAction(child.key)"
                                    >
                                        <span aria-hidden="true">?</span>
                                    </button>
                                </div>
                            </div>
                        </div>

                        <button
                            v-if="canDiagnoseDisabledBulkAction(action)"
                            type="button"
                            data-tabula-ai-diagnose-action
                            :data-tabula-ai-action="getGroupDiagnosticActionKey(action)"
                            :aria-label="
                                translate(
                                    tableState.schema.value,
                                    plugin.t,
                                    'ai.diagnose_action_label',
                                    { action: getGroupDiagnosticActionLabel(action) },
                                )
                            "
                            :title="
                                translate(
                                    tableState.schema.value,
                                    plugin.t,
                                    'ai.diagnose_action_label',
                                    { action: getGroupDiagnosticActionLabel(action) },
                                )
                            "
                            class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-semibold text-tabula-muted shadow-2xs transition-colors hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                            @click.stop="onDiagnoseBulkAction(getGroupDiagnosticActionKey(action))"
                        >
                            <span aria-hidden="true">?</span>
                        </button>
                    </div>

                    <div v-else class="inline-flex items-center gap-1">
                        <button
                            type="button"
                            :disabled="!tableState.canRunBulkAction(action)"
                            :title="(tableState.getBulkActionDisabledReason(action) ?? (action.icon_only ? action.label : undefined))"
                            :aria-label="action.icon_only ? action.label : undefined"
                            :data-tabula-action="action.key"
                            class="inline-flex min-h-8 items-center gap-1.5 rounded-md border px-3 py-1 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                            :class="SOLID_ACTION_VARIANT_CLASSES[action.variant]"
                            @click="onActionClick(action)"
                        >
                            <component
                                :is="resolveIcon(action.icon ?? 'moreHorizontal', plugin.icons)"
                                v-if="action.icon || action.icon_only"
                                class="h-3.5 w-3.5 shrink-0"
                            />
                            <span :class="action.icon_only ? 'sr-only' : ''">{{ action.label }}</span>
                        </button>

                        <button
                            v-if="canDiagnoseDisabledBulkAction(action)"
                            type="button"
                            data-tabula-ai-diagnose-action
                            :data-tabula-ai-action="action.key"
                            :aria-label="
                                translate(
                                    tableState.schema.value,
                                    plugin.t,
                                    'ai.diagnose_action_label',
                                    { action: action.label },
                                )
                            "
                            :title="
                                translate(
                                    tableState.schema.value,
                                    plugin.t,
                                    'ai.diagnose_action_label',
                                    { action: action.label },
                                )
                            "
                            class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-semibold text-tabula-muted shadow-2xs transition-colors hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                            @click.stop="onDiagnoseBulkAction(action.key)"
                        >
                            <span aria-hidden="true">?</span>
                        </button>
                    </div>
                </template>

                <button
                    v-if="tableState.ai?.canProposeBulkAction.value"
                    type="button"
                    data-tabula-bulk-ai-action
                    class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-accent/40 bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-accent shadow-2xs transition-colors hover:bg-tabula-accent/10 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    @click="emit('open-ai-action')"
                >
                    <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.actions.open_bulk_ai') }}</span>
                </button>

                <TableClipboardMenu
                    v-if="tableState.schema.value.capabilities.clipboard_copy"
                    v-model:open="isCopyMenuOpen"
                    :schema="tableState.schema.value"
                    variant="bulk"
                    @select="onCopySelected"
                />

                <button
                    type="button"
                    class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    @click="tableState.clearSelection()"
                >
                    <component :is="clearIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'selection.clear') }}</span>
                </button>
            </div>
        </div>

        <div
            v-if="tableState.bulkActionBatch.value !== null"
            data-tabula-bulk-batch
            class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
        >
            <div class="flex min-w-48 flex-1 flex-col gap-1">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-medium text-tabula-text">
                        <template v-if="tableState.bulkActionBatch.value.status === 'failed'">
                            {{ tableState.bulkActionBatch.value.error ?? translate(tableState.schema.value, plugin.t, 'actions.error') }}
                        </template>
                        <template v-else-if="tableState.bulkActionBatch.value.status === 'completed'">
                            {{ tableState.bulkActionBatch.value.message ?? translate(tableState.schema.value, plugin.t, 'actions.success') }}
                        </template>
                        <template v-else>
                            {{ translate(tableState.schema.value, plugin.t, 'actions.processing') }}
                        </template>
                    </span>
                    <span class="font-mono tabular-nums text-tabula-muted">
                        {{ tableState.bulkActionBatch.value.processed_rows }} / {{ tableState.bulkActionBatch.value.total_rows }}
                    </span>
                </div>
                <div
                    role="progressbar"
                    aria-label="Bulk action progress"
                    :aria-valuenow="tableState.bulkActionBatch.value.processed_rows"
                    :aria-valuemin="0"
                    :aria-valuemax="tableState.bulkActionBatch.value.total_rows"
                    class="h-1.5 w-full overflow-hidden rounded-full bg-slate-200 dark:bg-slate-700"
                >
                    <div
                        class="h-full rounded-full transition-[width] duration-200"
                        :class="
                            tableState.bulkActionBatch.value.status === 'failed'
                                ? 'bg-tabula-danger'
                                : tableState.bulkActionBatch.value.status === 'completed'
                                  ? 'bg-emerald-500'
                                  : 'bg-tabula-accent'
                        "
                        :style="{ width: `${batchProgressPercent}%` }"
                    />
                </div>
            </div>

            <button
                v-if="
                    tableState.bulkActionBatch.value.status === 'completed' ||
                    tableState.bulkActionBatch.value.status === 'failed'
                "
                type="button"
                :aria-label="translate(tableState.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border px-2 py-0.5 text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="tableState.dismissBulkActionBatch()"
            >
                <component :is="clearIcon" class="h-3.5 w-3.5" />
            </button>
        </div>
    </div>
</template>
