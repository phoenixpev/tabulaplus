<script setup lang="ts">
import { computed, defineAsyncComponent, onScopeDispose, ref, shallowRef, useTemplateRef, watch } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { isMinimalTheme, translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, FilterSlotProps } from '../types/components'
import type { FilterOption, FilterSchema, TableDensity, TableSchema } from '../types/schema'
import type {
    DatePreset,
    DateRangeFilterValue,
    FilterValue,
    HasRelationFilterValue,
    NumberRangeFilterValue,
} from '../types/state'
import type { FilterOptionsResponse } from '../types/wire'

const DATE_PRESETS: readonly DatePreset[] = [
    'today',
    'yesterday',
    'last_7_days',
    'last_30_days',
    'this_month',
    'last_month',
    'this_quarter',
    'year_to_date',
]

const props = defineProps<{
    filters: readonly FilterSchema[]
    values: Record<string, FilterValue>
    schema: TableSchema
    ui?: DataTableUiClasses | undefined
    compact?: boolean | undefined
    density?: TableDensity | undefined
    fetchOptions?:
        | ((
              filterKey: string,
              params?: { q?: string | undefined; page?: number | undefined },
          ) => Promise<FilterOptionsResponse>)
        | undefined
    optionsCache?: Record<string, readonly FilterOption[]> | undefined
    loadingOptions?: ReadonlySet<string> | undefined
    optionsHasMore?: Record<string, boolean> | undefined
    optionsError?: Record<string, string> | undefined
}>()

const emit = defineEmits<{
    'update:filter': [key: string, value: FilterValue]
}>()

const slots = defineSlots<{
    [key: `filter-${string}`]: ((props: FilterSlotProps) => unknown) | undefined
}>()

const plugin = useTabulaContext()
const TableQueryBuilder = defineAsyncComponent(() => import('./TableQueryBuilder.vue'))

const filterRootRef = useTemplateRef<HTMLElement>('filterRootEl')
const searchQueries = ref<Record<string, string>>({})
const openAsyncKey = shallowRef<string | null>(null)
const activeOptionIndex = shallowRef(-1)
const asyncPageNumbers = ref<Record<string, number>>({})
const asyncTimers = new Map<string, ReturnType<typeof setTimeout>>()

useOutsideDismiss(
    () => openAsyncKey.value !== null,
    {
        isInside: (target) => {
            if (!(target instanceof Node) || !filterRootRef.value?.contains(target)) {
                return false
            }
            return (
                target instanceof Element &&
                target.closest(`[data-tabula-filter="${openAsyncKey.value ?? ''}"]`) !== null
            )
        },
        onDismiss: () => {
            openAsyncKey.value = null
            activeOptionIndex.value = -1
        },
    },
)

onScopeDispose(() => {
    for (const timer of asyncTimers.values()) {
        clearTimeout(timer)
    }
    asyncTimers.clear()
})

watch(
    () =>
        props.filters
            .filter((filter) => Boolean(filter.depends_on))
            .map((filter) => `${filter.key}:${JSON.stringify(props.values[filter.depends_on ?? ''] ?? null)}`)
            .join('|'),
    () => {
        for (const filter of props.filters) {
            if (!filter.depends_on || !filter.async || !props.fetchOptions) {
                continue
            }
            if (openAsyncKey.value === filter.key) {
                void loadAsyncOptions(filter.key, searchQueries.value[filter.key] ?? '', 1)
            }
        }
    },
)

function getFilterSlot(key: string) {
    return slots[`filter-${key}`]
}

function makeSetValue(key: string): (value: FilterValue) => void {
    return (value: FilterValue) => {
        emit('update:filter', key, value)
    }
}

function getFilterValue(key: string): FilterValue {
    return props.values[key] ?? null
}

function isDisabled(filter: FilterSchema): boolean {
    if (!filter.disabled_when_parent_empty || !filter.depends_on) {
        return false
    }
    const parentVal = props.values[filter.depends_on]
    return (
        parentVal === null ||
        parentVal === undefined ||
        parentVal === '' ||
        (Array.isArray(parentVal) && parentVal.length === 0)
    )
}

function getStringValue(key: string): string {
    const val = props.values[key]
    if (typeof val === 'string' || typeof val === 'number') {
        return String(val)
    }
    return ''
}

function getBooleanValue(key: string): string {
    const val = props.values[key]
    if (val === true || val === '1' || val === 'true') {
        return '1'
    }
    if (val === false || val === '0' || val === 'false') {
        return '0'
    }
    return ''
}

function getMultiSelectValues(key: string): string[] {
    const val = props.values[key]
    if (Array.isArray(val)) {
        return val.map((item) => String(item))
    }
    return []
}

function toggleMultiSelectOption(key: string, optionValue: string): void {
    const current = getMultiSelectValues(key)
    const exists = current.includes(optionValue)
    const next = exists
        ? current.filter((item) => item !== optionValue)
        : [...current, optionValue]
    emit('update:filter', key, next.length > 0 ? next : null)
}

function isSearchableCombobox(filter: FilterSchema): boolean {
    return (
        (filter.type === 'select' || filter.type === 'multi_select') &&
        (filter.async === true || filter.searchable === true)
    )
}

function resolvedOptionsForFilter(filter: FilterSchema): readonly FilterOption[] {
    const baseOptions =
        filter.async === true
            ? (props.optionsCache?.[filter.key] ?? filter.options ?? [])
            : (filter.options ?? [])

    const q = (searchQueries.value[filter.key] ?? '').trim().toLowerCase()
    if (!filter.async && q !== '') {
        return baseOptions.filter(
            (opt) =>
                opt.label.toLowerCase().includes(q) ||
                opt.value.toLowerCase().includes(q),
        )
    }

    return baseOptions
}

async function loadAsyncOptions(filterKey: string, q: string, page: number): Promise<void> {
    if (!props.fetchOptions) {
        return
    }
    asyncPageNumbers.value = { ...asyncPageNumbers.value, [filterKey]: page }
    await props.fetchOptions(filterKey, { q, page })
}

function getComboboxInputId(filterKey: string): string {
    return `tabula-filter-${props.schema.name}-${filterKey}`
}

function getComboboxListboxId(filterKey: string): string {
    return `tabula-filter-listbox-${props.schema.name}-${filterKey}`
}

function getComboboxOptionId(filterKey: string, index: number): string {
    return `tabula-filter-option-${props.schema.name}-${filterKey}-${index}`
}

function getActiveOptionId(filter: FilterSchema): string | undefined {
    if (openAsyncKey.value !== filter.key || isDisabled(filter)) {
        return undefined
    }
    const options = resolvedOptionsForFilter(filter)
    const idx = activeOptionIndex.value
    if (idx < 0 || idx >= options.length) {
        return undefined
    }
    return getComboboxOptionId(filter.key, idx)
}

function scrollActiveOptionIntoView(filterKey: string, index: number): void {
    if (typeof document === 'undefined' || index < 0) {
        return
    }
    const el = document.getElementById(getComboboxOptionId(filterKey, index))
    el?.scrollIntoView?.({ block: 'nearest' })
}

function closeCombobox(filterKey?: string, restoreFocus = false): void {
    openAsyncKey.value = null
    activeOptionIndex.value = -1
    if (restoreFocus && filterKey && typeof document !== 'undefined') {
        document.getElementById(getComboboxInputId(filterKey))?.focus()
    }
}

function openCombobox(filter: FilterSchema): void {
    if (isDisabled(filter)) {
        return
    }
    if (openAsyncKey.value !== filter.key) {
        activeOptionIndex.value = -1
    }
    openAsyncKey.value = filter.key
    if (filter.async && props.fetchOptions) {
        void loadAsyncOptions(filter.key, searchQueries.value[filter.key] ?? '', 1)
    }
}

function onComboboxSearch(filter: FilterSchema, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const q = target.value
    searchQueries.value = { ...searchQueries.value, [filter.key]: q }
    openAsyncKey.value = filter.key
    activeOptionIndex.value = -1

    if (!filter.async || !props.fetchOptions) {
        return
    }

    const existing = asyncTimers.get(filter.key)
    if (existing !== undefined) {
        clearTimeout(existing)
    }
    const timer = setTimeout(() => {
        asyncTimers.delete(filter.key)
        void loadAsyncOptions(filter.key, q, 1)
    }, 150)
    asyncTimers.set(filter.key, timer)
}

function loadMoreAsyncOptions(filter: FilterSchema): void {
    if (!filter.async || !props.fetchOptions) {
        return
    }
    const nextPage = (asyncPageNumbers.value[filter.key] ?? 1) + 1
    void loadAsyncOptions(filter.key, searchQueries.value[filter.key] ?? '', nextPage)
}

function selectComboboxOption(filter: FilterSchema, optionValue: string): void {
    if (filter.type === 'multi_select') {
        toggleMultiSelectOption(filter.key, optionValue)
        return
    }
    const current = getStringValue(filter.key)
    emit('update:filter', filter.key, current === optionValue ? null : optionValue)
    closeCombobox()
}

function onComboboxKeydown(filter: FilterSchema, event: KeyboardEvent): void {
    if (isDisabled(filter)) {
        return
    }
    const options = resolvedOptionsForFilter(filter)
    const isOpen = openAsyncKey.value === filter.key

    if (event.key === 'ArrowDown') {
        event.preventDefault()
        if (!isOpen) {
            openCombobox(filter)
            activeOptionIndex.value = options.length > 0 ? 0 : -1
        } else if (options.length > 0) {
            activeOptionIndex.value = (activeOptionIndex.value + 1) % options.length
        }
        scrollActiveOptionIntoView(filter.key, activeOptionIndex.value)
        return
    }

    if (event.key === 'ArrowUp') {
        event.preventDefault()
        if (!isOpen) {
            openCombobox(filter)
            activeOptionIndex.value = options.length > 0 ? options.length - 1 : -1
        } else if (options.length > 0) {
            activeOptionIndex.value =
                activeOptionIndex.value <= 0 ? options.length - 1 : activeOptionIndex.value - 1
        }
        scrollActiveOptionIntoView(filter.key, activeOptionIndex.value)
        return
    }

    if (event.key === 'Escape') {
        if (isOpen) {
            event.preventDefault()
            event.stopPropagation()
            closeCombobox()
        }
        return
    }

    if (event.key === 'Enter') {
        onComboboxEnter(filter, event)
    }
}

function onComboboxEnter(filter: FilterSchema, event: KeyboardEvent): void {
    if (isDisabled(filter)) {
        return
    }
    const options = resolvedOptionsForFilter(filter)
    if (options.length === 0) {
        return
    }
    if (openAsyncKey.value === filter.key && activeOptionIndex.value >= 0) {
        const activeOption = options[activeOptionIndex.value]
        if (activeOption) {
            event.preventDefault()
            selectComboboxOption(filter, activeOption.value)
            return
        }
    }
    const q = (searchQueries.value[filter.key] ?? '').trim().toLowerCase()
    const exactMatch =
        q !== ''
            ? options.find(
                  (opt) =>
                      opt.label.trim().toLowerCase() === q ||
                      opt.value.trim().toLowerCase() === q,
              )
            : undefined
    const targetOption = exactMatch ?? (options.length === 1 ? options[0] : undefined)
    if (!targetOption) {
        return
    }
    event.preventDefault()
    selectComboboxOption(filter, targetOption.value)
}

function isComboboxSelected(filter: FilterSchema, optionValue: string): boolean {
    if (filter.type === 'multi_select') {
        return getMultiSelectValues(filter.key).includes(optionValue)
    }
    return getStringValue(filter.key) === optionValue
}

function getDateRangeValue(key: string): {
    from: string
    to: string
    preset: DatePreset | null
} {
    const val = props.values[key]
    if (val !== null && typeof val === 'object' && !Array.isArray(val)) {
        const record = val as DateRangeFilterValue
        if ('preset' in record && typeof record.preset === 'string') {
            return { from: '', to: '', preset: record.preset }
        }
        const from = 'from' in record && typeof record.from === 'string' ? record.from : ''
        const to = 'to' in record && typeof record.to === 'string' ? record.to : ''
        return { from, to, preset: null }
    }
    return { from: '', to: '', preset: null }
}

function updateDateBoundary(key: string, side: 'from' | 'to', rawValue: string): void {
    const current = getDateRangeValue(key)
    const nextFrom = side === 'from' ? rawValue : current.from
    const nextTo = side === 'to' ? rawValue : current.to

    if (nextFrom === '' && nextTo === '') {
        emit('update:filter', key, null)
        return
    }

    const nextValue: DateRangeFilterValue = {
        ...(nextFrom !== '' ? { from: nextFrom } : {}),
        ...(nextTo !== '' ? { to: nextTo } : {}),
    }
    emit('update:filter', key, nextValue)
}

function toggleDatePreset(key: string, preset: DatePreset): void {
    const current = getDateRangeValue(key)
    if (current.preset === preset) {
        emit('update:filter', key, null)
        return
    }
    emit('update:filter', key, { preset })
}

function getNumberRangeValue(key: string): { min: string; max: string } {
    const val = props.values[key]
    if (val !== null && typeof val === 'object' && !Array.isArray(val)) {
        const record = val as NumberRangeFilterValue
        return {
            min: record.min !== undefined ? String(record.min) : '',
            max: record.max !== undefined ? String(record.max) : '',
        }
    }
    return { min: '', max: '' }
}

function updateNumberBoundary(key: string, side: 'min' | 'max', rawValue: string): void {
    const current = getNumberRangeValue(key)
    const nextMinStr = side === 'min' ? rawValue : current.min
    const nextMaxStr = side === 'max' ? rawValue : current.max

    const parsedMin = nextMinStr !== '' ? Number(nextMinStr) : undefined
    const parsedMax = nextMaxStr !== '' ? Number(nextMaxStr) : undefined

    const validMin = parsedMin !== undefined && Number.isFinite(parsedMin) ? parsedMin : undefined
    const validMax = parsedMax !== undefined && Number.isFinite(parsedMax) ? parsedMax : undefined

    if (validMin === undefined && validMax === undefined) {
        emit('update:filter', key, null)
        return
    }

    const nextValue: NumberRangeFilterValue = {
        ...(validMin !== undefined ? { min: validMin } : {}),
        ...(validMax !== undefined ? { max: validMax } : {}),
    }
    emit('update:filter', key, nextValue)
}

function getHasRelationMode(key: string): string {
    const val = props.values[key]
    if (val === 'has' || val === 'doesnt_have') {
        return val
    }
    if (val !== null && typeof val === 'object' && 'op' in val) {
        return String((val as { op: string }).op)
    }
    return ''
}

function getHasRelationCount(key: string): number {
    const val = props.values[key]
    if (val !== null && typeof val === 'object' && 'count' in val) {
        const count = Number((val as { count: unknown }).count)
        return Number.isFinite(count) ? count : 1
    }
    return 1
}

function updateHasRelationMode(key: string, mode: string): void {
    if (mode === '') {
        emit('update:filter', key, null)
        return
    }
    if (mode === 'has' || mode === 'doesnt_have') {
        emit('update:filter', key, mode)
        return
    }
    if (mode === 'gte' || mode === 'lte' || mode === 'eq') {
        const next: HasRelationFilterValue = {
            op: mode,
            count: getHasRelationCount(key),
        }
        emit('update:filter', key, next)
    }
}

function updateHasRelationCount(key: string, rawCount: string): void {
    const mode = getHasRelationMode(key)
    if (mode !== 'gte' && mode !== 'lte' && mode !== 'eq') {
        return
    }
    const parsed = Math.max(0, Math.floor(Number(rawCount) || 0))
    emit('update:filter', key, { op: mode, count: parsed })
}

function onSelectChange(key: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    emit('update:filter', key, target.value === '' ? null : target.value)
}

function onDateInput(key: string, side: 'from' | 'to', event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    updateDateBoundary(key, side, target.value)
}

function onNumberInput(key: string, side: 'min' | 'max', event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    updateNumberBoundary(key, side, target.value)
}

function onHasRelationSelect(key: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    updateHasRelationMode(key, target.value)
}

function onHasRelationCountInput(key: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    updateHasRelationCount(key, target.value)
}

const layoutClasses = computed(() => {
    if (props.compact) {
        return 'flex flex-col gap-1.5'
    }
    if (props.schema.filter_layout === 'sidebar' || props.schema.filter_layout === 'popover') {
        return 'flex flex-col gap-3'
    }
    return 'flex flex-wrap items-end gap-3'
})

const filterControlHeight = computed(() => {
    if (!props.compact) {
        return 'min-h-9'
    }
    if (isMinimalTheme(props.schema) || props.density === 'compact') {
        return 'min-h-7'
    }
    if (props.density === 'spacious') {
        return 'min-h-10'
    }
    return 'min-h-9'
})
</script>

<template>
    <div v-if="props.filters.length > 0" ref="filterRootEl" :class="[layoutClasses, props.ui?.filters]">
        <div
            v-for="filter in props.filters"
            :key="filter.key"
            :data-tabula-filter="filter.key"
            class="flex flex-col gap-1"
        >
            <slot
                v-if="getFilterSlot(filter.key)"
                :name="`filter-${filter.key}`"
                :filter="filter"
                :value="getFilterValue(filter.key)"
                :set-value="makeSetValue(filter.key)"
            />

            <template v-else-if="isSearchableCombobox(filter)">
                <label
                    v-if="!props.compact"
                    :for="`tabula-filter-${props.schema.name}-${filter.key}`"
                    class="text-xs font-medium text-tabula-muted"
                >
                    {{ filter.label }}
                </label>
                <div class="relative">
                    <input
                        :id="getComboboxInputId(filter.key)"
                        type="search"
                        role="combobox"
                        aria-autocomplete="list"
                        :aria-expanded="openAsyncKey === filter.key"
                        :aria-controls="
                            openAsyncKey === filter.key && !isDisabled(filter)
                                ? getComboboxListboxId(filter.key)
                                : undefined
                        "
                        :aria-activedescendant="getActiveOptionId(filter)"
                        :aria-label="props.compact ? filter.label : undefined"
                        :disabled="isDisabled(filter)"
                        :value="searchQueries[filter.key] ?? ''"
                        :placeholder="filter.placeholder ?? filter.label"
                        :data-tabula-filter-search="filter.key"
                        class="w-full min-w-44 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted disabled:cursor-not-allowed disabled:opacity-50"
                        :class="filterControlHeight"
                        @focus="openCombobox(filter)"
                        @input="onComboboxSearch(filter, $event)"
                        @keydown="onComboboxKeydown(filter, $event)"
                    />

                    <div
                        v-if="openAsyncKey === filter.key && !isDisabled(filter)"
                        :id="getComboboxListboxId(filter.key)"
                        role="listbox"
                        :aria-label="filter.label"
                        :aria-multiselectable="filter.type === 'multi_select' ? 'true' : undefined"
                        class="absolute start-0 z-50 mt-1 max-h-52 w-full min-w-48 overflow-y-auto rounded-md border border-tabula-border bg-tabula-surface p-1 text-xs shadow-lg"
                        @keydown.escape.prevent.stop="closeCombobox(filter.key, true)"
                    >
                        <p
                            v-if="props.loadingOptions?.has(filter.key)"
                            role="status"
                            class="px-2.5 py-1.5 text-tabula-muted"
                        >
                            {{ translate(props.schema, plugin.t, 'search.searching') }}
                        </p>
                        <p
                            v-else-if="props.optionsError?.[filter.key]"
                            role="alert"
                            class="px-2.5 py-1.5 text-tabula-danger"
                        >
                            {{ props.optionsError[filter.key] }}
                        </p>
                        <template v-else>
                            <button
                                v-for="(option, optionIdx) in resolvedOptionsForFilter(filter)"
                                :id="getComboboxOptionId(filter.key, optionIdx)"
                                :key="option.value"
                                type="button"
                                role="option"
                                :aria-selected="isComboboxSelected(filter, option.value)"
                                :data-tabula-filter-option="`${filter.key}:${option.value}`"
                                class="flex w-full items-center justify-between rounded px-2.5 py-1.5 text-start hover:bg-tabula-surface-subtle"
                                :class="[
                                    isComboboxSelected(filter, option.value)
                                        ? 'bg-tabula-accent/10 font-semibold text-tabula-accent'
                                        : 'text-tabula-text',
                                    activeOptionIndex === optionIdx
                                        ? 'bg-tabula-surface-subtle ring-1 ring-inset ring-tabula-accent/50'
                                        : '',
                                ]"
                                @mouseenter="activeOptionIndex = optionIdx"
                                @click="selectComboboxOption(filter, option.value)"
                            >
                                <span>{{ option.label }}</span>
                            </button>
                            <p
                                v-if="resolvedOptionsForFilter(filter).length === 0"
                                class="px-2.5 py-1.5 text-tabula-muted"
                            >
                                {{ translate(props.schema, plugin.t, 'empty.heading') }}
                            </p>
                            <button
                                v-if="props.optionsHasMore?.[filter.key]"
                                type="button"
                                data-tabula-filter-options-more
                                class="mt-1 w-full rounded border-t border-tabula-border px-2.5 py-1.5 text-center font-medium text-tabula-accent hover:bg-tabula-surface-subtle"
                                @click="loadMoreAsyncOptions(filter)"
                            >
                                {{ translate(props.schema, plugin.t, 'pagination.load_more') }}
                            </button>
                        </template>
                    </div>
                </div>
            </template>

            <template v-else-if="filter.type === 'select'">
                <label
                    v-if="!props.compact"
                    :for="`tabula-filter-${props.schema.name}-${filter.key}`"
                    class="text-xs font-medium text-tabula-muted"
                >
                    {{ filter.label }}
                </label>
                <select
                    :id="`tabula-filter-${props.schema.name}-${filter.key}`"
                    :aria-label="props.compact ? filter.label : undefined"
                    :value="getStringValue(filter.key)"
                    :disabled="isDisabled(filter)"
                    class="rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text shadow-2xs transition-colors hover:border-slate-400 disabled:cursor-not-allowed disabled:opacity-50"
                    :class="filterControlHeight"
                    @change="onSelectChange(filter.key, $event)"
                >
                    <option value="">
                        {{ filter.placeholder ?? translate(props.schema, plugin.t, 'filters.all') }}
                    </option>
                    <option
                        v-for="option in filter.options ?? []"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </select>
            </template>

            <template v-else-if="filter.type === 'multi_select'">
                <span v-if="!props.compact" class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
                <div
                    role="group"
                    :aria-label="filter.label"
                    class="flex flex-wrap items-center gap-1.5"
                >
                    <button
                        v-for="option in filter.options ?? []"
                        :key="option.value"
                        type="button"
                        :aria-pressed="getMultiSelectValues(filter.key).includes(option.value)"
                        :disabled="isDisabled(filter)"
                        class="inline-flex items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                        :class="[
                            filterControlHeight,
                            getMultiSelectValues(filter.key).includes(option.value)
                                ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
                        ]"
                        @click="toggleMultiSelectOption(filter.key, option.value)"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </template>

            <template v-else-if="filter.type === 'boolean'">
                <label
                    v-if="!props.compact"
                    :for="`tabula-filter-${props.schema.name}-${filter.key}`"
                    class="text-xs font-medium text-tabula-muted"
                >
                    {{ filter.label }}
                </label>
                <select
                    :id="`tabula-filter-${props.schema.name}-${filter.key}`"
                    :aria-label="props.compact ? filter.label : undefined"
                    :disabled="isDisabled(filter)"
                    :value="getBooleanValue(filter.key)"
                    class="rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text shadow-2xs transition-colors hover:border-slate-400 disabled:cursor-not-allowed disabled:opacity-50"
                    :class="filterControlHeight"
                    @change="onSelectChange(filter.key, $event)"
                >
                    <option value="">
                        {{ filter.placeholder ?? translate(props.schema, plugin.t, 'filters.any') }}
                    </option>
                    <option value="1">{{ translate(props.schema, plugin.t, 'filters.yes') }}</option>
                    <option value="0">{{ translate(props.schema, plugin.t, 'filters.no') }}</option>
                </select>
            </template>

            <template v-else-if="filter.type === 'trashed'">
                <label
                    v-if="!props.compact"
                    :for="`tabula-filter-${props.schema.name}-${filter.key}`"
                    class="text-xs font-medium text-tabula-muted"
                >
                    {{ filter.label }}
                </label>
                <select
                    :id="`tabula-filter-${props.schema.name}-${filter.key}`"
                    :aria-label="props.compact ? filter.label : undefined"
                    :value="getStringValue(filter.key)"
                    class="rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text shadow-2xs transition-colors hover:border-slate-400"
                    :class="filterControlHeight"
                    @change="onSelectChange(filter.key, $event)"
                >
                    <option value="">
                        {{ translate(props.schema, plugin.t, 'filters.without_trashed') }}
                    </option>
                    <option value="with">
                        {{ translate(props.schema, plugin.t, 'filters.with_trashed') }}
                    </option>
                    <option value="only">
                        {{ translate(props.schema, plugin.t, 'filters.only_trashed') }}
                    </option>
                </select>
            </template>

            <template v-else-if="filter.type === 'date_range'">
                <span v-if="!props.compact" class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        type="date"
                        :aria-label="`${filter.label} ${translate(props.schema, plugin.t, 'filters.from')}`"
                        :value="getDateRangeValue(filter.key).from"
                        :disabled="isDisabled(filter)"
                        class="rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        :class="filterControlHeight"
                        @change="onDateInput(filter.key, 'from', $event)"
                    />
                    <span class="text-xs text-tabula-muted">–</span>
                    <input
                        type="date"
                        :aria-label="`${filter.label} ${translate(props.schema, plugin.t, 'filters.to')}`"
                        :value="getDateRangeValue(filter.key).to"
                        :disabled="isDisabled(filter)"
                        class="rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        :class="filterControlHeight"
                        @change="onDateInput(filter.key, 'to', $event)"
                    />
                </div>
                <div
                    v-if="!props.compact && props.schema.filter_layout !== 'toolbar'"
                    class="flex flex-wrap items-center gap-1 pt-0.5"
                >
                    <button
                        v-for="preset in DATE_PRESETS"
                        :key="preset"
                        type="button"
                        :aria-pressed="getDateRangeValue(filter.key).preset === preset"
                        class="inline-flex min-h-7 items-center rounded border px-2 py-0.5 text-[11px] font-medium transition-colors"
                        :class="
                            getDateRangeValue(filter.key).preset === preset
                                ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                        "
                        @click="toggleDatePreset(filter.key, preset)"
                    >
                        {{ translate(props.schema, plugin.t, `filters.presets.${preset}`) }}
                    </button>
                </div>
            </template>

            <template v-else-if="filter.type === 'number_range'">
                <span v-if="!props.compact" class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
                <div class="flex items-center gap-2">
                    <input
                        type="number"
                        step="any"
                        :placeholder="translate(props.schema, plugin.t, 'filters.min')"
                        :aria-label="`${filter.label} ${translate(props.schema, plugin.t, 'filters.min')}`"
                        :value="getNumberRangeValue(filter.key).min"
                        :disabled="isDisabled(filter)"
                        class="w-24 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        :class="filterControlHeight"
                        @change="onNumberInput(filter.key, 'min', $event)"
                    />
                    <span class="text-xs text-tabula-muted">–</span>
                    <input
                        type="number"
                        step="any"
                        :placeholder="translate(props.schema, plugin.t, 'filters.max')"
                        :aria-label="`${filter.label} ${translate(props.schema, plugin.t, 'filters.max')}`"
                        :value="getNumberRangeValue(filter.key).max"
                        :disabled="isDisabled(filter)"
                        class="w-24 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        :class="filterControlHeight"
                        @change="onNumberInput(filter.key, 'max', $event)"
                    />
                </div>
            </template>

            <template v-else-if="filter.type === 'has_relation'">
                <span v-if="!props.compact" class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
                <div class="flex items-center gap-2">
                    <select
                        :aria-label="filter.label"
                        :value="getHasRelationMode(filter.key)"
                        :disabled="isDisabled(filter)"
                        class="rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text"
                        :class="filterControlHeight"
                        @change="onHasRelationSelect(filter.key, $event)"
                    >
                        <option value="">{{ translate(props.schema, plugin.t, 'filters.any') }}</option>
                        <option value="has">Has</option>
                        <option value="doesnt_have">Does not have</option>
                        <option value="gte">At least (>=)</option>
                        <option value="lte">At most (&lt;=)</option>
                        <option value="eq">Exactly (=)</option>
                    </select>
                    <input
                        v-if="['gte', 'lte', 'eq'].includes(getHasRelationMode(filter.key))"
                        type="number"
                        min="0"
                        :aria-label="`${filter.label} count`"
                        :value="getHasRelationCount(filter.key)"
                        :disabled="isDisabled(filter)"
                        class="w-20 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        :class="filterControlHeight"
                        @change="onHasRelationCountInput(filter.key, $event)"
                    />
                </div>
            </template>

            <template v-else-if="filter.type === 'query_builder'">
                <span v-if="!props.compact" class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
                <TableQueryBuilder
                    :filter="filter"
                    :value="getFilterValue(filter.key)"
                    :schema="props.schema"
                    :ui="props.ui"
                    :compact="props.compact"
                    @update="makeSetValue(filter.key)($event)"
                />
            </template>
        </div>
    </div>
</template>
