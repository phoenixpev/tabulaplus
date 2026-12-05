<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, useTemplateRef } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    DataTableUiClasses,
    FilterSlotProps,
    UseServerTableReturn,
} from '../types/components'
import type { FilterSchema, TableDensity } from '../types/schema'
import type { FilterValue } from '../types/state'
import TableFilters from '@tabula/components/TableFilters.vue'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const slots = defineSlots<{
    filters?: (props: {
        table: UseServerTableReturn<TCells>
        filters: readonly FilterSchema[]
    }) => unknown
    [key: `filter-${string}`]: ((props: FilterSlotProps) => unknown) | undefined
}>()

const plugin = useTabulaContext()
const searchInputRef = useTemplateRef<HTMLInputElement>('searchInputEl')

const searchIcon = computed(() => resolveIcon('search', plugin.icons))
const clearIcon = computed(() => resolveIcon('x', plugin.icons))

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

const densityOptions: readonly TableDensity[] = ['compact', 'comfortable', 'spacious']

function isFilterSlotName(name: string): name is `filter-${string}` {
    return name.startsWith('filter-')
}

function getFilterSlotNames(): Array<`filter-${string}`> {
    return Object.keys(slots).filter(isFilterSlotName)
}

function onSearchInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    tableState.setSearch(target.value)
}

function clearSearchInput(): void {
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
</script>

<template>
    <div
        data-tabula-toolbar
        class="flex flex-col gap-3 border-b border-tabula-border bg-tabula-surface px-4 py-3.5 sm:px-5"
        :class="ui?.toolbar"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div v-if="searchEnabled" class="relative min-w-60 flex-1 sm:max-w-sm">
                <span
                    class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-muted"
                >
                    <component :is="searchIcon" class="h-4 w-4" />
                </span>
                <input
                    ref="searchInputEl"
                    type="search"
                    :value="tableState.searchInput.value"
                    :placeholder="searchPlaceholder"
                    :aria-label="searchPlaceholder"
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-9 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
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

            <div class="ms-auto flex flex-wrap items-center gap-2">
                <span
                    v-if="tableState.isFetching.value"
                    class="inline-flex items-center gap-1.5 rounded-full bg-tabula-surface-subtle px-2.5 py-1 text-xs font-medium text-tabula-muted"
                >
                    Updating…
                </span>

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
                        @click="tableState.setDensity(mode)"
                    >
                        {{ mode }}
                    </button>
                </div>

                <button
                    v-if="tableState.hasActiveFilters.value"
                    type="button"
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle"
                    @click="onClearAll"
                >
                    {{ translate(tableState.schema.value, plugin.t, 'empty.clear_filters') }}
                </button>
            </div>
        </div>

        <slot
            v-if="slots.filters"
            name="filters"
            :table="tableState"
            :filters="tableState.schema.value.filters"
        />
        <TableFilters
            v-else-if="tableState.schema.value.filters.length > 0"
            :filters="tableState.schema.value.filters"
            :values="tableState.queryState.value.filters"
            :schema="tableState.schema.value"
            :ui="ui"
            @update:filter="onFilterUpdate"
        >
            <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
                <slot :name="slotName" v-bind="slotProps" />
            </template>
        </TableFilters>
    </div>
</template>
