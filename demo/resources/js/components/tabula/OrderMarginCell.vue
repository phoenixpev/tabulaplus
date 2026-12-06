<script setup lang="ts">
import { computed } from 'vue'
import { formatMoney, useTabulaCellEnv } from '@tabula'
import type { CellComponentProps } from '@tabula'

export interface OrderMarginComponentProps {
    currency?: string | undefined
    in_cents?: boolean | undefined
    locale?: string | undefined
    empty_text?: string | undefined
    margin_percent?: number | undefined
    highlight_above_cents?: number | undefined
    margin_cents?: number | null | undefined
    is_high_margin?: boolean | undefined
}

const props = defineProps<CellComponentProps<number | string | null, OrderMarginComponentProps>>()
const env = useTabulaCellEnv()

const currency = computed(() => {
    const raw = props.componentProps.currency
    return typeof raw === 'string' && raw.trim() !== '' ? raw.trim() : 'USD'
})

const inCents = computed(() => props.componentProps.in_cents ?? true)

const marginPercent = computed(() => {
    const raw = props.componentProps.margin_percent
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : 28
})

const marginPercentLabel = computed(() =>
    Number.isInteger(marginPercent.value)
        ? String(marginPercent.value)
        : marginPercent.value.toFixed(1).replace(/\.0$/, ''),
)

const highlightAboveCents = computed(() => {
    const raw = props.componentProps.highlight_above_cents
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : 50000
})

const isEmpty = computed(
    () => props.value === null || props.value === undefined || props.value === '',
)

const formattedAmount = computed(() =>
    formatMoney(
        props.value,
        currency.value,
        {
            locale: props.componentProps.locale ?? env.locale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            inCents: inCents.value,
            emptyText: props.componentProps.empty_text,
        },
        env.formatters,
    ),
)

const resolvedMarginCents = computed<number | null>(() => {
    if (props.componentProps.margin_cents !== undefined) {
        const provided = props.componentProps.margin_cents
        return typeof provided === 'number' && Number.isFinite(provided)
            ? Math.round(provided)
            : null
    }

    if (isEmpty.value) {
        return null
    }

    const numeric = typeof props.value === 'number' ? props.value : Number(props.value)
    if (!Number.isFinite(numeric)) {
        return null
    }

    const amountCents = inCents.value ? Math.round(numeric) : Math.round(numeric * 100)
    return Math.round(amountCents * (marginPercent.value / 100))
})

const isHighMargin = computed(() => {
    if (props.componentProps.is_high_margin !== undefined) {
        return Boolean(props.componentProps.is_high_margin)
    }
    return (
        resolvedMarginCents.value !== null &&
        resolvedMarginCents.value >= highlightAboveCents.value
    )
})

const formattedMargin = computed(() => {
    if (resolvedMarginCents.value === null) {
        return null
    }

    return formatMoney(
        resolvedMarginCents.value,
        currency.value,
        {
            locale: props.componentProps.locale ?? env.locale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            inCents: true,
        },
        env.formatters,
    )
})
</script>

<template>
    <div
        class="inline-flex flex-col items-end gap-0.5"
        :data-high-margin="isHighMargin ? 'true' : 'false'"
    >
        <span
            data-margin-total
            class="font-mono text-sm font-medium tabular-nums"
            :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
        >
            {{ formattedAmount }}
        </span>

        <span
            v-if="formattedMargin !== null"
            data-margin-pill
            class="inline-flex items-center rounded-full px-2 py-0.5 font-mono text-[11px] font-medium tabular-nums ring-1 ring-inset"
            :class="
                isHighMargin
                    ? 'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60'
                    : 'bg-slate-100 text-slate-700 ring-slate-200 dark:bg-slate-800 dark:text-slate-300 dark:ring-slate-700'
            "
        >
            Margin {{ formattedMargin }} ({{ marginPercentLabel }}%)
        </span>
    </div>
</template>
