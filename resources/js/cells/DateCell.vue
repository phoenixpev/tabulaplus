<script setup lang="ts">
import { computed } from 'vue'
import { formatDate } from '../formatters'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface DateCellProps {
    format?: 'date' | 'datetime' | 'relative' | undefined
    timezone?: string | undefined
    tooltip_format?: 'date' | 'datetime' | undefined
    empty_text?: string | undefined
}

const props = defineProps<CellComponentProps<string | number | null, DateCellProps>>()
const env = useTabulaCellEnv()

const isEmpty = computed(() => props.value === null || props.value === undefined || props.value === '')
const activeTimezone = computed(() => props.componentProps.timezone ?? env.timezone.value)

const formatted = computed(() =>
    formatDate(
        props.value,
        {
            locale: env.locale.value,
            timezone: activeTimezone.value,
            column: props.column,
            row: props.row,
            format: props.componentProps.format ?? 'date',
            emptyText: props.componentProps.empty_text,
        },
        env.formatters,
    ),
)

const tooltipText = computed(() => {
    if (isEmpty.value) {
        return undefined
    }
    return formatDate(
        props.value,
        {
            locale: env.locale.value,
            timezone: activeTimezone.value,
            column: props.column,
            row: props.row,
            format: props.componentProps.tooltip_format ?? 'datetime',
        },
        env.formatters,
    )
})

const dateTimeAttr = computed(() => (isEmpty.value ? undefined : String(props.value)))
</script>

<template>
    <span v-if="isEmpty" class="text-xs text-tabula-muted">
        {{ componentProps.empty_text ?? '—' }}
    </span>
    <time
        v-else
        :datetime="dateTimeAttr"
        :title="tooltipText"
        class="whitespace-nowrap text-xs tabular-nums text-tabula-muted"
    >
        {{ formatted }}
    </time>
</template>
