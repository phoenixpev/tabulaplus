<script setup lang="ts">
import { computed } from 'vue'
import { formatNumber, useTabulaCellEnv } from '@tabula'
import type { CellComponentProps } from '@tabula'

export interface QuantityStepperComponentProps {
    min?: number | null | undefined
    max?: number | null | undefined
    prefix?: string | null | undefined
    suffix?: string | null | undefined
    decimals?: number | null | undefined
    locale?: string | null | undefined
    empty_text?: string | null | undefined
}

const props = defineProps<CellComponentProps<number | string | null, QuantityStepperComponentProps>>()
const env = useTabulaCellEnv()

const canDecrement = computed(() => props.allowedInteractions.includes('decrement'))
const canIncrement = computed(() => props.allowedInteractions.includes('increment'))

const formattedValue = computed(() =>
    formatNumber(
        props.value,
        {
            locale: props.componentProps.locale ?? env.locale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            decimals: props.componentProps.decimals ?? undefined,
            prefix: props.componentProps.prefix ?? undefined,
            suffix: props.componentProps.suffix ?? undefined,
            emptyText: props.componentProps.empty_text ?? undefined,
        },
        env.formatters,
    ),
)

async function step(interaction: 'decrement' | 'increment'): Promise<void> {
    if (props.isBusy || !props.allowedInteractions.includes(interaction)) {
        return
    }

    try {
        await props.invoke(interaction, {})
    } catch {
        // Error state is surfaced via props.error by useComponentInteractions.
    }
}
</script>

<template>
    <div data-tabula-stop-row-click class="inline-flex flex-col gap-1">
        <div
            data-tabula-stop-row-click
            class="inline-flex items-center rounded-md border border-tabula-border bg-tabula-surface shadow-2xs"
        >
            <button
                type="button"
                data-tabula-stop-row-click
                data-stepper-action="decrement"
                :disabled="props.isBusy || !canDecrement"
                :aria-label="`Decrease ${props.column.label}`"
                class="inline-flex min-h-7 min-w-7 items-center justify-center border-e border-tabula-border px-2 text-xs font-semibold text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                @click.stop="step('decrement')"
            >
                -
            </button>

            <span
                data-stepper-value
                class="min-w-10 px-2.5 text-center font-mono text-xs font-medium tabular-nums text-tabula-text"
            >
                {{ formattedValue }}
            </span>

            <button
                type="button"
                data-tabula-stop-row-click
                data-stepper-action="increment"
                :disabled="props.isBusy || !canIncrement"
                :aria-label="`Increase ${props.column.label}`"
                class="inline-flex min-h-7 min-w-7 items-center justify-center border-s border-tabula-border px-2 text-xs font-semibold text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                @click.stop="step('increment')"
            >
                +
            </button>
        </div>

        <p v-if="props.error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ props.error }}
        </p>
    </div>
</template>
