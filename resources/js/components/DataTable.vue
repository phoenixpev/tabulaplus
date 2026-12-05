<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import type {
    DataTableEmits,
    DataTableProps,
    DataTableSlots,
} from '../types/components'
import DataTableContent from '@tabula/components/DataTableContent.vue'
import TableSkeleton from '@tabula/components/TableSkeleton.vue'

const props = defineProps<DataTableProps<TCells>>()
const emit = defineEmits<DataTableEmits<TCells>>()
const slots = defineSlots<DataTableSlots<TCells>>()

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
    <template v-if="props.initial === undefined">
        <slot v-if="slots.loading" name="loading" />
        <TableSkeleton v-else :ui="props.ui" />
    </template>

    <DataTableContent
        v-else
        :initial="props.initial"
        :options="props.options"
        :transport="props.transport"
        :components="props.components"
        :ui="props.ui"
        :variant="props.variant ?? 'default'"
        @row-click="(row, event) => emit('row-click', row, event)"
        @action="(event) => emit('action', event)"
        @error="(error) => emit('error', error)"
    >
        <template v-if="slots.toolbar" #toolbar="slotProps">
            <slot name="toolbar" v-bind="slotProps" />
        </template>
        <template v-if="slots.filters" #filters="slotProps">
            <slot name="filters" v-bind="slotProps" />
        </template>
        <template v-for="slotName in getFilterSlotNames()" #[slotName]="slotProps">
            <slot :name="slotName" v-bind="slotProps" />
        </template>
        <template v-if="slots['filter-chips']" #filter-chips="slotProps">
            <slot name="filter-chips" v-bind="slotProps" />
        </template>
        <template v-if="slots.error" #error="slotProps">
            <slot name="error" v-bind="slotProps" />
        </template>
        <template v-for="slotName in getHeaderSlotNames()" #[slotName]="slotProps">
            <slot :name="slotName" v-bind="slotProps" />
        </template>
        <template v-for="slotName in getCellSlotNames()" #[slotName]="slotProps">
            <slot :name="slotName" v-bind="slotProps" />
        </template>
        <template v-if="slots['bulk-bar']" #bulk-bar="slotProps">
            <slot name="bulk-bar" v-bind="slotProps" />
        </template>
        <template v-if="slots['quick-create']" #quick-create="slotProps">
            <slot name="quick-create" v-bind="slotProps" />
        </template>
        <template v-if="slots['row-actions']" #row-actions="slotProps">
            <slot name="row-actions" v-bind="slotProps" />
        </template>
        <template v-if="slots.empty" #empty="slotProps">
            <slot name="empty" v-bind="slotProps" />
        </template>
        <template v-if="slots.pagination" #pagination="slotProps">
            <slot name="pagination" v-bind="slotProps" />
        </template>
    </DataTableContent>
</template>
