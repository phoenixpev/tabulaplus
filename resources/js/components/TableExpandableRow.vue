<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, nextTick, shallowRef, watch, type Component } from 'vue'
import { useTabulaContext } from '../plugin'
import { unwrapComponentEntry } from '../registry/componentRegistry'
import type {
    DataTableUiClasses,
    TableComponentEntry,
    UseServerTableReturn,
} from '../types/components'
import type { ActionSchema } from '../types/schema'
import type { RowDetailPayload, RowDetailSection, TableInitialPayload, TableRow } from '../types/wire'
import { ACTION_VARIANT_CLASSES } from './rowHelpers'

const EmbeddedDataTable = defineAsyncComponent(() => import('@tabula/components/DataTable.vue'))

const {
    table: tableState,
    row,
    components,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    row: TableRow<TCells>
    components?: Record<string, TableComponentEntry> | undefined
    ui?: DataTableUiClasses | undefined
}>()

const slots = defineSlots<{
    'row-detail'?: (props: {
        row: TableRow<TCells>
        detail: RowDetailPayload | null
        isLoading: boolean
        error: string | null
        retry: () => Promise<void>
    }) => unknown
}>()

const plugin = useTabulaContext()
const activeSectionTab = shallowRef<string | null>(null)

watch(
    () => row._key,
    () => {
        activeSectionTab.value = null
    },
)

watch(activeSectionTab, () => {
    void nextTick(() => tableState.remeasure?.())
})

const detail = computed<RowDetailPayload | null>(
    () => tableState.rowDetailsCache.value[row._key] ?? null,
)
const isLoading = computed<boolean>(() =>
    tableState.loadingDetailKeys.value.has(row._key),
)
const error = computed<string | null>(
    () => tableState.detailErrors.value[row._key] ?? null,
)

const sectionTabs = computed<readonly string[]>(() => {
    const names = new Set<string>()
    for (const section of detail.value?.sections ?? []) {
        if (section.tab) {
            names.add(section.tab)
        }
    }
    return Array.from(names)
})

const selectedTab = computed<string | null>(() => {
    if (sectionTabs.value.length === 0) {
        return null
    }
    if (activeSectionTab.value && sectionTabs.value.includes(activeSectionTab.value)) {
        return activeSectionTab.value
    }
    return sectionTabs.value[0] ?? null
})

const visibleSections = computed<readonly RowDetailSection[]>(() => {
    const all = detail.value?.sections ?? []
    if (!selectedTab.value) {
        return all
    }
    return all.filter((sec) => !sec.tab || sec.tab === selectedTab.value)
})

function resolveSubTableKey(section: RowDetailSection): string {
    const subTableKey = section.data['sub_table_key']
    if (typeof subTableKey === 'string' && subTableKey !== '') {
        return subTableKey
    }
    const subTable = section.data['sub_table']
    if (typeof subTable === 'string' && subTable !== '') {
        return subTable
    }
    return section.key
}

const unreferencedSubTables = computed<Array<[string, TableInitialPayload]>>(() => {
    const subTables = detail.value?.sub_tables
    if (!subTables) {
        return []
    }
    const referenced = new Set<string>()
    for (const section of detail.value?.sections ?? []) {
        if (section.type === 'sub_table') {
            referenced.add(resolveSubTableKey(section))
        }
    }
    return Object.entries(subTables).filter(([key]) => !referenced.has(key))
})

interface KeyValuePair {
    label: string
    value: string
}

interface StatItem {
    label: string
    value: string
    helper?: string | undefined
}

function formatDetailValue(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—'
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No'
    }
    if (typeof value === 'object') {
        return JSON.stringify(value)
    }
    return String(value)
}

function extractKeyValuePairs(data: Record<string, unknown>): KeyValuePair[] {
    const items = data['items'] ?? data['fields']
    if (Array.isArray(items)) {
        return items
            .filter((entry): entry is Record<string, unknown> => entry !== null && typeof entry === 'object')
            .map((entry) => ({
                label: String(entry['label'] ?? entry['key'] ?? ''),
                value: formatDetailValue(entry['value']),
            }))
    }
    const entriesObj = data['entries']
    const source =
        entriesObj !== null && typeof entriesObj === 'object' && !Array.isArray(entriesObj)
            ? (entriesObj as Record<string, unknown>)
            : data
    return Object.entries(source).map(([label, val]) => ({
        label,
        value: formatDetailValue(val),
    }))
}

function extractStats(data: Record<string, unknown>): StatItem[] {
    const items = data['items'] ?? data['stats']
    if (Array.isArray(items)) {
        return items
            .filter((entry): entry is Record<string, unknown> => entry !== null && typeof entry === 'object')
            .map((entry) => ({
                label: String(entry['label'] ?? ''),
                value: formatDetailValue(entry['value']),
                helper: typeof entry['helper'] === 'string' ? entry['helper'] : undefined,
            }))
    }
    return Object.entries(data).map(([label, val]) => ({
        label,
        value: formatDetailValue(val),
    }))
}

function resolveSectionSubTable(section: RowDetailSection): TableInitialPayload | null {
    const inlinePayload = section.data['payload']
    if (
        inlinePayload !== null &&
        typeof inlinePayload === 'object' &&
        'contract_version' in inlinePayload
    ) {
        return inlinePayload as TableInitialPayload
    }
    return detail.value?.sub_tables?.[resolveSubTableKey(section)] ?? null
}

function resolveSectionComponent(section: RowDetailSection): Component | null {
    const name = section.data['component']
    if (typeof name !== 'string' || name === '') {
        return null
    }
    const entry = components?.[name] ?? plugin.components[name]
    return entry ? unwrapComponentEntry(entry) : null
}

function resolveSectionComponentProps(section: RowDetailSection): Record<string, unknown> {
    const raw = section.data['props']
    return raw !== null && typeof raw === 'object' && !Array.isArray(raw)
        ? (raw as Record<string, unknown>)
        : {}
}

async function onDetailAction(action: ActionSchema): Promise<void> {
    await tableState.triggerAction(action, 'detail', row)
}
</script>

<template>
    <div data-tabula-row-detail class="space-y-4 text-start text-sm text-tabula-text">
        <slot
            v-if="slots['row-detail']"
            name="row-detail"
            :row="row"
            :detail="detail"
            :is-loading="isLoading"
            :error="error"
            :retry="() => tableState.retryRowDetails(row._key)"
        />

        <template v-else>
            <div
                v-if="isLoading"
                role="status"
                aria-busy="true"
                data-tabula-detail-loading
                class="space-y-2 py-4"
            >
                <div class="h-4 w-48 animate-pulse rounded bg-tabula-border" />
                <div class="h-3 w-full animate-pulse rounded bg-tabula-border" />
                <div class="h-3 w-2/3 animate-pulse rounded bg-tabula-border" />
            </div>

            <div
                v-else-if="error !== null"
                role="alert"
                data-tabula-detail-error
                class="flex items-center justify-between gap-3 rounded-md border border-rose-200 bg-rose-50 px-4 py-3 text-xs text-tabula-danger dark:border-rose-800/60 dark:bg-rose-950/40"
            >
                <span>{{ error }}</span>
                <button
                    type="button"
                    data-tabula-detail-retry
                    class="inline-flex min-h-8 items-center rounded border border-current px-2.5 py-1 font-medium"
                    @click="tableState.retryRowDetails(row._key)"
                >
                    Retry
                </button>
            </div>

            <div v-else-if="detail !== null" class="space-y-4">
                <div
                    v-if="detail.heading || detail.actions.length > 0"
                    class="flex flex-wrap items-center justify-between gap-2 border-b border-tabula-border pb-2.5"
                >
                    <h4 v-if="detail.heading" class="text-sm font-semibold text-tabula-text">
                        {{ detail.heading }}
                    </h4>
                    <div
                        v-if="detail.actions.length > 0"
                        class="ms-auto flex flex-wrap items-center gap-1.5"
                    >
                        <button
                            v-for="action in detail.actions"
                            :key="action.key"
                            type="button"
                            :data-tabula-detail-action="action.key"
                            class="inline-flex min-h-8 items-center rounded border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            :class="ACTION_VARIANT_CLASSES[action.variant]"
                            @click="onDetailAction(action)"
                        >
                            {{ action.label }}
                        </button>
                    </div>
                </div>

                <div v-if="sectionTabs.length > 0" role="tablist" class="flex flex-wrap gap-1 border-b border-tabula-border">
                    <button
                        v-for="tabName in sectionTabs"
                        :key="tabName"
                        type="button"
                        role="tab"
                        :aria-selected="selectedTab === tabName"
                        class="min-h-8 border-b-2 px-3 py-1 text-xs font-medium transition-colors"
                        :class="
                            selectedTab === tabName
                                ? 'border-tabula-accent text-tabula-accent'
                                : 'border-transparent text-tabula-muted hover:text-tabula-text'
                        "
                        @click="activeSectionTab = tabName"
                    >
                        {{ tabName }}
                    </button>
                </div>

                <div
                    v-for="section in visibleSections"
                    :key="section.key"
                    :data-tabula-detail-section="section.key"
                    class="space-y-2"
                >
                    <h5 v-if="section.title" class="text-xs font-semibold uppercase tracking-wide text-tabula-muted">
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
                            <p class="mt-0.5 text-base font-semibold tabular-nums text-tabula-text">{{ stat.value }}</p>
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
                        :is="resolveSectionComponent(section)"
                        v-else-if="section.type === 'component' && resolveSectionComponent(section) !== null"
                        v-bind="resolveSectionComponentProps(section)"
                        :row="row"
                        :invoke="
                            (interaction: string, payload?: Record<string, unknown>) =>
                                tableState.invokeCellInteraction(row._key, null, interaction, payload)
                        "
                    />

                    <div
                        v-else-if="section.type === 'sub_table' && resolveSectionSubTable(section) !== null"
                        :data-tabula-sub-table="section.key"
                    >
                        <EmbeddedDataTable
                            :initial="resolveSectionSubTable(section) ?? undefined"
                            :options="{ syncUrl: false }"
                            transport="fetch"
                            :components="components"
                            :ui="ui"
                            variant="embedded"
                        />
                    </div>
                </div>

                <div
                    v-for="[subKey, subPayload] in unreferencedSubTables"
                    :key="subKey"
                    :data-tabula-sub-table="subKey"
                >
                    <EmbeddedDataTable
                        :initial="subPayload"
                        :options="{ syncUrl: false }"
                        transport="fetch"
                        :components="components"
                        :ui="ui"
                        variant="embedded"
                    />
                </div>
            </div>
        </template>
    </div>
</template>
