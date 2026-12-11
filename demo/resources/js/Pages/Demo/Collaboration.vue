<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { shallowRef } from 'vue'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoCollaborationTelemetry, TabulaCellRecord } from '@/types/demo'
import type { CollaborationOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type CollaborationCells = TabulaCellRecord<CollaborationOrdersTableCells>

const props = defineProps<{
    collaborationTable: TableInitialPayload<CollaborationCells>
    collaborationTelemetry: DemoCollaborationTelemetry
    transport?: TableTransport<TableRow<CollaborationCells>> | undefined
}>()

const isRefreshing = shallowRef(false)

function refreshTelemetry(): void {
    if (isRefreshing.value) {
        return
    }
    isRefreshing.value = true
    router.reload({
        only: ['collaborationTelemetry'],
        onFinish: () => {
            isRefreshing.value = false
        },
    })
}
</script>

<template>
    <Head title="Comments, Mentions &amp; Merge — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Comments, @Mentions &amp; Record Merge
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Contextual row &amp; cell discussion threads with unread counts and <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">@mentions</code> (FEAT-39), paired with two-phase duplicate record merge (FEAT-43).
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.collaboration" />

        <div
            data-testid="collaboration-telemetry"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs shadow-2xs"
        >
            <div class="flex flex-wrap items-center gap-4">
                <span>
                    Comments:
                    <strong data-testid="comments-total" class="font-mono text-slate-900">
                        {{ props.collaborationTelemetry.comments_total }}
                    </strong>
                </span>
                <span>
                    Unresolved:
                    <strong data-testid="comments-unresolved" class="font-mono text-amber-800">
                        {{ props.collaborationTelemetry.comments_unresolved }}
                    </strong>
                </span>
                <span>
                    Mentions:
                    <strong data-testid="comment-mentions-count" class="font-mono text-indigo-800">
                        {{ props.collaborationTelemetry.comment_mentions_count }}
                    </strong>
                </span>
            </div>

            <button
                type="button"
                data-testid="refresh-collaboration-telemetry-btn"
                :disabled="isRefreshing"
                class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50 disabled:opacity-60"
                @click="refreshTelemetry"
            >
                {{ isRefreshing ? 'Refreshing…' : 'Refresh Counts' }}
            </button>
        </div>

        <DataTable :initial="props.collaborationTable" :transport="props.transport" />
    </section>
</template>
