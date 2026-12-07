<script setup lang="ts">
import { computed } from 'vue'
import {
    BadgeCell,
    MoneyCell,
    StatusDotCell,
    type CellComponentProps,
    type SemanticTone,
} from '@tabula'
import type { TabulaCellRecord } from '@/types/demo'
import type { ThemingShowcaseTableCells } from '@/types/tabula'

export interface BrandedOrderCellProps {
    colors?: Record<string, SemanticTone | string> | undefined
    labels?: Record<string, string> | undefined
    default_tone?: SemanticTone | string | undefined
    pulse_values?: readonly string[] | undefined
    pulse?: boolean | undefined
    empty_text?: string | null | undefined
    status_colors?: Record<string, SemanticTone> | undefined
    status_labels?: Record<string, string> | undefined
}

const DEFAULT_STATUS_COLORS: Record<string, SemanticTone> = {
    pending: 'warning',
    processing: 'info',
    completed: 'success',
    cancelled: 'danger',
}

const DEFAULT_STATUS_LABELS: Record<string, string> = {
    pending: 'Pending',
    processing: 'Processing',
    completed: 'Completed',
    cancelled: 'Cancelled',
}

const props = defineProps<
    CellComponentProps<string | null, BrandedOrderCellProps, TabulaCellRecord<ThemingShowcaseTableCells>>
>()

const resolvedCurrency = computed(() => {
    const metaCurrency = props.row.meta['currency']
    return typeof metaCurrency === 'string' && metaCurrency.trim() !== '' ? metaCurrency : 'USD'
})

const statusDotProps = computed(() => ({
    colors: props.componentProps.colors,
    labels: props.componentProps.labels,
    default_tone: props.componentProps.default_tone,
    pulse_values: props.componentProps.pulse_values,
    pulse: props.componentProps.pulse,
    empty_text: props.componentProps.empty_text,
}))

const statusBadgeProps = computed(() => ({
    colors: props.componentProps.status_colors ?? DEFAULT_STATUS_COLORS,
    labels: props.componentProps.status_labels ?? DEFAULT_STATUS_LABELS,
    default_tone: 'neutral' as SemanticTone,
}))

const moneyProps = computed(() => ({
    currency: resolvedCurrency.value,
    in_cents: true,
}))
</script>

<template>
    <div
        data-testid="branded-order-cell"
        class="inline-flex flex-col gap-1 rounded-lg border border-tabula-border/80 bg-tabula-surface-subtle/60 px-2.5 py-1.5 shadow-2xs"
    >
        <div class="flex flex-wrap items-center gap-2">
            <StatusDotCell
                :value="props.value"
                :row="props.row"
                :column="props.column"
                :component-props="statusDotProps"
                :row-props="props.rowProps"
                :allowed-interactions="props.allowedInteractions"
                :is-busy="props.isBusy"
                :error="props.error"
                :invoke="props.invoke"
                :validate="props.validate"
            />
            <span
                v-if="props.row.cells.is_priority"
                class="inline-flex items-center rounded bg-tabula-accent/15 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-tabula-accent"
            >
                VIP
            </span>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <BadgeCell
                :value="props.row.cells.status ?? null"
                :row="props.row"
                :column="props.column"
                :component-props="statusBadgeProps"
                :allowed-interactions="props.allowedInteractions"
                :is-busy="props.isBusy"
                :error="props.error"
                :invoke="props.invoke"
            />
            <MoneyCell
                :value="props.row.cells.amount_cents ?? null"
                :row="props.row"
                :column="props.column"
                :component-props="moneyProps"
                :allowed-interactions="props.allowedInteractions"
                :is-busy="props.isBusy"
                :error="props.error"
                :invoke="props.invoke"
            />
        </div>
    </div>
</template>
