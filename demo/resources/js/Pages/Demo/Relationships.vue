<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, shallowRef, useTemplateRef } from 'vue'
import {
    DataTable,
    type TableInitialPayload,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type {
    RelationshipsLabelsTableCells,
    RelationshipsNestedProductsTableCells,
    RelationshipsNotesTableCells,
    RelationshipsOrdersTableCells,
    RelationshipsXlsxModesTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type OrdersCells = TabulaCellRecord<RelationshipsOrdersTableCells>
type NotesCells = TabulaCellRecord<RelationshipsNotesTableCells>
type LabelsCells = TabulaCellRecord<RelationshipsLabelsTableCells>
type NestedProductsCells = TabulaCellRecord<RelationshipsNestedProductsTableCells>
type XlsxModesCells = TabulaCellRecord<RelationshipsXlsxModesTableCells>
type AnyRelationshipPayload = TableInitialPayload<Record<string, unknown>>

type RelationshipTabKey = 'orders' | 'notes' | 'labels' | 'nested' | 'xlsxModes'

interface RelationshipTabMeta {
    key: RelationshipTabKey
    label: string
    badge: string
    summary: string
    relations: readonly string[]
    lookupSheets: readonly string[]
}

const RELATIONSHIP_TABS: readonly RelationshipTabMeta[] = [
    {
        key: 'orders',
        label: 'Orders Matrix',
        badge: '27 cols · 9 relation types',
        summary:
            'Inline editing across HasOne (createIfMissing), BelongsTo, HasMany, BelongsToMany (pivot role), HasOneThrough, HasManyThrough, MorphOne (createIfMissing), MorphMany, and MorphToMany (pivot priority), plus ExpandableRow OrderLineItemsTable.',
        relations: [
            'HasOne',
            'BelongsTo',
            'HasMany',
            'BelongsToMany',
            'HasOneThrough',
            'HasManyThrough',
            'MorphOne',
            'MorphMany',
            'MorphToMany',
        ],
        lookupSheets: ['Ref_Teams', 'Ref_Customers', 'Ref_Tags', 'Ref_Labels', 'Ref_ManagerRegion'],
    },
    {
        key: 'notes',
        label: 'Order Notes',
        badge: '3 cols · MorphTo',
        summary:
            'Polymorphic MorphTo target switching across Order and Customer (or nullable dissociation), polymorphic target summary editing, and unloaded-safe withMorph() nested editing on notable.customer.company.',
        relations: ['MorphTo (notable -> Order | Customer)', 'withMorph (notable.customer.company)'],
        lookupSheets: ['Ref_Notable'],
    },
    {
        key: 'labels',
        label: 'Catalog Labels',
        badge: '3 cols · MorphedByMany',
        summary:
            'Inverse polymorphic MorphedByMany multi-select order syncing on CatalogLabel, inline catalog_labelables.priority updates, CountColumn order counts, and wildcard order_numbers badges.',
        relations: ['MorphedByMany (labeledOrders)', 'Inverse Pivot (priority)', 'CountColumn'],
        lookupSheets: ['Ref_Orders'],
    },
    {
        key: 'nested',
        label: 'Nested Products',
        badge: '3 cols · Nested Categories',
        summary:
            'Two-level hierarchical CatalogCategory > CatalogSubcategory multi-select syncing via syncNestedRelation(), parent category syncing, and formatted exportHierarchy() breadcrumb pills.',
        relations: [
            'BelongsToMany (categories)',
            'Nested (categories.subcategories)',
            'exportHierarchy()',
        ],
        lookupSheets: ['Ref_Categories', 'Ref_Subcategories'],
    },
    {
        key: 'xlsxModes',
        label: 'XLSX Multi-Select (FEAT-11)',
        badge: 'Slots · ChildSheet · Matrix',
        summary:
            'Switch between XlsxMultiSelectMode::Slots (Order Tags [1..5]), ChildSheet (Rel_OrderItems & Rel_OrderTags), Matrix (Matrix_Tags), and Delimited layouts with freezeHeaderRow(), autoFilter(), Ref_* lookup worksheets, and round-trip multi-sheet import.',
        relations: [
            'XlsxMultiSelectMode::Slots',
            'XlsxChildSheet (Rel_OrderItems / Rel_OrderTags)',
            'XlsxMultiSelectMode::Matrix (Matrix_Tags)',
        ],
        lookupSheets: ['Ref_Teams', 'Ref_Tags', 'Rel_OrderItems', 'Rel_OrderTags', 'Matrix_Tags'],
    },
]

const XLSX_LAYOUT_MODES = [
    {
        mode: 'slots',
        title: 'Slots Layout',
        api: 'XlsxMultiSelectMode::Slots / exportSlots(3, 5)',
        description:
            'Expands tags into Order Tags [1], Order Tags [2], Order Tags [3] columns with Ref_Tags OOXML dropdown validation per slot.',
    },
    {
        mode: 'child_sheet',
        title: 'ChildSheet Layout',
        api: 'XlsxMultiSelectMode::ChildSheet / XlsxChildSheet',
        description:
            'Normalizes 1:N order items and M:N tags onto dedicated Rel_OrderItems and Rel_OrderTags worksheets linked by Order #.',
    },
    {
        mode: 'matrix',
        title: 'Matrix Layout',
        api: 'XlsxMultiSelectMode::Matrix / exportMatrix()',
        description:
            'Builds a pivot Matrix_Tags worksheet with boolean membership indicators for each order and tag slug.',
    },
] as const

const props = defineProps<{
    relationshipsOrdersTable: TableInitialPayload<OrdersCells>
    notesTable?: TableInitialPayload<NotesCells> | undefined
    labelsTable?: TableInitialPayload<LabelsCells> | undefined
    nestedProductsTable?: TableInitialPayload<NestedProductsCells> | undefined
    relationshipsNotesTable?: TableInitialPayload<NotesCells> | undefined
    relationshipsLabelsTable?: TableInitialPayload<LabelsCells> | undefined
    relationshipsNestedProductsTable?: TableInitialPayload<NestedProductsCells> | undefined
    relationshipsXlsxModesTable?: TableInitialPayload<XlsxModesCells> | undefined
    transport?: TableTransport<any> | undefined
}>()

const tablistRef = useTemplateRef<HTMLElement>('tablistEl')
const activeTab = shallowRef<RelationshipTabKey>('orders')

const activeTabMeta = computed<RelationshipTabMeta>(
    () => RELATIONSHIP_TABS.find((tab) => tab.key === activeTab.value) ?? RELATIONSHIP_TABS[0]!,
)

const activePayload = computed<AnyRelationshipPayload | undefined>(() => {
    switch (activeTab.value) {
        case 'orders':
            return props.relationshipsOrdersTable
        case 'notes':
            return props.notesTable ?? props.relationshipsNotesTable
        case 'labels':
            return props.labelsTable ?? props.relationshipsLabelsTable
        case 'nested':
            return props.nestedProductsTable ?? props.relationshipsNestedProductsTable
        case 'xlsxModes':
            return props.relationshipsXlsxModesTable
    }
})

const xlsxTemplateUrl = computed<string | null>(() => {
    const endpoint = activePayload.value?.endpoints.import_template
    if (typeof endpoint !== 'string' || endpoint.trim() === '') {
        return null
    }
    return `${endpoint}${endpoint.includes('?') ? '&' : '?'}format=xlsx`
})

const canDownloadXlsxTemplate = computed(
    () => xlsxTemplateUrl.value !== null && activePayload.value?.schema.imports !== null,
)

function selectTab(key: RelationshipTabKey): void {
    activeTab.value = key
}

function focusTabByIndex(index: number): void {
    const target = RELATIONSHIP_TABS[index]
    if (!target) {
        return
    }
    activeTab.value = target.key
    const button = tablistRef.value?.querySelector<HTMLButtonElement>(
        `button[data-relationship-tab="${target.key}"]`,
    )
    button?.focus()
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        event.preventDefault()
        focusTabByIndex((index + 1) % RELATIONSHIP_TABS.length)
        return
    }

    if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        event.preventDefault()
        focusTabByIndex((index - 1 + RELATIONSHIP_TABS.length) % RELATIONSHIP_TABS.length)
        return
    }

    if (event.key === 'Home') {
        event.preventDefault()
        focusTabByIndex(0)
        return
    }

    if (event.key === 'End') {
        event.preventDefault()
        focusTabByIndex(RELATIONSHIP_TABS.length - 1)
    }
}
</script>

<template>
    <Head title="Relationships — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M8 Relationships Showcase
                </span>
                <span class="text-xs font-medium text-slate-600">
                    12 Relationship Types · 42 Live Columns · Multi-Sheet XLSX Ref_* Dropdowns · Slots / ChildSheet / Matrix
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Eloquent &amp; Hierarchical Relationships
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Explore three live column/cell examples for all 11 Eloquent relationship types plus nested
                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">categories → subcategories</code>
                and <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">FEAT-11</code> XLSX multi-select layouts across five showcase tables, complete with multi-sheet
                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">.xlsx</code>
                exports (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">Ref_*</code> lookup dropdowns) and round-trip CSV/XLSX imports.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.relationships" />

        <div class="space-y-4">
            <div
                ref="tablistEl"
                role="tablist"
                aria-label="Relationships showcase tables"
                data-testid="relationships-tablist"
                class="flex flex-wrap gap-2"
            >
                <button
                    v-for="(tab, index) in RELATIONSHIP_TABS"
                    :id="`relationships-tab-${tab.key}`"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-relationship-tab="tab.key"
                    :aria-selected="activeTab === tab.key"
                    :aria-controls="`relationships-panel-${tab.key}`"
                    :tabindex="activeTab === tab.key ? 0 : -1"
                    class="inline-flex min-h-10 items-center gap-2 rounded-xl border px-3.5 py-2 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600"
                    :class="
                        activeTab === tab.key
                            ? 'border-indigo-600 bg-indigo-600 text-white shadow-xs'
                            : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 hover:bg-slate-50 hover:text-slate-950'
                    "
                    @click="selectTab(tab.key)"
                    @keydown="onTabKeydown($event, index)"
                >
                    <span class="font-semibold">{{ tab.label }}</span>
                    <span
                        class="rounded-full px-2 py-0.5 font-mono text-[11px]"
                        :class="
                            activeTab === tab.key
                                ? 'bg-indigo-500 text-white'
                                : 'bg-slate-100 text-slate-700'
                        "
                    >
                        {{ tab.badge }}
                    </span>
                </button>
            </div>

            <div
                :id="`relationships-panel-${activeTabMeta.key}`"
                role="tabpanel"
                :aria-labelledby="`relationships-tab-${activeTabMeta.key}`"
                tabindex="0"
                class="space-y-4 focus-visible:outline-2 focus-visible:outline-indigo-600"
            >
                <aside
                    aria-label="Active relationship table details and XLSX template"
                    data-testid="relationships-active-info"
                    class="rounded-xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-3.5 text-xs text-slate-700 shadow-2xs sm:px-5"
                >
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div class="min-w-0 space-y-2">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    data-testid="relationships-persona-badge"
                                    class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-semibold ring-1 ring-inset"
                                    :class="
                                        canDownloadXlsxTemplate
                                            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                                            : 'bg-slate-100 text-slate-700 ring-slate-200'
                                    "
                                >
                                    {{
                                        canDownloadXlsxTemplate
                                            ? 'Interactive Mode (Admin / Manager)'
                                            : 'Read-Only Mode (Viewer / Guest)'
                                    }}
                                </span>
                                <span
                                    v-for="relation in activeTabMeta.relations"
                                    :key="relation"
                                    data-testid="active-relation-badge"
                                    class="inline-flex items-center rounded-md bg-white px-2 py-0.5 font-mono text-[11px] font-medium text-indigo-900 ring-1 ring-inset ring-indigo-200/80"
                                >
                                    {{ relation }}
                                </span>
                            </div>

                            <p class="leading-relaxed text-slate-700">
                                {{ activeTabMeta.summary }}
                            </p>

                            <p class="text-[11px] text-slate-600">
                                <strong class="font-semibold text-slate-800">XLSX Lookup Worksheets:</strong>
                                <span class="ms-1 font-mono">{{ activeTabMeta.lookupSheets.join(', ') }}</span>
                                <span class="mx-1.5" aria-hidden="true">·</span>
                                <span v-if="canDownloadXlsxTemplate">
                                    Admin and Manager personas can inline-edit all relation cells and import CSV or multi-sheet XLSX files.
                                </span>
                                <span v-else>
                                    Viewer and Guest personas have read-only access (inline edits and imports enforce 403).
                                </span>
                            </p>
                        </div>

                        <div class="shrink-0">
                            <a
                                v-if="canDownloadXlsxTemplate && xlsxTemplateUrl !== null"
                                :href="xlsxTemplateUrl"
                                data-testid="xlsx-import-template-link"
                                download
                                class="inline-flex min-h-9 items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white shadow-2xs transition-colors hover:bg-indigo-700 focus-visible:outline-2 focus-visible:outline-indigo-600"
                            >
                                Download XLSX Import Template (Ref_* Dropdowns)
                            </a>
                            <p
                                v-else
                                data-testid="xlsx-import-template-readonly"
                                class="inline-flex min-h-9 items-center rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs font-medium text-slate-700"
                            >
                                Switch to Admin or Manager in the persona bar to download XLSX import templates &amp; import rows.
                            </p>
                        </div>
                    </div>
                </aside>

                <section
                    v-if="activeTab === 'xlsxModes'"
                    data-testid="xlsx-modes-explainer"
                    aria-label="XLSX multi-select worksheet layouts"
                    class="grid grid-cols-1 gap-3 md:grid-cols-3"
                >
                    <article
                        v-for="item in XLSX_LAYOUT_MODES"
                        :key="item.mode"
                        :data-xlsx-mode-card="item.mode"
                        class="space-y-1.5 rounded-xl border border-slate-200 bg-white p-3.5 text-xs shadow-2xs"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-1.5">
                            <h2 class="font-semibold text-slate-900">{{ item.title }}</h2>
                            <span class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-indigo-800">
                                {{ item.mode }}
                            </span>
                        </div>
                        <code class="block font-mono text-[11px] text-slate-700">{{ item.api }}</code>
                        <p class="text-slate-600">{{ item.description }}</p>
                    </article>
                </section>

                <DataTable
                    v-if="activePayload"
                    :key="activeTab"
                    :initial="activePayload"
                    :transport="props.transport"
                />
            </div>
        </div>
    </section>
</template>
