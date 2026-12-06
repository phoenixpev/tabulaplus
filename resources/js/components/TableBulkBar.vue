<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, onScopeDispose, shallowRef, watch } from 'vue'
import { formatMoney, formatNumber, isMinimalTheme, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ClipboardFormat, DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ActionSchema, ActionVariant, GroupActionSchema } from '../types/schema'
import type { TableSummaryItem } from '../types/wire'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const openGroupKey = shallowRef<string | null>(null)
const isCopyMenuOpen = shallowRef(false)

const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const moreHorizontalIcon = computed(() => resolveIcon('moreHorizontal', plugin.icons))
const clearIcon = computed(() => resolveIcon('x', plugin.icons))
const copyIcon = computed(() => resolveIcon('copy', plugin.icons))

const isMinimal = computed(() => isMinimalTheme(tableState.schema.value))

const VARIANT_CLASSES: Record<ActionVariant, string> = {
    default:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    secondary:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    primary:
        'border-transparent bg-tabula-accent text-white hover:opacity-90',
    danger:
        'border-transparent bg-tabula-danger text-white hover:opacity-90',
}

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
        const componentName = colSchema?.component.name
        const componentProps = colSchema?.component.props ?? {}

        for (const item of items) {
            let formatted = '—'
            if (item.value !== null && item.value !== undefined) {
                if (
                    item.key !== 'count' &&
                    (componentName === 'tabula:money' || componentName === 'tabula:editable-money') &&
                    (typeof item.value === 'number' || typeof item.value === 'string')
                ) {
                    const currency =
                        typeof componentProps['currency'] === 'string'
                            ? componentProps['currency']
                            : 'USD'
                    const inCents =
                        typeof componentProps['in_cents'] === 'boolean'
                            ? componentProps['in_cents']
                            : true
                    formatted = formatMoney(
                        item.value,
                        currency,
                        {
                            locale: schema.locale,
                            timezone: schema.timezone,
                            inCents,
                        },
                        plugin.formatters,
                    )
                } else if (typeof item.value === 'number' || typeof item.value === 'string') {
                    formatted = formatNumber(
                        item.value,
                        {
                            locale: schema.locale,
                            timezone: schema.timezone,
                            decimals:
                                item.key === 'count'
                                    ? 0
                                    : typeof componentProps['decimals'] === 'number'
                                      ? componentProps['decimals']
                                      : undefined,
                        },
                        plugin.formatters,
                    )
                } else {
                    formatted = JSON.stringify(item.value)
                }
            }
            entries.push({ colKey, item, formatted })
        }
    }
    return entries
})

const batchProgressPercent = computed(() => {
    const batch = tableState.bulkActionBatch.value
    if (!batch || batch.total_rows <= 0) {
        return 0
    }
    return Math.min(100, Math.max(0, Math.round((batch.processed_rows / batch.total_rows) * 100)))
})

function isEllipsisGroup(action: GroupActionSchema): boolean {
    return action.trigger_style === 'ellipsis' || action.icon_only === true
}

function getMenuItems(menuEl: HTMLElement): HTMLButtonElement[] {
    return Array.from(
        menuEl.querySelectorAll<HTMLButtonElement>('button[role="menuitem"]:not([disabled])'),
    )
}

function handleMenuKeydown(event: KeyboardEvent, closeMenu: () => void): void {
    const menuEl = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
    if (!menuEl) {
        return
    }
    if (event.key === 'Escape') {
        event.preventDefault()
        event.stopPropagation()
        closeMenu()
        menuEl.parentElement
            ?.querySelector<HTMLElement>('[data-tabula-action-menu], [aria-haspopup="menu"]')
            ?.focus()
        return
    }
    if (event.key === 'Tab') {
        closeMenu()
        return
    }
    const items = getMenuItems(menuEl)
    if (items.length === 0) {
        return
    }
    const activeEl = typeof document !== 'undefined' ? document.activeElement : null
    const currentIdx = items.findIndex((el) => el === activeEl)
    if (event.key === 'ArrowDown') {
        event.preventDefault()
        items[(currentIdx + 1) % items.length]?.focus()
    } else if (event.key === 'ArrowUp') {
        event.preventDefault()
        items[(currentIdx - 1 + items.length) % items.length]?.focus()
    } else if (event.key === 'Home') {
        event.preventDefault()
        items[0]?.focus()
    } else if (event.key === 'End') {
        event.preventDefault()
        items[items.length - 1]?.focus()
    }
}

async function handleMenuTriggerKeydown(
    event: KeyboardEvent,
    isOpen: boolean,
    openFn: () => void,
    closeFn: () => void,
): Promise<void> {
    if (event.key === 'Escape' && isOpen) {
        event.preventDefault()
        event.stopPropagation()
        closeFn()
        return
    }
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
        return
    }
    event.preventDefault()
    const triggerEl = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
    if (!isOpen) {
        openFn()
        await nextTick()
    }
    const menuEl = triggerEl?.parentElement?.querySelector<HTMLElement>('[role="menu"]')
    if (!menuEl) {
        return
    }
    const items = getMenuItems(menuEl)
    if (items.length === 0) {
        return
    }
    const target = event.key === 'ArrowUp' ? items[items.length - 1] : items[0]
    target?.focus()
}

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

function handleDocumentClick(event: MouseEvent): void {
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
}

function handleDocumentKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        openGroupKey.value = null
        isCopyMenuOpen.value = false
    }
}

watch(
    () => openGroupKey.value !== null || isCopyMenuOpen.value,
    (active) => {
        if (typeof document === 'undefined') {
            return
        }
        if (active) {
            document.addEventListener('click', handleDocumentClick)
            document.addEventListener('keydown', handleDocumentKeydown)
        } else {
            document.removeEventListener('click', handleDocumentClick)
            document.removeEventListener('keydown', handleDocumentKeydown)
        }
    },
)

onScopeDispose(() => {
    if (typeof document !== 'undefined') {
        document.removeEventListener('click', handleDocumentClick)
        document.removeEventListener('keydown', handleDocumentKeydown)
    }
})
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
                            :class="VARIANT_CLASSES[action.variant]"
                            @click.stop="toggleGroupMenu(action.key)"
                            @keydown="
                                handleMenuTriggerKeydown(
                                    $event,
                                    openGroupKey === action.key,
                                    () => (openGroupKey = action.key),
                                    () => (openGroupKey = null),
                                )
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
                            :class="VARIANT_CLASSES[action.variant]"
                            @click.stop="toggleGroupMenu(action.key)"
                            @keydown="
                                handleMenuTriggerKeydown(
                                    $event,
                                    openGroupKey === action.key,
                                    () => (openGroupKey = action.key),
                                    () => (openGroupKey = null),
                                )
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
                            <button
                                v-for="child in action.actions"
                                :key="child.key"
                                type="button"
                                role="menuitem"
                                :disabled="!tableState.canRunBulkAction(child)"
                                :title="tableState.getBulkActionDisabledReason(child) ?? undefined"
                                :data-tabula-action="child.key"
                                class="flex w-full items-center justify-between px-3 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                                @click="onActionClick(child)"
                            >
                                <span>{{ child.label }}</span>
                            </button>
                        </div>
                    </div>

                    <button
                        v-else
                        type="button"
                        :disabled="!tableState.canRunBulkAction(action)"
                        :title="(tableState.getBulkActionDisabledReason(action) ?? (action.icon_only ? action.label : undefined))"
                        :aria-label="action.icon_only ? action.label : undefined"
                        :data-tabula-action="action.key"
                        class="inline-flex min-h-8 items-center gap-1.5 rounded-md border px-3 py-1 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50"
                        :class="VARIANT_CLASSES[action.variant]"
                        @click="onActionClick(action)"
                    >
                        <component
                            :is="resolveIcon(action.icon ?? 'moreHorizontal', plugin.icons)"
                            v-if="action.icon || action.icon_only"
                            class="h-3.5 w-3.5 shrink-0"
                        />
                        <span :class="action.icon_only ? 'sr-only' : ''">{{ action.label }}</span>
                    </button>
                </template>

                <div
                    v-if="tableState.schema.value.capabilities.clipboard_copy"
                    data-tabula-bulk-clipboard
                    class="relative inline-block"
                >
                    <button
                        type="button"
                        data-tabula-bulk-clipboard-trigger
                        aria-haspopup="menu"
                        :aria-expanded="isCopyMenuOpen"
                        class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click.stop="isCopyMenuOpen = !isCopyMenuOpen"
                        @keydown="
                            handleMenuTriggerKeydown(
                                $event,
                                isCopyMenuOpen,
                                () => (isCopyMenuOpen = true),
                                () => (isCopyMenuOpen = false),
                            )
                        "
                    >
                        <component :is="copyIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'clipboard.copy') }}</span>
                    </button>

                    <div
                        v-if="isCopyMenuOpen"
                        role="menu"
                        class="absolute end-0 z-30 mt-1 min-w-40 rounded-md border border-tabula-border bg-tabula-surface py-1 shadow-lg"
                        @keydown="handleMenuKeydown($event, () => (isCopyMenuOpen = false))"
                    >
                        <button
                            v-for="fmt in (['tsv', 'markdown', 'json'] as const)"
                            :key="fmt"
                            type="button"
                            role="menuitem"
                            :data-tabula-bulk-copy-format="fmt"
                            class="flex w-full items-center px-3 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle"
                            @click="onCopySelected(fmt)"
                        >
                            {{ translate(tableState.schema.value, plugin.t, `clipboard.${fmt}`) }}
                        </button>
                    </div>
                </div>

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
