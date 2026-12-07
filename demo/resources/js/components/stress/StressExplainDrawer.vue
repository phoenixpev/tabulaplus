<script setup lang="ts">
import { useDialogFocusTrap } from '@tabula/composables/useDialogFocusTrap'
import { computed, useTemplateRef } from 'vue'
import type { StressExplainBinding, StressTelemetrySnapshot } from '@/types/demo'
import { PLAN_BADGE_META, formatDurationMs } from './stressGuards'

const props = defineProps<{
    open: boolean
    tableKey: 'shipments' | 'wide'
    telemetry: StressTelemetrySnapshot | null
    isLoading: boolean
    error: string | null
}>()

const emit = defineEmits<{
    close: []
    reprofile: []
}>()

const dialogRef = useTemplateRef<HTMLElement>('dialogEl')

useDialogFocusTrap(
    () => props.open,
    dialogRef,
    () => emit('close'),
)

const worstPlanMeta = computed(() =>
    props.telemetry !== null ? PLAN_BADGE_META[props.telemetry.worst_plan] : null,
)

const primaryPlanMeta = computed(() =>
    props.telemetry !== null ? PLAN_BADGE_META[props.telemetry.primary_plan] : null,
)

const MAX_BINDING_PREVIEW_CHARS = 80

function formatBinding(binding: StressExplainBinding): string {
    if (binding === null) {
        return 'null'
    }
    if (typeof binding === 'string') {
        if (binding.length > MAX_BINDING_PREVIEW_CHARS) {
            return `${JSON.stringify(binding.slice(0, MAX_BINDING_PREVIEW_CHARS))}… (${binding.length} chars)`
        }
        return JSON.stringify(binding)
    }
    return String(binding)
}
</script>

<template>
    <div
        v-if="props.open"
        data-testid="stress-explain-backdrop"
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50 backdrop-blur-xs"
        @click.self="emit('close')"
    >
        <div
            ref="dialogEl"
            data-testid="stress-explain-drawer"
            role="dialog"
            aria-modal="true"
            aria-labelledby="stress-explain-drawer-title"
            tabindex="-1"
            class="flex h-full w-full max-w-3xl flex-col border-s border-slate-200 bg-white text-slate-900 shadow-2xl focus:outline-none"
        >
            <header class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4">
                <div class="space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800">
                            {{ props.tableKey === 'wide' ? 'StressWideMatrixTable' : 'StressShipmentsTable' }}
                        </span>
                        <span
                            v-if="worstPlanMeta !== null"
                            class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                            :class="worstPlanMeta.badgeClass"
                        >
                            <span class="size-1.5 rounded-full" :class="worstPlanMeta.dotClass" aria-hidden="true" />
                            {{ worstPlanMeta.label }}
                        </span>
                    </div>
                    <h2 id="stress-explain-drawer-title" class="text-base font-semibold text-slate-900">
                        SQL &amp; EXPLAIN QUERY PLAN Inspector
                    </h2>
                    <p class="text-xs text-slate-600">
                        Captured directly on the isolated <code class="font-mono">stress</code> connection with read-only SQLite <code class="font-mono">EXPLAIN QUERY PLAN</code> analysis.
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        data-testid="stress-explain-reprofile"
                        :disabled="props.isLoading"
                        class="inline-flex min-h-9 items-center justify-center rounded-lg border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-900 transition-colors hover:bg-indigo-100 disabled:cursor-wait disabled:opacity-60"
                        @click="emit('reprofile')"
                    >
                        {{ props.isLoading ? 'Profiling…' : 'Re-Profile' }}
                    </button>
                    <button
                        type="button"
                        data-testid="stress-explain-close"
                        aria-label="Close SQL and EXPLAIN inspector"
                        class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-700 transition-colors hover:bg-slate-100 hover:text-slate-950"
                        @click="emit('close')"
                    >
                        <svg viewBox="0 0 20 20" fill="currentColor" class="size-4" aria-hidden="true">
                            <path
                                d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z"
                            />
                        </svg>
                    </button>
                </div>
            </header>

            <div class="flex-1 space-y-5 overflow-y-auto px-5 py-4">
                <div
                    v-if="props.error !== null"
                    role="alert"
                    class="rounded-lg border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-xs font-medium text-rose-900"
                >
                    {{ props.error }}
                </div>

                <div
                    v-if="props.isLoading && props.telemetry === null"
                    class="rounded-xl border border-slate-200 bg-slate-50 p-6 text-center text-xs text-slate-600"
                >
                    Running live table query and EXPLAIN QUERY PLAN inspection…
                </div>

                <template v-else-if="props.telemetry !== null">
                    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-5">
                        <div class="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2">
                            <dt class="text-[11px] font-medium text-slate-600">Wall Time</dt>
                            <dd class="mt-0.5 font-mono text-sm font-semibold text-slate-950 tabular-nums">
                                {{ formatDurationMs(props.telemetry.wall_ms) }}
                            </dd>
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2">
                            <dt class="text-[11px] font-medium text-slate-600">SQL Time</dt>
                            <dd class="mt-0.5 font-mono text-sm font-semibold text-slate-950 tabular-nums">
                                {{ formatDurationMs(props.telemetry.sql_total_ms) }}
                            </dd>
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2">
                            <dt class="text-[11px] font-medium text-slate-600">Queries</dt>
                            <dd class="mt-0.5 font-mono text-sm font-semibold text-slate-950 tabular-nums">
                                {{ props.telemetry.query_count }}
                            </dd>
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2">
                            <dt class="text-[11px] font-medium text-slate-600">Peak RAM</dt>
                            <dd class="mt-0.5 font-mono text-sm font-semibold text-slate-950 tabular-nums">
                                {{ props.telemetry.memory_peak_mb.toFixed(2) }} MB
                            </dd>
                        </div>
                        <div class="rounded-lg border border-slate-200 bg-slate-50/70 px-3 py-2">
                            <dt class="text-[11px] font-medium text-slate-600">Primary Plan</dt>
                            <dd class="mt-0.5 font-mono text-xs font-semibold text-slate-950">
                                {{ primaryPlanMeta?.label ?? props.telemetry.primary_plan }}
                            </dd>
                        </div>
                    </dl>

                    <div class="rounded-lg border border-slate-200 bg-slate-50/60 p-3">
                        <h3 class="text-xs font-semibold text-slate-900">
                            Stage Waterfall Breakdown
                        </h3>
                        <dl class="mt-2 grid grid-cols-3 gap-2 font-mono text-[11px] sm:grid-cols-6 tabular-nums">
                            <div>
                                <dt class="text-slate-600">Validate</dt>
                                <dd class="font-semibold text-slate-950">
                                    {{ formatDurationMs(props.telemetry.waterfall.validate_ms) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-slate-600">Query</dt>
                                <dd class="font-semibold text-slate-950">
                                    {{ formatDurationMs(props.telemetry.waterfall.query_ms) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-slate-600">Count</dt>
                                <dd class="font-semibold text-slate-950">
                                    {{ formatDurationMs(props.telemetry.waterfall.count_ms) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-slate-600">Hydrate</dt>
                                <dd class="font-semibold text-slate-950">
                                    {{ formatDurationMs(props.telemetry.waterfall.hydrate_ms) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-slate-600">Serialize</dt>
                                <dd class="font-semibold text-slate-950">
                                    {{ formatDurationMs(props.telemetry.waterfall.serialize_ms) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-slate-600">Total</dt>
                                <dd class="font-semibold text-indigo-800">
                                    {{ formatDurationMs(props.telemetry.waterfall.total_ms) }}
                                </dd>
                            </div>
                        </dl>
                    </div>

                    <div class="space-y-3">
                        <h3 class="text-xs font-semibold text-slate-900">
                            Executed SQL Queries ({{ props.telemetry.queries.length }})
                        </h3>

                        <article
                            v-for="(entry, index) in props.telemetry.queries"
                            :key="`${index}-${entry.sql.slice(0, 32)}`"
                            :data-explain-query-index="index"
                            class="space-y-2.5 rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="font-mono text-xs font-semibold text-slate-900">
                                        #{{ index + 1 }}
                                    </span>
                                    <span
                                        class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-medium text-slate-700"
                                    >
                                        {{ entry.plan_scope }}
                                    </span>
                                    <span
                                        class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ring-1 ring-inset"
                                        :class="PLAN_BADGE_META[entry.plan_badge].badgeClass"
                                    >
                                        <span
                                            class="size-1.5 rounded-full"
                                            :class="PLAN_BADGE_META[entry.plan_badge].dotClass"
                                            aria-hidden="true"
                                        />
                                        {{ entry.plan_badge }}
                                    </span>
                                    <span
                                        class="rounded-full px-2 py-0.5 font-mono text-[10px] font-medium"
                                        :class="
                                            entry.uses_index
                                                ? 'bg-emerald-50 text-emerald-800'
                                                : 'bg-rose-50 text-rose-800'
                                        "
                                    >
                                        {{ entry.uses_index ? 'uses index' : 'no index' }}
                                    </span>
                                </div>

                                <span class="font-mono text-xs font-semibold text-indigo-800 tabular-nums">
                                    {{ formatDurationMs(entry.time_ms) }}
                                </span>
                            </div>

                            <pre
                                class="overflow-x-auto rounded-lg border border-slate-200 bg-slate-950 p-2.5 font-mono text-[11px] leading-relaxed text-slate-100"
                            ><code>{{ entry.sql }}</code></pre>

                            <div v-if="entry.bindings.length > 0" class="flex flex-wrap items-center gap-1.5">
                                <span class="text-[11px] font-medium text-slate-600">Bindings:</span>
                                <code
                                    v-for="(binding, bIndex) in entry.bindings"
                                    :key="bIndex"
                                    class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-800"
                                >
                                    {{ formatBinding(binding) }}
                                </code>
                            </div>

                            <div class="rounded-lg border border-slate-200/80 bg-slate-50 px-3 py-2">
                                <p class="text-[11px] font-semibold text-slate-700">
                                    EXPLAIN QUERY PLAN
                                </p>
                                <ul class="mt-1 space-y-0.5 font-mono text-[11px] text-slate-800">
                                    <li v-for="(line, lineIdx) in entry.plan_lines" :key="lineIdx">
                                        {{ line }}
                                    </li>
                                </ul>
                            </div>
                        </article>
                    </div>
                </template>
            </div>
        </div>
    </div>
</template>
