<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { shallowRef } from 'vue'
import {
    DataTable,
    formatDate,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoRevealLogEntry, TabulaCellRecord } from '@/types/demo'
import type { InlineEditingCatalogTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type InlineEditingCells = TabulaCellRecord<InlineEditingCatalogTableCells>

const props = defineProps<{
    inlineEditingTable: TableInitialPayload<InlineEditingCells>
    recentRevealLogs: DemoRevealLogEntry[]
    transport?: TableTransport<TableRow<InlineEditingCells>> | undefined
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
    <Head title="Inline Editing &amp; Masked PII — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Inline Editing &amp; Masked PII
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Interactive editable cells, <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">demo:quantity-stepper</code>, <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">demo:channel-pill</code>, confirmation + undoable saves, and audited <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">MaskedTextCell</code> PII reveals.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.inlineEditing" />

        <aside
            data-testid="components-ux-callout"
            class="rounded-lg border border-indigo-200/80 bg-indigo-50/60 px-3.5 py-2 text-xs text-slate-700"
        >
            <strong class="font-semibold text-indigo-950">Inline edit UX &amp; custom validation:</strong>
            Switch to <strong>Admin</strong> or <strong>Manager</strong> to edit <strong>Customer Company</strong> (<code class="font-mono text-slate-800">customer.company</code>), step <strong>Edit Qty</strong> (<code class="font-mono text-slate-800">step(5)</code>), test <code class="font-mono text-slate-800">confirm()</code> + <code class="font-mono text-slate-800">undo('revert_amount')</code> on <strong>Edit Amount</strong>, cycle <strong>Channel</strong>, or reveal Tax ID PII.
        </aside>

        <DataTable :initial="props.inlineEditingTable" :transport="props.transport" />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Recent Audited Reveal Feed ({{ props.recentRevealLogs.length }})
            </summary>

            <section
                aria-label="Recent PII reveal audit entries"
                data-testid="recent-reveal-logs"
                class="space-y-3 border-t border-slate-200 p-4 sm:px-5"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p class="text-xs text-slate-600">
                        Captured automatically whenever an authorized user unmasks a customer Tax ID via <code class="font-mono text-slate-800">MaskedTextCell::revealable(auditEvent: true)</code>.
                    </p>
                    <button
                        type="button"
                        data-testid="reload-reveal-logs"
                        :disabled="isReloadingLogs"
                        class="inline-flex min-h-8 items-center rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 transition-colors hover:bg-slate-50 disabled:cursor-wait disabled:opacity-60"
                        @click="reloadRevealLogs"
                    >
                        {{ isReloadingLogs ? 'Refreshing…' : 'Refresh Feed' }}
                    </button>
                </div>

                <p v-if="props.recentRevealLogs.length === 0" class="text-xs text-slate-500">
                    No PII reveal events recorded yet. Reveal a Tax ID cell above as Admin or Manager, then click Refresh Feed.
                </p>

                <ul v-else class="divide-y divide-slate-100 rounded-lg border border-slate-200">
                    <li
                        v-for="entry in props.recentRevealLogs"
                        :key="entry.id"
                        class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-xs"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="rounded bg-amber-50 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-amber-900">
                                {{ entry.event }}
                            </span>
                            <span class="font-medium text-slate-900">{{ entry.actor_name }}</span>
                            <span class="text-slate-600">
                                {{ entry.description }} (<code class="font-mono">{{ entry.column ?? 'pii' }}</code>)
                            </span>
                        </div>
                        <span class="font-mono text-[11px] text-slate-500">
                            {{ entry.created_at ? formatDate(entry.created_at, { format: 'datetime' }) : 'just now' }}
                        </span>
                    </li>
                </ul>
            </section>
        </details>
    </section>
</template>
