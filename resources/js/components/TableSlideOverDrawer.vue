<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, useTemplateRef } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { DRAWER_WIDTH_CLASSES } from '../utils/styles'
import type {
    DataTableUiClasses,
    TableComponentEntry,
    UseServerTableReturn,
} from '../types/components'
import type { RowDetailPayload, TableRow } from '../types/wire'
const TableExpandableRow = defineAsyncComponent(() => import('@tabula/components/TableExpandableRow.vue'))

const {
    table: tableState,
    components,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
}>()

const slots = defineSlots<{
    'row-detail'?: (props: {
        row: TableRow<TCells>
        detail: RowDetailPayload | null
        isLoading: boolean
        error: string | null
        retry: () => Promise<void>
    }) => unknown
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))

const drawerRef = useTemplateRef<HTMLElement>('drawerEl')

const activeKey = computed(() => tableState.activeDrawerRowKey.value)

const activeRow = computed<TableRow<TCells> | null>(() => {
    if (!activeKey.value) {
        return null
    }
    return tableState.rows.value.find((row) => row._key === activeKey.value) ?? null
})

const resolvedActiveRow = computed<TableRow<TCells> | null>(() => {
    if (activeRow.value !== null) {
        return activeRow.value
    }
    if (activeKey.value !== null) {
        const cached = tableState.drillDownRowCache.value[activeKey.value]
        if (cached !== undefined) {
            return cached
        }
        return {
            _key: activeKey.value,
            cells: {} as TCells,
            meta: {},
        }
    }
    return null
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

const widthClass = computed(() => {
    const width = tableState.schema.value.row_component?.drawer_width ?? 'lg'
    return DRAWER_WIDTH_CLASSES[width] ?? 'max-w-lg'
})

const drawerHeading = computed(() => {
    if (!activeKey.value) {
        return ''
    }
    const detail = tableState.rowDetailsCache.value[activeKey.value]
    return detail?.heading ?? `Details`
})

useDialogFocusTrap(
    computed(() => activeKey.value !== null),
    drawerRef,
    () => tableState.closeRowDrawer(),
)
</script>

<template>
    <div
        v-if="activeKey !== null"
        data-tabula-slide-over-drawer
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50"
        @click.self="tableState.closeRowDrawer()"
        @keydown.escape.prevent.stop="tableState.closeRowDrawer()"
    >
        <div
            ref="drawerEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-slide-over-title"
            class="flex h-full w-full flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[widthClass, ui?.modal]"
        >
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <h3 id="tabula-slide-over-title" class="truncate text-base font-semibold">
                    {{ drawerHeading }}
                </h3>

                <div class="flex shrink-0 items-center gap-1">
                    <button
                        type="button"
                        data-tabula-drawer-prev
                        :disabled="!canPrev"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.previous_row')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.navigateDrawer('prev')"
                    >
                        <component :is="prevIcon" class="h-4 w-4 rtl:rotate-180" />
                    </button>
                    <button
                        type="button"
                        data-tabula-drawer-next
                        :disabled="!canNext"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.next_row')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.navigateDrawer('next')"
                    >
                        <component :is="nextIcon" class="h-4 w-4 rtl:rotate-180" />
                    </button>
                    <button
                        type="button"
                        data-tabula-drawer-close
                        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.close_drawer')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.closeRowDrawer()"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <div class="flex-1 overflow-y-auto p-5">
                <TableExpandableRow
                    v-if="resolvedActiveRow !== null"
                    :table="tableState"
                    :row="resolvedActiveRow"
                    :components="components"
                    :ui="ui"
                >
                    <template v-if="slots['row-detail']" #row-detail="slotProps">
                        <slot name="row-detail" v-bind="slotProps" />
                    </template>
                </TableExpandableRow>
            </div>
        </div>
    </div>
</template>
