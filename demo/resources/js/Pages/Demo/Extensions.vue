<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { inject, onScopeDispose, shallowRef } from 'vue'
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
import type { DemoScheduledExportPreview, TabulaCellRecord } from '@/types/demo'
import type { ExtensionsShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ExtensionsCells = TabulaCellRecord<ExtensionsShowcaseTableCells>

const props = defineProps<{
    extensionsTable: TableInitialPayload<ExtensionsCells>
    embedUrl: string
    scheduledExportsPreview: DemoScheduledExportPreview[]
    transport?: TableTransport<TableRow<ExtensionsCells>> | undefined
}>()

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const copiedEmbedUrl = shallowRef(false)
const isFlushingCache = shallowRef(false)
const cacheFlushedMessage = shallowRef<string | null>(null)
let copyTimer: ReturnType<typeof setTimeout> | undefined

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

async function copyEmbedUrl(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(props.embedUrl)
        copiedEmbedUrl.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedEmbedUrl.value = false
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore clipboard denial gracefully.
    }
}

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
                    type: 'inactive',
                })
                void queryClient?.invalidateQueries({
                    queryKey: [props.extensionsTable.endpoints.get],
                })
                cacheFlushedMessage.value = 'Server response cache tags flushed.'
            },
            onFinish: () => {
                isFlushingCache.value = false
            },
        },
    )
}
</script>

<template>
    <Head title="Extensions (v2) — Tabula Showcase" />

    <section class="space-y-8">
        <div class="space-y-6">
            <header class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                    >
                        M6 Extensions
                    </span>
                    <span class="text-xs font-medium text-slate-600">
                        Clipboard Copy · CompareRowsAction · Signed Public Embed · Response Cache · Scheduled Exports
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    Extensions, Public Embeds &amp; Caching
                </h1>
                <p class="max-w-3xl text-sm text-slate-600">
                    Copy rows as TSV, Markdown, or JSON from the toolbar or bulk bar, select 2–4 rows to launch the side-by-side <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">CompareRowsAction</code> diff modal, inspect the signed read-only <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">publicEmbed()</code> feed, and flush taggable server cache.
                </p>
            </header>

            <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.extensions" />

            <DataTable :initial="props.extensionsTable" :transport="props.transport" />
        </div>

        <section
            aria-label="Signed read-only public embed preview"
            class="rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
        >
            <div class="space-y-4">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="space-y-1">
                        <h2 class="text-sm font-semibold text-slate-900">
                            Signed Read-Only Public Embed (<code class="font-mono text-xs text-slate-800">publicEmbed()</code>)
                        </h2>
                        <p class="text-xs text-slate-600">
                            Temporary signed URL serving read-only payload JSON with mutation endpoints, actions, and sensitive <code class="font-mono text-slate-800">tax_id</code> columns stripped.
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-testid="copy-embed-url"
                            class="inline-flex min-h-8 items-center rounded-md border border-slate-300 bg-white px-3 py-1 text-xs font-medium text-slate-700 shadow-2xs transition-colors hover:bg-slate-50 hover:text-slate-950"
                            @click="copyEmbedUrl"
                        >
                            {{ copiedEmbedUrl ? 'Copied Signed URL' : 'Copy Signed URL' }}
                        </button>
                        <a
                            :href="props.embedUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex min-h-8 items-center rounded-md border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800 transition-colors hover:bg-indigo-100"
                        >
                            Open JSON
                        </a>
                    </div>
                </div>

                <div class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 font-mono text-xs text-slate-700">
                    {{ props.embedUrl }}
                </div>

                <iframe
                    :src="props.embedUrl"
                    title="Signed read-only public embed"
                    class="h-[460px] w-full rounded-lg border border-slate-200 bg-slate-50"
                />
            </div>
        </section>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <section
                aria-label="Query result cache controls"
                class="flex flex-col justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="space-y-1.5">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Taggable Response Cache
                    </h2>
                    <p class="text-xs text-slate-600">
                        Configured with <code class="font-mono text-slate-800">cache(ttlSeconds: 60, tags: ['orders', 'demo-extensions'], varyByUser: true)</code>. Flush tags manually after out-of-band updates.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        data-testid="flush-table-cache"
                        :disabled="isFlushingCache"
                        class="inline-flex min-h-9 items-center justify-center rounded-md bg-indigo-600 px-4 py-1.5 text-xs font-semibold text-white shadow-2xs transition-colors hover:bg-indigo-700 disabled:cursor-wait disabled:opacity-60"
                        @click="flushTableCache"
                    >
                        {{ isFlushingCache ? 'Flushing Cache…' : 'Flush Table Cache' }}
                    </button>

                    <span
                        v-if="cacheFlushedMessage"
                        role="status"
                        class="text-xs font-medium text-emerald-700"
                    >
                        {{ cacheFlushedMessage }}
                    </span>
                </div>
            </section>

            <section
                aria-label="Scheduled exports preview"
                class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-5"
            >
                <div class="space-y-1">
                    <h2 class="text-sm font-semibold text-slate-900">
                        Scheduled Exports
                    </h2>
                    <p class="text-xs text-slate-600">
                        Registered <code class="font-mono text-slate-800">ScheduledExport</code> definitions and next cron execution windows.
                    </p>
                </div>

                <div
                    v-if="props.scheduledExportsPreview.length === 0"
                    class="rounded-lg border border-dashed border-slate-200 bg-slate-50 px-4 py-6 text-center text-xs text-slate-600"
                >
                    No scheduled exports registered.
                </div>

                <ul v-else class="divide-y divide-slate-200 rounded-lg border border-slate-200">
                    <li
                        v-for="item in props.scheduledExportsPreview"
                        :key="item.key"
                        class="space-y-1.5 px-3.5 py-3 text-xs"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="font-mono font-semibold text-slate-900">
                                {{ item.key }}
                            </span>
                            <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-medium text-indigo-800">
                                {{ item.format.toUpperCase() }} · {{ item.scope }}
                            </span>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-slate-600">
                            <span>Table: <strong class="text-slate-800">{{ item.table }}</strong></span>
                            <span>Cron: <code class="font-mono text-slate-800">{{ item.cron }}</code> ({{ item.timezone }})</span>
                            <span>Target: <code class="font-mono text-slate-800">{{ item.delivery_target }}</code></span>
                        </div>
                        <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-slate-500">
                            <span v-if="item.filename">File: <code class="font-mono">{{ item.filename }}</code></span>
                            <span>Next run: {{ formatDate(item.next_run_at, { format: 'datetime' }) }}</span>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </section>
</template>
