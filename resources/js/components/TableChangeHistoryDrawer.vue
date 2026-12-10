<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, onScopeDispose, useId, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import { DRAWER_WIDTH_CLASSES } from '../utils/styles'

const TableChangeHistoryPanel = defineAsyncComponent(
    () => import('@tabula/components/TableChangeHistoryPanel.vue'),
)

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const titleId = useId()
const drawerRef = useTemplateRef<HTMLElement>('drawerEl')

const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))

const activeKey = computed(() => tableState.changeHistory.activeRowKey.value)

watch(
    activeKey,
    (nextKey) => {
        tableState.registerActiveOverlay('change-history-drawer', nextKey !== null)
    },
    { immediate: true, flush: 'sync' },
)

onScopeDispose(() => {
    tableState.registerActiveOverlay('change-history-drawer', false)
})

const currentIndex = computed<number>(() => {
    if (!activeKey.value) {
        return -1
    }
    return tableState.rows.value.findIndex((row) => row._key === activeKey.value)
})

const canPrev = computed(() => currentIndex.value > 0)
const canNext = computed(
    () =>
        currentIndex.value >= 0 &&
        currentIndex.value < tableState.rows.value.length - 1,
)

function navigateRow(direction: 'prev' | 'next'): void {
    const idx = currentIndex.value
    if (idx < 0) {
        return
    }
    const targetRow =
        direction === 'prev'
            ? tableState.rows.value[idx - 1]
            : tableState.rows.value[idx + 1]
    if (targetRow) {
        void tableState.changeHistory.loadForRow(targetRow._key, true)
    }
}

const widthClass = computed(() => {
    const width = tableState.schema.value.change_history?.drawer_width ?? 'xl'
    return DRAWER_WIDTH_CLASSES[width] ?? 'max-w-xl'
})

const drawerHeading = computed(() => {
    if (!activeKey.value) {
        return ''
    }
    return (
        tableState.changeHistory.heading.value ||
        translate(tableState.schema.value, plugin.t, 'history.title')
    )
})

useDialogFocusTrap(
    computed(() => activeKey.value !== null),
    drawerRef,
    () => tableState.changeHistory.closeDrawer(),
)
</script>

<template>
    <div
        v-if="activeKey !== null"
        data-tabula-history-drawer
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50"
        @click.self="tableState.changeHistory.closeDrawer()"
        @keydown.escape.prevent.stop="tableState.changeHistory.closeDrawer()"
    >
        <div
            ref="drawerEl"
            role="dialog"
            aria-modal="true"
            :aria-labelledby="titleId"
            class="flex h-full w-full flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[widthClass, ui?.historyDrawer ?? ui?.modal]"
        >
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <h3 :id="titleId" class="truncate text-base font-semibold">
                    {{ drawerHeading }}
                </h3>

                <div class="flex shrink-0 items-center gap-1">
                    <button
                        type="button"
                        data-tabula-history-drawer-prev
                        :disabled="!canPrev"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.previous_row')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="navigateRow('prev')"
                    >
                        <component :is="prevIcon" class="h-4 w-4 rtl:rotate-180" />
                    </button>
                    <button
                        type="button"
                        data-tabula-history-drawer-next
                        :disabled="!canNext"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.next_row')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="navigateRow('next')"
                    >
                        <component :is="nextIcon" class="h-4 w-4 rtl:rotate-180" />
                    </button>
                    <button
                        type="button"
                        data-tabula-history-drawer-close
                        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.close_drawer')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.changeHistory.closeDrawer()"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <div class="flex-1 overflow-y-auto p-5">
                <TableChangeHistoryPanel
                    :table="tableState"
                    :row-key="activeKey"
                    :history="tableState.changeHistory"
                    :ui="ui"
                />
            </div>
        </div>
    </div>
</template>
