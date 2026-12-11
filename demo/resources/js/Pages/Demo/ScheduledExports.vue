<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoScheduledExportPreview } from '@/types/demo'

defineOptions({
    layout: DemoLayout,
})

const props = defineProps<{
    scheduledExportsPreview: DemoScheduledExportPreview[]
}>()
</script>

<template>
    <Head title="Scheduled Exports — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Scheduled Exports Registry
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Recurring cron exports registered in <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">AppServiceProvider::boot()</code> and executed cleanly via <code class="font-mono text-xs">php artisan tabula:run-scheduled-exports</code>.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.scheduledExports" />

        <div
            data-testid="scheduled-exports-table"
            class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs"
        >
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                    <thead class="bg-slate-50 text-[11px] font-semibold uppercase tracking-wide text-slate-600">
                        <tr>
                            <th scope="col" class="px-4 py-3">Key</th>
                            <th scope="col" class="px-4 py-3">Table</th>
                            <th scope="col" class="px-4 py-3">Cron &amp; TZ</th>
                            <th scope="col" class="px-4 py-3">Format &amp; Scope</th>
                            <th scope="col" class="px-4 py-3">Delivery Target</th>
                            <th scope="col" class="px-4 py-3">Next Run</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white text-slate-700">
                        <tr v-if="props.scheduledExportsPreview.length === 0">
                            <td colspan="6" class="px-4 py-6 text-center text-slate-500">
                                No scheduled exports registered.
                            </td>
                        </tr>
                        <tr
                            v-for="item in props.scheduledExportsPreview"
                            :key="item.key"
                            :data-schedule-key="item.key"
                        >
                            <td class="px-4 py-3 font-mono font-semibold text-indigo-800">
                                {{ item.key }}
                            </td>
                            <td class="px-4 py-3 font-mono text-slate-800">{{ item.table }}</td>
                            <td class="px-4 py-3 font-mono">
                                <span class="rounded bg-slate-100 px-1.5 py-0.5 text-slate-900">{{ item.cron }}</span>
                                <span class="ml-1.5 text-slate-500">{{ item.timezone }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded bg-emerald-50 px-1.5 py-0.5 font-mono font-semibold uppercase text-emerald-800">
                                    {{ item.format }}
                                </span>
                                <span class="ml-1.5 text-slate-600">{{ item.scope }}</span>
                            </td>
                            <td class="px-4 py-3 font-mono text-[11px] text-slate-700">
                                {{ item.delivery_target }}
                            </td>
                            <td class="px-4 py-3 font-mono text-[11px] text-slate-600">
                                {{ item.next_run_at }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</template>
