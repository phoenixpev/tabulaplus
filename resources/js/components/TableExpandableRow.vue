<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    onScopeDispose,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue'
import type {
    DataTableUiClasses,
    TableComponentEntry,
    UseServerTableReturn,
} from '../types/components'
import type { ActionSchema } from '../types/schema'
import type {
    ApprovalTrailSectionData,
    ChangeHistorySectionData,
    RowDetailPayload,
    RowDetailSection,
    TableInitialPayload,
    TableRow,
} from '../types/wire'
import { extractApprovalTrailData } from '../utils/approvals'
import { escapeSelectorAttr } from '../utils/dom'
import { isPlainRecord } from '../utils/guards'
import { computeRovingIndex } from '../utils/menuKeyboard'
import { resolveSubTableKey } from '../utils/rowDetail'
import {
    ACTION_VARIANT_CLASSES,
    resolveRowActionDisabledReason,
    resolveRowActionLabel,
} from './rowHelpers'
import TableDetailSection from '@tabula/components/TableDetailSection.vue'

const EmbeddedDataTable = defineAsyncComponent(() => import('@tabula/components/DataTable.vue'))
const TableApprovalTrail = defineAsyncComponent(
    () => import('@tabula/components/TableApprovalTrail.vue'),
)
const TableChangeHistoryPanel = defineAsyncComponent(
    () => import('@tabula/components/TableChangeHistoryPanel.vue'),
)

function extractChangeHistoryData(section: RowDetailSection): ChangeHistorySectionData {
    const raw = isPlainRecord(section.data) ? section.data : {}
    return {
        per_page:
            typeof raw['per_page'] === 'number' && Number.isFinite(raw['per_page'])
                ? raw['per_page']
                : 20,
        show_point_in_time_diff: raw['show_point_in_time_diff'] !== false,
        lazy: raw['lazy'] !== false,
    }
}

interface DetailNestedTab {
    key: string
    label: string
    sections: RowDetailSection[]
}

function extractDetailTabs(section: RowDetailSection): DetailNestedTab[] {
    const rawTabs = section.data['tabs']
    if (!Array.isArray(rawTabs)) {
        return []
    }
    const tabs: DetailNestedTab[] = []
    for (const entry of rawTabs) {
        if (!isPlainRecord(entry)) {
            continue
        }
        const key = typeof entry['key'] === 'string' ? entry['key'] : ''
        if (key === '') {
            continue
        }
        const label =
            typeof entry['label'] === 'string' && entry['label'] !== ''
                ? entry['label']
                : key
        const rawSections = Array.isArray(entry['sections']) ? entry['sections'] : []
        const sections = rawSections.filter(isPlainRecord) as unknown as RowDetailSection[]
        tabs.push({ key, label, sections })
    }
    return tabs
}

function sectionMatchesSubTable(section: RowDetailSection, targetKey: string): boolean {
    if (section.type === 'sub_table') {
        return resolveSubTableKey(section) === targetKey || section.key === targetKey
    }
    if (section.type === 'tabs') {
        return extractDetailTabs(section).some((tab) =>
            tab.sections.some((child) => sectionMatchesSubTable(child, targetKey)),
        )
    }
    return false
}

function collectReferencedSubTables(
    sections: readonly RowDetailSection[],
    referenced: Set<string>,
): void {
    for (const section of sections) {
        if (section.type === 'sub_table') {
            referenced.add(resolveSubTableKey(section))
        } else if (section.type === 'tabs') {
            for (const tab of extractDetailTabs(section)) {
                collectReferencedSubTables(tab.sections, referenced)
            }
        }
    }
}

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

const instanceId = useId()
const detailRootEl = useTemplateRef<HTMLElement>('detailRootEl')
const activeSectionTab = shallowRef<string | null>(null)
const activeNestedTabs = shallowRef<Record<string, string>>({})
const highlightedSubTableKey = shallowRef<string | null>(null)

let subTableHighlightTimer: ReturnType<typeof setTimeout> | undefined
let focusSeq = 0

function clearSubTableHighlightTimer(): void {
    if (subTableHighlightTimer !== undefined) {
        clearTimeout(subTableHighlightTimer)
        subTableHighlightTimer = undefined
    }
}

onScopeDispose(() => {
    clearSubTableHighlightTimer()
})

watch(
    () => row._key,
    () => {
        focusSeq++
        activeSectionTab.value = null
        activeNestedTabs.value = {}
        highlightedSubTableKey.value = null
        clearSubTableHighlightTimer()
    },
)

watch([activeSectionTab, activeNestedTabs], () => {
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

const approvalTrailBySectionKey = computed<ReadonlyMap<string, ApprovalTrailSectionData>>(() => {
    const map = new Map<string, ApprovalTrailSectionData>()
    for (const sec of visibleSections.value) {
        if (sec.type === 'approval_trail') {
            const parsed = extractApprovalTrailData(sec)
            if (parsed !== null) {
                map.set(sec.key, parsed)
            }
        }
    }
    return map
})

function canRenderChangeHistorySection(section: RowDetailSection): boolean {
    if (section.type !== 'change_history') {
        return false
    }
    return (
        tableState.schema.value.capabilities.change_history !== false &&
        tableState.schema.value.change_history?.enabled === true &&
        Boolean(tableState.endpoints.value.row_history)
    )
}

const unreferencedSubTables = computed<Array<[string, TableInitialPayload]>>(() => {
    const subTables = detail.value?.sub_tables
    if (!subTables) {
        return []
    }
    const referenced = new Set<string>()
    collectReferencedSubTables(detail.value?.sections ?? [], referenced)
    return Object.entries(subTables).filter(([key]) => !referenced.has(key))
})

function resolveSelectedNestedTab(sectionKey: string, tabs: readonly DetailNestedTab[]): string | null {
    if (tabs.length === 0) {
        return null
    }
    const current = activeNestedTabs.value[sectionKey]
    if (current && tabs.some((tab) => tab.key === current)) {
        return current
    }
    return tabs[0]?.key ?? null
}

function selectNestedTab(sectionKey: string, tabKey: string): void {
    activeNestedTabs.value = {
        ...activeNestedTabs.value,
        [sectionKey]: tabKey,
    }
}

function onFlatTabKeydown(event: KeyboardEvent, currentIndex: number): void {
    const tabs = sectionTabs.value
    const nextIndex = computeRovingIndex(event.key, currentIndex, tabs.length, {
        orientation: 'horizontal',
        rtl: tableState.schema.value.dir === 'rtl',
    })
    if (nextIndex === null) {
        return
    }
    const nextTab = tabs[nextIndex]
    if (nextTab === undefined) {
        return
    }
    event.preventDefault()
    activeSectionTab.value = nextTab
    const tablist = (event.currentTarget as HTMLElement | null)?.closest('[role="tablist"]')
    const buttons = tablist?.querySelectorAll<HTMLButtonElement>('[role="tab"]')
    buttons?.[nextIndex]?.focus()
}

function onNestedTabKeydown(
    event: KeyboardEvent,
    sectionKey: string,
    tabs: readonly DetailNestedTab[],
    currentIndex: number,
): void {
    const nextIndex = computeRovingIndex(event.key, currentIndex, tabs.length, {
        orientation: 'horizontal',
        rtl: tableState.schema.value.dir === 'rtl',
    })
    if (nextIndex === null) {
        return
    }
    const nextTab = tabs[nextIndex]
    if (!nextTab) {
        return
    }
    event.preventDefault()
    selectNestedTab(sectionKey, nextTab.key)
    const tablist = (event.currentTarget as HTMLElement | null)?.closest('[role="tablist"]')
    const buttons = tablist?.querySelectorAll<HTMLButtonElement>('[role="tab"]')
    buttons?.[nextIndex]?.focus()
}

watch(
    () => [detail.value, tableState.detailFocusTarget.value] as const,
    async ([currentDetail, target]) => {
        if (!currentDetail || !target || target.rowKey !== row._key) {
            return
        }

        const seq = ++focusSeq

        if (target.detailTab) {
            const lowerTargetTab = target.detailTab.toLowerCase()
            const matchedFlat = sectionTabs.value.find(
                (tab) => tab === target.detailTab || tab.toLowerCase() === lowerTargetTab,
            )
            if (matchedFlat) {
                activeSectionTab.value = matchedFlat
            }
        } else if (target.subTableKey) {
            const containingFlat = currentDetail.sections.find(
                (sec) => sec.tab && sectionMatchesSubTable(sec, target.subTableKey!),
            )
            if (containingFlat?.tab) {
                activeSectionTab.value = containingFlat.tab
            }
        }

        const nextNested: Record<string, string> = { ...activeNestedTabs.value }
        let nestedChanged = false
        for (const section of currentDetail.sections) {
            if (section.type !== 'tabs') {
                continue
            }
            const tabs = extractDetailTabs(section)
            if (tabs.length === 0) {
                continue
            }
            let matchedTab: DetailNestedTab | undefined
            if (target.detailTab) {
                const lowerTargetTab = target.detailTab.toLowerCase()
                matchedTab = tabs.find(
                    (tab) =>
                        tab.key === target.detailTab ||
                        tab.label.toLowerCase() === lowerTargetTab,
                )
            }
            if (!matchedTab && target.subTableKey) {
                matchedTab = tabs.find((tab) =>
                    tab.sections.some((child) =>
                        sectionMatchesSubTable(child, target.subTableKey!),
                    ),
                )
            }
            if (matchedTab && nextNested[section.key] !== matchedTab.key) {
                nextNested[section.key] = matchedTab.key
                nestedChanged = true
            }
        }
        if (nestedChanged) {
            activeNestedTabs.value = nextNested
        }

        if (target.subTableKey) {
            const subKey = target.subTableKey
            highlightedSubTableKey.value = subKey
            clearSubTableHighlightTimer()
            subTableHighlightTimer = setTimeout(() => {
                highlightedSubTableKey.value = null
                subTableHighlightTimer = undefined
            }, 2500)

            await nextTick()
            if (
                seq !== focusSeq ||
                tableState.detailFocusTarget.value?.rowKey !== row._key
            ) {
                return
            }

            const escaped = escapeSelectorAttr(subKey)
            const prefixedEscaped = escapeSelectorAttr(`sub_table:${subKey}`)
            const root = detailRootEl.value
            const subEl =
                root?.querySelector<HTMLElement>(`[data-tabula-sub-table-key="${escaped}"]`) ??
                root?.querySelector<HTMLElement>(`[data-tabula-sub-table="${escaped}"]`) ??
                root?.querySelector<HTMLElement>(`[data-tabula-sub-table="${prefixedEscaped}"]`)
            subEl?.scrollIntoView?.({ block: 'nearest', behavior: 'smooth' })
        }
    },
    { immediate: true },
)

async function onDetailAction(action: ActionSchema): Promise<void> {
    await tableState.triggerAction(action, 'detail', row)
}
</script>

<template>
    <div ref="detailRootEl" data-tabula-row-detail class="space-y-4 text-start text-sm text-tabula-text">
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
                            :disabled="resolveRowActionDisabledReason(action, row) !== null"
                            :title="resolveRowActionDisabledReason(action, row) ?? undefined"
                            class="inline-flex min-h-8 items-center rounded border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                            :class="ACTION_VARIANT_CLASSES[action.variant]"
                            @click="onDetailAction(action)"
                        >
                            {{ resolveRowActionLabel(action, row) }}
                        </button>
                    </div>
                </div>

                <div
                    v-if="sectionTabs.length > 0"
                    role="tablist"
                    class="flex flex-wrap gap-1 border-b border-tabula-border"
                >
                    <button
                        v-for="(tabName, tabIdx) in sectionTabs"
                        :key="tabName"
                        type="button"
                        role="tab"
                        :aria-selected="selectedTab === tabName"
                        :tabindex="selectedTab === tabName ? 0 : -1"
                        :data-tabula-detail-tab="tabName"
                        class="min-h-8 border-b-2 px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            selectedTab === tabName
                                ? 'border-tabula-accent text-tabula-accent'
                                : 'border-transparent text-tabula-muted hover:text-tabula-text'
                        "
                        @click="activeSectionTab = tabName"
                        @keydown="onFlatTabKeydown($event, tabIdx)"
                    >
                        {{ tabName }}
                    </button>
                </div>

                <template v-for="section in visibleSections" :key="section.key">
                    <div
                        v-if="section.type === 'tabs'"
                        :data-tabula-detail-section="section.key"
                        class="space-y-3"
                    >
                        <div
                            v-if="extractDetailTabs(section).length > 0"
                            role="tablist"
                            class="flex flex-wrap gap-1 border-b border-tabula-border"
                        >
                            <button
                                v-for="(nestedTab, nestedIdx) in extractDetailTabs(section)"
                                :key="nestedTab.key"
                                :id="`${instanceId}-tab-${section.key}-${nestedTab.key}`"
                                type="button"
                                role="tab"
                                :aria-selected="resolveSelectedNestedTab(section.key, extractDetailTabs(section)) === nestedTab.key"
                                :aria-controls="`${instanceId}-panel-${section.key}-${nestedTab.key}`"
                                :tabindex="resolveSelectedNestedTab(section.key, extractDetailTabs(section)) === nestedTab.key ? 0 : -1"
                                :data-tabula-detail-tab="nestedTab.key"
                                class="min-h-8 border-b-2 px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="
                                    resolveSelectedNestedTab(section.key, extractDetailTabs(section)) === nestedTab.key
                                        ? 'border-tabula-accent text-tabula-accent'
                                        : 'border-transparent text-tabula-muted hover:text-tabula-text'
                                "
                                @click="selectNestedTab(section.key, nestedTab.key)"
                                @keydown="onNestedTabKeydown($event, section.key, extractDetailTabs(section), nestedIdx)"
                            >
                                {{ nestedTab.label }}
                            </button>
                        </div>

                        <template
                            v-for="nestedTab in extractDetailTabs(section)"
                            :key="nestedTab.key"
                        >
                            <div
                                v-if="resolveSelectedNestedTab(section.key, extractDetailTabs(section)) === nestedTab.key"
                                :id="`${instanceId}-panel-${section.key}-${nestedTab.key}`"
                                role="tabpanel"
                                :aria-labelledby="`${instanceId}-tab-${section.key}-${nestedTab.key}`"
                                class="space-y-4"
                            >
                                <template
                                    v-for="childSection in nestedTab.sections"
                                    :key="childSection.key"
                                >
                                    <div
                                        v-if="
                                            childSection.type === 'approval_trail' &&
                                            extractApprovalTrailData(childSection) !== null
                                        "
                                        :data-tabula-detail-section="childSection.key"
                                        class="space-y-2"
                                    >
                                        <h5
                                            v-if="childSection.title"
                                            class="text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                                        >
                                            {{ childSection.title }}
                                        </h5>
                                        <TableApprovalTrail
                                            :data="extractApprovalTrailData(childSection)!"
                                            :locale="tableState.schema.value.locale"
                                            :timezone="tableState.schema.value.timezone"
                                        />
                                    </div>
                                    <div
                                        v-else-if="canRenderChangeHistorySection(childSection)"
                                        :data-tabula-detail-section="childSection.key"
                                        class="space-y-2"
                                    >
                                        <h5
                                            v-if="childSection.title"
                                            class="text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                                        >
                                            {{ childSection.title }}
                                        </h5>
                                        <TableChangeHistoryPanel
                                            :table="tableState"
                                            :row-key="row._key"
                                            :section-data="extractChangeHistoryData(childSection)"
                                            :ui="ui"
                                        />
                                    </div>
                                    <TableDetailSection
                                        v-else
                                        :table="tableState"
                                        :row="row"
                                        :detail="detail"
                                        :section="childSection"
                                        :components="components"
                                        :ui="ui"
                                        :highlighted-sub-table-key="highlightedSubTableKey"
                                    />
                                </template>
                            </div>
                        </template>
                    </div>

                    <div
                        v-else-if="
                            section.type === 'approval_trail' &&
                            approvalTrailBySectionKey.has(section.key)
                        "
                        :data-tabula-detail-section="section.key"
                        class="space-y-2"
                    >
                        <h5
                            v-if="section.title"
                            class="text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                        >
                            {{ section.title }}
                        </h5>
                        <TableApprovalTrail
                            :data="approvalTrailBySectionKey.get(section.key)!"
                            :locale="tableState.schema.value.locale"
                            :timezone="tableState.schema.value.timezone"
                        />
                    </div>

                    <div
                        v-else-if="canRenderChangeHistorySection(section)"
                        :data-tabula-detail-section="section.key"
                        class="space-y-2"
                    >
                        <h5
                            v-if="section.title"
                            class="text-xs font-semibold uppercase tracking-wide text-tabula-muted"
                        >
                            {{ section.title }}
                        </h5>
                        <TableChangeHistoryPanel
                            :table="tableState"
                            :row-key="row._key"
                            :section-data="extractChangeHistoryData(section)"
                            :ui="ui"
                        />
                    </div>

                    <TableDetailSection
                        v-else
                        :table="tableState"
                        :row="row"
                        :detail="detail"
                        :section="section"
                        :components="components"
                        :ui="ui"
                        :highlighted-sub-table-key="highlightedSubTableKey"
                    />
                </template>

                <div
                    v-for="[subKey, subPayload] in unreferencedSubTables"
                    :key="subKey"
                    :data-tabula-sub-table="subKey"
                    :data-tabula-sub-table-key="subKey"
                    :class="
                        highlightedSubTableKey === subKey
                            ? 'rounded-tabula ring-2 ring-tabula-accent/60 transition-shadow'
                            : undefined
                    "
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
