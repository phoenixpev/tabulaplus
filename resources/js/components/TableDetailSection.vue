<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, type Component } from 'vue'
import { useTabulaContext } from '../plugin'
import { unwrapComponentEntry } from '../registry/unwrapComponent'
import type {
    DataTableUiClasses,
    TableComponentEntry,
    UseServerTableReturn,
} from '../types/components'
import type { RowDetailPayload, RowDetailSection, TableInitialPayload, TableRow } from '../types/wire'
import {
    extractKeyValuePairs,
    extractStats,
    resolveSectionComponentProps,
    resolveSubTableKey,
} from '../utils/rowDetail'

const EmbeddedDataTable = defineAsyncComponent(() => import('@tabula/components/DataTable.vue'))

const {
    table: tableState,
    row,
    detail,
    section,
    components,
    ui,
    highlightedSubTableKey = null,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    row: TableRow<TCells>
    detail: RowDetailPayload
    section: RowDetailSection
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
    highlightedSubTableKey?: string | null | undefined
}>()

const plugin = useTabulaContext()

const subTableKey = computed<string>(() => resolveSubTableKey(section))

const resolvedSubTable = computed<TableInitialPayload | null>(() => {
    const inlinePayload = section.data['payload']
    if (
        inlinePayload !== null &&
        typeof inlinePayload === 'object' &&
        'contract_version' in inlinePayload
    ) {
        return inlinePayload as TableInitialPayload
    }
    return detail.sub_tables?.[subTableKey.value] ?? null
})

const resolvedComponent = computed<Component | null>(() => {
    const name = section.data['component']
    if (typeof name !== 'string' || name === '') {
        return null
    }
    const entry = components?.[name] ?? plugin.components[name]
    return entry ? unwrapComponentEntry(entry) : null
})

const isHighlightedSubTable = computed<boolean>(
    () =>
        highlightedSubTableKey !== null &&
        (highlightedSubTableKey === subTableKey.value ||
            highlightedSubTableKey === section.key),
)
</script>

<template>
    <div :data-tabula-detail-section="section.key" class="space-y-2">
        <h5
            v-if="section.title"
            class="text-xs font-semibold uppercase tracking-wide text-tabula-muted"
        >
            {{ section.title }}
        </h5>

        <div
            v-if="section.type === 'stats'"
            class="grid grid-cols-2 gap-3 sm:grid-cols-4"
        >
            <div
                v-for="(stat, idx) in extractStats(section.data)"
                :key="idx"
                class="rounded-md border border-tabula-border bg-tabula-surface px-3 py-2"
            >
                <p class="text-[11px] font-medium text-tabula-muted">{{ stat.label }}</p>
                <p class="mt-0.5 text-base font-semibold tabular-nums text-tabula-text">
                    {{ stat.value }}
                </p>
                <p v-if="stat.helper" class="text-[11px] text-tabula-muted">{{ stat.helper }}</p>
            </div>
        </div>

        <dl
            v-else-if="section.type === 'fields' || section.type === 'key_value'"
            class="grid grid-cols-1 gap-x-6 gap-y-2 rounded-md border border-tabula-border bg-tabula-surface p-3 sm:grid-cols-2 lg:grid-cols-3"
        >
            <div v-for="(item, idx) in extractKeyValuePairs(section.data)" :key="idx">
                <dt class="text-[11px] font-medium text-tabula-muted">{{ item.label }}</dt>
                <dd class="text-xs font-medium text-tabula-text">{{ item.value }}</dd>
            </div>
        </dl>

        <component
            :is="resolvedComponent"
            v-else-if="section.type === 'component' && resolvedComponent !== null"
            v-bind="resolveSectionComponentProps(section)"
            :row="row"
            :invoke="
                (interaction: string, payload?: Record<string, unknown>) =>
                    tableState.invokeCellInteraction(row._key, null, interaction, payload)
            "
        />

        <div
            v-else-if="section.type === 'sub_table' && resolvedSubTable !== null"
            :data-tabula-sub-table="section.key"
            :data-tabula-sub-table-key="subTableKey"
            :class="
                isHighlightedSubTable
                    ? 'rounded-tabula ring-2 ring-tabula-accent/60 transition-shadow'
                    : undefined
            "
        >
            <EmbeddedDataTable
                :initial="resolvedSubTable"
                :options="{ syncUrl: false }"
                transport="fetch"
                :components="components"
                :ui="ui"
                variant="embedded"
            />
        </div>
    </div>
</template>
