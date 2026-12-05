<script setup lang="ts">
import { computed } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import type { ActionVariant } from '../types/schema'
import { useTabulaCellEnv } from './cellEnv'

interface ActionButtonCellProps {
    label?: string | undefined
    icon?: string | null | undefined
    variant?: ActionVariant | undefined
    fallback_text?: string | null | undefined
    hidden?: boolean | undefined
}

const VARIANT_CLASSES: Record<ActionVariant, string> = {
    default:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    secondary:
        'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
    primary:
        'border-transparent bg-tabula-accent text-white hover:opacity-90',
    danger:
        'border-transparent bg-tabula-danger text-white hover:opacity-90',
}

const props = defineProps<CellComponentProps<unknown, ActionButtonCellProps>>()
const env = useTabulaCellEnv()

const canTrigger = computed(() => props.allowedInteractions.includes('trigger'))
const isHidden = computed(() => props.componentProps.hidden === true || !canTrigger.value)
const buttonLabel = computed(() => props.componentProps.label || props.column.label)
const variantClass = computed(() => VARIANT_CLASSES[props.componentProps.variant ?? 'secondary'])
const iconComponent = computed(() =>
    props.componentProps.icon ? resolveIcon(props.componentProps.icon, env.icons) : null,
)

async function onTrigger(): Promise<void> {
    if (isHidden.value || props.isBusy) {
        return
    }
    try {
        await props.invoke('trigger', {})
    } catch {
        // Error state is handled via props.error by useComponentInteractions.
    }
}
</script>

<template>
    <div class="flex flex-col gap-1">
        <span v-if="isHidden" class="text-xs text-tabula-muted">
            {{ componentProps.fallback_text ?? '' }}
        </span>

        <button
            v-else
            type="button"
            :disabled="isBusy"
            data-tabula-stop-row-click
            class="inline-flex min-h-7 min-w-7 items-center justify-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-60"
            :class="variantClass"
            @click.stop="onTrigger"
        >
            <component :is="iconComponent" v-if="iconComponent" class="h-3.5 w-3.5 shrink-0" />
            <span>{{ buttonLabel }}</span>
        </button>

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>
    </div>
</template>
