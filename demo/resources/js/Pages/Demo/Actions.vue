<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { ref } from 'vue'
import {
    DataTable,
    type FrontendActionEvent,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { ActionsShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ActionsCells = TabulaCellRecord<ActionsShowcaseTableCells>

const props = defineProps<{
    actionsTable: TableInitialPayload<ActionsCells>
    transport?: TableTransport<TableRow<ActionsCells>> | undefined
}>()

interface RecordedFrontendAction {
    id: number
    action: string
    event: string
    scope: FrontendActionEvent<ActionsCells>['scope']
    dataJson: string
    timestamp: string
}

const recordedEvents = ref<RecordedFrontendAction[]>([])
let nextEventId = 1

function onFrontendAction(event: FrontendActionEvent<ActionsCells>): void {
    const entry: RecordedFrontendAction = {
        id: nextEventId++,
        action: event.action,
        event: event.event,
        scope: event.scope,
        dataJson: JSON.stringify(event.data),
        timestamp: new Date().toLocaleTimeString(),
    }

    recordedEvents.value = [entry, ...recordedEvents.value].slice(0, 5)
}

function dismissEvent(id: number): void {
    recordedEvents.value = recordedEvents.value.filter((entry) => entry.id !== id)
}

function clearEvents(): void {
    recordedEvents.value = []
}
</script>

<template>
    <Head title="Actions & Bulk — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M2 Actions
                </span>
                <span class="text-xs font-medium text-slate-600">
                    5 Action Primitives · Cohort Selection · Precognition · Undo · Quick Create
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Actions &amp; Cohort Bulk Operations
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Demonstrates Function, Route, Frontend, Modal (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">demo:order-payload-modal</code>), and Download actions, cohort selection matching (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">status</code> + <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">currency</code>), <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">&lt;TableBulkBar&gt;</code> currency summaries, undoable mutations, and inline quick create.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.actions" />

        <aside
            aria-label="Ellipsis row actions and cross-page pinned selections"
            data-testid="actions-ux-callout"
            class="rounded-xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-3 text-xs text-slate-700 shadow-2xs sm:px-5"
        >
            <div class="flex flex-col gap-1.5 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-5 sm:gap-y-1.5">
                <p>
                    <strong class="font-semibold text-indigo-950">Row <code class="rounded bg-white px-1 py-0.5 font-mono text-[11px] text-indigo-900 ring-1 ring-inset ring-indigo-200/80">⋯</code> ellipsis menu:</strong>
                    <span class="ms-1">
                        Click the <code class="font-mono text-slate-800">⋯</code> trigger on any row to access secondary actions (Team Portal, Copy, Inspect, Receipt, Audit Logs, Toggle Shipped, Duplicate, Delete/Restore).
                    </span>
                </p>
                <p>
                    <strong class="font-semibold text-indigo-950">Auto-pinned selections (<code class="font-mono text-indigo-900">pinSelectedRows</code>):</strong>
                    <span class="ms-1">
                        Checking rows automatically pins selected rows to the top across paginated pages without reducing the page row count.
                    </span>
                </p>
            </div>
        </aside>

        <section
            v-if="recordedEvents.length > 0"
            role="status"
            aria-live="polite"
            aria-label="Frontend action event log"
            data-testid="frontend-action-strip"
            class="rounded-xl border border-indigo-200 bg-indigo-50/70 p-4 shadow-2xs"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 pb-2.5">
                <div class="flex items-center gap-2">
                    <span class="size-2 rounded-full bg-indigo-600" aria-hidden="true" />
                    <h2 class="text-xs font-semibold uppercase tracking-wide text-indigo-950">
                        Frontend Action Events
                    </h2>
                </div>
                <button
                    type="button"
                    class="inline-flex min-h-7 items-center rounded border border-indigo-200 bg-white px-2.5 py-0.5 text-xs font-medium text-indigo-800 transition-colors hover:bg-indigo-100"
                    @click="clearEvents"
                >
                    Clear log
                </button>
            </div>

            <ul class="space-y-2">
                <li
                    v-for="entry in recordedEvents"
                    :key="entry.id"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-indigo-200/80 bg-white px-3 py-2 text-xs"
                >
                    <div class="flex min-w-0 flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-100 px-1.5 py-0.5 font-mono font-semibold text-indigo-900">
                            {{ entry.action }}
                        </span>
                        <span class="font-mono text-slate-700">
                            event={{ entry.event }}
                        </span>
                        <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-slate-700">
                            scope={{ entry.scope }}
                        </span>
                        <code class="truncate rounded bg-slate-50 px-1.5 py-0.5 font-mono text-[11px] text-slate-700">
                            {{ entry.dataJson }}
                        </code>
                    </div>

                    <div class="flex shrink-0 items-center gap-2">
                        <span class="font-mono text-[11px] text-slate-500">
                            {{ entry.timestamp }}
                        </span>
                        <button
                            type="button"
                            aria-label="Dismiss frontend action event"
                            class="inline-flex min-h-6 items-center rounded px-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-900"
                            @click="dismissEvent(entry.id)"
                        >
                            Dismiss
                        </button>
                    </div>
                </li>
            </ul>
        </section>

        <DataTable
            :initial="props.actionsTable"
            :transport="props.transport"
            @action="onFrontendAction"
        />
    </section>
</template>
