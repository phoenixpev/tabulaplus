<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    onMounted,
    onScopeDispose,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue'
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
import type { FilterValue } from '../types/state'
import type { TableTransport } from '../types/transport'
import type { TableInitialPayload, TableRow } from '../types/wire'
import TableActionModal from '@tabula/components/TableActionModal.vue'
import TableBulkBar from '@tabula/components/TableBulkBar.vue'
import TableDebugFooter from '@tabula/components/TableDebugFooter.vue'
import TableErrorBanner from '@tabula/components/TableErrorBanner.vue'
import TableFilterChips from '@tabula/components/TableFilterChips.vue'
import TableFilters from '@tabula/components/TableFilters.vue'
import TableGrid from '@tabula/components/TableGrid.vue'
import TableManagedModal from '@tabula/components/TableManagedModal.vue'
import TableMobileCards from '@tabula/components/TableMobileCards.vue'
import TablePagination from '@tabula/components/TablePagination.vue'
import TableQuickCreateRow from '@tabula/components/TableQuickCreateRow.vue'
import TableTabsBar from '@tabula/components/TableTabsBar.vue'
import TableToolbar from '@tabula/components/TableToolbar.vue'
import TableUndoToast from '@tabula/components/TableUndoToast.vue'
import TableViewsBar from '@tabula/components/TableViewsBar.vue'

const TableExportModal = defineAsyncComponent(() => import('./TableExportModal.vue'))
const TableImportModal = defineAsyncComponent(() => import('./TableImportModal.vue'))
const TableSlideOverDrawer = defineAsyncComponent(() => import('./TableSlideOverDrawer.vue'))

const BREAKPOINT_MAX_WIDTH: Record<string, number> = {
    sm: 639,
    md: 767,
    lg: 1023,
    xl: 1279,
    '2xl': 1535,
}

function resolveMobileBreakpointMaxPx(breakpoint: string | undefined): number {
    if (!breakpoint) {
        return 767
    }
    const mapped = BREAKPOINT_MAX_WIDTH[breakpoint]
    if (mapped !== undefined) {
        return mapped
    }
    const parsed = Number.parseInt(breakpoint, 10)
    return Number.isFinite(parsed) && parsed > 0 ? parsed : 767
}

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

const toolbarRef = useTemplateRef<{ focusSearch: () => void }>('toolbarEl')
const isExportModalOpen = shallowRef(false)
const isImportModalOpen = shallowRef(false)
const hasOpenedDrawer = shallowRef(tableState.activeDrawerRowKey.value !== null)
const hasOpenedExport = shallowRef(false)
const hasOpenedImport = shallowRef(false)
const isSidebarOpen = shallowRef(tableState.schema.value.filter_layout === 'sidebar')
const isMobileViewport = shallowRef(false)

watch(
    () => tableState.activeDrawerRowKey.value,
    (nextKey) => {
        if (nextKey !== null) {
            hasOpenedDrawer.value = true
        }
    },
    { flush: 'sync' },
)

function openExportModal(): void {
    hasOpenedExport.value = true
    isExportModalOpen.value = true
}

function openImportModal(): void {
    hasOpenedImport.value = true
    isImportModalOpen.value = true
}

watch(
    () => tableState.schema.value.filter_layout,
    (layout) => {
        isSidebarOpen.value = layout === 'sidebar'
    },
)

let mediaQueryList: MediaQueryList | null = null
let mediaQueryCleanup: (() => void) | null = null

function updateMobileViewport(): void {
    if (typeof window === 'undefined') {
        isMobileViewport.value = false
        return
    }
    const maxPx = resolveMobileBreakpointMaxPx(tableState.schema.value.mobile_layout?.breakpoint)
    if (mediaQueryList) {
        isMobileViewport.value = mediaQueryList.matches
    } else {
        isMobileViewport.value = window.innerWidth <= maxPx
    }
}

function attachMediaListener(): void {
    mediaQueryCleanup?.()
    mediaQueryCleanup = null
    mediaQueryList = null

    if (typeof window === 'undefined') {
        return
    }
    const maxPx = resolveMobileBreakpointMaxPx(tableState.schema.value.mobile_layout?.breakpoint)
    if (typeof window.matchMedia === 'function') {
        const mql = window.matchMedia(`(max-width: ${maxPx}px)`)
        mediaQueryList = mql
        const onChange = (event: MediaQueryListEvent) => {
            isMobileViewport.value = event.matches
        }
        isMobileViewport.value = mql.matches
        mql.addEventListener('change', onChange)
        mediaQueryCleanup = () => mql.removeEventListener('change', onChange)
    } else {
        const onResize = () => updateMobileViewport()
        updateMobileViewport()
        window.addEventListener('resize', onResize)
        mediaQueryCleanup = () => window.removeEventListener('resize', onResize)
    }
}

onMounted(() => {
    attachMediaListener()
})

watch(
    () => tableState.schema.value.mobile_layout?.breakpoint,
    () => {
        attachMediaListener()
    },
)

onScopeDispose(() => {
    mediaQueryCleanup?.()
    mediaQueryCleanup = null
    mediaQueryList = null
})

watch(
    () => tableState.error.value,
    (nextErr) => {
        if (nextErr) {
            emit('error', nextErr)
        }
    },
)

const useMobileCards = computed(() => {
    const mode = tableState.schema.value.mobile_layout?.mode ?? 'scroll'
    if (mode === 'cards') {
        return true
    }
    if (mode === 'auto') {
        return isMobileViewport.value
    }
    return false
})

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

function isSummarySlotName(name: string): name is `summary-${string}` {
    return name.startsWith('summary-')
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

function getSummarySlotNames(): Array<`summary-${string}`> {
    return Object.keys(slots).filter(isSummarySlotName)
}

function onSidebarFilterUpdate(key: string, value: FilterValue): void {
    tableState.setFilter(key, value)
}

function onRootKeydown(event: KeyboardEvent): void {
    tableState.handleTableKeydown(event, {
        focusSearch: () => toolbarRef.value?.focusSearch(),
    })
}
</script>

<template>
    <section
        :data-tabula-table="tableState.schema.value.name"
        :dir="tableState.schema.value.dir"
        :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.table_label')"
        tabindex="-1"
        :class="rootClasses"
        @keydown="onRootKeydown"
    >
        <p class="sr-only" role="status" aria-live="polite">
            {{ liveStatusText }}
        </p>

        <TableViewsBar :table="tableState" :ui="props.ui" />

        <slot
            v-if="slots.tabs"
            name="tabs"
            :tabs="tableState.schema.value.tabs"
            :active-tab="tableState.activeTab.value"
            :set-tab="tableState.setTab"
            :tab-counts="tableState.dynamic.value.tab_counts"
        />
        <TableTabsBar v-else :table="tableState" :ui="props.ui" />

        <slot v-if="slots.toolbar" name="toolbar" :table="tableState" />
        <TableToolbar
            v-else
            ref="toolbarEl"
            :table="tableState"
            :ui="props.ui"
            :sidebar-open="isSidebarOpen"
            @open-export="openExportModal"
            @open-import="openImportModal"
            @toggle-sidebar="isSidebarOpen = !isSidebarOpen"
        >
            <template v-if="slots.filters" #filters="slotProps">
                <slot name="filters" v-bind="slotProps" />
            </template>
            <template v-if="slots['toolbar-actions']" #toolbar-actions="slotProps">
                <slot name="toolbar-actions" v-bind="slotProps" />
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

        <div
            v-if="tableState.isLinkedEmpty.value"
            data-tabula-linked-empty
            class="border-b border-tabula-border bg-tabula-surface-subtle/50 px-4 py-6 text-center text-xs text-tabula-muted"
        >
            Select a record in "{{ tableState.schema.value.linked_from?.source_table }}" to view related rows.
        </div>

        <div
            v-else
            class="flex flex-col md:flex-row"
            :class="tableState.isPlaceholderData.value ? 'opacity-75 transition-opacity' : ''"
        >
            <aside
                v-if="
                    tableState.schema.value.filter_layout === 'sidebar' &&
                    isSidebarOpen &&
                    tableState.schema.value.filters.length > 0 &&
                    !slots.filters
                "
                data-tabula-filter-sidebar
                class="w-full shrink-0 border-b border-tabula-border bg-tabula-surface-subtle/40 p-4 md:w-64 md:border-b-0 md:border-e"
                :class="props.ui?.sidebar"
            >
                <TableFilters
                    :filters="tableState.schema.value.filters"
                    :values="tableState.queryState.value.filters"
                    :schema="tableState.schema.value"
                    :ui="props.ui"
                    :fetch-options="tableState.fetchFilterOptions"
                    :options-cache="tableState.filterOptionsCache.value"
                    :loading-options="tableState.loadingFilterOptions.value"
                    :options-has-more="tableState.filterOptionsHasMore.value"
                    :options-error="tableState.filterOptionsError.value"
                    @update:filter="onSidebarFilterUpdate"
                >
                    <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                </TableFilters>
            </aside>

            <div class="min-w-0 flex-1">
                <TableMobileCards
                    v-if="useMobileCards"
                    :table="tableState"
                    :components="resolvedOptions.components"
                    :ui="props.ui"
                    @row-click="(row, event) => emit('row-click', row, event)"
                >
                    <template v-if="slots['mobile-card']" #mobile-card="slotProps">
                        <slot name="mobile-card" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-detail']" #row-detail="slotProps">
                        <slot name="row-detail" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-actions']" #row-actions="slotProps">
                        <slot name="row-actions" v-bind="slotProps" />
                    </template>
                    <template v-if="slots.empty" #empty="slotProps">
                        <slot name="empty" v-bind="slotProps" />
                    </template>
                </TableMobileCards>

                <TableGrid
                    v-else
                    :table="tableState"
                    :components="resolvedOptions.components"
                    :ui="props.ui"
                    @row-click="(row, event) => emit('row-click', row, event)"
                >
                    <template v-for="slotName in getCellSlotNames()" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in getHeaderSlotNames()" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-for="slotName in getSummarySlotNames()" #[slotName]="slotProps">
                        <slot :name="slotName" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-detail']" #row-detail="slotProps">
                        <slot name="row-detail" v-bind="slotProps" />
                    </template>
                    <template v-if="slots['row-actions']" #row-actions="slotProps">
                        <slot name="row-actions" v-bind="slotProps" />
                    </template>
                    <template v-if="slots.empty" #empty="slotProps">
                        <slot name="empty" v-bind="slotProps" />
                    </template>
                </TableGrid>
            </div>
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
            :is-loading-more="tableState.isLoadingMore.value"
            :ui="props.ui"
            @first-page="tableState.firstPage()"
            @previous-page="tableState.previousPage()"
            @next-page="tableState.nextPage()"
            @load-more="tableState.loadMore()"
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
        <TableSlideOverDrawer
            v-if="hasOpenedDrawer"
            :table="tableState"
            :components="resolvedOptions.components"
            :ui="props.ui"
        >
            <template v-if="slots['row-detail']" #row-detail="slotProps">
                <slot name="row-detail" v-bind="slotProps" />
            </template>
        </TableSlideOverDrawer>
        <TableExportModal
            v-if="hasOpenedExport"
            :table="tableState"
            :open="isExportModalOpen"
            :ui="props.ui"
            @close="isExportModalOpen = false"
        />
        <TableImportModal
            v-if="hasOpenedImport"
            :table="tableState"
            :open="isImportModalOpen"
            :ui="props.ui"
            @close="isImportModalOpen = false"
        />
        <TableUndoToast :table="tableState" :ui="props.ui" />
    </section>
</template>
