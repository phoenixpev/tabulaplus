<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, watch } from 'vue'
import { provideTabulaCellEnv } from '../cells/cellEnv'
import { useServerTable } from '../composables/useServerTable'
import { translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import type {
    DataTableEmits,
    DataTableSlots,
    DataTableUiClasses,
    UseServerTableOptions,
} from '../types/components'
import type { TransportMode } from '../types/schema'
import type { TableTransport } from '../types/transport'
import type { TableInitialPayload, TableRow } from '../types/wire'
import TableActionModal from '@tabula/components/TableActionModal.vue'
import TableBulkBar from '@tabula/components/TableBulkBar.vue'
import TableDebugFooter from '@tabula/components/TableDebugFooter.vue'
import TableErrorBanner from '@tabula/components/TableErrorBanner.vue'
import TableFilterChips from '@tabula/components/TableFilterChips.vue'
import TableGrid from '@tabula/components/TableGrid.vue'
import TableManagedModal from '@tabula/components/TableManagedModal.vue'
import TablePagination from '@tabula/components/TablePagination.vue'
import TableQuickCreateRow from '@tabula/components/TableQuickCreateRow.vue'
import TableToolbar from '@tabula/components/TableToolbar.vue'
import TableUndoToast from '@tabula/components/TableUndoToast.vue'

const props = defineProps<{
    initial: TableInitialPayload<TCells>
    options?: UseServerTableOptions<TCells> | undefined
    transport?: TableTransport<TableRow<TCells>> | TransportMode | undefined
    components?: UseServerTableOptions<TCells>['components'] | undefined
    ui?: DataTableUiClasses | undefined
    variant?: 'default' | 'embedded' | undefined
}>()

const emit = defineEmits<DataTableEmits<TCells>>()
const slots = defineSlots<DataTableSlots<TCells>>()

const plugin = useTabulaContext()

const resolvedOptions: UseServerTableOptions<TCells> = {
    ...(props.options ?? {}),
    ...(props.transport !== undefined ? { transport: props.transport } : {}),
    ...(props.components !== undefined ? { components: props.components } : {}),
    onFrontendAction: async (event) => {
        await props.options?.onFrontendAction?.(event)
        emit('action', event)
    },
}

const tableState = useServerTable<TCells>(() => props.initial, resolvedOptions)

provideTabulaCellEnv({
    searchTerm: computed(() => tableState.queryState.value.search),
    highlightSearch: computed(() => tableState.schema.value.capabilities.highlight_search),
    locale: computed(() => tableState.schema.value.locale),
    timezone: computed(() => tableState.schema.value.timezone),
    precognitionEnabled: computed(
        () => props.options?.precognition ?? tableState.schema.value.capabilities.precognition,
    ),
    formatters: plugin.formatters,
    icons: plugin.icons,
    validateCellInteraction: tableState.validateCellInteraction,
})

watch(
    () => tableState.error.value,
    (nextErr) => {
        if (nextErr) {
            emit('error', nextErr)
        }
    },
)

const rootClasses = computed(() => {
    const themeClasses =
        tableState.schema.value.theme !== undefined
            ? plugin.themes[tableState.schema.value.theme]?.root
            : undefined
    const base =
        props.variant === 'embedded'
            ? 'overflow-hidden bg-tabula-surface text-tabula-text'
            : 'overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-tabula-text shadow-xs'
    return [base, themeClasses, props.ui?.root]
})

const liveStatusText = computed(() => {
    if (tableState.isFetching.value) {
        return translate(tableState.schema.value, plugin.t, 'accessibility.loading')
    }
    const total = tableState.meta.value.total
    if (total === null) {
        return `${tableState.rows.value.length} rows displayed`
    }
    return tableState.meta.value.mode === 'offset' && tableState.meta.value.total_capped
        ? `${total}+ total results`
        : `${total} total results`
})

function isCellSlotName(name: string): name is `cell-${string}` {
    return name.startsWith('cell-')
}

function isHeaderSlotName(name: string): name is `header-${string}` {
    return name.startsWith('header-')
}

function isFilterSlotName(name: string): name is `filter-${string}` {
    return name.startsWith('filter-') && name !== 'filter-chips'
}

function getCellSlotNames(): Array<`cell-${string}`> {
    return Object.keys(slots).filter(isCellSlotName)
}

function getHeaderSlotNames(): Array<`header-${string}`> {
    return Object.keys(slots).filter(isHeaderSlotName)
}

function getFilterSlotNames(): Array<`filter-${string}`> {
    return Object.keys(slots).filter(isFilterSlotName)
}
</script>

<template>
    <section
        :data-tabula-table="tableState.schema.value.name"
        :dir="tableState.schema.value.dir"
        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.table_label')"
        :class="rootClasses"
    >
        <p class="sr-only" role="status" aria-live="polite">
            {{ liveStatusText }}
        </p>

        <slot v-if="slots.toolbar" name="toolbar" :table="tableState" />
        <TableToolbar v-else :table="tableState" :ui="props.ui">
            <template v-if="slots.filters" #filters="slotProps">
                <slot name="filters" v-bind="slotProps" />
            </template>
            <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
                <slot :name="slotName" v-bind="slotProps" />
            </template>
        </TableToolbar>

        <slot
            v-if="slots['filter-chips']"
            name="filter-chips"
            :chips="tableState.activeFilterChips.value"
            :clear-filter="tableState.clearFilter"
            :clear-all="tableState.clearAllFilters"
        />
        <TableFilterChips
            v-else
            :chips="tableState.activeFilterChips.value"
            :schema="tableState.schema.value"
            :ui="props.ui"
            @clear-all="tableState.clearAllFilters()"
        />

        <template v-if="tableState.isError.value && tableState.error.value !== null">
            <slot
                v-if="slots.error"
                name="error"
                :error="tableState.error.value"
                :retry="tableState.retry"
            />
            <TableErrorBanner
                v-else
                :error="tableState.error.value"
                :schema="tableState.schema.value"
                :ui="props.ui"
                @retry="tableState.retry()"
            />
        </template>

        <slot
            v-if="slots['bulk-bar']"
            name="bulk-bar"
            :table="tableState"
        />
        <TableBulkBar v-else :table="tableState" :ui="props.ui" />

        <template
            v-if="
                tableState.schema.value.quick_create !== null &&
                tableState.schema.value.quick_create.position === 'top'
            "
        >
            <slot
                v-if="slots['quick-create']"
                name="quick-create"
                :table="tableState"
                :config="tableState.schema.value.quick_create"
            />
            <TableQuickCreateRow
                v-else
                :table="tableState"
                :config="tableState.schema.value.quick_create"
                :ui="props.ui"
            />
        </template>

        <div :class="tableState.isPlaceholderData.value ? 'opacity-75 transition-opacity' : ''">
            <TableGrid
                :table="tableState"
                :ui="props.ui"
                @row-click="(row, event) => emit('row-click', row, event)"
            >
                <template v-for="slotName in getCellSlotNames()" #[slotName]="slotProps">
                    <slot :name="slotName" v-bind="slotProps" />
                </template>
                <template v-for="slotName in getHeaderSlotNames()" #[slotName]="slotProps">
                    <slot :name="slotName" v-bind="slotProps" />
                </template>
                <template v-if="slots['row-actions']" #row-actions="slotProps">
                    <slot name="row-actions" v-bind="slotProps" />
                </template>
                <template v-if="slots.empty" #empty="slotProps">
                    <slot name="empty" v-bind="slotProps" />
                </template>
            </TableGrid>
        </div>

        <template
            v-if="
                tableState.schema.value.quick_create !== null &&
                tableState.schema.value.quick_create.position !== 'top'
            "
        >
            <slot
                v-if="slots['quick-create']"
                name="quick-create"
                :table="tableState"
                :config="tableState.schema.value.quick_create"
            />
            <TableQuickCreateRow
                v-else
                :table="tableState"
                :config="tableState.schema.value.quick_create"
                :ui="props.ui"
            />
        </template>

        <slot
            v-if="slots.pagination"
            name="pagination"
            :meta="tableState.meta.value"
            :table="tableState"
        />
        <TablePagination
            v-else
            :meta="tableState.meta.value"
            :per-page="tableState.queryState.value.per_page"
            :schema="tableState.schema.value"
            :ui="props.ui"
            @first-page="tableState.firstPage()"
            @previous-page="tableState.previousPage()"
            @next-page="tableState.nextPage()"
            @last-page="tableState.lastPage()"
            @update:per-page="tableState.setPerPage($event)"
        />

        <TableDebugFooter
            :debug="tableState.debug.value"
            :transport-mode="tableState.transportMode.value"
            :ui="props.ui"
        />

        <TableActionModal :table="tableState" :ui="props.ui" />
        <TableManagedModal
            :table="tableState"
            :components="resolvedOptions.components"
            :ui="props.ui"
        />
        <TableUndoToast :table="tableState" :ui="props.ui" />
    </section>
</template>
