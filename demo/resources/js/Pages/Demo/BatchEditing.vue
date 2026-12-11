<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    DataTable,
    type RowLockConfigSchema,
    type TableInitialPayload,
    type TableRow,
    type TableSchema,
    type TableTransport,
} from '@tabula'
import { computed, inject, shallowRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { BatchEditingOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type BatchEditingCells = TabulaCellRecord<BatchEditingOrdersTableCells>

interface BackendLockingSchema {
    enabled?: boolean | undefined
    ttl_seconds?: number | undefined
    heartbeat_seconds?: number | undefined
    block_other_editors?: boolean | undefined
}

const props = defineProps<{
    batchEditingTable: TableInitialPayload<BatchEditingCells>
    transport?: TableTransport<TableRow<BatchEditingCells>> | undefined
}>()

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingLock = shallowRef(false)

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function extractBackendLocking(schema: TableSchema): BackendLockingSchema | null {
    if (!('locking' in schema) || !isRecord(schema.locking)) {
        return null
    }

    const raw = schema.locking
    return {
        enabled: typeof raw['enabled'] === 'boolean' ? raw['enabled'] : undefined,
        ttl_seconds:
            typeof raw['ttl_seconds'] === 'number' && Number.isFinite(raw['ttl_seconds'])
                ? raw['ttl_seconds']
                : undefined,
        heartbeat_seconds:
            typeof raw['heartbeat_seconds'] === 'number' &&
            Number.isFinite(raw['heartbeat_seconds'])
                ? raw['heartbeat_seconds']
                : undefined,
        block_other_editors:
            typeof raw['block_other_editors'] === 'boolean'
                ? raw['block_other_editors']
                : undefined,
    }
}

const effectiveBatchEditingTable = computed<TableInitialPayload<BatchEditingCells>>(() => {
    const base = props.batchEditingTable
    if (base.schema.lock_config != null) {
        return base
    }

    const locking = extractBackendLocking(base.schema)
    if (locking?.enabled !== true) {
        return base
    }

    const lockConfig: RowLockConfigSchema = {
        ttl_seconds: locking.ttl_seconds ?? 60,
        heartbeat_seconds: locking.heartbeat_seconds ?? 20,
        block_other_editors: locking.block_other_editors ?? false,
    }

    return {
        ...base,
        schema: {
            ...base.schema,
            lock_config: lockConfig,
        },
    }
})

const activeHardLock = computed<boolean>(
    () => effectiveBatchEditingTable.value.schema.lock_config?.block_other_editors === true,
)

function switchHardLock(hardLock: boolean): void {
    if (isSwitchingLock.value || activeHardLock.value === hardLock) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.batchEditingTable.endpoints.get],
    })

    isSwitchingLock.value = true
    router.get(
        '/demo/batch-editing',
        { hard_lock: hardLock ? '1' : '0' },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingLock.value = false
            },
        },
    )
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    return active
        ? `${base} bg-indigo-600 text-white shadow-2xs`
        : `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Batch Editing &amp; Locks — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Batch Editing &amp; Collaborative Locks
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Stage up to 100 cell mutations via transactional <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">allowBatchCellEditing</code>, guarded by soft advisory vs hard collaborative <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">lockOnEdit</code> leases, conditional <code class="font-mono text-xs">pinRowWhen</code>, context menus, and <kbd class="rounded border border-slate-300 bg-slate-100 px-1 font-mono text-[11px]">Cmd/Ctrl+K</kbd> command palette.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.batchEditing" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div class="flex items-center gap-2">
                <span class="text-xs font-medium text-slate-600">Edit Lock Mode:</span>
                <div
                    role="group"
                    aria-label="Collaborative edit lock mode"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        type="button"
                        data-hard-lock="0"
                        :aria-pressed="!activeHardLock"
                        :disabled="isSwitchingLock"
                        :class="getSwitcherButtonClasses(!activeHardLock)"
                        @click="switchHardLock(false)"
                    >
                        Soft Advisory
                    </button>
                    <button
                        type="button"
                        data-hard-lock="1"
                        :aria-pressed="activeHardLock"
                        :disabled="isSwitchingLock"
                        :class="getSwitcherButtonClasses(activeHardLock)"
                        @click="switchHardLock(true)"
                    >
                        Hard Block Others
                    </button>
                </div>
            </div>

            <span class="text-xs text-slate-600">
                Right-click rows for context menu, or press <kbd class="rounded border border-slate-300 bg-slate-100 px-1 font-mono text-[11px]">Cmd/Ctrl+K</kbd> for quick actions.
            </span>
        </div>

        <DataTable
            :key="activeHardLock ? 'hard-1' : 'hard-0'"
            :initial="effectiveBatchEditingTable"
            :transport="props.transport"
        />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-xs font-semibold text-slate-800 hover:bg-slate-50/80 sm:px-5">
                Batch Edit, Lease Heartbeat &amp; Pinning Reference
            </summary>
            <div class="grid gap-3 border-t border-slate-200 p-4 text-xs text-slate-600 sm:grid-cols-3 sm:px-5">
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <div class="font-semibold text-slate-900">Transactional Save</div>
                    <p class="mt-1">Edits queue cleanly in toolbar draft state and commit together inside one DB transaction (max 100 cells).</p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <div class="font-semibold text-slate-900">60s Lock + 20s Heartbeat</div>
                    <p class="mt-1">Soft advisory shows who else holds a row lease; Hard Block rejects edits while another editor holds the lease.</p>
                </div>
                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
                    <div class="font-semibold text-slate-900">Rule-Driven Row Pinning</div>
                    <p class="mt-1"><code class="font-mono">pinRowWhen()</code> auto-pins VIP orders to top and Cancelled orders to bottom.</p>
                </div>
            </div>
        </details>
    </section>
</template>
