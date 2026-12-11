<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed } from 'vue'
import {
    DataTable,
    TableGlobalSearch,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import { useTableLinkBus } from '@tabula/headless'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type {
    CustomersDashboardTableCells,
    InvoicesDashboardTableCells,
} from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type CustomersCells = TabulaCellRecord<CustomersDashboardTableCells>
type InvoicesCells = TabulaCellRecord<InvoicesDashboardTableCells>

const props = defineProps<{
    customersTable: TableInitialPayload<CustomersCells>
    invoicesTable: TableInitialPayload<InvoicesCells>
    customersTransport?: TableTransport<TableRow<CustomersCells>> | undefined
    invoicesTransport?: TableTransport<TableRow<InvoicesCells>> | undefined
}>()

const linkBus = useTableLinkBus()

const linkedCustomerSelection = computed(() =>
    linkBus.getSelection(props.customersTable.schema.name).value,
)

function clearLinkedCustomer(): void {
    linkBus.clear(props.customersTable.schema.name)
}
</script>

<template>
    <Head title="Multi-Table Linked Dashboard — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Multi-Table Linked Dashboard
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Coordinated Customers + Invoices tables connected via <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">useTableLinkBus()</code> and unified <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">&lt;TableGlobalSearch&gt;</code>.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.linkedTables" />

        <div class="space-y-3 rounded-xl border border-slate-200 bg-white p-3.5 shadow-2xs">
            <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <span>
                    Search both tables below, or click any Customer row to filter its linked Invoices.
                </span>
                <div v-if="linkedCustomerSelection !== null" class="flex items-center gap-2">
                    <span
                        data-testid="linked-customer-pill"
                        class="inline-flex items-center rounded-full bg-indigo-50 px-2.5 py-0.5 font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200"
                    >
                        Linked Customer Key: {{ linkedCustomerSelection.rowKey }}
                    </span>
                    <button
                        type="button"
                        data-testid="clear-linked-customer"
                        class="rounded border border-slate-200 bg-white px-2 py-0.5 text-[11px] font-medium text-slate-700 hover:bg-slate-50"
                        @click="clearLinkedCustomer"
                    >
                        Clear Link
                    </button>
                </div>
            </div>

            <TableGlobalSearch
                :tables="[props.customersTable.schema.name, props.invoicesTable.schema.name]"
                placeholder="Search customers and invoices..."
            />
        </div>

        <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
            <section aria-label="Customers directory" class="space-y-2">
                <h2 class="text-sm font-semibold text-slate-900">
                    Customers ({{ props.customersTable.meta.total ?? props.customersTable.data.length }})
                </h2>
                <DataTable
                    data-testid="linked-customers-table"
                    :initial="props.customersTable"
                    :transport="props.customersTransport"
                />
            </section>

            <section aria-label="Linked customer invoices" class="space-y-2">
                <h2 class="text-sm font-semibold text-slate-900">
                    Invoices ({{ props.invoicesTable.meta.total ?? props.invoicesTable.data.length }})
                </h2>
                <DataTable
                    data-testid="linked-invoices-table"
                    :initial="props.invoicesTable"
                    :transport="props.invoicesTransport"
                />
            </section>
        </div>
    </section>
</template>
