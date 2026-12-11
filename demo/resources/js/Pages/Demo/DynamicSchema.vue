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
import type { DemoDynamicSchemaSummary, TabulaCellRecord } from '@/types/demo'
import type { DynamicSchemaOrdersTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type DynamicSchemaCells = TabulaCellRecord<DynamicSchemaOrdersTableCells>

const props = defineProps<{
    dynamicSchemaTable: TableInitialPayload<DynamicSchemaCells>
    dynamicSchemaSummary: DemoDynamicSchemaSummary
    transport?: TableTransport<TableRow<DynamicSchemaCells>> | undefined
}>()

const isRefreshing = shallowRef(false)

function refreshDynamicSchema(): void {
    if (isRefreshing.value) {
        return
    }
    isRefreshing.value = true
    router.reload({
        only: ['dynamicSchemaSummary'],
        onFinish: () => {
            isRefreshing.value = false
        },
    })
}
</script>

<template>
    <Head title="Custom Fields &amp; Formulas — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Dynamic Custom Fields, Formulas &amp; Conditional Formatting
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                User-configured conditional highlight rules (FEAT-06), JSON-backed tenant custom fields, and AST-validated SQL formula columns (FEAT-08).
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.dynamicSchema" />

        <DataTable :initial="props.dynamicSchemaTable" :transport="props.transport" />

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Tenant Custom Fields ({{ props.dynamicSchemaSummary.custom_fields.length }}) &amp; Formula Columns ({{ props.dynamicSchemaSummary.formula_columns.length }})
            </summary>

            <div class="space-y-4 border-t border-slate-200 p-4 text-xs sm:p-5">
                <div class="flex justify-end">
                    <button
                        type="button"
                        data-testid="refresh-dynamic-schema-btn"
                        :disabled="isRefreshing"
                        class="rounded border border-slate-300 bg-white px-2.5 py-1 font-medium text-slate-700 hover:bg-slate-50"
                        @click="refreshDynamicSchema"
                    >
                        {{ isRefreshing ? 'Refreshing…' : 'Refresh Schema Registry' }}
                    </button>
                </div>

                <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <section data-testid="custom-fields-panel" class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5">
                        <h2 class="font-semibold text-slate-900">Tenant Custom Fields</h2>
                        <p v-if="props.dynamicSchemaSummary.custom_fields.length === 0" class="text-slate-500">
                            No custom fields defined yet.
                        </p>
                        <ul v-else class="space-y-2">
                            <li
                                v-for="field in props.dynamicSchemaSummary.custom_fields"
                                :key="field.id"
                                class="rounded border border-slate-200 bg-white p-2.5"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="font-semibold text-slate-900">{{ field.label }}</span>
                                    <code class="font-mono text-[11px] text-indigo-800">{{ field.key }}</code>
                                </div>
                                <div class="mt-0.5 text-slate-600">
                                    {{ field.type }} · {{ field.storage_target }}
                                </div>
                            </li>
                        </ul>
                    </section>

                    <section data-testid="formula-columns-panel" class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3.5">
                        <h2 class="font-semibold text-slate-900">SQL Formula Columns</h2>
                        <p v-if="props.dynamicSchemaSummary.formula_columns.length === 0" class="text-slate-500">
                            No formula columns defined yet.
                        </p>
                        <ul v-else class="space-y-2">
                            <li
                                v-for="formula in props.dynamicSchemaSummary.formula_columns"
                                :key="formula.id"
                                class="rounded border border-slate-200 bg-white p-2.5"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="font-semibold text-slate-900">{{ formula.label }}</span>
                                    <code class="font-mono text-[11px] text-indigo-800">{{ formula.key }}</code>
                                </div>
                                <code class="mt-1 block font-mono text-[11px] text-slate-700">
                                    {{ formula.expression }}
                                </code>
                            </li>
                        </ul>
                    </section>
                </div>
            </div>
        </details>
    </section>
</template>
