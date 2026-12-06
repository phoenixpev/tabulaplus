<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { shallowRef } from 'vue'
import { DataTable, formatDate, type TableInitialPayload, type TableRow, type TableTransport } from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoRevealLogEntry, TabulaCellRecord } from '@/types/demo'
import type { ComponentsCatalogTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ComponentsCatalogCells = TabulaCellRecord<ComponentsCatalogTableCells>

const props = defineProps<{
    componentsCatalogTable: TableInitialPayload<ComponentsCatalogCells>
    recentRevealLogs: DemoRevealLogEntry[]
    transport?: TableTransport<TableRow<ComponentsCatalogCells>> | undefined
}>()

const isReloadingLogs = shallowRef(false)

function reloadRevealLogs(): void {
    if (isReloadingLogs.value) {
        return
    }

    isReloadingLogs.value = true
    router.reload({
        only: ['recentRevealLogs'],
        onFinish: () => {
            isReloadingLogs.value = false
        },
    })
}
</script>

<template>
    <Head title="Cell Components — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M2 Components
                </span>
                <span class="text-xs font-medium text-slate-600">
                    29 Columns · Built-in &amp; Interactive Cells · Confirm &amp; Undo · Custom Validation · Audited Reveals
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Cell Components Catalog
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Showcases all built-in <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">tabula:*</code> cell components (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">CodeCell::prefix('ID-')->mask(4)</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">AvatarCell::shape('rounded')</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">LinkCell::external()</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">TagListCell::separator(',')</code>) alongside interactive custom cells (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">demo:quantity-stepper</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">demo:channel-pill</code>). Switch to Admin or Manager to test inline edits, confirmation/undo, custom validation messages, channel cycling, and audited tax ID reveals.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.components" />

        <aside
            aria-label="Truncated text info modes and interactive cell highlights"
            data-testid="components-ux-callout"
            class="rounded-xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-3 text-xs text-slate-700 shadow-2xs sm:px-5"
        >
            <div class="flex flex-col gap-1.5 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-5 sm:gap-y-1.5">
                <p>
                    <strong class="font-semibold text-indigo-950">TruncatedTextCell <code class="rounded bg-white px-1 py-0.5 font-mono text-[11px] text-indigo-900 ring-1 ring-inset ring-indigo-200/80">'i'</code> info modes:</strong>
                    <span class="ms-1">
                        <strong>Hover</strong> on <code class="font-mono text-slate-800">Notes</code>,
                        <strong>Popover</strong> on <code class="font-mono text-slate-800">Shipping</code>, and
                        <strong>Modal</strong> on <code class="font-mono text-slate-800">Terms</code>.
                    </span>
                </p>
                <p>
                    <strong class="font-semibold text-indigo-950">Inline edit UX &amp; custom validation:</strong>
                    <span class="ms-1">
                        Switch persona to <strong>Admin</strong> or <strong>Manager</strong> to edit <code class="font-mono text-slate-800">Customer Company</code> (<code class="font-mono text-slate-800">customer.company</code>) or <code class="font-mono text-slate-800">Edit Qty</code> (<code class="font-mono text-slate-800">step(5)</code>) with custom <code class="font-mono text-slate-800">messages()</code>, test multiline <code class="font-mono text-slate-800">Edit Name</code>, bounded <code class="font-mono text-slate-800">Edit Shipped</code> (<code class="font-mono text-slate-800">2020–2035</code>), <code class="font-mono text-slate-800">confirm()</code> + <code class="font-mono text-slate-800">undo('revert_amount')</code> on <code class="font-mono text-slate-800">Edit Amount</code>, or click <code class="font-mono text-slate-800">Channel</code> to cycle <code class="font-mono text-slate-800">web → api → sales → partner</code>.
                    </span>
                </p>
            </div>
        </aside>

        <DataTable :initial="props.componentsCatalogTable" :transport="props.transport" />

        <section
            aria-label="Audited tax ID reveal logs"
            class="rounded-xl border border-slate-200 bg-white shadow-xs"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-4 py-3.5 sm:px-5">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">
                        Recent Audited Reveal Feed
                    </h2>
                    <p class="text-xs text-slate-600">
                        Recorded via <code class="font-mono text-slate-800">TableSensitiveValueRevealed</code> without exposing plaintext secrets or PII.
                    </p>
                </div>

                <button
                    type="button"
                    data-testid="reload-reveal-logs"
                    :disabled="isReloadingLogs"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 hover:text-slate-950 disabled:cursor-wait disabled:opacity-60"
                    @click="reloadRevealLogs"
                >
                    {{ isReloadingLogs ? 'Reloading…' : 'Reload Feed' }}
                </button>
            </div>

            <div v-if="props.recentRevealLogs.length === 0" class="px-4 py-8 text-center text-xs text-slate-600 sm:px-5">
                No reveal events logged yet. Switch persona to Admin or Manager and reveal a Customer Tax ID cell, then click Reload Feed.
            </div>

            <ul v-else class="divide-y divide-slate-200">
                <li
                    v-for="entry in props.recentRevealLogs"
                    :key="entry.id"
                    class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm sm:px-5"
                >
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium text-slate-900">
                                {{ entry.actor_name }}
                            </span>
                            <span
                                v-if="entry.column"
                                class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-medium text-slate-700"
                            >
                                {{ entry.column }}
                            </span>
                            <span
                                v-if="entry.order_id !== null"
                                class="rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[11px] font-medium text-indigo-800"
                            >
                                Order #{{ entry.order_id }}
                            </span>
                        </div>
                        <p class="text-xs text-slate-600">
                            {{ entry.description }}
                        </p>
                    </div>

                    <time
                        :datetime="entry.created_at"
                        class="shrink-0 font-mono text-xs tabular-nums text-slate-500"
                    >
                        {{ formatDate(entry.created_at, { format: 'datetime' }) }}
                    </time>
                </li>
            </ul>
        </section>
    </section>
</template>
