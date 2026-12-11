<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef } from 'vue'
import {
    DataTable,
    type TabulaEchoChannel,
    type TabulaEchoClient,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableOptions,
    type UseServerTableReturn,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type {
    DemoHookTelemetry,
    DemoObservabilityEvent,
    TabulaCellRecord,
} from '@/types/demo'
import type { AutoColumnsOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type AutoCells = TabulaCellRecord<AutoColumnsOrdersTableCells>

const BLUEPRINTS = [
    {
        id: 'scout-driver',
        title: 'ScoutDataSource',
        summary: 'Plug Laravel Scout full-text engines into any AbstractTable.',
        code: `public function dataSource(): DataSource\n{\n    return ScoutDataSource::make(Order::class)\n        ->forceWriteAfterMutation(true);\n}`,
    },
    {
        id: 'lifecycle-hooks',
        title: 'Lifecycle Hooks & Audit',
        summary: 'Tap beforeQuery, afterQuery, and afterAction hooks.',
        code: `protected function afterAction(ActionContext $ctx, ActionResult $result): void\n{\n    event(new TableActionExecuted($this->name(), $ctx->actionKey));\n}`,
    },
    {
        id: 'tabula-plugin',
        title: 'TabulaPlugin Echo Registration',
        summary: 'Bind Laravel Echo once globally across all embedded DataTables.',
        code: `app.use(TabulaPlugin, {\n    echo: window.Echo,\n    themes: DEMO_THEME_PRESETS,\n})`,
    },
] as const

const props = defineProps<{
    autoColumnsTable: TableInitialPayload<AutoCells>
    hookTelemetry?: DemoHookTelemetry | undefined
    recentEvents?: DemoObservabilityEvent[] | undefined
    autoColumnsTransport?: TableTransport<TableRow<AutoCells>> | undefined
}>()

const eventsFeed = shallowRef<DemoObservabilityEvent[]>(props.recentEvents ?? [])
const isRefreshingEvents = shallowRef(false)
const copiedBlueprintId = shallowRef<string | null>(null)
let copyTimer: ReturnType<typeof setTimeout> | undefined
onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

const echoListeners = new Map<string, Set<(payload: Record<string, unknown>) => void>>()

const fakeEchoClient: TabulaEchoClient = {
    private(channelName: string): TabulaEchoChannel {
        const channelObj: TabulaEchoChannel = {
            listen(eventName: string, callback: (payload: Record<string, unknown>) => void) {
                const key = `${channelName}:${eventName}`
                let listeners = echoListeners.get(key)
                if (!listeners) {
                    listeners = new Set()
                    echoListeners.set(key, listeners)
                }
                listeners.add(callback)
                return channelObj
            },
            stopListening(eventName: string) {
                echoListeners.delete(`${channelName}:${eventName}`)
                return channelObj
            },
        }
        return channelObj
    },
    leave(channelName: string): void {
        for (const key of echoListeners.keys()) {
            if (key.startsWith(`${channelName}:`)) {
                echoListeners.delete(key)
            }
        }
    },
    channel(channelName: string): TabulaEchoChannel {
        return fakeEchoClient.private!(channelName)
    },
}

const tableOptions = computed<UseServerTableOptions<AutoCells>>(() => ({
    echo: fakeEchoClient,
}))

function simulateRealtimeBroadcast(table: UseServerTableReturn<AutoCells>): void {
    const rawChannel = table.schema.value.broadcast?.channel
    const channelName = rawChannel?.startsWith('private:')
        ? rawChannel.slice('private:'.length)
        : rawChannel
    const events = table.schema.value.broadcast?.events ?? ['.OrderUpdated']
    if (channelName) {
        for (const evt of events) {
            const listeners = echoListeners.get(`${channelName}:${evt}`)
            if (listeners) {
                for (const cb of listeners) {
                    cb({ event: 'updated', simulated: true })
                }
            }
        }
    }
}

async function refreshObservabilityFeed(): Promise<void> {
    if (isRefreshingEvents.value) {
        return
    }
    isRefreshingEvents.value = true
    try {
        const res = await fetch('/demo/realtime-and-hooks/observability', {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        })
        if (res.ok) {
            const data = (await res.json()) as { events?: DemoObservabilityEvent[] }
            if (Array.isArray(data.events)) {
                eventsFeed.value = data.events
            }
        }
    } finally {
        isRefreshingEvents.value = false
    }
}

async function copyBlueprint(id: string, code: string): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(code)
        copiedBlueprintId.value = id
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedBlueprintId.value = null
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore gracefully.
    }
}
</script>

<template>
    <Head title="AutoColumns, Hooks &amp; Realtime — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                AutoColumns, Lifecycle Hooks &amp; Realtime
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Embedded <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">AutoColumns::from(Order::class)</code> schema introspection, <code class="font-mono text-xs">TableRealtimeBanner</code> Echo notifications, request lifecycle hooks, and live observability events.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.realtimeAndHooks" />

        <DataTable
            variant="embedded"
            :initial="props.autoColumnsTable"
            :options="tableOptions"
            :transport="props.autoColumnsTransport"
        >
            <template #toolbar-actions="{ table }">
                <div data-testid="slot-toolbar-actions" class="flex items-center gap-2">
                    <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-medium text-indigo-800">
                        Embedded Variant
                    </span>
                    <button
                        type="button"
                        data-testid="simulate-realtime-btn"
                        class="inline-flex min-h-8 items-center rounded-md border border-sky-200 bg-sky-50 px-2.5 py-1 text-xs font-medium text-sky-900 hover:bg-sky-100"
                        @click="simulateRealtimeBroadcast(table)"
                    >
                        Simulate Realtime Update
                    </button>
                </div>
            </template>

            <template #header-order_number>
                <span data-testid="slot-header-order-number" class="inline-flex items-center gap-1.5">
                    <span>Order Number</span>
                    <span class="rounded bg-emerald-50 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-emerald-800">
                        Auto
                    </span>
                </span>
            </template>

            <template #empty="{ hasActiveFilters, clearFilters }">
                <div data-testid="slot-empty-state" class="space-y-2 py-8 text-center text-xs">
                    <p class="font-medium text-slate-800">
                        {{ hasActiveFilters ? 'No matching auto-columns orders' : 'No orders found' }}
                    </p>
                    <span v-if="hasActiveFilters" class="inline-block rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[10px] text-slate-600">
                        #empty
                    </span>
                    <div>
                        <button
                            v-if="hasActiveFilters"
                            type="button"
                            data-testid="slot-empty-clear-filters"
                            class="rounded-md border border-slate-300 bg-white px-2.5 py-1 font-medium text-slate-700 hover:bg-slate-50"
                            @click="clearFilters()"
                        >
                            Clear Filters
                        </button>
                    </div>
                </div>
            </template>
        </DataTable>

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Hook Telemetry, Live Observability Feed &amp; Enterprise Blueprints
            </summary>

            <div class="space-y-5 border-t border-slate-200 p-4 sm:p-5">
                <section
                    v-if="props.hookTelemetry"
                    data-testid="hook-telemetry"
                    class="rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                >
                    <h2 class="font-semibold text-slate-900">Request Hooks Executed</h2>
                    <div class="mt-2 flex flex-wrap gap-1.5">
                        <span
                            v-for="hook in props.hookTelemetry.hooks_executed"
                            :key="hook"
                            class="rounded bg-white px-2 py-0.5 font-mono text-[11px] text-slate-800 ring-1 ring-inset ring-slate-200"
                        >
                            {{ hook }}
                        </span>
                    </div>
                </section>

                <section
                    data-testid="observability-feed"
                    class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5 text-xs"
                >
                    <div class="flex items-center justify-between">
                        <h2 class="font-semibold text-slate-900">Live Observability Event Feed</h2>
                        <button
                            type="button"
                            data-testid="refresh-observability-btn"
                            :disabled="isRefreshingEvents"
                            class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                            @click="refreshObservabilityFeed"
                        >
                            {{ isRefreshingEvents ? 'Refreshing…' : 'Refresh Feed' }}
                        </button>
                    </div>

                    <p v-if="eventsFeed.length === 0" class="text-slate-500">
                        No observability events captured yet. Interact with the table or refresh feed.
                    </p>
                    <ul v-else class="divide-y divide-slate-200 rounded border border-slate-200 bg-white">
                        <li
                            v-for="evt in eventsFeed"
                            :key="evt.id"
                            class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
                        >
                            <div>
                                <span class="font-mono font-semibold text-indigo-800">{{ evt.event_type }}</span>
                                <span class="ml-2 text-slate-700">{{ evt.summary }}</span>
                            </div>
                            <span class="font-mono text-[11px] text-slate-500">{{ evt.actor }} · {{ evt.occurred_at }}</span>
                        </li>
                    </ul>
                </section>

                <section
                    data-testid="enterprise-blueprints-panel"
                    class="grid grid-cols-1 gap-3 md:grid-cols-3"
                >
                    <article
                        v-for="bp in BLUEPRINTS"
                        :key="bp.id"
                        data-blueprint-card
                        class="flex flex-col justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs"
                    >
                        <div>
                            <div class="flex items-center justify-between">
                                <h3 class="font-semibold text-slate-900">{{ bp.title }}</h3>
                                <button
                                    type="button"
                                    class="rounded border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-100"
                                    @click="copyBlueprint(bp.id, bp.code)"
                                >
                                    {{ copiedBlueprintId === bp.id ? 'Copied' : `Copy ${bp.title}` }}
                                </button>
                            </div>
                            <p class="mt-1 text-slate-600">{{ bp.summary }}</p>
                        </div>
                        <pre class="overflow-x-auto rounded bg-slate-950 p-2.5 font-mono text-[11px] text-slate-100"><code>{{ bp.code }}</code></pre>
                    </article>
                </section>
            </div>
        </details>
    </section>
</template>
