<script setup lang="ts">
import { computed } from 'vue'
import type { CellComponentProps } from '@tabula'

interface ChannelPillComponentProps {
    tones?: Record<string, string> | undefined
}

const TONE_CLASSES: Record<string, string> = {
    neutral:
        'bg-slate-100 text-slate-800 ring-slate-300/80 dark:bg-slate-800 dark:text-slate-200 dark:ring-slate-600/70',
    info:
        'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
    success:
        'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60',
    warning:
        'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
    danger:
        'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-700/60',
    muted:
        'bg-slate-100/70 text-slate-700 ring-slate-200 dark:bg-slate-800/70 dark:text-slate-300 dark:ring-slate-700',
}

const CHANNEL_ORDER = ['web', 'api', 'sales', 'partner'] as const

const CHANNEL_LABELS: Record<string, string> = {
    web: 'Web',
    api: 'API',
    sales: 'Sales',
    partner: 'Partner',
}

const props = defineProps<CellComponentProps<string | null, ChannelPillComponentProps>>()

const rawChannel = computed(() => {
    if (props.value === null || props.value === undefined) {
        return null
    }
    const trimmed = String(props.value).trim()
    return trimmed === '' ? null : trimmed
})

const canCycle = computed(() => props.allowedInteractions.includes('cycle_channel'))

const availableChannels = computed<readonly string[]>(() => {
    const toneKeys = props.componentProps.tones ? Object.keys(props.componentProps.tones) : []
    return toneKeys.length > 0 ? toneKeys : CHANNEL_ORDER
})

const nextChannel = computed<string>(() => {
    const channels = availableChannels.value
    if (rawChannel.value === null) {
        return channels[0] ?? 'web'
    }
    const currentIdx = channels.indexOf(rawChannel.value)
    return channels[currentIdx === -1 ? 0 : (currentIdx + 1) % channels.length] ?? 'web'
})

const channelLabel = computed(() => {
    if (rawChannel.value === null) {
        return '—'
    }
    return CHANNEL_LABELS[rawChannel.value] ?? rawChannel.value
})

const nextChannelLabel = computed(
    () => CHANNEL_LABELS[nextChannel.value] ?? nextChannel.value,
)

const toneClass = computed(() => {
    if (rawChannel.value === null) {
        return TONE_CLASSES['muted']
    }
    const tone = props.componentProps.tones?.[rawChannel.value] ?? 'neutral'
    return TONE_CLASSES[tone] ?? TONE_CLASSES['neutral']
})

async function cycleChannel(): Promise<void> {
    if (props.isBusy || !canCycle.value) {
        return
    }

    try {
        await props.invoke('cycle_channel', { value: nextChannel.value })
    } catch {
        // Error state is surfaced via props.error by useComponentInteractions.
    }
}
</script>

<template>
    <div data-tabula-stop-row-click class="inline-flex flex-col items-start gap-1">
        <button
            v-if="canCycle"
            type="button"
            data-tabula-stop-row-click
            data-channel-cycle
            :disabled="props.isBusy"
            :aria-label="
                rawChannel === null
                    ? `Set channel to ${nextChannelLabel}`
                    : `Cycle channel from ${channelLabel} to ${nextChannelLabel}`
            "
            :title="`Switch channel to ${nextChannelLabel}`"
            class="inline-flex min-h-6 items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset transition-opacity hover:opacity-85 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-wait disabled:opacity-60"
            :class="toneClass"
            @click.stop="cycleChannel"
        >
            <span>{{ channelLabel }}</span>
        </button>

        <span v-else-if="rawChannel === null" class="text-xs text-tabula-muted">—</span>

        <span
            v-else
            class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
            :class="toneClass"
        >
            {{ channelLabel }}
        </span>

        <p v-if="props.error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ props.error }}
        </p>
    </div>
</template>
