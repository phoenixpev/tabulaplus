<script setup lang="ts">
import { computed } from 'vue'
import { formatDate, formatMoney } from '@tabula'
import type { ActionSchema, ActionVariant, TableRow, ViewModeComponentProps } from '@tabula'

interface InvoiceStripViewProps {
    description?: string | undefined
}

const props = defineProps<ViewModeComponentProps<Record<string, unknown>, InvoiceStripViewProps>>()

const STATUS_BADGE_CLASSES: Record<string, string> = {
    pending:
        'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
    processing:
        'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
    completed:
        'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60',
    cancelled:
        'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-700/60',
}

const ACTION_BUTTON_CLASSES: Record<ActionVariant, string> = {
    default: 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    secondary: 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    primary: 'border-transparent bg-tabula-accent text-white hover:opacity-90',
    danger: 'border-tabula-border bg-tabula-surface text-tabula-danger hover:bg-rose-50 dark:hover:bg-rose-950/40',
}

const selectionEnabled = computed(
    () => props.schema.capabilities.row_selection || props.schema.selection.enabled,
)

function resolveOrderNumber(row: TableRow<Record<string, unknown>>): string {
    const val = row.cells['order_number']
    return typeof val === 'string' && val.trim() !== '' ? val : row._key
}

function resolveCustomerName(row: TableRow<Record<string, unknown>>): string {
    const val = row.cells['customer_name']
    return typeof val === 'string' && val.trim() !== '' ? val : '—'
}

function resolveStatus(row: TableRow<Record<string, unknown>>): string {
    const val = row.cells['status']
    return typeof val === 'string' && val.trim() !== '' ? val : 'unknown'
}

function statusPillClasses(status: string): string {
    return (
        STATUS_BADGE_CLASSES[status] ??
        'bg-slate-100 text-slate-800 ring-slate-300/80 dark:bg-slate-800 dark:text-slate-200 dark:ring-slate-600/70'
    )
}

function resolveCurrency(row: TableRow<Record<string, unknown>>): string {
    const compCurrency = row._component_props?.['amount_cents']?.['currency']
    if (typeof compCurrency === 'string' && compCurrency.trim() !== '') {
        return compCurrency
    }

    const cellCurrency = row.cells['currency']
    if (typeof cellCurrency === 'string' && cellCurrency.trim() !== '') {
        return cellCurrency
    }

    const metaCurrency = row.meta['currency']
    if (typeof metaCurrency === 'string' && metaCurrency.trim() !== '') {
        return metaCurrency
    }

    return 'USD'
}

function formatAmount(row: TableRow<Record<string, unknown>>): string {
    const raw = row.cells['amount_cents']
    const amount = typeof raw === 'number' || typeof raw === 'string' ? raw : null

    return formatMoney(amount, resolveCurrency(row), {
        locale: props.schema.locale,
        timezone: props.schema.timezone,
        inCents: true,
    })
}

function formatOrderedAt(row: TableRow<Record<string, unknown>>): string {
    const raw = row.cells['ordered_at']
    const value = typeof raw === 'string' || typeof raw === 'number' ? raw : null

    return formatDate(value, {
        locale: props.schema.locale,
        timezone: props.schema.timezone,
    })
}

function getVisibleRowActions(row: TableRow<Record<string, unknown>>): ActionSchema[] {
    const allowed = row._actions
    const visible: ActionSchema[] = []

    for (const item of props.schema.row_actions) {
        if (item.type === 'group') {
            visible.push(
                ...item.actions.filter(
                    (child) => allowed === undefined || allowed.includes(child.key),
                ),
            )
            continue
        }

        if (allowed === undefined || allowed.includes(item.key)) {
            visible.push(item)
        }
    }

    return visible
}
</script>

<template>
    <div data-tabula-view="invoice-strip" class="divide-y divide-tabula-border bg-tabula-surface">
        <div
            v-if="props.viewProps.description"
            class="flex flex-wrap items-center justify-between gap-2 bg-tabula-surface-subtle/60 px-4 py-2.5 text-xs text-tabula-muted sm:px-5"
        >
            <span>{{ props.viewProps.description }}</span>
            <span class="font-mono tabular-nums text-tabula-text">
                {{ props.rows.length }} {{ props.rows.length === 1 ? 'invoice' : 'invoices' }}
            </span>
        </div>

        <div v-if="props.rows.length === 0" data-tabula-empty class="px-6 py-12 text-center">
            <div class="mx-auto max-w-md space-y-2">
                <p class="text-sm font-semibold text-tabula-text">
                    {{
                        props.table.hasActiveFilters.value
                            ? props.schema.empty_state.filtered_heading
                            : props.schema.empty_state.heading
                    }}
                </p>
                <p class="text-xs text-tabula-muted">
                    {{
                        props.table.hasActiveFilters.value
                            ? props.schema.empty_state.filtered_description
                            : props.schema.empty_state.description
                    }}
                </p>
                <div v-if="props.table.hasActiveFilters.value" class="pt-2">
                    <button
                        type="button"
                        class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                        @click="props.table.clearAllFilters()"
                    >
                        Clear filters
                    </button>
                </div>
            </div>
        </div>

        <div v-else class="space-y-2.5 p-4 sm:p-5">
            <article
                v-for="row in props.rows"
                :key="row._key"
                :data-tabula-row="row._key"
                class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-tabula-border bg-tabula-surface px-4 py-3 shadow-2xs transition-colors hover:bg-tabula-surface-subtle/50"
            >
                <div class="flex min-w-0 flex-1 items-center gap-3">
                    <input
                        v-if="selectionEnabled"
                        type="checkbox"
                        data-tabula-stop-row-click
                        :checked="props.table.isRowSelected(row)"
                        :disabled="!props.table.isRowSelectable(row)"
                        :title="props.table.getRowDisabledReason(row) ?? undefined"
                        :aria-label="`Select row ${row._key}`"
                        class="h-4 w-4 shrink-0 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click.stop
                        @change="props.table.toggleRowSelection(row)"
                    />

                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-mono text-xs font-semibold text-tabula-text">
                                {{ resolveOrderNumber(row) }}
                            </span>

                            <span
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium capitalize ring-1 ring-inset"
                                :class="statusPillClasses(resolveStatus(row))"
                            >
                                {{ resolveStatus(row) }}
                            </span>
                        </div>

                        <p class="truncate text-sm font-medium text-tabula-text">
                            {{ resolveCustomerName(row) }}
                        </p>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-4">
                    <div class="text-end">
                        <p class="font-mono text-sm font-semibold tabular-nums text-tabula-text">
                            {{ formatAmount(row) }}
                        </p>
                        <p class="text-xs text-tabula-muted">
                            {{ formatOrderedAt(row) }}
                        </p>
                    </div>

                    <div
                        v-if="getVisibleRowActions(row).length > 0"
                        class="flex flex-wrap items-center gap-1.5"
                    >
                        <button
                            v-for="action in getVisibleRowActions(row)"
                            :key="action.key"
                            type="button"
                            data-tabula-stop-row-click
                            :data-tabula-action="action.key"
                            :disabled="props.table.isRowLockedByOther(row)"
                            class="inline-flex min-h-7 items-center rounded border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                            :class="ACTION_BUTTON_CLASSES[action.variant]"
                            @click.stop="props.triggerRowAction(action, row)"
                        >
                            {{ row._action_meta?.[action.key]?.label ?? action.label }}
                        </button>
                    </div>
                </div>
            </article>
        </div>
    </div>
</template>
