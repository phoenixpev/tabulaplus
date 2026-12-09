<script setup lang="ts">
import { computed, nextTick, ref, shallowRef, watch, type ComponentPublicInstance } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import {
    buildDefaultParamValues,
    coercePromptParamSubmissionValues,
    tokenizePromptTemplate,
    validatePromptParams,
} from '../utils/aiPromptTemplates'
import type { DataTableUiClasses } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { AiPromptParameterSchema, AiPromptTemplateSchema } from '../types/wire'

const props = withDefaults(
    defineProps<{
        template: AiPromptTemplateSchema
        schema: TableSchema
        maxPromptLength: number
        isLoading: boolean
        canInsertText?: boolean | undefined
        ui?: DataTableUiClasses | undefined
    }>(),
    {
        canInsertText: true,
    },
)

const emit = defineEmits<{
    run: [params: Record<string, string | number | null>]
    'insert-text': [renderedPrompt: string]
    cancel: []
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const paramValues = ref<Record<string, string | number | null>>(
    buildDefaultParamValues(props.template),
)
const touchedKeys = ref<Set<string>>(new Set())
const submitAttempted = shallowRef(false)
const paramControlRefs = new Map<string, HTMLElement>()

function setParamRef(key: string, el: Element | ComponentPublicInstance | null): void {
    if (el instanceof HTMLElement) {
        paramControlRefs.set(key, el)
    } else {
        paramControlRefs.delete(key)
    }
}

function focusFirstParamInput(): void {
    const firstKey = props.template.parameters[0]?.key
    if (!firstKey) {
        return
    }
    paramControlRefs.get(firstKey)?.focus()
}

watch(
    () => props.template,
    async (nextTemplate) => {
        paramValues.value = buildDefaultParamValues(nextTemplate)
        touchedKeys.value = new Set()
        submitAttempted.value = false
        await nextTick()
        focusFirstParamInput()
    },
    { immediate: true },
)

const tokens = computed(() =>
    tokenizePromptTemplate(props.template.template, props.template.parameters),
)

const validation = computed(() =>
    validatePromptParams(props.template, paramValues.value, props.maxPromptLength),
)

const isOverLength = computed<boolean>(
    () => props.maxPromptLength > 0 && validation.value.rendered.length > props.maxPromptLength,
)

const visibleErrors = computed<Array<{ key: string; message: string }>>(() => {
    const entries: Array<{ key: string; message: string }> = []
    for (const [key, message] of Object.entries(validation.value.errors)) {
        if (key === 'prompt') {
            entries.push({ key, message })
            continue
        }
        const currentVal = paramValues.value[key]
        const hasNonEmptyInput =
            currentVal !== undefined && currentVal !== null && String(currentVal).trim() !== ''
        if (submitAttempted.value || touchedKeys.value.has(key) || hasNonEmptyInput) {
            entries.push({ key, message })
        }
    }
    return entries
})

function hasVisibleError(key: string): boolean {
    return visibleErrors.value.some((entry) => entry.key === key)
}

function fieldId(key: string): string {
    return `tabula-ai-tpl-${props.schema.name}-${props.template.id.replace(/[^a-zA-Z0-9_-]/g, '_')}-${key}`
}

function hasSelectedEnumValue(key: string, param: AiPromptParameterSchema): boolean {
    const current = String(paramValues.value[key] ?? '')
    if (current === '') {
        return false
    }
    return (param.options ?? []).some((opt) => opt.value === current)
}

function markTouched(key: string): void {
    if (!touchedKeys.value.has(key)) {
        const next = new Set(touchedKeys.value)
        next.add(key)
        touchedKeys.value = next
    }
}

function onParamInput(key: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    markTouched(key)
    paramValues.value = {
        ...paramValues.value,
        [key]: target.value,
    }
}

function onParamChange(key: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    markTouched(key)
    paramValues.value = {
        ...paramValues.value,
        [key]: target.value,
    }
}

function onSubmit(): void {
    submitAttempted.value = true
    if (!validation.value.valid || props.isLoading) {
        return
    }
    emit('run', coercePromptParamSubmissionValues(props.template, paramValues.value))
}

function onInsertText(): void {
    emit('insert-text', validation.value.rendered)
}
</script>

<template>
    <form
        :data-tabula-ai-template-form="props.template.id"
        novalidate
        class="mt-2.5 rounded-tabula border border-tabula-border bg-tabula-surface p-3 text-start shadow-2xs"
        @submit.prevent="onSubmit"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex min-w-0 flex-wrap items-center gap-1.5">
                <span class="text-xs font-semibold text-tabula-text">
                    {{ props.template.title }}
                </span>
                <span
                    v-if="props.template.target === 'summarize'"
                    class="rounded bg-tabula-accent/15 px-1.5 py-0.5 text-[10px] font-medium text-tabula-accent"
                >
                    {{ translate(props.schema, plugin.t, 'ai.summarize_label') }}
                </span>
            </div>
            <span
                v-if="props.template.description"
                class="text-[11px] text-tabula-muted"
            >
                {{ props.template.description }}
            </span>
        </div>

        <div class="mt-2.5 flex flex-wrap items-center gap-1.5 text-xs leading-relaxed text-tabula-text">
            <template v-for="(token, idx) in tokens" :key="idx">
                <span v-if="token.kind === 'text'">{{ token.text }}</span>

                <span v-else class="inline-flex items-center">
                    <label :for="fieldId(token.key)" class="sr-only">
                        {{ token.param.label }}
                    </label>

                    <select
                        v-if="token.param.type === 'enum'"
                        :id="fieldId(token.key)"
                        :ref="(el) => setParamRef(token.key, el)"
                        :data-tabula-ai-template-input="token.key"
                        :aria-label="token.param.label"
                        :aria-invalid="hasVisibleError(token.key) ? 'true' : undefined"
                        :value="String(paramValues[token.key] ?? '')"
                        class="min-h-8 rounded-md border bg-tabula-surface-subtle px-2 py-1 text-xs font-medium text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="hasVisibleError(token.key) ? 'border-tabula-danger' : 'border-tabula-border'"
                        @change="onParamChange(token.key, $event)"
                        @blur="markTouched(token.key)"
                    >
                        <option
                            v-if="!token.param.required || !hasSelectedEnumValue(token.key, token.param)"
                            value=""
                        >
                            {{ token.param.placeholder || token.param.label }}
                        </option>
                        <option
                            v-for="opt in token.param.options ?? []"
                            :key="opt.value"
                            :value="opt.value"
                        >
                            {{ opt.label }}
                        </option>
                    </select>

                    <input
                        v-else-if="token.param.type === 'number'"
                        :id="fieldId(token.key)"
                        :ref="(el) => setParamRef(token.key, el)"
                        type="number"
                        :data-tabula-ai-template-input="token.key"
                        :aria-label="token.param.label"
                        :aria-invalid="hasVisibleError(token.key) ? 'true' : undefined"
                        :value="paramValues[token.key] ?? ''"
                        :min="token.param.min ?? undefined"
                        :max="token.param.max ?? undefined"
                        :step="token.param.step ?? 'any'"
                        :placeholder="token.param.placeholder ?? token.param.label"
                        class="min-h-8 w-28 rounded-md border bg-tabula-surface-subtle px-2 py-1 text-xs font-medium text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="hasVisibleError(token.key) ? 'border-tabula-danger' : 'border-tabula-border'"
                        @input="onParamInput(token.key, $event)"
                        @blur="markTouched(token.key)"
                    />

                    <input
                        v-else-if="token.param.type === 'date'"
                        :id="fieldId(token.key)"
                        :ref="(el) => setParamRef(token.key, el)"
                        type="date"
                        :data-tabula-ai-template-input="token.key"
                        :aria-label="token.param.label"
                        :aria-invalid="hasVisibleError(token.key) ? 'true' : undefined"
                        :value="String(paramValues[token.key] ?? '')"
                        :min="typeof token.param.min === 'string' ? token.param.min : undefined"
                        :max="typeof token.param.max === 'string' ? token.param.max : undefined"
                        class="min-h-8 rounded-md border bg-tabula-surface-subtle px-2 py-1 text-xs font-medium text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="hasVisibleError(token.key) ? 'border-tabula-danger' : 'border-tabula-border'"
                        @input="onParamInput(token.key, $event)"
                        @blur="markTouched(token.key)"
                    />

                    <input
                        v-else
                        :id="fieldId(token.key)"
                        :ref="(el) => setParamRef(token.key, el)"
                        type="text"
                        :data-tabula-ai-template-input="token.key"
                        :aria-label="token.param.label"
                        :aria-invalid="hasVisibleError(token.key) ? 'true' : undefined"
                        :value="String(paramValues[token.key] ?? '')"
                        :maxlength="Math.min(token.param.max_length ?? 200, 200)"
                        :placeholder="token.param.placeholder ?? token.param.label"
                        class="min-h-8 w-36 rounded-md border bg-tabula-surface-subtle px-2 py-1 text-xs font-medium text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="hasVisibleError(token.key) ? 'border-tabula-danger' : 'border-tabula-border'"
                        @input="onParamInput(token.key, $event)"
                        @blur="markTouched(token.key)"
                    />
                </span>
            </template>
        </div>

        <div
            v-if="visibleErrors.length > 0"
            class="mt-2 space-y-1"
        >
            <p
                v-for="err in visibleErrors"
                :key="err.key"
                role="alert"
                :data-tabula-ai-template-error="err.key"
                class="text-[11px] font-medium text-tabula-danger"
            >
                {{ err.message }}
            </p>
        </div>

        <div class="mt-2.5 flex items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/60 px-2.5 py-1.5 text-xs">
            <div class="min-w-0 flex-1">
                <span class="me-1.5 text-[11px] font-medium text-tabula-muted">
                    {{ translate(props.schema, plugin.t, 'ai.prompts_preview') }}:
                </span>
                <span data-tabula-ai-template-preview class="break-words text-tabula-text">
                    {{ validation.rendered }}
                </span>
            </div>
            <span
                class="shrink-0 text-[11px] tabular-nums"
                :class="isOverLength ? 'font-semibold text-tabula-danger' : 'text-tabula-muted'"
            >
                {{ validation.rendered.length }}/{{ props.maxPromptLength }}
            </span>
        </div>

        <div class="mt-2.5 flex flex-wrap items-center gap-2">
            <button
                type="submit"
                data-tabula-ai-template-run
                :disabled="!validation.valid || props.isLoading"
                class="inline-flex min-h-8 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                <span>{{ translate(props.schema, plugin.t, 'ai.prompts_run') }}</span>
            </button>
            <button
                v-if="props.canInsertText"
                type="button"
                data-tabula-ai-template-insert
                class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onInsertText"
            >
                {{ translate(props.schema, plugin.t, 'ai.prompts_insert_text') }}
            </button>
            <button
                type="button"
                data-tabula-ai-template-cancel
                class="inline-flex min-h-8 items-center rounded-md px-2.5 py-1 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="emit('cancel')"
            >
                {{ translate(props.schema, plugin.t, 'ai.cancel') }}
            </button>
        </div>
    </form>
</template>
