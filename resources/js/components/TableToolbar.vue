<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, nextTick, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { isMinimalTheme, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    ClipboardFormat,
    DataTableUiClasses,
    FilterSlotProps,
    UseServerTableReturn,
} from '../types/components'
import type {
    ActionSchema,
    ActionVariant,
    FilterSchema,
    GroupActionSchema,
    TableDensity,
} from '../types/schema'
import type { FilterValue } from '../types/state'
const TableColumnCustomizer = defineAsyncComponent(() => import('@tabula/components/TableColumnCustomizer.vue'))
const TableFilters = defineAsyncComponent(() => import('@tabula/components/TableFilters.vue'))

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
    'toggle-sidebar': []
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
const copyIcon = computed(() => resolveIcon('copy', plugin.icons))

const isMinimal = computed(() => isMinimalTheme(tableState.schema.value))

const showCustomizer = computed(() => {
    const caps = tableState.schema.value.capabilities
    return (
        caps.column_visibility ||
        caps.column_ordering ||
        caps.column_pinning ||
        tableState.schema.value.column_sets.length > 0
    )
})

const openHeaderGroupKey = shallowRef<string | null>(null)
const isFilterPopoverOpen = shallowRef(false)
const isClipboardMenuOpen = shallowRef(false)

const ACTION_VARIANT_CLASSES: Record<ActionVariant, string> = {
    default:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    secondary:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    primary:
        'border-transparent bg-tabula-accent text-white hover:opacity-90',
    danger:
        'border-transparent bg-tabula-danger text-white hover:opacity-90',
}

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

function toggleHeaderGroup(key: string): void {
    openHeaderGroupKey.value = openHeaderGroupKey.value === key ? null : key
}

async function onHeaderActionClick(action: ActionSchema): Promise<void> {
    openHeaderGroupKey.value = null
    await tableState.triggerAction(action, 'table')
}

function handleDocumentClick(event: MouseEvent): void {
    const target = event.target
    if (openHeaderGroupKey.value !== null) {
        if (!(target instanceof Element && target.closest('[data-tabula-header-group]'))) {
            openHeaderGroupKey.value = null
        }
    }
    if (isFilterPopoverOpen.value) {
        if (!(target instanceof Element && target.closest('[data-tabula-filter-popover-root]'))) {
            isFilterPopoverOpen.value = false
        }
    }
    if (isClipboardMenuOpen.value) {
        if (!(target instanceof Element && target.closest('[data-tabula-clipboard-root]'))) {
            isClipboardMenuOpen.value = false
        }
    }
}

function handleDocumentKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        openHeaderGroupKey.value = null
        isFilterPopoverOpen.value = false
        isClipboardMenuOpen.value = false
    }
}

const hasOpenMenus = computed(
    () =>
        openHeaderGroupKey.value !== null ||
        isFilterPopoverOpen.value ||
        isClipboardMenuOpen.value,
)

watch(hasOpenMenus, (active) => {
    tableState.registerActiveOverlay('toolbar-menus', active)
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
})

onScopeDispose(() => {
    tableState.registerActiveOverlay('toolbar-menus', false)
    if (typeof document !== 'undefined') {
        document.removeEventListener('click', handleDocumentClick)
        document.removeEventListener('keydown', handleDocumentKeydown)
    }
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

function isFilterSlotName(name: string): name is `filter-${string}` {
    return name.startsWith('filter-') && name !== 'filter-chips'
}

function onSelectDensity(mode: TableDensity): void {
    tableState.setDensity(mode)
    const driver = tableState.schema.value.preference_driver
    if (driver === 'session' || driver === 'database') {
        void tableState.savePreferences()
    }
}

function getFilterSlotNames(): Array<`filter-${string}`> {
    return Object.keys(slots).filter(isFilterSlotName)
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

function onGroupByChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    tableState.setGroupBy(target.value === '' ? null : target.value)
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
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-9 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    @compositionstart="onSearchCompositionStart"
                    @compositionend="onSearchCompositionEnd"
                    @input="onSearchInput"
                />
                <button
                    v-if="tableState.searchInput.value !== ''"
                    type="button"
                    :aria-label="translate(tableState.schema.value, plugin.t, 'search.clear')"
                    class="absolute inset-y-0 end-0 flex min-w-9 items-center justify-center text-tabula-muted hover:text-tabula-text"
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
                    data-tabula-filter-popover-root
                    class="relative inline-block"
                >
                    <button
                        type="button"
                        data-tabula-filters-popover-trigger
                        aria-haspopup="true"
                        :aria-expanded="isFilterPopoverOpen"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click.stop="isFilterPopoverOpen = !isFilterPopoverOpen"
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
                        data-tabula-filters-popover
                        role="dialog"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'filters.label')"
                        class="absolute end-0 z-40 mt-1.5 w-80 max-w-[92vw] rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-xl"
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
                            <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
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

                <TableColumnCustomizer v-if="showCustomizer" :table="tableState" :ui="ui" />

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
                        class="inline-flex min-h-8 items-center gap-1 rounded px-2 text-xs font-medium transition-colors"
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

                <label
                    v-if="tableState.schema.value.group_by_options.length > 0"
                    class="inline-flex items-center gap-1.5 text-xs text-tabula-muted"
                >
                    <span class="sr-only">{{ translate(tableState.schema.value, plugin.t, 'group_by.label') }}</span>
                    <select
                        data-tabula-group-by
                        :aria-label="translate(tableState.schema.value, plugin.t, 'group_by.label')"
                        :value="tableState.groupBy.value ?? ''"
                        class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs font-medium text-tabula-text shadow-2xs"
                        @change="onGroupByChange"
                    >
                        <option value="">
                            {{ translate(tableState.schema.value, plugin.t, 'group_by.none') }}
                        </option>
                        <option
                            v-for="opt in tableState.schema.value.group_by_options"
                            :key="opt.key"
                            :value="opt.key"
                        >
                            {{ opt.label }}
                        </option>
                    </select>
                </label>

                <button
                    v-if="tableState.schema.value.capabilities.batch_cell_editing"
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
                    <span>{{ translate(tableState.schema.value, plugin.t, 'batch.edit_mode') }}</span>
                </button>

                <div
                    v-if="tableState.schema.value.capabilities.clipboard_copy"
                    data-tabula-clipboard-root
                    class="relative inline-block"
                >
                    <button
                        type="button"
                        data-tabula-clipboard-trigger
                        aria-haspopup="menu"
                        :aria-expanded="isClipboardMenuOpen"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click.stop="isClipboardMenuOpen = !isClipboardMenuOpen"
                        @keydown="
                            handleMenuTriggerKeydown(
                                $event,
                                isClipboardMenuOpen,
                                () => (isClipboardMenuOpen = true),
                                () => (isClipboardMenuOpen = false),
                            )
                        "
                    >
                        <component :is="copyIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'clipboard.copy') }}</span>
                    </button>

                    <div
                        v-if="isClipboardMenuOpen"
                        role="menu"
                        class="absolute end-0 z-30 mt-1 min-w-40 rounded-md border border-tabula-border bg-tabula-surface py-1 shadow-lg"
                        @keydown="handleMenuKeydown($event, () => (isClipboardMenuOpen = false))"
                    >
                        <button
                            v-for="fmt in (['tsv', 'markdown', 'json'] as const)"
                            :key="fmt"
                            type="button"
                            role="menuitem"
                            :data-tabula-copy-format="fmt"
                            class="flex w-full items-center px-3 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle"
                            @click="onCopyFormat(fmt)"
                        >
                            {{ translate(tableState.schema.value, plugin.t, `clipboard.${fmt}`) }}
                        </button>
                    </div>
                </div>

                <button
                    v-if="tableState.schema.value.command_palette"
                    type="button"
                    data-tabula-command-palette-trigger
                    aria-label="Open command palette"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="tableState.openCommandPalette()"
                >
                    <component :is="commandIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span class="hidden sm:inline">⌘K</span>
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
                        class="min-h-8 rounded px-2 text-xs font-medium capitalize transition-colors"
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
                    v-if="tableState.schema.value.capabilities.exports && tableState.schema.value.exports !== null"
                    type="button"
                    data-tabula-export-trigger
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-export')"
                >
                    <component :is="exportIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'exports.label') }}</span>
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
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle"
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
                            :class="ACTION_VARIANT_CLASSES[action.variant]"
                            @click.stop="toggleHeaderGroup(action.key)"
                            @keydown="
                                handleMenuTriggerKeydown(
                                    $event,
                                    openHeaderGroupKey === action.key,
                                    () => (openHeaderGroupKey = action.key),
                                    () => (openHeaderGroupKey = null),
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
                            aria-haspopup="menu"
                            :aria-expanded="openHeaderGroupKey === action.key"
                            :data-tabula-action="action.key"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-md border px-3 py-1.5 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                            :class="ACTION_VARIANT_CLASSES[action.variant]"
                            @click.stop="toggleHeaderGroup(action.key)"
                            @keydown="
                                handleMenuTriggerKeydown(
                                    $event,
                                    openHeaderGroupKey === action.key,
                                    () => (openHeaderGroupKey = action.key),
                                    () => (openHeaderGroupKey = null),
                                )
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
                        :class="ACTION_VARIANT_CLASSES[action.variant]"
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
                class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 text-xs font-medium transition-colors"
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
            <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
                <slot :name="slotName" v-bind="slotProps" />
            </template>
        </TableFilters>
    </div>
</template>
