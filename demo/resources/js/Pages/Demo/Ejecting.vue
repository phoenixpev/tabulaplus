<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef } from 'vue'
import type { TableInitialPayload, TableRow, TableTransport } from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import ComposedTableShell from '@/components/tabula/ComposedTableShell.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoEjectionReference, TabulaCellRecord } from '@/types/demo'
import type { ThemingShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ThemingCells = TabulaCellRecord<ThemingShowcaseTableCells>

interface ExportGroupCard {
    key: 'core-layout' | 'overlays-modals' | 'cells' | 'lazy-views' | 'headless-composables'
    title: string
    importPath: string
    description: string
    exports: readonly string[]
}

const EXPORT_GROUP_CARDS: readonly ExportGroupCard[] = [
    {
        key: 'core-layout',
        title: 'Core Layout',
        importPath: '@tabula',
        description:
            'Assemble full or partial tables with built-in toolbar, filter bars, data grid, skeletons, error banners, and pagination.',
        exports: [
            'DataTable',
            'DataTableContent',
            'TableToolbar',
            'TableFilters',
            'TableFilterChips',
            'TableGrid',
            'TableSkeleton',
            'TableErrorBanner',
            'TablePagination',
            'TableBulkBar',
        ],
    },
    {
        key: 'overlays-modals',
        title: 'Overlays & Modals',
        importPath: '@tabula',
        description:
            'Action dialogs, slide-over detail drawers, CSV/XLSX export/import modals, command palette, batch bar, and realtime banners.',
        exports: [
            'TableActionModal',
            'TableSlideOverDrawer',
            'TableExportModal',
            'TableImportModal',
            'TableColumnCustomizer',
            'TableCommandPalette',
            'TableBatchEditBar',
            'TableRealtimeBanner',
        ],
    },
    {
        key: 'cells',
        title: 'Built-in Cells',
        importPath: '@tabula',
        description: '24+ built-in display and inline-editing cell components ready for composition.',
        exports: [
            'CodeCell',
            'AvatarCell',
            'StackCell',
            'BadgeCell',
            'EnumCell',
            'StatusDotCell',
            'MoneyCell',
            'EditableTextCell',
            'EditableMoneyCell',
            'MaskedTextCell',
        ],
    },
    {
        key: 'lazy-views',
        title: 'Lazy View Modes',
        importPath: '@tabula',
        description: 'Async-chunked alternate views loaded only when activated by the user.',
        exports: [
            'TableGridView',
            'TableListView',
            'TableKanbanView',
            'TableCalendarView',
            'TableTimelineView',
            'TableMapView',
            'TableTreeGridView',
            'TableGanttView',
        ],
    },
    {
        key: 'headless-composables',
        title: 'Headless & Composables',
        importPath: '@tabula / @tabula/headless',
        description: 'Zero-UI state, transport, link bus, and preference composables.',
        exports: [
            'useServerTable',
            'useHeadlessTable',
            'useTableLinkBus',
            'useTabulaContext',
            'provideTabulaCellEnv',
        ],
    },
]

const props = defineProps<{
    composedTable: TableInitialPayload<ThemingCells>
    ejectionReference: DemoEjectionReference
    composedTransport?: TableTransport<TableRow<ThemingCells>> | undefined
}>()

const copiedVite = shallowRef(false)
let copyTimer: ReturnType<typeof setTimeout> | undefined
onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

const composedInitial = computed<TableInitialPayload<ThemingCells>>(() => ({
    ...props.composedTable,
    schema: {
        ...props.composedTable.schema,
        name: 'theming_composed',
    },
}))

async function copyViteConfig(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(props.ejectionReference.viteConfigSnippet)
        copiedVite.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedVite.value = false
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore gracefully.
    }
}
</script>

<template>
    <Head title="Composing &amp; Ejecting — Tabula Showcase" />

    <section data-testid="composed-primitives-section" class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Composing Primitives &amp; Ejecting Components
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Assemble custom shells directly from <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">@tabula</code> primitives or eject vendor components into your app via <code class="font-mono text-xs">tabula:eject</code> &amp; Vite plugin aliases.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.ejecting" />

        <div data-testid="composed-table-shell">
            <ComposedTableShell
                :initial="composedInitial"
                :transport="props.composedTransport"
            />
        </div>

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                @tabula Exports Catalog &amp; Vite Ejection CLI Reference
            </summary>

            <div class="space-y-6 border-t border-slate-200 p-4 sm:p-5">
                <section data-testid="tabula-exports-catalog" class="space-y-3">
                    <h2 class="text-sm font-semibold text-slate-900">@tabula Exports Catalog</h2>
                    <div class="grid grid-cols-1 gap-3 md:grid-cols-2 lg:grid-cols-3">
                        <article
                            v-for="group in EXPORT_GROUP_CARDS"
                            :key="group.key"
                            :data-export-group="group.key"
                            class="rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                        >
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="font-semibold text-slate-900">{{ group.title }}</h3>
                                <code class="rounded bg-white px-1.5 py-0.5 font-mono text-[10px] text-indigo-700">
                                    {{ group.importPath }}
                                </code>
                            </div>
                            <p class="mt-1 text-slate-600">{{ group.description }}</p>
                            <div class="mt-2 flex flex-wrap gap-1">
                                <code
                                    v-for="sym in group.exports"
                                    :key="sym"
                                    class="rounded bg-white px-1.5 py-0.5 font-mono text-[11px] text-slate-800 ring-1 ring-inset ring-slate-200"
                                >
                                    {{ sym }}
                                </code>
                            </div>
                        </article>
                    </div>
                </section>

                <section data-testid="ejection-reference-panel" class="space-y-3 border-t border-slate-200 pt-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="text-sm font-semibold text-slate-900">Ejection &amp; Diff Workflow</h2>
                        <span class="font-mono text-xs text-slate-600">
                            Target: {{ props.ejectionReference.defaultEjectedDir }}
                        </span>
                    </div>

                    <div class="grid grid-cols-1 gap-2 md:grid-cols-3">
                        <div class="rounded border border-slate-200 bg-slate-50 p-2.5 font-mono text-xs text-slate-800">
                            {{ props.ejectionReference.publishCommand }}
                        </div>
                        <div class="rounded border border-slate-200 bg-slate-50 p-2.5 font-mono text-xs text-slate-800">
                            {{ props.ejectionReference.diffCommand }}
                        </div>
                        <div class="rounded border border-slate-200 bg-slate-50 p-2.5 font-mono text-xs text-slate-800">
                            {{ props.ejectionReference.diffComponentExample }}
                        </div>
                    </div>

                    <div class="grid grid-cols-1 gap-2 md:grid-cols-2">
                        <div
                            v-for="item in props.ejectionReference.steps"
                            :key="item.step"
                            :data-ejection-step="item.step"
                            class="rounded-lg border border-slate-200 bg-white p-3 text-xs"
                        >
                            <div class="font-semibold text-slate-900">
                                {{ item.step }}. {{ item.title }}
                            </div>
                            <code class="mt-1 block font-mono text-[11px] text-indigo-800">{{ item.command }}</code>
                            <p class="mt-1 text-slate-600">{{ item.description }}</p>
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-semibold text-slate-800">vite.config.ts</span>
                            <button
                                type="button"
                                data-testid="copy-vite-config-btn"
                                class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                @click="copyViteConfig"
                            >
                                {{ copiedVite ? 'Copied' : 'Copy Vite Config' }}
                            </button>
                        </div>
                        <pre class="overflow-x-auto rounded-lg bg-slate-950 p-3.5 font-mono text-xs leading-relaxed text-slate-100"><code>{{ props.ejectionReference.viteConfigSnippet }}</code></pre>
                    </div>
                </section>
            </div>
        </details>
    </section>
</template>
