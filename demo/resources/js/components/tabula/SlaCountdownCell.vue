<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '@tabula'

export type SlaState = 'shipped' | 'on_track' | 'due_soon' | 'breached'

export interface SlaCountdownComponentProps {
    target_days?: number | undefined
    warn_within_hours?: number | undefined
    state?: SlaState | string | undefined
    label?: string | undefined
    detail?: string | undefined
}

const SLA_STATE_CONFIG: Record<
    SlaState,
    { label: string; pillClass: string; dotClass: string }
> = {
    shipped: {
        label: 'Shipped',
        pillClass:
            'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60',
        dotClass: 'bg-emerald-500',
    },
    on_track: {
        label: 'On Track',
        pillClass:
            'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
        dotClass: 'bg-sky-500',
    },
    due_soon: {
        label: 'Due Soon',
        pillClass:
            'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
        dotClass: 'bg-amber-500',
    },
    breached: {
        label: 'SLA Breached',
        pillClass:
            'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-700/60',
        dotClass: 'bg-rose-500',
    },
}

const props = defineProps<CellComponentProps<string | null, SlaCountdownComponentProps>>()

const resolvedState = computed<SlaState>(() => {
    const candidate = props.componentProps.state
    if (
        candidate === 'shipped' ||
        candidate === 'on_track' ||
        candidate === 'due_soon' ||
        candidate === 'breached'
    ) {
        return candidate
    }
    return 'on_track'
})

const stateConfig = computed(() => SLA_STATE_CONFIG[resolvedState.value])

const resolvedLabel = computed(() => {
    const custom = props.componentProps.label
    if (typeof custom === 'string' && custom.trim() !== '') {
        return custom
    }
    return stateConfig.value.label
})

const resolvedDetail = computed(() => {
    const custom = props.componentProps.detail
    if (typeof custom === 'string' && custom.trim() !== '') {
        return custom
    }

    const targetDays = props.componentProps.target_days ?? 3
    const warnHours = props.componentProps.warn_within_hours ?? 24

    switch (resolvedState.value) {
        case 'shipped':
            return 'Completed'
        case 'due_soon':
            return `Within ${warnHours}h window`
        case 'breached':
            return `Exceeded ${targetDays}d SLA`
        case 'on_track':
            return `${targetDays}d SLA target`
    }
})
</script>

<template>
    <div :data-sla-state="resolvedState" class="inline-flex flex-col items-start gap-0.5">
        <span
            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
            :class="stateConfig.pillClass"
        >
            <span class="size-1.5 shrink-0 rounded-full" :class="stateConfig.dotClass" aria-hidden="true" />
            <span>{{ resolvedLabel }}</span>
        </span>
        <span class="text-[11px] leading-tight text-tabula-muted">
            {{ resolvedDetail }}
        </span>
    </div>
</template>
