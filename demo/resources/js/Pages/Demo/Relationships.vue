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
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type OrdersCells = TabulaCellRecord<RelationshipsOrdersTableCells>
type NotesCells = TabulaCellRecord<RelationshipsNotesTableCells>
type LabelsCells = TabulaCellRecord<RelationshipsLabelsTableCells>
type NestedProductsCells = TabulaCellRecord<RelationshipsNestedProductsTableCells>
type RelationshipTabKey = 'orders' | 'notes' | 'labels' | 'nested'

interface RelationshipTabMeta {
    key: RelationshipTabKey
    label: string
    badge: string
    summary: string
    relations: readonly string[]
}

const RELATIONSHIP_TABS: readonly RelationshipTabMeta[] = [
    {
        key: 'orders',
        label: 'Orders (All 12 Relations)',
        badge: 'Orders Hub',
        summary:
            'Exercises BelongsTo, HasOne, HasMany, BelongsToMany, HasManyThrough, HasOneThrough, MorphOne/Many, MorphToMany, and MorphedByMany on Order with zero N+1 queries.',
        relations: [
            'customer / team',
            'latestShipment (HasOne)',
            'items (HasMany)',
            'tags (BelongsToMany)',
            'invoices (HasManyThrough)',
            'notes (MorphMany)',
        ],
    },
    {
        key: 'notes',
        label: 'Polymorphic Notes (MorphTo)',
        badge: 'MorphTo',
        summary:
            'Displays morph-to polymorphic parent resolution across Order, Customer, and Invoice records with type filtering and search.',
        relations: ['notable (MorphTo)', 'author (BelongsTo)'],
    },
    {
        key: 'labels',
        label: 'Polymorphic Labels (MorphedByMany)',
        badge: 'MorphedByMany',
        summary:
            'Inspects shared semantic labels attached across polymorphic entities via inverse many-to-many morph pivots.',
        relations: ['orders (MorphedByMany)', 'customers (MorphedByMany)'],
    },
    {
        key: 'nested',
        label: 'Nested Products (Deep Dot-Notation)',
        badge: 'Nested Relations',
        summary:
            'Projects multi-hop dot-notation attributes (product.subcategory.category.name) with sortable and searchable joins.',
        relations: ['product.subcategory.category (BelongsTo chain)'],
    },
]

// Prop names match `DemoRelationshipsController@extraProps` exactly. A single
// transport is shared by all 4 sub-tables; `TableTransport.connect()` is generic
// over the bound row type, so the default (untyped-row) transport binds to each.
const props = defineProps<{
    relationshipsOrdersTable: TableInitialPayload<OrdersCells>
    notesTable?: TableInitialPayload<NotesCells> | undefined
    labelsTable?: TableInitialPayload<LabelsCells> | undefined
    nestedProductsTable?: TableInitialPayload<NestedProductsCells> | undefined
    transport?: TableTransport | undefined
}>()

const tablistRef = useTemplateRef<HTMLElement>('tablistEl')
const activeTab = shallowRef<RelationshipTabKey>('orders')

const activeTabMeta = computed<RelationshipTabMeta>(
    () => RELATIONSHIP_TABS.find((tab) => tab.key === activeTab.value) ?? RELATIONSHIP_TABS[0]!,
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
    const btn = tablistRef.value?.querySelector<HTMLButtonElement>(
        `button[data-relationship-tab="${target.key}"]`,
    )
    btn?.focus()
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
    <Head title="Eloquent Relationships — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Eloquent Relationships
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                All 12 Eloquent relationship types, nested dot-notation sorting/filtering, morph-to parents, and zero-N+1 <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">preventLazyLoading(true)</code> verification. See <strong>CSV &amp; XLSX Import / Export</strong> for XLSX multi-select &amp; ingestion.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.relationships" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div
                ref="tablistEl"
                role="tablist"
                data-testid="relationships-tablist"
                aria-label="Eloquent relationship sub-tables"
                class="flex flex-wrap gap-1.5"
            >
                <button
                    v-for="(tab, index) in RELATIONSHIP_TABS"
                    :id="`relationship-tab-${tab.key}`"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-relationship-tab="tab.key"
                    :aria-selected="activeTab === tab.key"
                    :aria-controls="`relationship-panel-${tab.key}`"
                    :tabindex="activeTab === tab.key ? 0 : -1"
                    class="inline-flex min-h-8 items-center rounded-lg border px-3 py-1 text-xs font-medium transition-colors"
                    :class="
                        activeTab === tab.key
                            ? 'border-indigo-600 bg-indigo-600 text-white shadow-2xs'
                            : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-slate-300 hover:bg-slate-100'
                    "
                    @click="selectTab(tab.key)"
                    @keydown="onTabKeydown($event, index)"
                >
                    {{ tab.label }}
                </button>
            </div>

            <span
                data-testid="active-relation-badge"
                class="inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
            >
                {{ activeTabMeta.badge }}
            </span>
        </div>

        <div
            :id="`relationship-panel-${activeTabMeta.key}`"
            role="tabpanel"
            :aria-labelledby="`relationship-tab-${activeTabMeta.key}`"
            class="space-y-4"
        >
            <DataTable
                v-if="activeTab === 'orders'"
                key="orders"
                :initial="props.relationshipsOrdersTable"
                :transport="props.transport"
            />
            <DataTable
                v-else-if="activeTab === 'notes' && props.notesTable !== undefined"
                key="notes"
                :initial="props.notesTable"
                :transport="props.transport"
            />
            <DataTable
                v-else-if="activeTab === 'labels' && props.labelsTable !== undefined"
                key="labels"
                :initial="props.labelsTable"
                :transport="props.transport"
            />
            <DataTable
                v-else-if="activeTab === 'nested' && props.nestedProductsTable !== undefined"
                key="nested"
                :initial="props.nestedProductsTable"
                :transport="props.transport"
            />
            <p v-else class="rounded-xl border border-slate-200 bg-white p-6 text-xs text-slate-600">
                Sub-table payload unavailable for {{ activeTabMeta.label }}.
            </p>

            <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
                <summary class="cursor-pointer select-none px-4 py-3 text-xs font-semibold text-slate-800 hover:bg-slate-50/80 sm:px-5">
                    Active Relationship Graph &amp; Eager-Load Notes
                </summary>
                <div
                    data-testid="relationships-active-info"
                    class="space-y-2 border-t border-slate-200 px-4 py-3 text-xs text-slate-600 sm:px-5"
                >
                    <p>{{ activeTabMeta.summary }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        <span
                            v-for="rel in activeTabMeta.relations"
                            :key="rel"
                            class="rounded bg-slate-100 px-2 py-0.5 font-mono text-[11px] text-slate-800"
                        >
                            {{ rel }}
                        </span>
                    </div>
                </div>
            </details>
        </div>
    </section>
</template>
