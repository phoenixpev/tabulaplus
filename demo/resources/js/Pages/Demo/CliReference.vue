<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, shallowRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { DemoCliCommandRef, DemoGeneratorExample } from '@/types/demo'

defineOptions({
    layout: DemoLayout,
})

const props = defineProps<{
    cliCommands: DemoCliCommandRef[]
    generatorExamples: DemoGeneratorExample[]
}>()

const searchQuery = shallowRef('')

const filteredCommands = computed(() => {
    const q = searchQuery.value.trim().toLowerCase()
    if (q === '') {
        return props.cliCommands
    }
    return props.cliCommands.filter(
        (cmd) =>
            cmd.command.toLowerCase().includes(q) ||
            cmd.category.toLowerCase().includes(q) ||
            cmd.description.toLowerCase().includes(q),
    )
})
</script>

<template>
    <Head title="Artisan CLI &amp; Generators — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Artisan CLI &amp; Schema Generators
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Complete reference for all {{ props.cliCommands.length }} Tabula Artisan commands plus live <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">FEAT-10</code> database-introspected Table generator outputs.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.cliReference" />

        <div class="flex items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <input
                v-model="searchQuery"
                type="search"
                aria-label="Filter Artisan commands"
                placeholder="Filter commands by name, category, or description..."
                class="min-h-8 w-full max-w-md rounded-md border border-slate-300 bg-white px-3 py-1 text-xs text-slate-900 placeholder:text-slate-400 focus:border-indigo-500 focus:outline-none"
            />
            <span class="font-mono text-xs text-slate-600">
                {{ filteredCommands.length }} / {{ props.cliCommands.length }} commands
            </span>
        </div>

        <section
            data-testid="cli-commands-panel"
            aria-label="Artisan CLI commands reference"
            class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs"
        >
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-left text-xs">
                    <thead class="bg-slate-50 text-[11px] font-semibold uppercase tracking-wide text-slate-600">
                        <tr>
                            <th scope="col" class="px-4 py-3">Command</th>
                            <th scope="col" class="px-4 py-3">Category</th>
                            <th scope="col" class="px-4 py-3">Signature</th>
                            <th scope="col" class="px-4 py-3">Description</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 bg-white">
                        <tr v-for="cmd in filteredCommands" :key="cmd.command">
                            <td class="px-4 py-2.5 font-mono font-semibold text-indigo-800">{{ cmd.command }}</td>
                            <td class="px-4 py-2.5">
                                <span class="rounded bg-slate-100 px-2 py-0.5 font-medium text-slate-700">{{ cmd.category }}</span>
                            </td>
                            <td class="px-4 py-2.5 font-mono text-[11px] text-slate-700">{{ cmd.signature }}</td>
                            <td class="px-4 py-2.5 text-slate-600">{{ cmd.description }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            data-testid="generator-examples-panel"
            aria-label="FEAT-10 Schema Generator examples"
            class="space-y-3"
        >
            <h2 class="text-sm font-semibold text-slate-900">Schema-to-Table Generator Examples (FEAT-10)</h2>
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                <article
                    v-for="example in props.generatorExamples"
                    :key="example.title"
                    class="space-y-2 rounded-xl border border-slate-200 bg-white p-4 shadow-2xs"
                >
                    <h3 class="text-xs font-semibold text-slate-900">{{ example.title }}</h3>
                    <code class="block rounded bg-slate-100 px-2.5 py-1.5 font-mono text-[11px] text-indigo-800">
                        {{ example.command }}
                    </code>
                    <p class="text-xs text-slate-600">{{ example.summary }}</p>
                    <pre class="overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-[11px] leading-relaxed text-slate-100"><code>{{ example.generated_snippet }}</code></pre>
                </article>
            </div>
        </section>
    </section>
</template>
