<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import type {
    DataTableEmits,
    DataTableProps,
    DataTableSlots,
} from '../types/components'
import DataTableContent from '@tabula/components/DataTableContent.vue'
import TableSkeleton from '@tabula/components/TableSkeleton.vue'

const props = withDefaults(defineProps<DataTableProps<TCells>>(), {
    topScrollbar: undefined,
})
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

function isSummarySlotName(name: string): name is `summary-${string}` {
    return name.startsWith('summary-')
}

function isChartSlotName(name: string): name is `chart-${string}` {
    return name.startsWith('chart-')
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

function getChartSlotNames(): Array<`chart-${string}`> {
    return Object.keys(slots).filter(isChartSlotName)
}
</script>

<template>
    <template v-if="props.initial === undefined">
        <slot v-if="slots.loading" name="loading" />
        <TableSkeleton
            v-else
            :rows="props.skeletonRows"
            :columns="props.skeletonColumns"
            :max-height="props.maxHeight"
            :ui="props.ui"
        />
    </template>

    <DataTableContent
        v-else
        :initial="props.initial"
        :options="props.options"
        :transport="props.transport"
        :components="props.components"
        :views="props.views"
        :ui="props.ui"
        :variant="props.variant ?? 'default'"
        :top-scrollbar="props.topScrollbar"
        :max-height="props.maxHeight"
        @row-click="(row, event) => emit('row-click', row, event)"
        @action="(event) => emit('action', event)"
        @error="(error) => emit('error', error)"
    >
        <template v-if="slots.tabs" #tabs="slotProps">
            <slot name="tabs" v-bind="slotProps" />
        </template>
        <template v-if="slots.toolbar" #toolbar="slotProps">
            <slot name="toolbar" v-bind="slotProps" />
        </template>
        <template v-if="slots['toolbar-actions']" #toolbar-actions="slotProps">
            <slot name="toolbar-actions" v-bind="slotProps" />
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
        <template v-for="slotName in getSummarySlotNames()" #[slotName]="slotProps">
            <slot :name="slotName" v-bind="slotProps" />
        </template>
        <template v-for="slotName in getChartSlotNames()" #[slotName]="slotProps">
            <slot :name="slotName" v-bind="slotProps" />
        </template>
        <template v-if="slots['bulk-bar']" #bulk-bar="slotProps">
            <slot name="bulk-bar" v-bind="slotProps" />
        </template>
        <template v-if="slots['quick-create']" #quick-create="slotProps">
            <slot name="quick-create" v-bind="slotProps" />
        </template>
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
        <template v-if="slots.pagination" #pagination="slotProps">
            <slot name="pagination" v-bind="slotProps" />
        </template>
    </DataTableContent>
</template>
