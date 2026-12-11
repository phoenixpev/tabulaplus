<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { ComponentsCatalogTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ComponentsCells = TabulaCellRecord<ComponentsCatalogTableCells>

const props = defineProps<{
    componentsCatalogTable: TableInitialPayload<ComponentsCells>
    transport?: TableTransport<TableRow<ComponentsCells>> | undefined
}>()
</script>

<template>
    <Head title="Cell Components (Display) — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Cell Components (Display)
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                All 17 read-only built-in <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">tabula:*</code> display cells including <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">CodeCell::prefix('ID-')->mask(4)</code>, <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">AvatarCell</code>, <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">StackCell</code>, <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">ProgressCell</code>, and <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">TagListCell</code>.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.components" />

        <aside
            data-testid="components-ux-callout"
            class="rounded-lg border border-indigo-200/80 bg-indigo-50/60 px-3.5 py-2 text-xs text-slate-700"
        >
            <strong class="font-semibold text-indigo-950">TruncatedTextCell info-modes:</strong>
            Compare inline <strong>Hover</strong> tooltip, interactive <strong>Popover</strong> card, and accessible <strong>Modal</strong> expansion across long note columns. See <strong>Inline Editing &amp; Masked PII</strong> for editable &amp; reveal cells.
        </aside>

        <DataTable :initial="props.componentsCatalogTable" :transport="props.transport" />
    </section>
</template>
