<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, onMounted, shallowRef, useTemplateRef, watch } from 'vue'
import { extractNonDefaultQuickCreateValues } from '../composables/useTableAi'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiQuickCreateMergeMode, AiQuickCreateProposalResponse } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    extracted: [proposal: AiQuickCreateProposalResponse]
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))

const snippetInputRef = useTemplateRef<HTMLTextAreaElement>('snippetInputEl')
const localSnippet = shallowRef(props.table.ai.quickCreateSnippet.value)
const mergeMode = shallowRef<AiQuickCreateMergeMode>('fill_empty')

watch(
    () => props.table.ai.quickCreateSnippet.value,
    (nextSnippet) => {
        if (nextSnippet !== localSnippet.value) {
            localSnippet.value = nextSnippet
        }
    },
    { immediate: true, flush: 'sync' },
)

onMounted(async () => {
    await nextTick()
    snippetInputRef.value?.focus()
})

const maxSnippetLength = computed<number>(
    () => props.table.schema.value.ai?.max_quick_create_snippet_length ?? 2000,
)

const exampleSnippets = computed<readonly string[]>(
    () => props.table.schema.value.ai?.quick_create_example_snippets ?? [],
)

const isLoading = computed<boolean>(
    () => props.table.ai.quickCreateStatus.value === 'loading',
)

const hasExistingUserValues = computed<boolean>(() => {
    const fields = props.table.schema.value.quick_create?.fields ?? []
    return (
        Object.keys(
            extractNonDefaultQuickCreateValues(fields, props.table.quickCreateValues.value),
        ).length > 0
    )
})

function onSnippetInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLTextAreaElement)) {
        return
    }
    const maxLen = maxSnippetLength.value
    const value =
        maxLen > 0 && target.value.length > maxLen
            ? target.value.slice(0, maxLen)
            : target.value
    if (value !== target.value) {
        target.value = value
    }
    localSnippet.value = value
    props.table.ai.setQuickCreateSnippet(value)
}

function onMergeModeChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    mergeMode.value = target.value === 'overwrite' ? 'overwrite' : 'fill_empty'
}

async function onExtract(explicitSnippet?: string): Promise<void> {
    const source = explicitSnippet ?? localSnippet.value
    if (source.trim() === '' || isLoading.value) {
        return
    }
    const resolvedMergeMode: AiQuickCreateMergeMode = hasExistingUserValues.value
        ? mergeMode.value
        : 'fill_empty'
    const result = await props.table.ai.submitAiQuickCreate(source, {
        mergeMode: resolvedMergeMode,
    })
    if (result !== null) {
        emit('extracted', result)
    }
}

function onSelectExample(example: string): void {
    const maxLen = maxSnippetLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    localSnippet.value = clamped
    props.table.ai.setQuickCreateSnippet(clamped)
    void onExtract(clamped)
}

function onCancel(): void {
    props.table.ai.cancelAiRequests()
}

function onClose(): void {
    if (isLoading.value) {
        props.table.ai.cancelAiRequests()
    }
    emit('close')
}
</script>

<template>
    <div
        data-tabula-quick-create-ai-panel
        data-tabula-no-print
        role="region"
        :aria-label="translate(props.table.schema.value, plugin.t, 'ai.quick_create_trigger')"
        class="mb-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3 text-start text-tabula-text shadow-2xs"
        :class="props.ui?.quickCreateAiPanel"
        @keydown.escape.prevent.stop="onClose"
    >
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 items-center gap-2">
                <span class="inline-flex items-center gap-1 text-xs font-semibold text-tabula-text">
                    <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_trigger') }}</span>
                </span>
                <span class="text-[11px] text-tabula-muted">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_review_notice') }}
                </span>
            </div>

            <button
                type="button"
                data-tabula-quick-create-ai-close
                :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onClose"
            >
                <component :is="closeIcon" class="h-4 w-4" />
            </button>
        </div>

        <div class="relative">
            <textarea
                ref="snippetInputEl"
                data-tabula-quick-create-ai-input
                rows="3"
                :value="localSnippet"
                :maxlength="maxSnippetLength"
                :placeholder="translate(props.table.schema.value, plugin.t, 'ai.quick_create_placeholder')"
                :aria-label="translate(props.table.schema.value, plugin.t, 'ai.quick_create_placeholder')"
                class="w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 pe-16 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                @input="onSnippetInput"
                @keydown.meta.enter.prevent="onExtract()"
                @keydown.ctrl.enter.prevent="onExtract()"
            />
            <span
                data-tabula-quick-create-ai-char-count
                class="pointer-events-none absolute bottom-2 end-2.5 text-[11px] tabular-nums text-tabula-muted"
            >
                {{ localSnippet.length }}/{{ maxSnippetLength }}
            </span>
        </div>

        <div
            v-if="localSnippet.trim() === '' && exampleSnippets.length > 0 && !isLoading"
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="example in exampleSnippets"
                :key="example"
                type="button"
                data-tabula-quick-create-ai-example
                class="inline-flex min-h-7 items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2.5 py-0.5 text-start text-xs text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSelectExample(example)"
            >
                {{ example }}
            </button>
        </div>

        <div class="mt-2.5 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <select
                    v-if="hasExistingUserValues"
                    data-tabula-quick-create-ai-merge-mode
                    :value="mergeMode"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'ai.quick_create_merge_fill_empty')"
                    class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @change="onMergeModeChange"
                >
                    <option value="fill_empty">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_merge_fill_empty') }}
                    </option>
                    <option value="overwrite">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_merge_overwrite') }}
                    </option>
                </select>
            </div>

            <div class="ms-auto flex items-center gap-2">
                <span
                    v-if="isLoading"
                    role="status"
                    aria-live="polite"
                    class="text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_loading') }}
                </span>

                <button
                    v-if="isLoading"
                    type="button"
                    data-tabula-quick-create-ai-cancel
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onCancel"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.cancel') }}
                </button>

                <button
                    v-else
                    type="button"
                    data-tabula-quick-create-ai-submit
                    :disabled="localSnippet.trim() === ''"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white shadow-2xs transition-opacity hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    @click="onExtract()"
                >
                    <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_submit') }}</span>
                </button>
            </div>
        </div>

        <div
            v-if="props.table.ai.quickCreateError.value"
            role="alert"
            data-tabula-quick-create-ai-error
            class="mt-2.5 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ props.table.ai.quickCreateError.value }}
            </p>
            <p
                v-if="props.table.ai.quickCreateErrorDetail.value"
                data-tabula-quick-create-ai-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ props.table.ai.quickCreateErrorDetail.value }}
            </p>
        </div>
    </div>
</template>
