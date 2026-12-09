<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef, useId, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    AiFormulaExistingDraft,
    AiFormulaPreviewRow,
    AiFormulaProposalResponse,
} from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    proposal?: AiFormulaProposalResponse | null | undefined
    existingFormula?: AiFormulaExistingDraft | null | undefined
    draftLabel?: string | undefined
    manuallyModified?: boolean | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    proposal: [proposal: AiFormulaProposalResponse]
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const promptInputId = useId()
const localPrompt = shallowRef('')

const activeProposal = computed<AiFormulaProposalResponse | null>(
    () => props.proposal ?? props.table.ai.formulaProposal.value,
)

const isLoading = computed<boolean>(() => props.table.ai.formulaStatus.value === 'loading')

const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)

const formulaExamplePrompts = computed<readonly string[]>(
    () => props.table.schema.value.ai?.formula_example_prompts ?? [],
)

const isRefineMode = computed<boolean>(() => {
    const existing = props.existingFormula
    if (!existing) {
        return false
    }
    return Boolean(
        (existing.expression && existing.expression.trim() !== '') ||
            (existing.label && existing.label.trim() !== ''),
    )
})

const promptPlaceholder = computed<string>(() => {
    const s = props.table.schema.value
    return isRefineMode.value
        ? translate(s, plugin.t, 'ai.formula_refine_placeholder')
        : translate(s, plugin.t, 'ai.formula_placeholder')
})

const submitButtonLabel = computed<string>(() => {
    const s = props.table.schema.value
    return isRefineMode.value
        ? translate(s, plugin.t, 'ai.formula_refine')
        : translate(s, plugin.t, 'ai.formula_generate')
})

const liveAnnouncement = computed<string>(() => {
    const s = props.table.schema.value
    const status = props.table.ai.formulaStatus.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_formula')
    }
    if (status === 'error' && props.table.ai.formulaError.value) {
        return props.table.ai.formulaError.value
    }
    if (status === 'ready' && activeProposal.value !== null) {
        return translate(s, plugin.t, 'ai.formula_ready_announcement')
    }
    return ''
})

const previewColumnKeys = computed<readonly string[]>(() => {
    const current = activeProposal.value
    if (!current) {
        return []
    }
    if (current.referenced_columns.length > 0) {
        return current.referenced_columns
    }
    const firstRow = current.preview_rows[0]
    return firstRow ? Object.keys(firstRow.inputs) : []
})

const outputColumnLabel = computed<string>(() => {
    const trimmedDraft = props.draftLabel?.trim()
    if (trimmedDraft) {
        return trimmedDraft
    }
    return activeProposal.value?.label ?? translate(props.table.schema.value, plugin.t, 'ai.formula_preview')
})

const hasWarningsOrAmbiguities = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current) {
        return false
    }
    return current.warnings.length > 0 || current.ambiguities.length > 0
})

watch(
    () => props.proposal?.proposal_id,
    () => {
        if (props.table.ai.formulaStatus.value === 'ready') {
            localPrompt.value = ''
        }
    },
)

function resolveColumnLabel(colKey: string): string {
    const refCol = props.table.schema.value.formulas?.referenceable_columns.find(
        (col) => col.key === colKey,
    )
    if (refCol && refCol.label.trim() !== '') {
        return refCol.label
    }
    const tableCol = props.table.schema.value.columns.find((col) => col.key === colKey)
    if (tableCol && tableCol.label.trim() !== '') {
        return tableCol.label
    }
    return colKey
}

function formatPreviewInput(value: string | number | boolean | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—'
    }
    return String(value)
}

function formatPreviewOutput(row: AiFormulaPreviewRow): string {
    if (row.formatted !== null && row.formatted !== '') {
        return row.formatted
    }
    if (row.value !== null && row.value !== undefined && row.value !== '') {
        return String(row.value)
    }
    return '—'
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = maxPromptLength.value
    const nextValue =
        maxLen > 0 && target.value.length > maxLen ? target.value.slice(0, maxLen) : target.value
    if (nextValue !== target.value) {
        target.value = nextValue
    }
    localPrompt.value = nextValue
}

async function submitPrompt(rawPrompt: string): Promise<void> {
    if (rawPrompt.trim() === '' || isLoading.value) {
        return
    }
    const result = await props.table.ai.authorFormula(rawPrompt, {
        ...(props.existingFormula !== undefined ? { existingFormula: props.existingFormula } : {}),
    })
    if (result !== null) {
        localPrompt.value = ''
        emit('proposal', result)
    }
}

function onSubmit(): void {
    void submitPrompt(localPrompt.value)
}

function onSelectExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    localPrompt.value = clamped
    void submitPrompt(clamped)
}
</script>

<template>
    <div
        data-tabula-ai-formula-prompt
        :aria-busy="isLoading ? 'true' : undefined"
        class="space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface-subtle/60 p-3 text-start text-tabula-text"
        :class="props.ui?.aiFormulaPrompt"
    >
        <p class="sr-only" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <form class="space-y-2" @submit.prevent="onSubmit">
            <label :for="promptInputId" class="block text-xs font-medium text-tabula-muted">
                {{ translate(props.table.schema.value, plugin.t, 'ai.formula_label') }}
            </label>
            <div class="flex flex-wrap items-center gap-2">
                <div class="relative min-w-52 flex-1">
                    <span
                        class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-accent"
                    >
                        <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                    </span>
                    <input
                        :id="promptInputId"
                        type="text"
                        data-tabula-ai-formula-input
                        :value="localPrompt"
                        :maxlength="maxPromptLength"
                        :placeholder="promptPlaceholder"
                        class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-8 pe-14 py-1.5 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                        @input="onPromptInput"
                    />
                    <span
                        class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                    >
                        {{ localPrompt.length }}/{{ maxPromptLength }}
                    </span>
                </div>

                <button
                    v-if="isLoading"
                    type="button"
                    data-tabula-ai-formula-cancel
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="props.table.ai.cancelAiRequests()"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.cancel') }}
                </button>
                <button
                    v-else
                    type="button"
                    data-tabula-ai-formula-submit
                    :disabled="localPrompt.trim() === ''"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onSubmit"
                >
                    <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                    <span>{{ submitButtonLabel }}</span>
                </button>
            </div>

            <div
                v-if="!isRefineMode && localPrompt.trim() === '' && formulaExamplePrompts.length > 0"
                class="flex flex-wrap items-center gap-1.5"
            >
                <button
                    v-for="example in formulaExamplePrompts"
                    :key="example"
                    type="button"
                    data-tabula-ai-formula-example
                    class="inline-flex min-h-7 items-center rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onSelectExample(example)"
                >
                    {{ example }}
                </button>
            </div>
        </form>

        <p
            v-if="isLoading"
            role="status"
            aria-busy="true"
            data-tabula-ai-formula-loading
            class="text-xs text-tabula-muted"
        >
            {{ translate(props.table.schema.value, plugin.t, 'ai.loading_formula') }}
        </p>

        <div
            v-if="props.table.ai.formulaError.value"
            role="alert"
            data-tabula-ai-formula-error
            class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ props.table.ai.formulaError.value }}
            </p>
            <p
                v-if="props.table.ai.formulaErrorDetail.value"
                data-tabula-ai-formula-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ props.table.ai.formulaErrorDetail.value }}
            </p>
        </div>

        <div v-if="activeProposal !== null" class="space-y-2.5">
            <div
                data-tabula-ai-formula-explanation
                class="rounded-md border border-tabula-border bg-tabula-surface p-2.5 text-xs"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-semibold text-tabula-text">
                            {{ translate(props.table.schema.value, plugin.t, 'ai.formula_explanation') }}
                        </span>
                        <span
                            v-if="props.manuallyModified"
                            data-tabula-ai-formula-modified
                            class="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'ai.formula_manually_modified') }}
                        </span>
                    </div>
                    <span
                        data-tabula-ai-formula-confidence
                        class="inline-flex shrink-0 items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                    >
                        {{
                            translate(props.table.schema.value, plugin.t, 'ai.confidence', {
                                percent: Math.round(activeProposal.confidence * 100),
                            })
                        }}
                    </span>
                </div>
                <p class="mt-1 text-tabula-text">
                    {{ activeProposal.explanation }}
                </p>
                <p
                    v-if="!activeProposal.sql_compilable || (!activeProposal.sql_sortable && activeProposal.sql_non_compilable_reason)"
                    class="mt-1 text-[11px] text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.formula_sql_disabled') }}
                    <span v-if="activeProposal.sql_non_compilable_reason">
                        — {{ activeProposal.sql_non_compilable_reason }}
                    </span>
                </p>
            </div>

            <div
                v-if="hasWarningsOrAmbiguities"
                data-tabula-ai-formula-warnings
                class="space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <ul v-if="activeProposal.warnings.length > 0" class="space-y-0.5">
                    <li
                        v-for="(warning, idx) in activeProposal.warnings"
                        :key="`w-${idx}`"
                        class="flex items-start gap-1.5"
                    >
                        <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>{{ warning }}</span>
                    </li>
                </ul>
                <ul v-if="activeProposal.ambiguities.length > 0" class="list-disc space-y-0.5 ps-5">
                    <li v-for="(ambiguity, idx) in activeProposal.ambiguities" :key="`a-${idx}`">
                        {{ ambiguity }}
                    </li>
                </ul>
            </div>

            <div
                data-tabula-ai-formula-preview
                class="overflow-hidden rounded-md border border-tabula-border bg-tabula-surface"
            >
                <div class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-3 py-1.5 text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.formula_preview') }}
                </div>

                <p
                    v-if="activeProposal.preview_rows.length === 0"
                    class="px-3 py-3 text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.formula_preview_empty') }}
                </p>

                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-tabula-border text-start text-xs">
                        <thead class="bg-tabula-surface-subtle/40 text-tabula-muted">
                            <tr>
                                <th
                                    v-for="colKey in previewColumnKeys"
                                    :key="colKey"
                                    scope="col"
                                    class="px-3 py-1.5 text-start font-medium"
                                >
                                    {{ resolveColumnLabel(colKey) }}
                                </th>
                                <th
                                    scope="col"
                                    class="bg-tabula-accent/10 px-3 py-1.5 text-start font-semibold text-tabula-accent"
                                >
                                    {{ outputColumnLabel }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-tabula-border/70">
                            <tr
                                v-for="row in activeProposal.preview_rows"
                                :key="row.row_key"
                                :data-tabula-ai-formula-preview-row="row.row_key"
                            >
                                <td
                                    v-for="colKey in previewColumnKeys"
                                    :key="colKey"
                                    class="px-3 py-1.5 tabular-nums text-tabula-muted"
                                >
                                    {{ formatPreviewInput(row.inputs[colKey]) }}
                                </td>
                                <td class="bg-tabula-accent/5 px-3 py-1.5 font-medium tabular-nums text-tabula-text">
                                    {{ formatPreviewOutput(row) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</template>
