<script setup lang="ts">
import { computed } from 'vue'
import { formatNumber, translateWithFallback } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { TableSchema } from '../types/schema'
import type { AiProposalImpactPreview } from '../types/wire'

const props = defineProps<{
    preview: AiProposalImpactPreview | null
    schema: TableSchema
    compact?: boolean | undefined
    silent?: boolean | undefined
}>()

const plugin = useTabulaContext()
const infoIcon = computed(() => resolveIcon('info', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

function tf(key: string, fallback: string, params?: Record<string, string | number>): string {
    return translateWithFallback(props.schema, plugin.t, key, fallback, params)
}

const state = computed(() => {
    const p = props.preview
    if (p === null) {
        return { tone: 'muted' as const, text: tf('ai.impact.loading', 'Counting rows…') }
    }
    const locale = props.schema.locale

    switch (p.status) {
        case 'redacted':
            return {
                tone: 'warning' as const,
                text: tf('ai.impact.redacted', 'Row count hidden: this filter targets a protected column'),
            }
        case 'timeout':
            return {
                tone: 'warning' as const,
                text: tf('ai.impact.timeout', 'Row count skipped (query timeout)'),
            }
        case 'unavailable':
            return {
                tone: 'muted' as const,
                text: tf('ai.impact.unavailable', 'Row count unavailable'),
            }
        default: {
            const matched = formatNumber(p.matched_count ?? 0, { locale }, plugin.formatters)
            const delta = p.delta_vs_current

            if (delta === null || delta === 0) {
                return {
                    tone: 'neutral' as const,
                    text: tf('ai.impact.matches_same', ':matched of :total rows match', {
                        matched,
                        total: formatNumber(p.total_count ?? 0, { locale }, plugin.formatters),
                    }),
                }
            }

            const abs = formatNumber(Math.abs(delta), { locale }, plugin.formatters)
            return delta < 0
                ? {
                      tone: 'positive' as const,
                      text: tf('ai.impact.matches_fewer', ':matched rows match · :delta fewer than now', {
                          matched,
                          delta: abs,
                      }),
                  }
                : {
                      tone: 'neutral' as const,
                      text: tf('ai.impact.matches_more', ':matched rows match · :delta more than now', {
                          matched,
                          delta: abs,
                      }),
                  }
        }
    }
})

const truncatedText = computed<string>(() => {
    const p = props.preview
    if (!p?.truncated) {
        return ''
    }
    return tf('ai.impact.truncated', 'Counted the first :rows rows', {
        rows: formatNumber(p.total_count ?? 0, { locale: props.schema.locale }, plugin.formatters),
    })
})

const TONE_CLASSES = {
    muted: 'border-tabula-border text-tabula-muted',
    neutral: 'border-tabula-border text-tabula-muted',
    positive: 'border-emerald-300 text-emerald-900 dark:border-emerald-700/70 dark:text-emerald-200',
    warning: 'border-amber-300 text-amber-900 dark:border-amber-700/70 dark:text-amber-200',
} as const
</script>

<template>
    <span
        data-tabula-ai-impact-preview
        :data-tabula-ai-impact-status="preview?.status ?? 'loading'"
        :data-tabula-ai-impact-kind="preview?.kind ?? undefined"
        :data-tabula-ai-impact-truncated="preview?.truncated ? 'true' : undefined"
        :role="props.silent ? undefined : 'status'"
        :aria-live="props.silent ? undefined : 'polite'"
        class="inline-flex min-h-7 max-w-full flex-wrap items-center gap-1.5 rounded-full border bg-tabula-surface-subtle px-2.5 py-0.5 text-[11px] font-medium tabular-nums"
        :class="[TONE_CLASSES[state.tone], props.compact ? 'mt-1.5' : '']"
    >
        <component
            :is="state.tone === 'warning' ? alertIcon : infoIcon"
            aria-hidden="true"
            class="h-3.5 w-3.5 shrink-0"
        />
        <span><bdi dir="auto">{{ state.text }}</bdi></span>
        <span
            v-if="preview?.truncated"
            data-tabula-ai-impact-truncated-note
            class="text-[10px]"
        >
            <bdi dir="auto">{{ truncatedText }}</bdi>
        </span>
    </span>
</template>
