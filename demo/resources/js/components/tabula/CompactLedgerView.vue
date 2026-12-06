<script setup lang="ts">
import { computed } from 'vue'
import { formatMoney } from '@tabula'
import type { ActionSchema, ActionVariant, TableRow, ViewModeComponentProps } from '@tabula'

export interface CompactLedgerViewProps {
    highlight_breached?: boolean | undefined
    show_margin?: boolean | undefined
}

const props = defineProps<ViewModeComponentProps<Record<string, unknown>, CompactLedgerViewProps>>()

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

const SLA_BADGE_CLASSES: Record<string, string> = {
    shipped:
        'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60',
    on_track:
        'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
    due_soon:
        'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
    breached:
        'bg-rose-100 text-rose-900 ring-rose-300 dark:bg-rose-950/80 dark:text-rose-200 dark:ring-rose-700',
}

const SLA_DEFAULT_LABELS: Record<string, string> = {
    shipped: 'Shipped',
    on_track: 'On Track',
    due_soon: 'Due Soon',
    breached: 'SLA Breached',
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

const highlightBreached = computed(() => props.viewProps.highlight_breached !== false)
const showMargin = computed(() => props.viewProps.show_margin !== false)

function resolveOrderNumber(row: TableRow<Record<string, unknown>>): string {
    const val = row.cells['order_number']
    return typeof val === 'string' && val.trim() !== '' ? val : row._key
}

function resolveCustomerName(row: TableRow<Record<string, unknown>>): string {
    const val = row.cells['customer_name']
    return typeof val === 'string' && val.trim() !== '' ? val : '—'
}

function resolveTeamName(row: TableRow<Record<string, unknown>>): string {
    const val = row.cells['team_name']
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

function resolveSlaMeta(row: TableRow<Record<string, unknown>>): {
    state: string
    label: string
    detail: string | null
} {
    const slaProps = row._component_props?.['sla_deadline']
    const rawState = typeof slaProps?.['state'] === 'string' ? slaProps['state'] : 'on_track'
    const rawLabel = typeof slaProps?.['label'] === 'string' ? slaProps['label'] : null
    const rawDetail = typeof slaProps?.['detail'] === 'string' ? slaProps['detail'] : null

    return {
        state: rawState,
        label: rawLabel && rawLabel.trim() !== '' ? rawLabel : (SLA_DEFAULT_LABELS[rawState] ?? rawState),
        detail: rawDetail && rawDetail.trim() !== '' ? rawDetail : null,
    }
}

function isRowSlaBreached(row: TableRow<Record<string, unknown>>): boolean {
    if (!highlightBreached.value) {
        return false
    }
    return row._component_props?.['sla_deadline']?.['state'] === 'breached'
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

function resolveMarginSummary(row: TableRow<Record<string, unknown>>): {
    formatted: string | null
    isHighMargin: boolean
} {
    const marginProps = row._component_props?.['amount_cents']
    const providedMargin = marginProps?.['margin_cents']
    let marginCents: number | null = null

    if (typeof providedMargin === 'number' && Number.isFinite(providedMargin)) {
        marginCents = Math.round(providedMargin)
    } else if (providedMargin === undefined) {
        const rawAmount = row.cells['amount_cents']
        const numeric =
            typeof rawAmount === 'number'
                ? rawAmount
                : typeof rawAmount === 'string' && rawAmount.trim() !== ''
                  ? Number(rawAmount)
                  : Number.NaN
        if (Number.isFinite(numeric)) {
            const pct =
                typeof marginProps?.['margin_percent'] === 'number'
                    ? marginProps['margin_percent']
                    : 28
            marginCents = Math.round(numeric * (pct / 100))
        }
    }

    if (marginCents === null) {
        return { formatted: null, isHighMargin: false }
    }

    const threshold =
        typeof marginProps?.['highlight_above_cents'] === 'number'
            ? marginProps['highlight_above_cents']
            : 50000
    const isHighMargin =
        typeof marginProps?.['is_high_margin'] === 'boolean'
            ? marginProps['is_high_margin']
            : marginCents >= threshold

    return {
        formatted: formatMoney(marginCents, resolveCurrency(row), {
            locale: props.schema.locale,
            timezone: props.schema.timezone,
            inCents: true,
        }),
        isHighMargin,
    }
}

function formatPriorityRating(row: TableRow<Record<string, unknown>>): {
    score: string
    stars: string
    hasRating: boolean
} {
    const raw = row.cells['priority_rating']
    if (typeof raw !== 'number' || !Number.isFinite(raw) || raw < 1) {
        return { score: 'Unrated', stars: '☆☆☆☆☆', hasRating: false }
    }

    const rating = Math.min(5, Math.max(1, Math.trunc(raw)))
    return {
        score: `${rating}/5`,
        stars: '★'.repeat(rating) + '☆'.repeat(5 - rating),
        hasRating: true,
    }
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
    <div data-tabula-view="compact-ledger" class="divide-y divide-tabula-border bg-tabula-surface">
        <div
            class="flex flex-wrap items-center justify-between gap-2 bg-tabula-surface-subtle/60 px-4 py-2 text-xs text-tabula-muted sm:px-5"
        >
            <div class="flex flex-wrap items-center gap-2">
                <span class="font-semibold text-tabula-text">Compact Financial &amp; SLA Ledger</span>
                <span
                    v-if="highlightBreached"
                    class="rounded-full bg-rose-50 px-2 py-0.5 text-[11px] font-medium text-rose-800 ring-1 ring-inset ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-800"
                >
                    Breached Highlight
                </span>
                <span
                    v-if="showMargin"
                    class="rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium text-emerald-800 ring-1 ring-inset ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-800"
                >
                    Net Margin Column
                </span>
            </div>
            <span class="font-mono tabular-nums text-tabula-text">
                {{ props.rows.length }} {{ props.rows.length === 1 ? 'entry' : 'entries' }}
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

        <div v-else class="overflow-x-auto">
            <table class="w-full border-collapse text-left text-xs text-tabula-text">
                <thead
                    class="border-b border-tabula-border bg-tabula-surface-subtle/80 text-[11px] font-semibold uppercase tracking-wide text-tabula-muted"
                >
                    <tr>
                        <th v-if="selectionEnabled" scope="col" class="w-10 px-3 py-2">
                            <span class="sr-only">Select</span>
                        </th>
                        <th scope="col" class="px-3 py-2">Order / Customer</th>
                        <th scope="col" class="px-3 py-2">Team</th>
                        <th scope="col" class="px-3 py-2">Status</th>
                        <th scope="col" class="px-3 py-2">SLA State</th>
                        <th scope="col" class="px-3 py-2 text-right">Amount</th>
                        <th v-if="showMargin" scope="col" class="px-3 py-2 text-right">
                            Est. Margin
                        </th>
                        <th scope="col" class="px-3 py-2">Priority</th>
                        <th scope="col" class="px-3 py-2 text-right">Actions</th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-tabula-border">
                    <tr
                        v-for="row in props.rows"
                        :key="row._key"
                        :data-tabula-row="row._key"
                        :data-sla-breached="isRowSlaBreached(row) ? 'true' : 'false'"
                        class="transition-colors"
                        :class="
                            isRowSlaBreached(row)
                                ? 'bg-rose-50/80 hover:bg-rose-100/70 dark:bg-rose-950/35 dark:hover:bg-rose-950/50'
                                : 'bg-tabula-surface hover:bg-tabula-surface-subtle/60'
                        "
                    >
                        <td v-if="selectionEnabled" class="px-3 py-2 align-middle">
                            <input
                                type="checkbox"
                                data-tabula-stop-row-click
                                :checked="props.table.isRowSelected(row)"
                                :disabled="!props.table.isRowSelectable(row)"
                                :title="props.table.getRowDisabledReason(row) ?? undefined"
                                :aria-label="`Select row ${row._key}`"
                                class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click.stop
                                @change="props.table.toggleRowSelection(row)"
                            />
                        </td>

                        <td class="px-3 py-2 align-middle">
                            <div class="flex flex-col">
                                <span class="font-mono font-semibold text-tabula-text">
                                    {{ resolveOrderNumber(row) }}
                                </span>
                                <span class="truncate text-xs text-tabula-muted">
                                    {{ resolveCustomerName(row) }}
                                </span>
                            </div>
                        </td>

                        <td class="whitespace-nowrap px-3 py-2 align-middle text-tabula-text">
                            {{ resolveTeamName(row) }}
                        </td>

                        <td class="whitespace-nowrap px-3 py-2 align-middle">
                            <span
                                class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium capitalize ring-1 ring-inset"
                                :class="statusPillClasses(resolveStatus(row))"
                            >
                                {{ resolveStatus(row) }}
                            </span>
                        </td>

                        <td class="whitespace-nowrap px-3 py-2 align-middle">
                            <div class="flex flex-col items-start gap-0.5">
                                <span
                                    class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset"
                                    :class="
                                        SLA_BADGE_CLASSES[resolveSlaMeta(row).state] ??
                                        SLA_BADGE_CLASSES['on_track']
                                    "
                                >
                                    {{ resolveSlaMeta(row).label }}
                                </span>
                                <span
                                    v-if="resolveSlaMeta(row).detail"
                                    class="text-[11px] text-tabula-muted"
                                >
                                    {{ resolveSlaMeta(row).detail }}
                                </span>
                            </div>
                        </td>

                        <td
                            class="whitespace-nowrap px-3 py-2 text-right align-middle font-mono font-semibold tabular-nums text-tabula-text"
                        >
                            {{ formatAmount(row) }}
                        </td>

                        <td
                            v-if="showMargin"
                            data-ledger-margin
                            class="whitespace-nowrap px-3 py-2 text-right align-middle"
                        >
                            <span
                                v-if="resolveMarginSummary(row).formatted !== null"
                                class="inline-flex items-center rounded-full px-2 py-0.5 font-mono text-[11px] font-medium tabular-nums ring-1 ring-inset"
                                :class="
                                    resolveMarginSummary(row).isHighMargin
                                        ? 'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60'
                                        : 'bg-slate-100 text-slate-700 ring-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-700'
                                "
                            >
                                {{ resolveMarginSummary(row).formatted }}
                            </span>
                            <span v-else class="text-tabula-muted">—</span>
                        </td>

                        <td class="whitespace-nowrap px-3 py-2 align-middle">
                            <span
                                class="inline-flex items-center gap-1 font-mono text-[11px]"
                                :class="
                                    formatPriorityRating(row).hasRating
                                        ? 'text-amber-700 dark:text-amber-300'
                                        : 'text-tabula-muted'
                                "
                            >
                                <span aria-hidden="true">{{ formatPriorityRating(row).stars }}</span>
                                <span>{{ formatPriorityRating(row).score }}</span>
                            </span>
                        </td>

                        <td class="whitespace-nowrap px-3 py-2 text-right align-middle">
                            <div
                                v-if="getVisibleRowActions(row).length > 0"
                                class="inline-flex flex-wrap items-center justify-end gap-1.5"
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
                            <span v-else class="text-tabula-muted">—</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
