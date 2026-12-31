<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, nextTick, shallowRef, useTemplateRef, watch } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { isMinimalTheme, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { isElementRtl } from '../utils/dom'
import {
    handleMenuKeydown,
    handleMenuTriggerKeydown,
    isEllipsisGroup,
} from '../utils/menuKeyboard'
import { getFilterSlotNames } from '../utils/slots'
import { SOLID_ACTION_VARIANT_CLASSES } from '../utils/styles'
import type {
    ClipboardFormat,
    DataTableUiClasses,
    FilterSlotProps,
    UseServerTableReturn,
} from '../types/components'
import type {
    ActionSchema,
    FilterSchema,
    FormulaColumnMetaSchema,
    TableDensity,
} from '../types/schema'
import type { FilterValue } from '../types/state'
import TableClipboardMenu from '@tabula/components/TableClipboardMenu.vue'

const TableColumnCustomizer = defineAsyncComponent(() => import('@tabula/components/TableColumnCustomizer.vue'))
const TableComparisonControl = defineAsyncComponent(() => import('@tabula/components/TableComparisonControl.vue'))
const TableCurrencyControl = defineAsyncComponent(() => import('@tabula/components/TableCurrencyControl.vue'))
const TableFilters = defineAsyncComponent(() => import('@tabula/components/TableFilters.vue'))
const TableGroupByControl = defineAsyncComponent(() => import('@tabula/components/TableGroupByControl.vue'))

const {
    table: tableState,
    ui,
    sidebarOpen = false,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
    sidebarOpen?: boolean | undefined
}>()

const emit = defineEmits<{
    'open-export': []
    'open-import': []
    'open-schedule': []
    'open-alerts': []
    'open-formatting': []
    'open-formula-builder': [formula: FormulaColumnMetaSchema | null]
    'toggle-sidebar': []
    'open-ai-query': []
    'open-ai-summary': []
    'open-ai-batch-edits': []
    'open-ai-formula': []
    'open-ai-investigate': []
    'open-ai-what-if': []
    'open-ai-triage': []
    'open-ai-diagnose': []
}>()

const slots = defineSlots<{
    filters?: (props: {
        table: UseServerTableReturn<TCells>
        filters: readonly FilterSchema[]
    }) => unknown
    'toolbar-actions'?: (props: {
        table: UseServerTableReturn<TCells>
        headerActions: readonly ActionSchema[]
    }) => unknown
    [key: `filter-${string}`]: ((props: FilterSlotProps) => unknown) | undefined
}>()

const plugin = useTabulaContext()
const searchInputRef = useTemplateRef<HTMLInputElement>('searchInputEl')

const searchIcon = computed(() => resolveIcon('search', plugin.icons))
const clearIcon = computed(() => resolveIcon('x', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const moreHorizontalIcon = computed(() => resolveIcon('moreHorizontal', plugin.icons))
const filterIcon = computed(() => resolveIcon('filter', plugin.icons))
const exportIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const importIcon = computed(() => resolveIcon('upload', plugin.icons))
const printIcon = computed(() => resolveIcon('printer', plugin.icons))
const commandIcon = computed(() => resolveIcon('command', plugin.icons))
const scheduleIcon = computed(() => resolveIcon('clock', plugin.icons))
const bellIcon = computed(() => resolveIcon('bell', plugin.icons))
const formattingIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const sparklesIcon = formattingIcon
const listIcon = computed(() => resolveIcon('list', plugin.icons))
const summarizeIcon = computed(() => resolveIcon('barChart', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const whatIfIcon = computed(() => resolveIcon('sliders', plugin.icons))
const triageIcon = computed(() => resolveIcon('inbox', plugin.icons))
const shieldCheckIcon = computed(() => resolveIcon('shieldCheck', plugin.icons))
const alertCircleIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const isMinimal = computed(() => isMinimalTheme(tableState.schema.value))

const showCurrencyControl = computed<boolean>(
    () =>
        tableState.schema.value.capabilities.fx_normalization === true &&
        tableState.schema.value.fx?.enabled === true,
)

const hasExportsTrigger = computed<boolean>(
    () =>
        tableState.schema.value.capabilities.exports === true &&
        tableState.schema.value.exports !== null,
)

const hasFeedsTrigger = computed<boolean>(
    () =>
        tableState.schema.value.capabilities.feeds === true &&
        tableState.schema.value.feeds != null,
)

const showExportOrFeedsTrigger = computed<boolean>(
    () => hasExportsTrigger.value || hasFeedsTrigger.value,
)

const exportOrFeedsLabel = computed<string>(() =>
    hasExportsTrigger.value
        ? translate(tableState.schema.value, plugin.t, 'exports.label')
        : translate(tableState.schema.value, plugin.t, 'feeds.tab_label'),
)

const showHygieneTrigger = computed<boolean>(
    () =>
        tableState.schema.value.capabilities.data_hygiene === true ||
        tableState.schema.value.capabilities.duplicate_detection === true,
)

const hygieneSummary = computed(() => tableState.hygiene.summary.value)
const hygieneIssuesCount = computed<number>(() => hygieneSummary.value?.issues_count ?? 0)
const hygieneDuplicatesCount = computed<number>(
    () => hygieneSummary.value?.duplicate_clusters_count ?? 0,
)
const hygieneHasErrors = computed<boolean>(() => (hygieneSummary.value?.errors_count ?? 0) > 0)
const hygieneTitle = computed<string>(() =>
    translate(tableState.schema.value, plugin.t, 'hygiene.title'),
)
const hygieneButtonAriaLabel = computed<string>(() => {
    const parts: string[] = []
    if (hygieneIssuesCount.value > 0) {
        parts.push(
            `${hygieneIssuesCount.value} ${translate(tableState.schema.value, plugin.t, 'hygiene.tab_issues')}`,
        )
    }
    if (hygieneDuplicatesCount.value > 0) {
        parts.push(
            `${hygieneDuplicatesCount.value} ${translate(tableState.schema.value, plugin.t, 'hygiene.tab_duplicates')}`,
        )
    }
    return parts.length > 0 ? `${hygieneTitle.value} (${parts.join(', ')})` : hygieneTitle.value
})

const canOpenQueryMode = computed<boolean>(() => {
    const ai = tableState.ai
    if (!ai) {
        return false
    }
    return Boolean(
        ai.canQuery.value ||
            ai.canRowDrillDown.value ||
            ai.canPinRows.value ||
            ai.canCompareRows.value ||
            ai.canExportPrefill.value ||
            ai.canSchedulePrefill.value ||
            ai.canAlertPrefill.value ||
            ai.canRouteIntents.value,
    )
})

const canOpenQueryOrActionBar = computed<boolean>(() =>
    Boolean(canOpenQueryMode.value || tableState.ai?.canProposeAction.value),
)

const showCustomizer = computed(() => {
    const caps = tableState.schema.value.capabilities
    return (
        caps.column_visibility ||
        caps.column_ordering ||
        caps.column_pinning ||
        caps.formula_columns_manage === true ||
        tableState.schema.value.column_sets.length > 0
    )
})

const openHeaderGroupKey = shallowRef<string | null>(null)
const isFilterPopoverOpen = shallowRef(false)
const filterPopoverRootRef = useTemplateRef<HTMLElement>('filterPopoverRootEl')
const filterPopoverRef = useTemplateRef<HTMLElement>('filterPopoverEl')
const filterPopoverAlign = shallowRef<'start' | 'end'>('start')
const filterPopoverShiftPx = shallowRef(0)
const isClipboardMenuOpen = shallowRef(false)

function updateFilterPopoverPosition(): void {
    const rootEl = filterPopoverRootRef.value
    if (!rootEl || typeof window === 'undefined') {
        filterPopoverAlign.value = 'start'
        filterPopoverShiftPx.value = 0
        return
    }
    const viewportWidth = window.innerWidth
    if (viewportWidth <= 0) {
        filterPopoverAlign.value = 'start'
        filterPopoverShiftPx.value = 0
        return
    }
    const rect = rootEl.getBoundingClientRect()
    const margin = 8
    const popoverWidth = Math.min(
        filterPopoverRef.value?.offsetWidth || 320,
        Math.max(0, viewportWidth - 32),
    )
    const isRtl = isElementRtl(rootEl)

    const startLeft = isRtl ? rect.right - popoverWidth : rect.left
    const startRight = startLeft + popoverWidth
    const endLeft = isRtl ? rect.left : rect.right - popoverWidth
    const endRight = endLeft + popoverWidth

    const startVisible = Math.max(
        0,
        Math.min(startRight, viewportWidth - margin) - Math.max(startLeft, margin),
    )
    const endVisible = Math.max(
        0,
        Math.min(endRight, viewportWidth - margin) - Math.max(endLeft, margin),
    )

    const nextAlign = endVisible > startVisible ? 'end' : 'start'
    const chosenLeft = nextAlign === 'end' ? endLeft : startLeft
    const chosenRight = chosenLeft + popoverWidth
    let nextShift = 0
    if (chosenRight > viewportWidth - margin) {
        nextShift = viewportWidth - margin - chosenRight
    } else if (chosenLeft < margin) {
        nextShift = margin - chosenLeft
    }
    if (chosenLeft + nextShift < margin) {
        nextShift = margin - chosenLeft
    }

    filterPopoverAlign.value = nextAlign
    filterPopoverShiftPx.value = Math.round(nextShift)
}

function toggleFilterPopover(): void {
    if (isFilterPopoverOpen.value) {
        isFilterPopoverOpen.value = false
        return
    }
    updateFilterPopoverPosition()
    isFilterPopoverOpen.value = true
}

watch(isFilterPopoverOpen, (open, _prev, onCleanup) => {
    if (!open || typeof window === 'undefined') {
        filterPopoverAlign.value = 'start'
        filterPopoverShiftPx.value = 0
        return
    }
    void nextTick(updateFilterPopoverPosition)
    window.addEventListener('resize', updateFilterPopoverPosition, { passive: true })
    onCleanup(() => {
        window.removeEventListener('resize', updateFilterPopoverPosition)
    })
})

function toggleHeaderGroup(key: string): void {
    openHeaderGroupKey.value = openHeaderGroupKey.value === key ? null : key
}

async function onHeaderActionClick(action: ActionSchema): Promise<void> {
    openHeaderGroupKey.value = null
    await tableState.triggerAction(action, 'table')
}

const hasOpenMenus = computed(
    () =>
        openHeaderGroupKey.value !== null ||
        isFilterPopoverOpen.value ||
        isClipboardMenuOpen.value,
)

useOutsideDismiss(hasOpenMenus, {
    isInside: (target) => {
        if (!(target instanceof Element)) {
            return false
        }
        if (openHeaderGroupKey.value !== null && !target.closest('[data-tabula-header-group]')) {
            return false
        }
        if (isFilterPopoverOpen.value && !target.closest('[data-tabula-filter-popover-root]')) {
            return false
        }
        if (isClipboardMenuOpen.value && !target.closest('[data-tabula-clipboard-root]')) {
            return false
        }
        return true
    },
    onDismiss: (reason, event) => {
        if (reason === 'escape') {
            openHeaderGroupKey.value = null
            isFilterPopoverOpen.value = false
            isClipboardMenuOpen.value = false
            return
        }
        const target = event.target
        if (
            openHeaderGroupKey.value !== null &&
            !(target instanceof Element && target.closest('[data-tabula-header-group]'))
        ) {
            openHeaderGroupKey.value = null
        }
        if (
            isFilterPopoverOpen.value &&
            !(target instanceof Element && target.closest('[data-tabula-filter-popover-root]'))
        ) {
            isFilterPopoverOpen.value = false
        }
        if (
            isClipboardMenuOpen.value &&
            !(target instanceof Element && target.closest('[data-tabula-clipboard-root]'))
        ) {
            isClipboardMenuOpen.value = false
        }
    },
    onActiveChange: (active) => {
        tableState.registerActiveOverlay('toolbar-menus', active)
    },
})

const searchEnabled = computed(
    () =>
        tableState.schema.value.capabilities.search &&
        tableState.schema.value.search !== null,
)

const searchPlaceholder = computed(
    () =>
        tableState.schema.value.search?.placeholder ??
        translate(tableState.schema.value, plugin.t, 'search.placeholder'),
)

const filterLayout = computed(() => tableState.schema.value.filter_layout)

const activeFilterValueCount = computed(
    () =>
        tableState.activeFilterChips.value.filter((chip) => chip.type === 'filter').length,
)

const densityOptions: readonly TableDensity[] = ['compact', 'comfortable', 'spacious']

function onSelectDensity(mode: TableDensity): void {
    tableState.setDensity(mode)
    const driver = tableState.schema.value.preference_driver
    if (driver === 'session' || driver === 'database') {
        void tableState.savePreferences()
    }
}

const isSearchComposing = shallowRef(false)
const localSearchText = shallowRef(tableState.searchInput.value)

watch(
    () => tableState.searchInput.value,
    (nextValue) => {
        if (!isSearchComposing.value) {
            localSearchText.value = nextValue
        }
    },
    { flush: 'sync' },
)

function onSearchCompositionStart(): void {
    isSearchComposing.value = true
}

function onSearchCompositionEnd(event: CompositionEvent): void {
    isSearchComposing.value = false
    const target = event.target
    if (target instanceof HTMLInputElement) {
        localSearchText.value = target.value
        tableState.setSearch(target.value)
    }
}

function onSearchInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    localSearchText.value = target.value
    const isImeEvent =
        typeof InputEvent !== 'undefined' && event instanceof InputEvent && event.isComposing
    if (isSearchComposing.value || isImeEvent) {
        return
    }
    tableState.setSearch(target.value)
}

function clearSearchInput(): void {
    isSearchComposing.value = false
    localSearchText.value = ''
    tableState.setSearch('')
    searchInputRef.value?.focus()
}

function onClearAll(): void {
    tableState.clearAllFilters()
    searchInputRef.value?.focus()
}

function onFilterUpdate(key: string, value: FilterValue): void {
    tableState.setFilter(key, value)
}

function onPrint(): void {
    if (typeof window !== 'undefined' && typeof window.print === 'function') {
        window.print()
    }
}

async function onCopyFormat(format: ClipboardFormat): Promise<void> {
    isClipboardMenuOpen.value = false
    await tableState.copyRowsToClipboard(format)
}

defineExpose({
    focusSearch: () => {
        searchInputRef.value?.focus()
    },
})
</script>

<template>
    <div
        data-tabula-toolbar
        :class="[
            isMinimal
                ? 'flex flex-col gap-1 border-b border-tabula-border/50 bg-transparent px-1 py-1'
                : 'flex flex-col gap-3 border-b border-tabula-border bg-tabula-surface px-4 py-3.5 sm:px-5',
            ui?.toolbar,
        ]"
    >
        <div
            class="flex flex-wrap items-center justify-between"
            :class="isMinimal ? 'gap-1' : 'gap-3'"
        >
            <div v-if="searchEnabled" class="relative min-w-60 flex-1 sm:max-w-sm">
                <span
                    class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-muted"
                >
                    <component :is="searchIcon" class="h-4 w-4" />
                </span>
                <input
                    ref="searchInputEl"
                    type="search"
                    :value="localSearchText"
                    :placeholder="searchPlaceholder"
                    :aria-label="searchPlaceholder"
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-9 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0 [&::-webkit-search-cancel-button]:hidden"
                    @compositionstart="onSearchCompositionStart"
                    @compositionend="onSearchCompositionEnd"
                    @input="onSearchInput"
                />
                <button
                    v-if="tableState.searchInput.value !== ''"
                    type="button"
                    :aria-label="translate(tableState.schema.value, plugin.t, 'search.clear')"
                    class="absolute inset-y-0 end-0 flex min-w-9 items-center justify-center rounded-e-md text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent"
                    @click="clearSearchInput"
                >
                    <component :is="clearIcon" class="h-3.5 w-3.5" />
                </button>
            </div>

            <div
                class="ms-auto flex flex-wrap items-center"
                :class="isMinimal ? 'gap-1' : 'gap-2'"
            >
                <span
                    v-if="tableState.isFetching.value"
                    class="inline-flex items-center gap-1.5 rounded-full bg-tabula-surface-subtle px-2.5 py-1 text-xs font-medium text-tabula-muted"
                >
                    Updating…
                </span>

                <div
                    v-if="
                        filterLayout === 'popover' &&
                        tableState.schema.value.filters.length > 0 &&
                        !slots.filters
                    "
                    ref="filterPopoverRootEl"
                    data-tabula-filter-popover-root
                    class="relative inline-block"
                >
                    <button
                        type="button"
                        data-tabula-filters-popover-trigger
                        aria-haspopup="true"
                        :aria-expanded="isFilterPopoverOpen"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click.stop="toggleFilterPopover"
                    >
                        <component :is="filterIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'filters.label') }}</span>
                        <span
                            v-if="activeFilterValueCount > 0"
                            class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-tabula-accent/15 px-1 text-[10px] font-bold text-tabula-accent"
                        >
                            {{ activeFilterValueCount }}
                        </span>
                    </button>

                    <div
                        v-if="isFilterPopoverOpen"
                        ref="filterPopoverEl"
                        data-tabula-filters-popover
                        role="dialog"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'filters.label')"
                        class="absolute z-40 mt-1.5 w-80 max-w-[calc(100vw-2rem)] rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-xl"
                        :class="filterPopoverAlign === 'end' ? 'end-0' : 'start-0'"
                        :style="
                            filterPopoverShiftPx !== 0
                                ? { transform: `translateX(${filterPopoverShiftPx}px)` }
                                : undefined
                        "
                    >
                        <TableFilters
                            :filters="tableState.schema.value.filters"
                            :values="tableState.queryState.value.filters"
                            :schema="tableState.schema.value"
                            :ui="ui"
                            :fetch-options="tableState.fetchFilterOptions"
                            :options-cache="tableState.filterOptionsCache.value"
                            :loading-options="tableState.loadingFilterOptions.value"
                            :options-has-more="tableState.filterOptionsHasMore.value"
                            :options-error="tableState.filterOptionsError.value"
                            @update:filter="onFilterUpdate"
                        >
                            <template v-for="slotName in getFilterSlotNames(slots)" #[slotName]="slotProps">
                                <slot :name="slotName" v-bind="slotProps" />
                            </template>
                        </TableFilters>
                    </div>
                </div>

                <button
                    v-else-if="
                        filterLayout === 'sidebar' &&
                        tableState.schema.value.filters.length > 0 &&
                        !slots.filters
                    "
                    type="button"
                    data-tabula-filters-sidebar-trigger
                    :aria-expanded="sidebarOpen"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('toggle-sidebar')"
                >
                    <component :is="filterIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'filters.label') }}</span>
                    <span
                        v-if="activeFilterValueCount > 0"
                        class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-tabula-accent/15 px-1 text-[10px] font-bold text-tabula-accent"
                    >
                        {{ activeFilterValueCount }}
                    </span>
                </button>

                <TableComparisonControl
                    v-if="tableState.canComparePeriods.value"
                    :table="tableState"
                    :ui="ui"
                />

                <TableColumnCustomizer
                    v-if="showCustomizer"
                    :table="tableState"
                    :ui="ui"
                    @open-formula-builder="emit('open-formula-builder', $event)"
                />

                <button
                    v-if="tableState.schema.value.capabilities.conditional_formatting"
                    type="button"
                    data-tabula-formatting-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-formatting')"
                >
                    <component :is="formattingIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'formatting.trigger_label') }}</span>
                    <span
                        v-if="tableState.effectiveFormattingRules.value.length > 0"
                        class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-tabula-accent/15 px-1 text-[10px] font-bold text-tabula-accent"
                    >
                        {{ tableState.effectiveFormattingRules.value.length }}
                    </span>
                </button>

                <div
                    v-if="tableState.schema.value.view_modes.length > 1"
                    data-tabula-view-switcher
                    role="group"
                    aria-label="View mode"
                    class="inline-flex rounded-md border border-tabula-border bg-tabula-surface-subtle p-0.5"
                >
                    <button
                        v-for="mode in tableState.schema.value.view_modes"
                        :key="mode.key"
                        type="button"
                        :data-tabula-view-mode="mode.key"
                        :aria-pressed="tableState.viewMode.value === mode.key"
                        class="inline-flex min-h-8 items-center gap-1 rounded px-2 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            tableState.viewMode.value === mode.key
                                ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                                : 'text-tabula-muted hover:text-tabula-text'
                        "
                        @click="tableState.setViewMode(mode.key)"
                    >
                        <component
                            :is="resolveIcon(mode.icon, plugin.icons)"
                            v-if="mode.icon"
                            class="h-3.5 w-3.5"
                        />
                        <span>{{ mode.label }}</span>
                    </button>
                </div>

                <TableGroupByControl
                    v-if="tableState.schema.value.group_by_options.length > 0"
                    :table="tableState"
                    :ui="ui"
                />

                <TableCurrencyControl
                    v-if="showCurrencyControl"
                    :table="tableState"
                    :ui="ui"
                />

                <button
                    v-if="tableState.schema.value.capabilities.batch_cell_editing === true"
                    type="button"
                    data-tabula-batch-toggle
                    :aria-pressed="tableState.isBatchEditMode.value"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border px-3 py-1.5 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        tableState.isBatchEditMode.value
                            ? 'border-amber-400 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200'
                            : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                    "
                    @click="tableState.toggleBatchEditMode()"
                >
                    <span
                        v-if="tableState.isBatchEditMode.value"
                        class="h-2 w-2 shrink-0 rounded-full bg-amber-500 dark:bg-amber-400"
                        aria-hidden="true"
                    />
                    <span>
                        {{ translate(tableState.schema.value, plugin.t, 'batch.edit_mode') }}<template v-if="tableState.isBatchEditMode.value"> (active)</template>
                    </span>
                </button>

                <TableClipboardMenu
                    v-if="tableState.schema.value.capabilities.clipboard_copy"
                    v-model:open="isClipboardMenuOpen"
                    :schema="tableState.schema.value"
                    variant="toolbar"
                    @select="onCopyFormat"
                />

                <button
                    v-if="canOpenQueryOrActionBar"
                    type="button"
                    data-tabula-ai-query-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-query')"
                >
                    <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>
                        {{
                            canOpenQueryMode
                                ? translate(tableState.schema.value, plugin.t, 'ai.ask_label')
                                : translate(tableState.schema.value, plugin.t, 'ai.actions.title')
                        }}
                    </span>
                </button>

                <button
                    v-else-if="tableState.ai?.canInvestigateOutliers.value"
                    type="button"
                    data-tabula-ai-investigate-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-investigate')"
                >
                    <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>
                        {{
                            translate(
                                tableState.schema.value,
                                plugin.t,
                                'ai.investigate_outliers_label',
                            )
                        }}
                    </span>
                </button>

                <button
                    v-if="!tableState.ai?.canOpenAssistant.value && tableState.ai?.canAuthorFormula.value"
                    type="button"
                    data-tabula-ai-formula-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-formula')"
                >
                    <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.mode_formula') }}</span>
                </button>

                <button
                    v-if="!(tableState.ai?.canOpenAssistant?.value ?? tableState.ai?.canQuery.value) && tableState.ai?.canDiagnose.value"
                    type="button"
                    data-tabula-ai-diagnose-open
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-diagnose')"
                >
                    <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.diagnose_open') }}</span>
                </button>

                <button
                    v-if="!(tableState.ai?.canOpenAssistant?.value ?? tableState.ai?.canQuery.value) && tableState.ai?.canPromptLibrary.value"
                    type="button"
                    data-tabula-ai-prompts-toolbar-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-query')"
                >
                    <component :is="listIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.prompts_label') }}</span>
                </button>

                <button
                    v-if="tableState.ai?.canSummarize.value"
                    type="button"
                    data-tabula-ai-summarize-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-summary')"
                >
                    <component :is="summarizeIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.summarize_label') }}</span>
                </button>

                <button
                    v-if="tableState.ai?.canBatchEdit.value"
                    type="button"
                    data-tabula-ai-batch-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-batch-edits')"
                >
                    <component :is="pencilIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.mode_batch_edits') }}</span>
                </button>

                <button
                    v-if="tableState.ai?.canWhatIfSimulation.value"
                    type="button"
                    data-tabula-ai-what-if-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-what-if')"
                >
                    <component :is="whatIfIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.what_if_label') }}</span>
                </button>

                <button
                    v-if="tableState.ai?.canTriageApprovals.value"
                    type="button"
                    data-tabula-ai-triage-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-ai-triage')"
                >
                    <component :is="triageIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'ai.triage_label') }}</span>
                </button>

                <button
                    v-if="tableState.schema.value.command_palette"
                    type="button"
                    data-tabula-command-palette-trigger
                    aria-label="Open command palette"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="tableState.openCommandPalette()"
                >
                    <component :is="commandIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span dir="ltr" class="hidden sm:inline">⌘K</span>
                </button>

                <div
                    v-if="tableState.schema.value.capabilities.density_toggle"
                    role="group"
                    aria-label="Table density"
                    class="inline-flex rounded-md border border-tabula-border bg-tabula-surface-subtle p-0.5"
                >
                    <button
                        v-for="mode in densityOptions"
                        :key="mode"
                        type="button"
                        :aria-pressed="tableState.density.value === mode"
                        class="min-h-8 rounded px-2 text-xs font-medium capitalize transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            tableState.density.value === mode
                                ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                                : 'text-tabula-muted hover:text-tabula-text'
                        "
                        @click="onSelectDensity(mode)"
                    >
                        {{ mode }}
                    </button>
                </div>

                <button
                    v-if="showExportOrFeedsTrigger"
                    type="button"
                    data-tabula-export-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-export')"
                >
                    <component :is="exportIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ exportOrFeedsLabel }}</span>
                </button>

                <button
                    v-if="tableState.schema.value.capabilities.imports && tableState.schema.value.imports"
                    type="button"
                    data-tabula-import-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-import')"
                >
                    <component :is="importIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'imports.label') }}</span>
                </button>

                <button
                    v-if="tableState.schema.value.capabilities.scheduled_reports === true"
                    type="button"
                    data-tabula-schedule-btn
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-schedule')"
                >
                    <component :is="scheduleIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'scheduled_reports.label') }}</span>
                </button>

                <button
                    v-if="tableState.schema.value.capabilities.table_alerts === true"
                    type="button"
                    data-tabula-alerts-btn
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-alerts')"
                >
                    <component :is="bellIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'alerts.label') }}</span>
                </button>

                <button
                    v-if="showHygieneTrigger"
                    type="button"
                    data-tabula-hygiene-trigger
                    :aria-label="hygieneButtonAriaLabel"
                    :title="hygieneButtonAriaLabel"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="ui?.hygieneBadge"
                    @click="tableState.hygiene.openDrawer()"
                >
                    <component
                        :is="hygieneHasErrors ? alertCircleIcon : shieldCheckIcon"
                        class="h-3.5 w-3.5 shrink-0"
                        :class="
                            hygieneHasErrors
                                ? 'text-rose-600 dark:text-rose-400'
                                : hygieneIssuesCount > 0
                                  ? 'text-amber-600 dark:text-amber-400'
                                  : 'text-tabula-muted'
                        "
                        aria-hidden="true"
                    />
                    <span>{{ hygieneTitle }}</span>
                    <span
                        v-if="hygieneIssuesCount > 0"
                        data-tabula-hygiene-issues-count
                        class="inline-flex h-4 min-w-4 items-center justify-center rounded-full px-1.5 text-[10px] font-bold"
                        :class="
                            hygieneHasErrors
                                ? 'bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-200'
                                : 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-200'
                        "
                    >
                        {{ hygieneIssuesCount }} {{ hygieneIssuesCount === 1 ? 'issue' : 'issues' }}
                    </span>
                    <span
                        v-if="hygieneDuplicatesCount > 0"
                        data-tabula-hygiene-duplicates-count
                        class="inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-tabula-accent/15 px-1.5 text-[10px] font-bold text-tabula-accent"
                    >
                        {{ hygieneDuplicatesCount }} {{ hygieneDuplicatesCount === 1 ? 'duplicate' : 'duplicates' }}
                    </span>
                </button>

                <button
                    v-if="tableState.schema.value.capabilities.printable"
                    type="button"
                    data-tabula-print-btn
                    aria-label="Print table"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onPrint"
                >
                    <component :is="printIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>Print</span>
                </button>

                <slot
                    name="toolbar-actions"
                    :table="tableState"
                    :header-actions="tableState.schema.value.header_actions"
                />

                <button
                    v-if="tableState.hasActiveFilters.value"
                    type="button"
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClearAll"
                >
                    {{ translate(tableState.schema.value, plugin.t, 'empty.clear_filters') }}
                </button>

                <template v-for="action in tableState.schema.value.header_actions" :key="action.key">
                    <div
                        v-if="action.type === 'group'"
                        data-tabula-header-group
                        class="relative inline-block"
                    >
                        <button
                            v-if="isEllipsisGroup(action)"
                            type="button"
                            data-tabula-action-menu
                            aria-haspopup="menu"
                            :aria-expanded="openHeaderGroupKey === action.key"
                            :aria-label="action.label"
                            :data-tabula-action="action.key"
                            class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border px-2 py-1 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                            :class="SOLID_ACTION_VARIANT_CLASSES[action.variant]"
                            @click.stop="toggleHeaderGroup(action.key)"
                            @keydown="
                                handleMenuTriggerKeydown($event, {
                                    isOpen: openHeaderGroupKey === action.key,
                                    open: () => (openHeaderGroupKey = action.key),
                                    close: () => (openHeaderGroupKey = null),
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
                            aria-haspopup="menu"
                            :aria-expanded="openHeaderGroupKey === action.key"
                            :data-tabula-action="action.key"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-md border px-3 py-1.5 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                            :class="SOLID_ACTION_VARIANT_CLASSES[action.variant]"
                            @click.stop="toggleHeaderGroup(action.key)"
                            @keydown="
                                handleMenuTriggerKeydown($event, {
                                    isOpen: openHeaderGroupKey === action.key,
                                    open: () => (openHeaderGroupKey = action.key),
                                    close: () => (openHeaderGroupKey = null),
                                    waitForRender: nextTick,
                                })
                            "
                        >
                            <component
                                :is="resolveIcon(action.icon, plugin.icons)"
                                v-if="action.icon"
                                class="h-3.5 w-3.5 shrink-0"
                            />
                            <span>{{ action.label }}</span>
                            <component :is="chevronDownIcon" class="h-3.5 w-3.5 shrink-0" />
                        </button>

                        <div
                            v-if="openHeaderGroupKey === action.key"
                            role="menu"
                            class="absolute end-0 z-30 mt-1 min-w-44 rounded-md border border-tabula-border bg-tabula-surface py-1 shadow-lg"
                            @keydown="handleMenuKeydown($event, () => (openHeaderGroupKey = null))"
                        >
                            <button
                                v-for="child in action.actions"
                                :key="child.key"
                                type="button"
                                role="menuitem"
                                :data-tabula-action="child.key"
                                class="flex w-full items-center gap-2 px-3 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onHeaderActionClick(child)"
                            >
                                <component
                                    :is="resolveIcon(child.icon, plugin.icons)"
                                    v-if="child.icon"
                                    class="h-3.5 w-3.5 shrink-0 text-tabula-muted"
                                />
                                <span>{{ child.label }}</span>
                            </button>
                        </div>
                    </div>

                    <button
                        v-else
                        type="button"
                        :data-tabula-action="action.key"
                        :aria-label="action.icon_only ? action.label : undefined"
                        :title="action.icon_only ? action.label : undefined"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border px-3 py-1.5 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                        :class="SOLID_ACTION_VARIANT_CLASSES[action.variant]"
                        @click="onHeaderActionClick(action)"
                    >
                        <component
                            :is="resolveIcon(action.icon ?? 'moreHorizontal', plugin.icons)"
                            v-if="action.icon || action.icon_only"
                            class="h-3.5 w-3.5 shrink-0"
                        />
                        <span :class="action.icon_only ? 'sr-only' : ''">{{ action.label }}</span>
                    </button>
                </template>
            </div>
        </div>

        <div
            v-if="(tableState.schema.value.filter_presets?.length ?? 0) > 0"
            data-tabula-filter-presets
            role="group"
            aria-label="Filter presets"
            class="flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="preset in tableState.schema.value.filter_presets ?? []"
                :key="preset.key"
                type="button"
                :data-tabula-filter-preset="preset.key"
                :aria-pressed="tableState.activeFilterPresets.value.includes(preset.key)"
                class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    tableState.activeFilterPresets.value.includes(preset.key)
                        ? 'border-tabula-accent bg-tabula-accent/15 text-tabula-accent'
                        : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text'
                "
                @click="tableState.toggleFilterPreset(preset.key)"
            >
                {{ preset.label }}
            </button>
        </div>

        <slot
            v-if="slots.filters"
            name="filters"
            :table="tableState"
            :filters="tableState.schema.value.filters"
        />
        <TableFilters
            v-else-if="filterLayout === 'toolbar' && tableState.schema.value.filters.length > 0"
            :filters="tableState.schema.value.filters"
            :values="tableState.queryState.value.filters"
            :schema="tableState.schema.value"
            :ui="ui"
            :fetch-options="tableState.fetchFilterOptions"
            :options-cache="tableState.filterOptionsCache.value"
            :loading-options="tableState.loadingFilterOptions.value"
            :options-has-more="tableState.filterOptionsHasMore.value"
            :options-error="tableState.filterOptionsError.value"
            @update:filter="onFilterUpdate"
        >
            <template v-for="slotName in getFilterSlotNames(slots)" #[slotName]="slotProps">
                <slot :name="slotName" v-bind="slotProps" />
            </template>
        </TableFilters>
    </div>
</template>
