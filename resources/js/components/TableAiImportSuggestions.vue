<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { resolveAiTextDirection, type ResolvedAiTextDirection } from '../utils/locale'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const importAssistBudgetExceeded = computed(() => props.table.ai.importAssistBudgetExceeded.value)

const preview = computed(() => props.table.importState.value.preview)
const isLoading = computed(() => props.table.ai.importAssistStatus.value === 'loading')

const activeAssist = computed(() => {
    const assist = props.table.ai.importAssist.value
    const currentPreview = preview.value
    if (!assist || !currentPreview || assist.import_token !== currentPreview.import_token) {
        return null
    }
    return assist
})

const importTextMeta = computed<ResolvedAiTextDirection>(() =>
    resolveAiTextDirection(
        activeAssist.value?.response_dir,
        activeAssist.value?.response_locale,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    ),
)

const highConfidenceCount = computed<number>(() => {
    if (!activeAssist.value) {
        return 0
    }
    return activeAssist.value.suggestions.filter(
        (s) => s.suggested_header !== null && s.suggested_header !== '' && s.confidence >= 0.8,
    ).length
})

function resolveColumnLabel(columnKey: string): string {
    const col = props.table.schema.value.imports?.columns.find((entry) => entry.key === columnKey)
    return col?.label ?? columnKey
}

function onSuggest(): void {
    const token = preview.value?.import_token
    if (!token || isLoading.value) {
        return
    }
    void props.table.ai.requestAiImportAssist(token)
}

async function onApplyHighConfidence(): Promise<void> {
    const applied = props.table.ai.applyAiImportSuggestions(0.8)
    const file = props.table.importState.value.file
    if (file !== null && Object.keys(applied).length > 0) {
        const nextPreview = await props.table.uploadImportPreview(file, applied)
        if (nextPreview !== null && Object.keys(nextPreview.detected_mapping).length === 0) {
            props.table.setImportMapping(applied)
        }
    }
}
</script>

<template>
    <div
        data-tabula-ai-import-suggestions
        class="space-y-3 rounded-md border border-tabula-border bg-tabula-surface-subtle/60 p-3 text-start text-xs"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <button
                type="button"
                data-tabula-ai-import-assist-trigger
                :disabled="isLoading || !preview?.import_token"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSuggest"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>
                    {{ translate(props.table.schema.value, plugin.t, 'ai.import_suggest_mappings') }}
                </span>
            </button>

            <span
                v-if="isLoading"
                role="status"
                aria-live="polite"
                class="text-tabula-muted"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.loading_import') }}
            </span>
        </div>

        <div
            v-if="props.table.ai.importAssistError.value"
            role="alert"
            data-tabula-ai-import-error
            :data-tabula-ai-budget-exceeded="
                importAssistBudgetExceeded
                    ? (importAssistBudgetExceeded.scope ?? 'unknown')
                    : undefined
            "
            class="rounded-md border px-3 py-2 text-xs"
            :class="
                importAssistBudgetExceeded
                    ? 'border-amber-300 bg-amber-50/90 text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200'
                    : 'border-rose-200 bg-rose-50 text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40'
            "
        >
            <div v-if="importAssistBudgetExceeded" class="flex items-start gap-2">
                <component :is="clockIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                <div class="min-w-0 flex-1">
                    <p class="font-medium">
                        {{ props.table.ai.importAssistError.value }}
                    </p>
                    <p
                        v-if="props.table.ai.importAssistErrorDetail.value"
                        data-tabula-ai-import-error-detail
                        class="mt-1 break-words font-mono text-[11px] opacity-90"
                    >
                        {{ props.table.ai.importAssistErrorDetail.value }}
                    </p>
                </div>
            </div>
            <template v-else>
                <p class="font-medium">
                    {{ props.table.ai.importAssistError.value }}
                </p>
                <p
                    v-if="props.table.ai.importAssistErrorDetail.value"
                    data-tabula-ai-import-error-detail
                    class="mt-1 break-words font-mono text-[11px] opacity-90"
                >
                    {{ props.table.ai.importAssistErrorDetail.value }}
                </p>
            </template>
        </div>

        <div v-if="activeAssist !== null" class="space-y-3">
            <ul
                v-if="activeAssist.warnings.length > 0"
                data-tabula-ai-import-warnings
                :lang="importTextMeta.lang"
                :dir="importTextMeta.dir"
                class="list-disc space-y-1 rounded-md border border-amber-300 bg-amber-50/80 ps-6 pe-3 py-2 text-start text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <li v-for="(warning, idx) in activeAssist.warnings" :key="idx">
                    {{ warning }}
                </li>
            </ul>

            <ul v-if="activeAssist.suggestions.length > 0" class="space-y-1.5">
                <li
                    v-for="suggestion in activeAssist.suggestions"
                    :key="suggestion.column_key"
                    class="rounded border border-tabula-border bg-tabula-surface px-2.5 py-2"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="font-medium text-tabula-text">
                                {{ resolveColumnLabel(suggestion.column_key) }}
                            </span>
                            <span class="inline-block text-tabula-muted rtl:rotate-180">→</span>
                            <bdi dir="auto" class="font-mono text-tabula-text">
                                {{ suggestion.suggested_header ?? '—' }}
                            </bdi>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <span
                                data-tabula-ai-import-confidence
                                class="inline-flex items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                            >
                                {{ Math.round(suggestion.confidence * 100) }}%
                            </span>
                            <span class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] text-tabula-muted">
                                {{ suggestion.source }}
                            </span>
                        </div>
                    </div>
                    <details v-if="suggestion.reason" class="mt-1 text-[11px] text-tabula-muted">
                        <summary class="cursor-pointer select-none hover:text-tabula-text">
                            {{ translate(props.table.schema.value, plugin.t, 'ai.import_rationale') }}
                        </summary>
                        <p
                            :lang="importTextMeta.lang"
                            :dir="importTextMeta.dir"
                            class="mt-1 text-start"
                        >
                            {{ suggestion.reason }}
                        </p>
                    </details>
                </li>
            </ul>

            <div
                v-if="activeAssist.normalizations.length > 0"
                data-tabula-ai-import-normalizations
                class="space-y-1.5 rounded border border-tabula-border bg-tabula-surface p-2.5"
            >
                <p class="font-semibold text-tabula-text">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.import_normalizations') }}
                </p>
                <ul class="space-y-1.5">
                    <li
                        v-for="(norm, idx) in activeAssist.normalizations"
                        :key="`${norm.column_key}-${idx}`"
                        class="rounded bg-tabula-surface-subtle px-2 py-1.5"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-1.5">
                            <span class="font-medium text-tabula-text">{{ norm.header }}</span>
                            <span class="rounded bg-tabula-surface px-1.5 py-0.5 text-[10px] text-tabula-muted">
                                {{ norm.kind }}
                            </span>
                        </div>
                        <p
                            :lang="importTextMeta.lang"
                            :dir="importTextMeta.dir"
                            class="mt-0.5 text-start text-tabula-muted"
                        >
                            {{ norm.description }}
                        </p>
                        <p
                            v-if="norm.example_before !== undefined || norm.example_after !== undefined"
                            class="mt-0.5 font-mono text-[11px] text-tabula-text"
                        >
                            <bdi dir="auto">{{ norm.example_before ?? '' }}</bdi>{{ ' ' }}<span class="inline-block rtl:rotate-180">→</span>{{ ' ' }}<bdi dir="auto">{{ norm.example_after ?? '' }}</bdi>
                        </p>
                    </li>
                </ul>
            </div>

            <div class="flex justify-end">
                <button
                    type="button"
                    data-tabula-ai-import-apply-all
                    :disabled="highConfidenceCount === 0"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onApplyHighConfidence"
                >
                    <component :is="checkIcon" class="h-3.5 w-3.5" />
                    <span>
                        {{
                            translate(
                                props.table.schema.value,
                                plugin.t,
                                'ai.import_apply_high_confidence',
                            )
                        }}
                    </span>
                </button>
            </div>
        </div>
    </div>
</template>
