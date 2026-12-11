<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { onScopeDispose, shallowRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import StressChaosLab from '@/components/stress/StressChaosLab.vue'
import { formatBytes, formatNumber } from '@/components/stress/stressGuards'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoStressDatasetStats, StressBrowserMetrics } from '@/types/demo'

defineOptions({
    layout: DemoLayout,
})

const props = defineProps<{
    datasetStats: DemoStressDatasetStats
    seedCommand: string
}>()

const copiedSeedCommand = shallowRef(false)
const browserMetrics = shallowRef<StressBrowserMetrics>({
    dom_nodes: typeof document !== 'undefined' ? document.querySelectorAll('*').length : 0,
    fps: null,
    cls: 0,
    cls_supported: false,
})

let copyResetTimer: ReturnType<typeof setTimeout> | undefined
onScopeDispose(() => {
    if (copyResetTimer !== undefined) {
        clearTimeout(copyResetTimer)
        copyResetTimer = undefined
    }
})

async function copySeedCommand(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(props.seedCommand)
        copiedSeedCommand.value = true
        if (copyResetTimer !== undefined) {
            clearTimeout(copyResetTimer)
        }
        copyResetTimer = setTimeout(() => {
            copiedSeedCommand.value = false
            copyResetTimer = undefined
        }, 1800)
    } catch {
        // Ignore gracefully.
    }
}
</script>

<template>
    <Head title="Chaos, Drift &amp; Race Lab — Scale Lab — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Chaos, Cache-Tag Drift &amp; Race Lab
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Interactive chaos engineering harness for 1.05M shipments: Slow-vs-Tuned query race, Offset drift injection, concurrent burst percentile runner, stale-request cancellation, and SLA scorecard export.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.scaleChaosLab" />

        <div
            v-if="!props.datasetStats.seeded"
            data-testid="stress-unseeded-banner"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-950"
        >
            <div>
                <p class="font-semibold">Stress SQLite database not seeded yet.</p>
                <code data-testid="stress-seed-command" class="mt-1 block font-mono text-[11px]">
                    {{ props.seedCommand }}
                </code>
            </div>
            <button
                type="button"
                data-testid="copy-seed-command"
                class="rounded border border-amber-400 bg-white px-2.5 py-1 font-medium text-amber-900 hover:bg-amber-100"
                @click="copySeedCommand"
            >
                {{ copiedSeedCommand ? 'Copied' : 'Copy Seed Command' }}
            </button>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2 text-xs text-slate-600 shadow-2xs">
            <span>Rows: <strong class="font-mono text-slate-900">{{ formatNumber(props.datasetStats.total_rows) }}</strong> · Shipments: <strong class="font-mono text-slate-900">{{ formatNumber(props.datasetStats.shipments_total) }}</strong></span>
            <span>DB Size: <strong class="font-mono text-slate-900">{{ formatBytes(props.datasetStats.db_size_bytes) }}</strong></span>
        </div>

        <StressChaosLab
            :seeded="props.datasetStats.seeded"
            :latest-benchmark="null"
            :latest-explain="null"
            :browser-metrics="browserMetrics"
        />
    </section>
</template>
