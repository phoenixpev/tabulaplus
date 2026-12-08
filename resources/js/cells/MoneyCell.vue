<script setup lang="ts">
import { computed } from 'vue'
import { formatMoney } from '../formatters'
import type { CellComponentProps } from '../types/components'
import { resolveMoneyCurrency } from '../utils/cellValues'
import { useTabulaCellEnv } from './cellEnv'

interface MoneyCellProps {
    currency?: string | undefined
    currency_column?: string | null | undefined
    in_cents?: boolean | undefined
    locale?: string | undefined
    empty_text?: string | undefined
}

const props = defineProps<CellComponentProps<number | string | null, MoneyCellProps>>()
const env = useTabulaCellEnv()

const activeCurrency = computed(() =>
    resolveMoneyCurrency(props.row, props.column, props.componentProps as Record<string, unknown>),
)

const formatted = computed(() =>
    formatMoney(
        props.value,
        activeCurrency.value,
        {
            locale: props.componentProps.locale ?? env.locale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            inCents: props.componentProps.in_cents ?? true,
            emptyText: props.componentProps.empty_text,
        },
        env.formatters,
    ),
)

const isEmpty = computed(() => props.value === null || props.value === undefined || props.value === '')
</script>

<template>
    <span
        class="font-mono text-sm font-medium tabular-nums"
        :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
    >
        {{ formatted }}
    </span>
</template>
