<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef, useTemplateRef } from 'vue'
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
type InfiniteTabKey = 'primary' | 'deferred'

const props = defineProps<{
    infiniteTable: TableInitialPayload<InfiniteCells>
    deferredSkeletonTable?: TableInitialPayload<InfiniteCells> | undefined
    transport?: TableTransport<TableRow<InfiniteCells>> | undefined
    deferredTransport?: TableTransport<TableRow<InfiniteCells>> | undefined
}>()

const MAX_HEIGHT_OPTIONS: ReadonlyArray<{ value: string | null; label: string }> = [
    { value: '360px', label: '360px' },
    { value: '460px', label: '460px' },
    { value: null, label: 'Unbounded' },
]

const DELAY_OPTIONS: ReadonlyArray<{ value: number; label: string }> = [
    { value: 0, label: '0 ms' },
    { value: 400, label: '400 ms' },
    { value: 800, label: '800 ms' },
]

const tablistRef = useTemplateRef<HTMLElement>('tablistEl')
const activeTab = shallowRef<InfiniteTabKey>('primary')
const selectedMaxHeight = shallowRef<string | null>(props.infiniteTable.schema.max_height ?? '460px')
const topScrollbarEnabled = shallowRef<boolean>(props.infiniteTable.schema.top_scrollbar ?? true)
const autoLoadOnScroll = shallowRef<boolean>(props.infiniteTable.schema.auto_load_on_scroll ?? true)
const hasToggledAutoLoad = shallowRef<boolean>(false)
const selectedDelayMs = shallowRef<number>(0)
const isReplayingSkeleton = shallowRef<boolean>(false)

let replayTimer: ReturnType<typeof setTimeout> | undefined
const defaultHttpClient = createDefaultHttpClient()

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

const effectivePrimaryInitial = computed<TableInitialPayload<InfiniteCells>>(() => {
    if (!hasToggledAutoLoad.value) {
        return props.infiniteTable
    }

    return {
        ...props.infiniteTable,
        schema: {
            ...props.infiniteTable.schema,
            auto_load_on_scroll: autoLoadOnScroll.value,
        },
    }
})

const primaryTableKey = computed(() =>
    hasToggledAutoLoad.value ? `inf-autoload-${autoLoadOnScroll.value ? '1' : '0'}` : 'inf-default',
)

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
            auto_load_on_scroll: autoLoadOnScroll.value,
        },
        dynamic: {
            ...payload.dynamic,
            client_storage_scope: 'infinite_scroll_deferred',
        },
    }
})

const isDeferredHydrated = computed<boolean>(() => deferredInitial.value !== undefined)

const infiniteTabs = computed<ReadonlyArray<{ key: InfiniteTabKey; label: string }>>(() => [
    { key: 'primary', label: 'Primary Feed' },
    {
        key: 'deferred',
        label: `Deferred Prop (${isDeferredHydrated.value ? 'Hydrated' : 'Streaming'})`,
    },
])

function focusTabByIndex(index: number): void {
    const target = infiniteTabs.value[index]
    if (!target) {
        return
    }
    activeTab.value = target.key
    const btn = tablistRef.value?.querySelector<HTMLButtonElement>(
        `button[data-infinite-tab="${target.key}"]`,
    )
    btn?.focus()
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    const count = infiniteTabs.value.length
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        event.preventDefault()
        focusTabByIndex((index + 1) % count)
        return
    }
    if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        event.preventDefault()
        focusTabByIndex((index - 1 + count) % count)
        return
    }
    if (event.key === 'Home') {
        event.preventDefault()
        focusTabByIndex(0)
        return
    }
    if (event.key === 'End') {
        event.preventDefault()
        focusTabByIndex(count - 1)
    }
}

const primaryTotalLabel = computed<string | null>(() => {
    const total = props.infiniteTable.meta.total
    return typeof total === 'number' ? `${total} orders` : null
})

function replayInitialSkeleton(): void {
    clearReplayTimer()
    isReplayingSkeleton.value = true
    replayTimer = setTimeout(() => {
        isReplayingSkeleton.value = false
        replayTimer = undefined
    }, 1200)
}

function toggleAutoLoadOnScroll(): void {
    hasToggledAutoLoad.value = true
    autoLoadOnScroll.value = !autoLoadOnScroll.value
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Infinite Scroll &amp; Skeletons — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Infinite Scroll &amp; Zero-Jump Skeletons
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                LoadMore cursor appending with IntersectionObserver <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">autoLoadOnScroll</code>, bounded viewports, top scrollbar, and zero-jump skeletons.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.infiniteScroll" />

        <div
            data-testid="infinite-scroll-controls"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs"
        >
            <div class="flex flex-wrap items-center gap-3">
                <div
                    ref="tablistEl"
                    role="tablist"
                    aria-label="Infinite scroll table demos"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="(tab, index) in infiniteTabs"
                        :id="`infinite-tab-${tab.key}`"
                        :key="tab.key"
                        type="button"
                        role="tab"
                        :data-testid="`infinite-tab-${tab.key}`"
                        :data-infinite-tab="tab.key"
                        :aria-selected="activeTab === tab.key"
                        :aria-controls="`infinite-panel-${tab.key}`"
                        :tabindex="activeTab === tab.key ? 0 : -1"
                        :class="getSwitcherButtonClasses(activeTab === tab.key)"
                        @click="activeTab = tab.key"
                        @keydown="onTabKeydown($event, index)"
                    >
                        {{ tab.label }}
                    </button>
                </div>

                <button
                    type="button"
                    role="switch"
                    data-testid="auto-load-on-scroll-toggle"
                    :aria-checked="autoLoadOnScroll"
                    class="inline-flex min-h-8 items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                    :class="
                        autoLoadOnScroll
                            ? 'border-indigo-300 bg-indigo-50 text-indigo-900'
                            : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                    "
                    @click="toggleAutoLoadOnScroll"
                >
                    <span>Auto-Load Scroll:</span>
                    <span class="font-semibold">{{ autoLoadOnScroll ? 'On' : 'Off' }}</span>
                </button>

                <div
                    role="group"
                    aria-label="Scroll container height"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
                >
                    <button
                        v-for="option in MAX_HEIGHT_OPTIONS"
                        :key="option.value ?? 'null'"
                        type="button"
                        :data-max-height-option="option.value ?? 'null'"
                        :aria-pressed="selectedMaxHeight === option.value"
                        :class="getSwitcherButtonClasses(selectedMaxHeight === option.value)"
                        @click="selectedMaxHeight = option.value"
                    >
                        {{ option.label }}
                    </button>
                </div>

                <button
                    type="button"
                    role="switch"
                    data-testid="top-scrollbar-toggle"
                    :aria-checked="topScrollbarEnabled"
                    class="inline-flex min-h-8 items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium transition-colors"
                    :class="
                        topScrollbarEnabled
                            ? 'border-indigo-300 bg-indigo-50 text-indigo-900'
                            : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50'
                    "
                    @click="topScrollbarEnabled = !topScrollbarEnabled"
                >
                    <span>Top Scrollbar:</span>
                    <span class="font-semibold">{{ topScrollbarEnabled ? 'On' : 'Off' }}</span>
                </button>

                <div
                    role="group"
                    aria-label="Simulated fetch latency"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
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

            <button
                type="button"
                data-testid="replay-skeleton-button"
                :disabled="isReplayingSkeleton || activeTab !== 'primary'"
                class="inline-flex min-h-8 items-center justify-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-900 transition-colors hover:bg-indigo-100 disabled:cursor-wait disabled:opacity-60"
                @click="replayInitialSkeleton"
            >
                {{ isReplayingSkeleton ? 'Replaying Skeleton (1.2s)…' : 'Replay Initial Skeleton (1.2s)' }}
            </button>
        </div>

        <section
            v-if="activeTab === 'primary'"
            id="infinite-panel-primary"
            role="tabpanel"
            aria-labelledby="infinite-tab-primary"
            data-testid="infinite-scroll-primary-section"
            class="space-y-2.5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <div class="flex flex-wrap items-center gap-2">
                    <span v-if="primaryTotalLabel" class="font-medium text-slate-800">
                        {{ primaryTotalLabel }}
                    </span>
                    <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-700">
                        L1/L2 · R1/R2 Pinned
                    </span>
                    <span
                        v-if="isReplayingSkeleton"
                        data-testid="replay-skeleton-status"
                        role="status"
                        aria-live="polite"
                        class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-amber-900 ring-1 ring-inset ring-amber-200"
                    >
                        Replaying Skeleton (8 rows x 7 cols)
                    </span>
                </div>
            </div>

            <DataTable
                :key="primaryTableKey"
                :initial="isReplayingSkeleton ? undefined : effectivePrimaryInitial"
                :options="tableOptions"
                :transport="props.transport"
                :max-height="selectedMaxHeight"
                :top-scrollbar="topScrollbarEnabled"
                :skeleton-rows="8"
                :skeleton-columns="7"
            />
        </section>

        <section
            v-else
            id="infinite-panel-deferred"
            role="tabpanel"
            aria-labelledby="infinite-tab-deferred"
            data-testid="infinite-scroll-deferred-section"
            class="space-y-2.5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs text-slate-600">
                    Hydrates via <code class="font-mono text-slate-800">toDeferredInertiaProp()</code> with isolated <code class="font-mono text-slate-800">inf_def</code> URL prefix and <code class="font-mono text-slate-800">infinite_scroll_deferred</code> storage scope.
                </p>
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
