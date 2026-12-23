<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import type {
    DataTableEmits,
    DataTableProps,
    DataTableSlots,
} from '../types/components'
import { getFilterSlotNames, getPrefixedSlotNames } from '../utils/slots'
import DataTableContent from '@tabula/components/DataTableContent.vue'
import TableSkeleton from '@tabula/components/TableSkeleton.vue'

const props = withDefaults(defineProps<DataTableProps<TCells>>(), {
    topScrollbar: undefined,
})
const emit = defineEmits<DataTableEmits<TCells>>()
const slots = defineSlots<DataTableSlots<TCells>>()

function getCellSlotNames(): Array<`cell-${string}`> {
    return getPrefixedSlotNames(slots, 'cell-')
}

function getHeaderSlotNames(): Array<`header-${string}`> {
    return getPrefixedSlotNames(slots, 'header-')
}

function getSummarySlotNames(): Array<`summary-${string}`> {
    return getPrefixedSlotNames(slots, 'summary-')
}

function getChartSlotNames(): Array<`chart-${string}`> {
    return getPrefixedSlotNames(slots, 'chart-')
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
        <template v-if="slots['ai-bar']" #ai-bar="slotProps">
            <slot name="ai-bar" v-bind="slotProps" />
        </template>
        <template v-if="slots['ai-summary']" #ai-summary="slotProps">
            <slot name="ai-summary" v-bind="slotProps" />
        </template>
        <template v-if="slots['ai-action-confirm-modal']" #ai-action-confirm-modal="slotProps">
            <slot name="ai-action-confirm-modal" v-bind="slotProps" />
        </template>
        <template v-if="slots['ai-formatting-prompt']" #ai-formatting-prompt="slotProps">
            <slot name="ai-formatting-prompt" v-bind="slotProps" />
        </template>
        <template v-if="slots['ai-formatting-preview']" #ai-formatting-preview="slotProps">
            <slot name="ai-formatting-preview" v-bind="slotProps" />
        </template>
        <template v-if="slots['formatting-modal']" #formatting-modal="slotProps">
            <slot name="formatting-modal" v-bind="slotProps" />
        </template>
        <template v-if="slots['ai-saved-view']" #ai-saved-view="slotProps">
            <slot name="ai-saved-view" v-bind="slotProps" />
        </template>
        <template v-if="slots['ai-what-if']" #ai-what-if="slotProps">
            <slot name="ai-what-if" v-bind="slotProps" />
        </template>
        <template v-if="slots['ai-diagnostics']" #ai-diagnostics="slotProps">
            <slot name="ai-diagnostics" v-bind="slotProps" />
        </template>
        <template v-if="slots.filters" #filters="slotProps">
            <slot name="filters" v-bind="slotProps" />
        </template>
        <template v-for="slotName in getFilterSlotNames(slots)" #[slotName]="slotProps">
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
        <template v-if="slots['action-dry-run-preview']" #action-dry-run-preview="slotProps">
            <slot name="action-dry-run-preview" v-bind="slotProps" />
        </template>
        <template v-if="slots['record-merge-modal']" #record-merge-modal="slotProps">
            <slot name="record-merge-modal" v-bind="slotProps" />
        </template>
        <template v-if="slots['hygiene-drawer']" #hygiene-drawer="slotProps">
            <slot name="hygiene-drawer" v-bind="slotProps" />
        </template>
    </DataTableContent>
</template>
