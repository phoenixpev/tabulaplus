<script setup lang="ts">
import { computed, nextTick, onMounted, onScopeDispose, shallowRef, watch } from 'vue'
import type { TableDebugTelemetry } from '@tabula'
import type {
    StressBrowserMetrics,
    StressTelemetrySnapshot,
} from '@/types/demo'
import {
    PLAN_BADGE_META,
    formatDurationMs,
    formatNumber,
    isFiniteNumber,
    isRecord,
} from './stressGuards'

interface WaterfallSegment {
    key: 'validate' | 'query' | 'count' | 'hydrate' | 'serialize'
    label: string
    ms: number
    widthPct: number
    barClass: string
    dotClass: string
}

const props = defineProps<{
    tableKey: 'shipments' | 'wide'
    seeded: boolean
    debugTelemetry: TableDebugTelemetry | null
    explainTelemetry: StressTelemetrySnapshot | null
    isExplaining: boolean
    explainError: string | null
}>()

const emit = defineEmits<{
    inspect: []
    'update:browserMetrics': [metrics: StressBrowserMetrics]
}>()

const domNodes = shallowRef<number>(
    typeof document !== 'undefined' ? document.querySelectorAll('*').length : 0,
)
const fps = shallowRef<number | null>(null)
const clsScore = shallowRef<number>(0)
const clsSupported = shallowRef<boolean>(false)

let disposed = false
let rafId: number | undefined
let clsObserver: PerformanceObserver | null = null

function readNowMs(): number {
    if (typeof performance !== 'undefined' && typeof performance.now === 'function') {
        return performance.now()
    }
    return Date.now()
}

function emitBrowserMetrics(): void {
    emit('update:browserMetrics', {
        dom_nodes: domNodes.value,
        fps: fps.value,
        cls: clsScore.value,
        cls_supported: clsSupported.value,
    })
}

function sampleDomNodes(): void {
    if (disposed || typeof document === 'undefined') {
        return
    }
    const nextCount = document.querySelectorAll('*').length
    if (nextCount !== domNodes.value) {
        domNodes.value = nextCount
        emitBrowserMetrics()
    }
}

function startBrowserPulseSampling(): void {
    if (typeof PerformanceObserver === 'function') {
        try {
            clsObserver = new PerformanceObserver((list) => {
                let delta = 0
                for (const entry of list.getEntries()) {
                    if (!isRecord(entry)) {
                        continue
                    }
                    const hadRecentInput = entry.hadRecentInput === true
                    const value = entry.value
                    if (!hadRecentInput && isFiniteNumber(value)) {
                        delta += value
                    }
                }
                if (delta > 0) {
                    clsScore.value = Number((clsScore.value + delta).toFixed(4))
                    emitBrowserMetrics()
                }
            })
            clsObserver.observe({ type: 'layout-shift', buffered: true })
            clsSupported.value = true
        } catch {
            clsObserver = null
            clsSupported.value = false
        }
    }

    if (
        typeof window !== 'undefined' &&
        typeof requestAnimationFrame === 'function' &&
        typeof cancelAnimationFrame === 'function'
    ) {
        let frameCount = 0
        let windowStart = readNowMs()

        const tick = (timestamp: number): void => {
            if (disposed) {
                return
            }
            frameCount += 1
            const now = Number.isFinite(timestamp) ? timestamp : readNowMs()
            const elapsed = now - windowStart

            if (elapsed >= 500) {
                const measuredFps = Math.max(
                    1,
                    Math.min(240, Math.round((frameCount * 1000) / elapsed)),
                )
                let changed = false
                if (fps.value !== measuredFps) {
                    fps.value = measuredFps
                    changed = true
                }
                if (typeof document !== 'undefined') {
                    const nextDom = document.querySelectorAll('*').length
                    if (nextDom !== domNodes.value) {
                        domNodes.value = nextDom
                        changed = true
                    }
                }
                if (changed) {
                    emitBrowserMetrics()
                }
                frameCount = 0
                windowStart = now
            }

            rafId = requestAnimationFrame(tick)
        }

        rafId = requestAnimationFrame(tick)
    }
}

onMounted(() => {
    sampleDomNodes()
    emitBrowserMetrics()
    startBrowserPulseSampling()
})

watch(
    [() => props.tableKey, () => props.debugTelemetry, () => props.explainTelemetry],
    async () => {
        await nextTick()
        sampleDomNodes()
    },
)

onScopeDispose(() => {
    disposed = true
    if (rafId !== undefined && typeof cancelAnimationFrame === 'function') {
        cancelAnimationFrame(rafId)
        rafId = undefined
    }
    if (clsObserver !== null) {
        clsObserver.disconnect()
        clsObserver = null
    }
})

const hasValidDebugTelemetry = computed(
    () =>
        props.debugTelemetry !== null &&
        (isFiniteNumber(props.debugTelemetry.duration_ms) ||
            isFiniteNumber(props.debugTelemetry.query_count)),
)

const planMeta = computed(() =>
    props.explainTelemetry !== null ? PLAN_BADGE_META[props.explainTelemetry.worst_plan] : null,
)

const waterfallSegments = computed<WaterfallSegment[]>(() => {
    if (props.explainTelemetry === null) {
        return []
    }
    const wf = props.explainTelemetry.waterfall
    const stageSum =
        wf.validate_ms + wf.query_ms + wf.count_ms + wf.hydrate_ms + wf.serialize_ms
    const denominator = Math.max(stageSum, wf.total_ms, 0.001)

    const items: Array<{
        key: WaterfallSegment['key']
        label: string
        ms: number
        barClass: string
        dotClass: string
    }> = [
        {
            key: 'validate',
            label: 'Validate',
            ms: wf.validate_ms,
            barClass: 'bg-sky-500',
            dotClass: 'bg-sky-500',
        },
        {
            key: 'query',
            label: 'Query',
            ms: wf.query_ms,
            barClass: 'bg-indigo-600',
            dotClass: 'bg-indigo-600',
        },
        {
            key: 'count',
            label: 'Count',
            ms: wf.count_ms,
            barClass: 'bg-amber-500',
            dotClass: 'bg-amber-500',
        },
        {
            key: 'hydrate',
            label: 'Hydrate',
            ms: wf.hydrate_ms,
            barClass: 'bg-emerald-500',
            dotClass: 'bg-emerald-500',
        },
        {
            key: 'serialize',
            label: 'Serialize',
            ms: wf.serialize_ms,
            barClass: 'bg-violet-500',
            dotClass: 'bg-violet-500',
        },
    ]

    return items.map((item) => ({
        ...item,
        widthPct: item.ms > 0 ? Math.max(2, (item.ms / denominator) * 100) : 0,
    }))
})

const formattedCls = computed(() => clsScore.value.toFixed(3))
</script>

<template>
    <section
        data-testid="stress-telemetry-hud"
        aria-label="Live server and browser telemetry"
        class="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-xs font-semibold text-slate-900">
                    Telemetry HUD
                </span>
                <span
                    class="rounded-md bg-slate-100 px-2 py-0.5 font-mono text-[11px] font-medium text-slate-700"
                >
                    {{ props.tableKey === 'wide' ? 'stress_wide_matrix (50 cols)' : 'stress_shipments (17 cols)' }}
                </span>

                <div
                    v-if="hasValidDebugTelemetry && props.debugTelemetry !== null"
                    data-testid="stress-live-telemetry"
                    class="inline-flex flex-wrap items-center gap-2.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 font-mono text-xs text-slate-700"
                >
                    <span v-if="isFiniteNumber(props.debugTelemetry.duration_ms)" class="tabular-nums">
                        last query:
                        <strong class="text-slate-950">
                            {{ formatDurationMs(props.debugTelemetry.duration_ms) }}
                        </strong>
                    </span>
                    <span v-if="isFiniteNumber(props.debugTelemetry.query_count)" class="tabular-nums">
                        SQL:
                        <strong class="text-slate-950">
                            {{ props.debugTelemetry.query_count }}
                        </strong>
                    </span>
                </div>

                <template v-if="props.explainTelemetry !== null && planMeta !== null">
                    <span
                        data-testid="stress-hud-sql-ms"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 font-mono text-xs text-slate-700 tabular-nums"
                    >
                        Server SQL:
                        <strong class="text-slate-950">
                            {{ formatDurationMs(props.explainTelemetry.sql_total_ms) }}
                        </strong>
                    </span>
                    <span
                        data-testid="stress-hud-query-count"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 font-mono text-xs text-slate-700 tabular-nums"
                    >
                        Queries:
                        <strong class="text-slate-950">
                            {{ props.explainTelemetry.query_count }}
                        </strong>
                    </span>
                    <span
                        data-testid="stress-hud-memory"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 font-mono text-xs text-slate-700 tabular-nums"
                    >
                        Peak RAM:
                        <strong class="text-slate-950">
                            {{ props.explainTelemetry.memory_peak_mb.toFixed(2) }} MB
                        </strong>
                    </span>
                    <span
                        data-testid="stress-hud-explain-badge"
                        :title="planMeta.description"
                        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 font-mono text-[11px] font-semibold ring-1 ring-inset"
                        :class="planMeta.badgeClass"
                    >
                        <span class="size-1.5 rounded-full" :class="planMeta.dotClass" aria-hidden="true" />
                        {{ planMeta.label }}
                    </span>
                </template>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <div
                    data-testid="stress-browser-pulse"
                    class="inline-flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 bg-slate-50/80 px-3 py-1.5 font-mono text-[11px] text-slate-700 tabular-nums"
                >
                    <span data-testid="stress-pulse-dom">
                        DOM: <strong class="text-slate-950">{{ formatNumber(domNodes) }}</strong>
                    </span>
                    <span data-testid="stress-pulse-fps">
                        FPS: <strong class="text-slate-950">{{ fps === null ? '—' : fps }}</strong>
                    </span>
                    <span data-testid="stress-pulse-cls">
                        CLS: <strong class="text-slate-950">{{ formattedCls }}</strong>
                    </span>
                </div>

                <button
                    type="button"
                    data-testid="inspect-sql-explain-btn"
                    :disabled="!props.seeded || props.isExplaining"
                    class="inline-flex min-h-9 items-center justify-center gap-1.5 rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-900 shadow-2xs transition-colors hover:bg-indigo-100 disabled:cursor-not-allowed disabled:border-slate-200 disabled:bg-slate-100 disabled:text-slate-500"
                    @click="emit('inspect')"
                >
                    <span
                        v-if="props.isExplaining"
                        class="size-2 animate-pulse rounded-full bg-indigo-600 motion-reduce:animate-none"
                        aria-hidden="true"
                    />
                    {{ props.isExplaining ? 'Profiling SQL…' : 'Inspect SQL & EXPLAIN' }}
                </button>
            </div>
        </div>

        <div
            v-if="props.explainError !== null"
            data-testid="stress-explain-error"
            role="alert"
            class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs font-medium text-rose-900"
        >
            {{ props.explainError }}
        </div>

        <div
            v-if="props.explainTelemetry !== null"
            data-testid="stress-stage-waterfall"
            class="space-y-1.5 border-t border-slate-100 pt-2.5"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px]">
                <span class="font-medium text-slate-600">
                    Request Stage Waterfall
                </span>
                <span class="font-mono text-slate-700 tabular-nums">
                    Total wall: <strong class="text-slate-950">{{ formatDurationMs(props.explainTelemetry.waterfall.total_ms) }}</strong>
                </span>
            </div>

            <div
                class="flex h-2.5 w-full overflow-hidden rounded-full bg-slate-100 ring-1 ring-inset ring-slate-200/80"
                role="img"
                aria-label="Request stage latency breakdown bar"
            >
                <div
                    v-for="segment in waterfallSegments"
                    v-show="segment.widthPct > 0"
                    :key="segment.key"
                    :data-waterfall-stage="segment.key"
                    :title="`${segment.label}: ${formatDurationMs(segment.ms)}`"
                    class="h-full transition-all duration-200"
                    :class="segment.barClass"
                    :style="{ width: `${segment.widthPct}%` }"
                />
            </div>

            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 font-mono text-[11px] text-slate-600 tabular-nums">
                <span
                    v-for="segment in waterfallSegments"
                    :key="`${segment.key}-legend`"
                    class="inline-flex items-center gap-1.5"
                >
                    <span class="size-2 rounded-full" :class="segment.dotClass" aria-hidden="true" />
                    <span>{{ segment.label }}:</span>
                    <strong class="text-slate-900">{{ formatDurationMs(segment.ms) }}</strong>
                </span>
            </div>
        </div>
    </section>
</template>
