<script setup lang="ts">
import { computed } from 'vue'
import { formatNumber } from '../formatters'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface NumberCellProps {
    decimals?: number | undefined
    prefix?: string | undefined
    suffix?: string | undefined
    locale?: string | undefined
    empty_text?: string | undefined
}

const props = defineProps<CellComponentProps<number | string | null, NumberCellProps>>()
const env = useTabulaCellEnv()

const formatted = computed(() =>
    formatNumber(
        props.value,
        {
            locale: props.componentProps.locale ?? env.locale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            decimals: props.componentProps.decimals,
            prefix: props.componentProps.prefix,
            suffix: props.componentProps.suffix,
            emptyText: props.componentProps.empty_text,
        },
        env.formatters,
    ),
)

const isEmpty = computed(() => props.value === null || props.value === undefined || props.value === '')
</script>

<template>
    <span
        class="font-mono text-xs tabular-nums"
        :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
    >
        {{ formatted }}
    </span>
</template>
