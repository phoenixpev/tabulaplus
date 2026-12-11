<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { inject, shallowRef } from 'vue'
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
import type { ExtensionsShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ExtensionsCells = TabulaCellRecord<ExtensionsShowcaseTableCells>

const props = defineProps<{
    extensionsTable: TableInitialPayload<ExtensionsCells>
    transport?: TableTransport<TableRow<ExtensionsCells>> | undefined
}>()

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isFlushingCache = shallowRef(false)
const cacheFlushedMessage = shallowRef<string | null>(null)

function flushTableCache(): void {
    if (isFlushingCache.value) {
        return
    }

    cacheFlushedMessage.value = null
    isFlushingCache.value = true

    router.post(
        '/demo/extensions/flush-cache',
        {},
        {
            preserveScroll: true,
            onSuccess: () => {
                queryClient?.removeQueries({
                    queryKey: [props.extensionsTable.endpoints.get],
                })
                cacheFlushedMessage.value = 'Tagged server query cache flushed.'
            },
            onFinish: () => {
                isFlushingCache.value = false
            },
        },
    )
}
</script>

<template>
    <Head title="Clipboard, Row Diff &amp; Cache — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Clipboard, Row Diff &amp; Tagged Query Cache
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                One-click clipboard cell/row actions, side-by-side <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">CompareRowsAction</code> diff modal, and tagged server caching. See <strong>Signed Public Embed</strong> and <strong>Scheduled Exports</strong> in the sidebar for embed &amp; cron previews.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.extensions" />

        <div
            data-testid="extensions-cache-panel"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs"
        >
            <div class="flex flex-wrap items-center gap-2 text-xs text-slate-600">
                <span class="font-semibold text-slate-900">Query Cache:</span>
                <span>Select any 2 orders and click <strong>Compare Rows</strong> in the bulk bar, or flush server cache tags manually.</span>
                <span
                    v-if="cacheFlushedMessage"
                    data-testid="cache-flushed-status"
                    role="status"
                    class="rounded-full bg-emerald-50 px-2.5 py-0.5 font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200"
                >
                    {{ cacheFlushedMessage }}
                </span>
            </div>

            <button
                type="button"
                data-testid="flush-table-cache"
                :disabled="isFlushingCache"
                class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-semibold text-indigo-900 transition-colors hover:bg-indigo-100 disabled:opacity-60"
                @click="flushTableCache"
            >
                {{ isFlushingCache ? 'Flushing…' : 'Flush Table Cache' }}
            </button>
        </div>

        <DataTable :initial="props.extensionsTable" :transport="props.transport" />
    </section>
</template>
