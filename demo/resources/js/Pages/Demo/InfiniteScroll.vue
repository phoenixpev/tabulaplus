<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef } from 'vue'
import {
    DataTable,
    createDefaultHttpClient,
    type TableHttpRequest,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type UseServerTableOptions,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { InfiniteScrollOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type InfiniteCells = TabulaCellRecord<InfiniteScrollOrdersTableCells>
type MaxHeightOptionValue = '360px' | '460px' | '600px' | null
type DelayMsOption = 0 | 400 | 1200

const MAX_HEIGHT_OPTIONS: ReadonlyArray<{ value: MaxHeightOptionValue; label: string }> = [
    { value: '360px', label: '360px' },
    { value: '460px', label: '460px' },
    { value: '600px', label: '600px' },
    { value: null, label: 'Unbounded (null)' },
]

const DELAY_OPTIONS: ReadonlyArray<{ value: DelayMsOption; label: string }> = [
    { value: 0, label: '0 ms' },
    { value: 400, label: '400 ms' },
    { value: 1200, label: '1200 ms' },
]

const SKELETON_REPLAY_DURATION_MS = 1200

const props = defineProps<{
    infiniteTable: TableInitialPayload<InfiniteCells>
    deferredSkeletonTable?: TableInitialPayload<InfiniteCells> | undefined
    transport?: TableTransport<TableRow<InfiniteCells>> | undefined
    deferredTransport?: TableTransport<TableRow<InfiniteCells>> | undefined
}>()

const defaultHttpClient = createDefaultHttpClient()

const selectedMaxHeight = shallowRef<MaxHeightOptionValue>('460px')
const topScrollbarEnabled = shallowRef<boolean>(props.infiniteTable.schema.top_scrollbar ?? true)
const selectedDelayMs = shallowRef<DelayMsOption>(0)
const isReplayingSkeleton = shallowRef<boolean>(false)

let replayTimer: ReturnType<typeof setTimeout> | undefined

function clearReplayTimer(): void {
    if (replayTimer !== undefined) {
        clearTimeout(replayTimer)
        replayTimer = undefined
    }
}

onScopeDispose(() => {
    clearReplayTimer()
})

function appendDelayQueryParam(url: string, delayMs: number): string {
    if (delayMs <= 0) {
        return url
    }

    const hashIndex = url.indexOf('#')
    const base = hashIndex !== -1 ? url.slice(0, hashIndex) : url
    const hash = hashIndex !== -1 ? url.slice(hashIndex) : ''
    const queryIndex = base.indexOf('?')
    const path = queryIndex !== -1 ? base.slice(0, queryIndex) : base
    const rawQuery = queryIndex !== -1 ? base.slice(queryIndex + 1) : ''

    const params = new URLSearchParams(rawQuery)
    params.set('delay_ms', String(delayMs))

    const formatted = params.toString().replace(/%5B/gi, '[').replace(/%5D/gi, ']')
    return `${path}?${formatted}${hash}`
}

const tableOptions: UseServerTableOptions<InfiniteCells> = {
    httpClient: {
        async request<TResponse = unknown>(input: TableHttpRequest) {
            const targetInput =
                input.method === 'GET' && selectedDelayMs.value > 0
                    ? {
                          ...input,
                          url: appendDelayQueryParam(input.url, selectedDelayMs.value),
                      }
                    : input

            return defaultHttpClient.request<TResponse>(targetInput)
        },
    },
}

const deferredInitial = computed<TableInitialPayload<InfiniteCells> | undefined>(() => {
    const payload = props.deferredSkeletonTable
    if (payload === undefined) {
        return undefined
    }

    return {
        ...payload,
        schema: {
            ...payload.schema,
            name: 'infinite_scroll_deferred',
        },
        dynamic: {
            ...payload.dynamic,
            client_storage_scope: 'infinite_scroll_deferred',
        },
    }
})

const isDeferredHydrated = computed<boolean>(() => deferredInitial.value !== undefined)

const primaryTotalLabel = computed<string | null>(() => {
    const total = props.infiniteTable.meta.total
    return typeof total === 'number' ? `${total} orders` : null
})

function toggleTopScrollbar(): void {
    topScrollbarEnabled.value = !topScrollbarEnabled.value
}

function replayInitialSkeleton(): void {
    clearReplayTimer()
    isReplayingSkeleton.value = true
    replayTimer = setTimeout(() => {
        isReplayingSkeleton.value = false
        replayTimer = undefined
    }, SKELETON_REPLAY_DURATION_MS)
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Infinite Scroll, Skeletons & Pinning — Tabula Showcase" />

    <section class="space-y-8">
        <div class="space-y-6">
            <header class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <span
                        class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                    >
                        M11 Infinite Scroll
                    </span>
                    <span class="text-xs font-medium text-slate-600">
                        Auto-Load Scroll · Zero-Jump Skeletons · Top Scrollbar · Multi-Column Pinning
                    </span>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    Infinite Scroll, Skeletons &amp; Pinning
                </h1>
                <p class="max-w-3xl text-sm text-slate-600">
                    Explore <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">InfiniteScrollOrdersTable</code>
                    using <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">PaginationMode::LoadMore</code>,
                    <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">autoLoadOnScroll(true)</code>,
                    <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">topScrollbar(true)</code>,
                    14 wide <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">pinnable()</code> columns
                    (<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">L1/L2</code> left + <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">R1/R2</code> right + sticky row actions),
                    and real <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">Inertia::defer()</code> skeleton hydration.
                </p>
            </header>

            <DemoFeatureChecklist
                title="Infinite Scroll, Skeletons & Pinning Feature Coverage"
                :groups="DEMO_PAGE_FEATURES.infiniteScroll"
            />

            <section
                data-testid="infinite-scroll-controls"
                aria-label="Infinite scroll, layout, and skeleton controls"
                class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
            >
                <div class="flex flex-wrap items-end justify-between gap-4">
                    <div class="flex flex-wrap items-end gap-x-6 gap-y-3">
                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Container Max Height
                            </span>
                            <div
                                role="group"
                                aria-label="Container max height"
                                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    v-for="option in MAX_HEIGHT_OPTIONS"
                                    :key="String(option.value)"
                                    type="button"
                                    :data-max-height-option="option.value ?? 'null'"
                                    :aria-pressed="selectedMaxHeight === option.value"
                                    :class="getSwitcherButtonClasses(selectedMaxHeight === option.value)"
                                    @click="selectedMaxHeight = option.value"
                                >
                                    {{ option.label }}
                                </button>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Top Scrollbar
                            </span>
                            <button
                                type="button"
                                role="switch"
                                data-testid="top-scrollbar-toggle"
                                :aria-checked="topScrollbarEnabled"
                                aria-label="Top horizontal scrollbar"
                                class="inline-flex min-h-10 items-center gap-2 rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors"
                                :class="
                                    topScrollbarEnabled
                                        ? 'border-indigo-200 bg-indigo-50 text-indigo-900 hover:bg-indigo-100'
                                        : 'border-slate-200 bg-slate-100/80 text-slate-700 hover:bg-slate-200/70'
                                "
                                @click="toggleTopScrollbar"
                            >
                                <span
                                    class="size-2 rounded-full"
                                    :class="topScrollbarEnabled ? 'bg-indigo-600' : 'bg-slate-400'"
                                    aria-hidden="true"
                                />
                                <span>{{ topScrollbarEnabled ? 'On' : 'Off' }}</span>
                            </button>
                        </div>

                        <div class="space-y-1.5">
                            <span class="block text-xs font-medium text-slate-600">
                                Simulated Latency (<code class="font-mono text-[11px]">?delay_ms</code>)
                            </span>
                            <div
                                role="group"
                                aria-label="Simulated fetch latency"
                                class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                            >
                                <button
                                    v-for="option in DELAY_OPTIONS"
                                    :key="option.value"
                                    type="button"
                                    :data-delay-ms="option.value"
                                    :aria-pressed="selectedDelayMs === option.value"
                                    :class="getSwitcherButtonClasses(selectedDelayMs === option.value)"
                                    @click="selectedDelayMs = option.value"
                                >
                                    {{ option.label }}
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            v-if="isReplayingSkeleton"
                            data-testid="replay-skeleton-status"
                            role="status"
                            aria-live="polite"
                            class="inline-flex items-center gap-2 rounded-full border border-amber-200 bg-amber-50 px-3 py-1 text-xs font-medium text-amber-900"
                        >
                            <span
                                class="size-2 animate-pulse rounded-full bg-amber-600 motion-reduce:animate-none"
                                aria-hidden="true"
                            />
                            Showing &lt;TableSkeleton&gt; (8×7)…
                        </span>

                        <button
                            type="button"
                            data-testid="replay-skeleton-button"
                            :disabled="isReplayingSkeleton"
                            class="inline-flex min-h-10 items-center justify-center gap-2 rounded-lg bg-indigo-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs transition-colors hover:bg-indigo-700 disabled:cursor-wait disabled:bg-indigo-400"
                            @click="replayInitialSkeleton"
                        >
                            {{
                                isReplayingSkeleton
                                    ? 'Replaying Skeleton… (1.2s)'
                                    : 'Replay Initial Skeleton (1.2s)'
                            }}
                        </button>
                    </div>
                </div>

                <p class="rounded-lg border border-slate-200/80 bg-slate-50/70 px-3 py-2 text-xs text-slate-600">
                    Set <strong>Simulated Latency</strong> to <code class="font-mono text-slate-800">1200 ms</code> before sorting, filtering, or scrolling to the bottom to inspect zero-jump inline cell skeletons and bottom append skeleton rows. Open <strong>Columns</strong> to pin extra columns (<code class="font-mono text-slate-800">L3</code>/<code class="font-mono text-slate-800">R3</code>).
                </p>
            </section>

            <section
                data-testid="infinite-scroll-primary-section"
                aria-label="Primary infinite scroll orders table"
                class="space-y-2.5"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-semibold text-slate-900">
                            1. LoadMore Auto-Scroll &amp; Multi-Column Pinning
                        </h2>
                        <p class="text-xs text-slate-600">
                            14 cursor-safe columns (~2120px width) with <code class="font-mono text-slate-800">order_number</code> &amp; <code class="font-mono text-slate-800">customer_name</code> pinned left, <code class="font-mono text-slate-800">amount_cents</code> &amp; <code class="font-mono text-slate-800">status</code> pinned right, sticky row actions, and right-click context menu.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span
                            v-if="primaryTotalLabel"
                            class="rounded-full bg-slate-100 px-2.5 py-0.5 font-mono text-[11px] font-medium text-slate-700 ring-1 ring-inset ring-slate-200"
                        >
                            {{ primaryTotalLabel }}
                        </span>
                        <span
                            class="rounded-full bg-indigo-50 px-2.5 py-0.5 font-mono text-[11px] font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                        >
                            L1/L2 · R1/R2 Pinned
                        </span>
                    </div>
                </div>

                <DataTable
                    :initial="isReplayingSkeleton ? undefined : props.infiniteTable"
                    :options="tableOptions"
                    :transport="props.transport"
                    :max-height="selectedMaxHeight"
                    :top-scrollbar="topScrollbarEnabled"
                    :skeleton-rows="8"
                    :skeleton-columns="7"
                />
            </section>
        </div>

        <section
            data-testid="infinite-scroll-deferred-section"
            aria-label="Deferred Inertia skeleton hydration"
            class="space-y-3 border-t border-slate-200 pt-6"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="space-y-0.5">
                    <h2 class="text-base font-semibold text-slate-900">
                        2. Deferred Inertia Prop Hydration (<code class="font-mono text-sm text-slate-800">Inertia::defer()</code>)
                    </h2>
                    <p class="text-xs text-slate-600">
                        Hydrates via <code class="font-mono text-slate-800">toDeferredInertiaProp()</code> with isolated <code class="font-mono text-slate-800">inf_def</code> URL prefix and <code class="font-mono text-slate-800">infinite_scroll_deferred</code> storage scope, rendering <code class="font-mono text-slate-800">&lt;TableSkeleton :rows="6" :columns="7" max-height="320px"&gt;</code> until the deferred request resolves.
                    </p>
                </div>

                <span
                    data-testid="deferred-skeleton-status"
                    role="status"
                    aria-live="polite"
                    class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                    :class="
                        isDeferredHydrated
                            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                            : 'bg-amber-50 text-amber-900 ring-amber-200'
                    "
                >
                    <span
                        class="size-1.5 rounded-full"
                        :class="
                            isDeferredHydrated
                                ? 'bg-emerald-600'
                                : 'bg-amber-600 animate-pulse motion-reduce:animate-none'
                        "
                        aria-hidden="true"
                    />
                    {{ isDeferredHydrated ? 'Hydrated (inf_def)' : 'Streaming Deferred Prop' }}
                </span>
            </div>

            <DataTable
                :initial="deferredInitial"
                :transport="props.deferredTransport"
                :max-height="'320px'"
                :top-scrollbar="true"
                :skeleton-rows="6"
                :skeleton-columns="7"
            />
        </section>
    </section>
</template>
