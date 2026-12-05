<script setup lang="ts">
import { computed } from 'vue'
import { translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, FilterSlotProps } from '../types/components'
import type { FilterSchema, TableSchema } from '../types/schema'
import type {
    DatePreset,
    DateRangeFilterValue,
    FilterValue,
    HasRelationFilterValue,
    NumberRangeFilterValue,
} from '../types/state'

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

const {
    filters,
    values,
    schema,
    ui,
} = defineProps<{
    filters: readonly FilterSchema[]
    values: Record<string, FilterValue>
    schema: TableSchema
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'update:filter': [key: string, value: FilterValue]
}>()

const slots = defineSlots<{
    [key: `filter-${string}`]: ((props: FilterSlotProps) => unknown) | undefined
}>()

const plugin = useTabulaContext()

function getFilterSlot(key: string) {
    return slots[`filter-${key}`]
}

function makeSetValue(key: string): (value: FilterValue) => void {
    return (value: FilterValue) => {
        emit('update:filter', key, value)
    }
}

function getFilterValue(key: string): FilterValue {
    return values[key] ?? null
}

function isDisabled(filter: FilterSchema): boolean {
    if (!filter.disabled_when_parent_empty || !filter.depends_on) {
        return false
    }
    const parentVal = values[filter.depends_on]
    return (
        parentVal === null ||
        parentVal === undefined ||
        parentVal === '' ||
        (Array.isArray(parentVal) && parentVal.length === 0)
    )
}

function getStringValue(key: string): string {
    const val = values[key]
    if (typeof val === 'string' || typeof val === 'number') {
        return String(val)
    }
    return ''
}

function getBooleanValue(key: string): string {
    const val = values[key]
    if (val === true || val === '1' || val === 'true') {
        return '1'
    }
    if (val === false || val === '0' || val === 'false') {
        return '0'
    }
    return ''
}

function getMultiSelectValues(key: string): string[] {
    const val = values[key]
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

function getDateRangeValue(key: string): {
    from: string
    to: string
    preset: DatePreset | null
} {
    const val = values[key]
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
    const val = values[key]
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
    const val = values[key]
    if (val === 'has' || val === 'doesnt_have') {
        return val
    }
    if (val !== null && typeof val === 'object' && 'op' in val) {
        return String((val as { op: string }).op)
    }
    return ''
}

function getHasRelationCount(key: string): number {
    const val = values[key]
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

const layoutClasses = computed(() =>
    schema.filter_layout === 'sidebar'
        ? 'flex flex-col gap-3'
        : 'flex flex-wrap items-end gap-3',
)
</script>

<template>
    <div v-if="filters.length > 0" :class="[layoutClasses, ui?.filters]">
        <div
            v-for="filter in filters"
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

            <template v-else-if="filter.type === 'select'">
                <label :for="`tabula-filter-${schema.name}-${filter.key}`" class="text-xs font-medium text-tabula-muted">
                    {{ filter.label }}
                </label>
                <select
                    :id="`tabula-filter-${schema.name}-${filter.key}`"
                    :value="getStringValue(filter.key)"
                    :disabled="isDisabled(filter)"
                    class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text shadow-2xs transition-colors hover:border-slate-400 disabled:cursor-not-allowed disabled:opacity-50"
                    @change="onSelectChange(filter.key, $event)"
                >
                    <option value="">
                        {{ filter.placeholder ?? translate(schema, plugin.t, 'filters.all') }}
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
                <span class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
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
                        class="inline-flex min-h-9 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                        :class="
                            getMultiSelectValues(filter.key).includes(option.value)
                                ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                        "
                        @click="toggleMultiSelectOption(filter.key, option.value)"
                    >
                        {{ option.label }}
                    </button>
                </div>
            </template>

            <template v-else-if="filter.type === 'boolean'">
                <label :for="`tabula-filter-${schema.name}-${filter.key}`" class="text-xs font-medium text-tabula-muted">
                    {{ filter.label }}
                </label>
                <select
                    :id="`tabula-filter-${schema.name}-${filter.key}`"
                    :value="getBooleanValue(filter.key)"
                    class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text shadow-2xs transition-colors hover:border-slate-400"
                    @change="onSelectChange(filter.key, $event)"
                >
                    <option value="">
                        {{ filter.placeholder ?? translate(schema, plugin.t, 'filters.any') }}
                    </option>
                    <option value="1">{{ translate(schema, plugin.t, 'filters.yes') }}</option>
                    <option value="0">{{ translate(schema, plugin.t, 'filters.no') }}</option>
                </select>
            </template>

            <template v-else-if="filter.type === 'trashed'">
                <label :for="`tabula-filter-${schema.name}-${filter.key}`" class="text-xs font-medium text-tabula-muted">
                    {{ filter.label }}
                </label>
                <select
                    :id="`tabula-filter-${schema.name}-${filter.key}`"
                    :value="getStringValue(filter.key)"
                    class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text shadow-2xs transition-colors hover:border-slate-400"
                    @change="onSelectChange(filter.key, $event)"
                >
                    <option value="">
                        {{ translate(schema, plugin.t, 'filters.without_trashed') }}
                    </option>
                    <option value="with">
                        {{ translate(schema, plugin.t, 'filters.with_trashed') }}
                    </option>
                    <option value="only">
                        {{ translate(schema, plugin.t, 'filters.only_trashed') }}
                    </option>
                </select>
            </template>

            <template v-else-if="filter.type === 'date_range'">
                <span class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
                <div class="flex flex-wrap items-center gap-2">
                    <input
                        type="date"
                        :aria-label="`${filter.label} ${translate(schema, plugin.t, 'filters.from')}`"
                        :value="getDateRangeValue(filter.key).from"
                        class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        @change="onDateInput(filter.key, 'from', $event)"
                    />
                    <span class="text-xs text-tabula-muted">–</span>
                    <input
                        type="date"
                        :aria-label="`${filter.label} ${translate(schema, plugin.t, 'filters.to')}`"
                        :value="getDateRangeValue(filter.key).to"
                        class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        @change="onDateInput(filter.key, 'to', $event)"
                    />
                </div>
                <div class="flex flex-wrap items-center gap-1 pt-0.5">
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
                        {{ translate(schema, plugin.t, `filters.presets.${preset}`) }}
                    </button>
                </div>
            </template>

            <template v-else-if="filter.type === 'number_range'">
                <span class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
                <div class="flex items-center gap-2">
                    <input
                        type="number"
                        step="any"
                        :placeholder="translate(schema, plugin.t, 'filters.min')"
                        :aria-label="`${filter.label} ${translate(schema, plugin.t, 'filters.min')}`"
                        :value="getNumberRangeValue(filter.key).min"
                        class="min-h-9 w-24 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        @change="onNumberInput(filter.key, 'min', $event)"
                    />
                    <span class="text-xs text-tabula-muted">–</span>
                    <input
                        type="number"
                        step="any"
                        :placeholder="translate(schema, plugin.t, 'filters.max')"
                        :aria-label="`${filter.label} ${translate(schema, plugin.t, 'filters.max')}`"
                        :value="getNumberRangeValue(filter.key).max"
                        class="min-h-9 w-24 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        @change="onNumberInput(filter.key, 'max', $event)"
                    />
                </div>
            </template>

            <template v-else-if="filter.type === 'has_relation'">
                <span class="text-xs font-medium text-tabula-muted">{{ filter.label }}</span>
                <div class="flex items-center gap-2">
                    <select
                        :aria-label="filter.label"
                        :value="getHasRelationMode(filter.key)"
                        class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text"
                        @change="onHasRelationSelect(filter.key, $event)"
                    >
                        <option value="">{{ translate(schema, plugin.t, 'filters.any') }}</option>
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
                        class="min-h-9 w-20 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-sm text-tabula-text"
                        @change="onHasRelationCountInput(filter.key, $event)"
                    />
                </div>
            </template>
        </div>
    </div>
</template>
