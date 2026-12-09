<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, ref, shallowRef, useTemplateRef, watch } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import {
    extractPromptPlaceholders,
    humanizePromptParamKey,
    validatePromptTemplateSyntax,
} from '../utils/aiPromptTemplates'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { FilterSchema } from '../types/schema'
import type {
    AiPromptParameterOption,
    AiPromptParameterType,
    AiPromptSavePayload,
    AiPromptTemplateSchema,
} from '../types/wire'

type ScopeFilter = 'all' | 'code' | 'team' | 'personal'

interface EditorParamDraft {
    key: string
    label: string
    type: AiPromptParameterType
    required: boolean
    defaultValue: string
    optionsText: string
    filterKey: string
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    initialDraftPrompt?: string | undefined
    draftNonce?: number | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'select-template': [template: AiPromptTemplateSchema]
    'clear-draft': []
}>()

const plugin = useTabulaContext()
const searchIcon = computed(() => resolveIcon('search', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const pinIcon = computed(() => resolveIcon('pin', plugin.icons))

const searchInputRef = useTemplateRef<HTMLInputElement>('searchInputEl')
const editorTitleRef = useTemplateRef<HTMLInputElement>('editorTitleEl')

const searchQuery = shallowRef('')
const activeScope = shallowRef<ScopeFilter>('all')
const confirmDeleteId = shallowRef<string | null>(null)
const liveNotice = shallowRef('')

const isEditorOpen = shallowRef(false)
const editingTemplate = shallowRef<AiPromptTemplateSchema | null>(null)
const isSavingEditor = shallowRef(false)
const editorError = shallowRef<string | null>(null)

const editorTitle = shallowRef('')
const editorCategory = shallowRef('')
const editorDescription = shallowRef('')
const editorTarget = shallowRef<'query' | 'summarize'>('query')
const editorTemplate = shallowRef('')
const editorScope = shallowRef<'personal' | 'team'>('personal')
const editorPinned = shallowRef(false)
const editorParams = ref<EditorParamDraft[]>([])

const schema = computed(() => props.table.schema.value)
const maxPromptLength = computed<number>(() => schema.value.ai?.max_prompt_length ?? 500)

const availableSelectFilters = computed<readonly FilterSchema[]>(() =>
    schema.value.filters.filter(
        (filter) => filter.type === 'select' && !filter.async,
    ),
)

const scopeOptions = computed<Array<{ key: ScopeFilter; label: string }>>(() => [
    { key: 'all', label: translate(schema.value, plugin.t, 'ai.prompts_scope_all') },
    { key: 'code', label: translate(schema.value, plugin.t, 'ai.prompts_scope_code') },
    { key: 'team', label: translate(schema.value, plugin.t, 'ai.prompts_scope_team') },
    { key: 'personal', label: translate(schema.value, plugin.t, 'ai.prompts_scope_personal') },
])

const filteredTemplates = computed<readonly AiPromptTemplateSchema[]>(() => {
    const q = searchQuery.value.trim().toLowerCase()
    const scope = activeScope.value
    return props.table.ai.promptTemplates.value.filter((tpl) => {
        if (scope === 'code' && tpl.source !== 'code' && tpl.scope !== 'code') {
            return false
        }
        if (scope === 'team' && tpl.scope !== 'team') {
            return false
        }
        if (scope === 'personal' && tpl.scope !== 'personal') {
            return false
        }
        if (q === '') {
            return true
        }
        const haystack = [
            tpl.title,
            tpl.description ?? '',
            tpl.category ?? '',
            tpl.template,
            tpl.owner_name ?? '',
        ]
            .join(' ')
            .toLowerCase()
        return haystack.includes(q)
    })
})

useOutsideDismiss(
    () => props.open,
    {
        isInside: (target) =>
            target instanceof Element &&
            (target.closest('[data-tabula-ai-prompt-popover]') !== null ||
                target.closest('[data-tabula-ai-prompts-trigger]') !== null ||
                target.closest('[data-tabula-ai-save-prompt-trigger]') !== null),
        onDismiss: () => {
            emit('close')
        },
        onActiveChange: (active) => {
            props.table.registerActiveOverlay('ai-prompt-popover', active)
        },
    },
)

function defaultTarget(): 'query' | 'summarize' {
    return props.table.ai.canQuery.value ? 'query' : 'summarize'
}

function formatOptionsForEditor(options?: readonly AiPromptParameterOption[]): string {
    if (!options || options.length === 0) {
        return ''
    }
    return options
        .map((opt) =>
            opt.label && opt.label !== opt.value ? `${opt.value}:${opt.label}` : opt.value,
        )
        .join(', ')
}

function parseOptionsText(raw: string): AiPromptParameterOption[] {
    const tokens = raw
        .split(/[\n,]+/)
        .map((part) => part.trim())
        .filter((part) => part !== '')
    const seen = new Set<string>()
    const result: AiPromptParameterOption[] = []
    for (const token of tokens) {
        const sep = token.indexOf(':')
        const value = (sep >= 0 ? token.slice(0, sep) : token).trim()
        const label = (sep >= 0 ? token.slice(sep + 1) : humanizePromptParamKey(value)).trim()
        if (value === '' || seen.has(value)) {
            continue
        }
        seen.add(value)
        result.push({ value, label: label || value })
    }
    return result
}

function syncEditorParamsFromTemplate(templateBody: string): void {
    const keys = extractPromptPlaceholders(templateBody)
    const existingByKey = new Map(editorParams.value.map((row) => [row.key, row]))
    editorParams.value = keys.map((key) => {
        const existing = existingByKey.get(key)
        if (existing) {
            return existing
        }
        return {
            key,
            label: humanizePromptParamKey(key),
            type: 'string',
            required: true,
            defaultValue: '',
            optionsText: '',
            filterKey: '',
        }
    })
}

watch(editorTemplate, (nextTemplate) => {
    if (isEditorOpen.value) {
        syncEditorParamsFromTemplate(nextTemplate)
    }
})

function openCreateEditor(draftPrompt = ''): void {
    editingTemplate.value = null
    editorTitle.value = ''
    editorCategory.value = ''
    editorDescription.value = ''
    editorTarget.value = defaultTarget()
    editorTemplate.value = draftPrompt
    editorScope.value = 'personal'
    editorPinned.value = false
    editorError.value = null
    editorParams.value = []
    syncEditorParamsFromTemplate(draftPrompt)
    isEditorOpen.value = true
    void nextTick(() => {
        editorTitleRef.value?.focus()
    })
}

function openEditEditor(tpl: AiPromptTemplateSchema): void {
    if (!tpl.can_edit) {
        return
    }
    editingTemplate.value = tpl
    editorTitle.value = tpl.title
    editorCategory.value = tpl.category ?? ''
    editorDescription.value = tpl.description ?? ''
    editorTarget.value = tpl.target
    editorTemplate.value = tpl.template
    editorScope.value = tpl.scope === 'team' ? 'team' : 'personal'
    editorPinned.value = tpl.is_pinned
    editorError.value = null
    editorParams.value = tpl.parameters.map((param) => ({
        key: param.key,
        label: param.label,
        type: param.type,
        required: param.required,
        defaultValue:
            param.default !== undefined && param.default !== null ? String(param.default) : '',
        optionsText: formatOptionsForEditor(param.options),
        filterKey:
            param.options_source?.type === 'filter' ? param.options_source.filter_key : '',
    }))
    syncEditorParamsFromTemplate(tpl.template)
    isEditorOpen.value = true
    void nextTick(() => {
        editorTitleRef.value?.focus()
    })
}

function closeEditor(): void {
    isEditorOpen.value = false
    editingTemplate.value = null
    editorError.value = null
    emit('clear-draft')
}

watch(
    () => [props.open, props.draftNonce] as const,
    async ([isOpen]) => {
        if (!isOpen) {
            confirmDeleteId.value = null
            isEditorOpen.value = false
            editingTemplate.value = null
            editorError.value = null
            return
        }
        liveNotice.value = ''
        confirmDeleteId.value = null
        if (props.table.ai.canPromptLibrary.value) {
            void props.table.ai.loadPromptLibrary()
        }
        const draft = props.initialDraftPrompt?.trim() ?? ''
        if (draft !== '' && props.table.ai.canSavePrompts.value) {
            openCreateEditor(draft)
            return
        }
        isEditorOpen.value = false
        await nextTick()
        searchInputRef.value?.focus()
    },
    { immediate: true },
)

function scopeLabel(tpl: AiPromptTemplateSchema): string {
    if (tpl.source === 'code' || tpl.scope === 'code') {
        return translate(schema.value, plugin.t, 'ai.prompts_scope_code')
    }
    if (tpl.scope === 'team') {
        return translate(schema.value, plugin.t, 'ai.prompts_scope_team')
    }
    return translate(schema.value, plugin.t, 'ai.prompts_scope_personal')
}

function onSelectTemplate(tpl: AiPromptTemplateSchema): void {
    confirmDeleteId.value = null
    emit('select-template', tpl)
}

async function confirmDelete(templateId: string): Promise<void> {
    const ok = await props.table.ai.deletePromptTemplate(templateId)
    confirmDeleteId.value = null
    if (ok) {
        liveNotice.value = translate(schema.value, plugin.t, 'ai.prompts_deleted_notice')
    }
}

function buildSavePayload(): AiPromptSavePayload | null {
    const title = editorTitle.value.trim()
    if (title === '') {
        editorError.value = 'Title is required.'
        return null
    }
    const templateBody = editorTemplate.value.trim()
    const syntaxErr = validatePromptTemplateSyntax(templateBody)
    if (syntaxErr !== null) {
        editorError.value = syntaxErr
        return null
    }
    if (templateBody.length > maxPromptLength.value) {
        editorError.value = `Template must not exceed ${maxPromptLength.value} characters.`
        return null
    }

    const parameters: AiPromptSavePayload['parameters'] = []
    for (const row of editorParams.value) {
        const label = row.label.trim() || humanizePromptParamKey(row.key)
        const baseParam: AiPromptSavePayload['parameters'][number] = {
            key: row.key,
            label,
            type: row.type,
            required: row.required,
        }
        if (row.defaultValue.trim() !== '') {
            if (row.type === 'number') {
                const num = Number(row.defaultValue.trim())
                if (!Number.isFinite(num)) {
                    editorError.value = `Default value for "${label}" must be a number.`
                    return null
                }
                baseParam.default = num
            } else {
                baseParam.default = row.defaultValue.trim()
            }
        }
        if (row.type === 'enum') {
            if (row.filterKey !== '') {
                baseParam.options_source = { type: 'filter', filter_key: row.filterKey }
            } else {
                const parsedOpts = parseOptionsText(row.optionsText)
                if (parsedOpts.length === 0) {
                    editorError.value = `Enum parameter "${label}" requires at least one option or a filter source.`
                    return null
                }
                baseParam.options = parsedOpts
            }
        }
        parameters.push(baseParam)
    }

    const trimmedCategory = editorCategory.value.trim()
    const trimmedDesc = editorDescription.value.trim()
    const scope = props.table.ai.canSharePrompts.value ? editorScope.value : 'personal'
    const existing = editingTemplate.value

    return {
        title,
        description: trimmedDesc !== '' ? trimmedDesc : null,
        category: trimmedCategory !== '' ? trimmedCategory : null,
        target: editorTarget.value,
        merge_mode:
            editorTarget.value === 'summarize'
                ? null
                : (existing?.merge_mode ?? null),
        template: templateBody,
        parameters,
        scope,
        is_pinned: editorPinned.value,
        ...(scope === 'team' && existing?.visible_to_roles !== undefined
            ? { visible_to_roles: existing.visible_to_roles }
            : {}),
        ...(scope === 'team' && existing?.shared_with_teams !== undefined
            ? { shared_with_teams: existing.shared_with_teams }
            : {}),
        ...(scope === 'team' && existing?.shared_with_users !== undefined
            ? { shared_with_users: existing.shared_with_users }
            : {}),
    }
}

async function submitEditor(): Promise<void> {
    if (isSavingEditor.value) {
        return
    }
    editorError.value = null
    const payload = buildSavePayload()
    if (!payload) {
        return
    }

    isSavingEditor.value = true
    try {
        const saved = editingTemplate.value
            ? await props.table.ai.updatePromptTemplate(editingTemplate.value.id, payload)
            : await props.table.ai.savePromptTemplate(payload)
        if (saved !== null) {
            closeEditor()
            liveNotice.value = translate(schema.value, plugin.t, 'ai.prompts_saved_notice')
            await nextTick()
            searchInputRef.value?.focus()
        } else if (props.table.ai.promptLibraryError.value) {
            editorError.value = props.table.ai.promptLibraryError.value
        }
    } finally {
        isSavingEditor.value = false
    }
}

function onShareToggle(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        editorScope.value = target.checked ? 'team' : 'personal'
    }
}

function onSearchInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        searchQuery.value = target.value
    }
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-ai-prompt-popover
        role="dialog"
        :aria-label="translate(schema, plugin.t, 'ai.prompts_title')"
        class="mt-2 rounded-tabula border border-tabula-border bg-tabula-surface p-3 text-start text-tabula-text shadow-lg"
        :class="props.ui?.aiPromptPopover"
    >
        <p class="sr-only" aria-live="polite">
            {{ liveNotice }}
        </p>

        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-tabula-border pb-2">
            <h4 class="text-xs font-semibold text-tabula-text">
                {{
                    isEditorOpen
                        ? editingTemplate !== null
                            ? translate(schema, plugin.t, 'ai.prompts_edit')
                            : translate(schema, plugin.t, 'ai.prompts_new')
                        : translate(schema, plugin.t, 'ai.prompts_title')
                }}
            </h4>
            <div class="flex items-center gap-1.5">
                <button
                    v-if="!isEditorOpen && props.table.ai.canSavePrompts.value"
                    type="button"
                    data-tabula-ai-prompts-new
                    class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="openCreateEditor('')"
                >
                    <component :is="plusIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(schema, plugin.t, 'ai.prompts_new') }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-prompts-close
                    :aria-label="translate(schema, plugin.t, 'actions.close')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('close')"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>
        </div>

        <form
            v-if="isEditorOpen"
            data-tabula-ai-prompt-editor
            novalidate
            class="mt-3 space-y-3"
            @submit.prevent="submitEditor"
        >
            <p
                v-if="editorError"
                role="alert"
                data-tabula-ai-prompt-editor-error
                class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
            >
                {{ editorError }}
            </p>

            <div class="grid gap-2.5 sm:grid-cols-2">
                <div class="flex flex-col gap-1">
                    <label
                        :for="`tabula-prompt-title-${schema.name}`"
                        class="text-[11px] font-medium text-tabula-muted"
                    >
                        Title
                    </label>
                    <input
                        :id="`tabula-prompt-title-${schema.name}`"
                        ref="editorTitleEl"
                        v-model="editorTitle"
                        data-tabula-ai-prompt-editor-title
                        type="text"
                        maxlength="120"
                        required
                        class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                </div>

                <div class="flex flex-col gap-1">
                    <label
                        :for="`tabula-prompt-category-${schema.name}`"
                        class="text-[11px] font-medium text-tabula-muted"
                    >
                        Category
                    </label>
                    <input
                        :id="`tabula-prompt-category-${schema.name}`"
                        v-model="editorCategory"
                        data-tabula-ai-prompt-editor-category
                        type="text"
                        maxlength="64"
                        placeholder="e.g. Sales"
                        class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                </div>
            </div>

            <div class="grid gap-2.5 sm:grid-cols-2">
                <div class="flex flex-col gap-1">
                    <label
                        :for="`tabula-prompt-description-${schema.name}`"
                        class="text-[11px] font-medium text-tabula-muted"
                    >
                        Description
                    </label>
                    <input
                        :id="`tabula-prompt-description-${schema.name}`"
                        v-model="editorDescription"
                        data-tabula-ai-prompt-editor-description
                        type="text"
                        maxlength="280"
                        class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                </div>

                <div class="flex flex-col gap-1">
                    <label
                        :for="`tabula-prompt-target-${schema.name}`"
                        class="text-[11px] font-medium text-tabula-muted"
                    >
                        Target
                    </label>
                    <select
                        :id="`tabula-prompt-target-${schema.name}`"
                        v-model="editorTarget"
                        data-tabula-ai-prompt-editor-target
                        class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        <option v-if="props.table.ai.canQuery.value" value="query">
                            {{ translate(schema, plugin.t, 'ai.ask_label') }}
                        </option>
                        <option v-if="props.table.ai.canSummarize.value" value="summarize">
                            {{ translate(schema, plugin.t, 'ai.summarize_label') }}
                        </option>
                    </select>
                </div>
            </div>

            <div class="flex flex-col gap-1">
                <div class="flex items-center justify-between gap-2">
                    <label
                        :for="`tabula-prompt-body-${schema.name}`"
                        class="text-[11px] font-medium text-tabula-muted"
                    >
                        Template
                    </label>
                    <span class="text-[11px] text-tabula-muted">
                        Use {param_name} for typed inputs
                    </span>
                </div>
                <textarea
                    :id="`tabula-prompt-body-${schema.name}`"
                    v-model="editorTemplate"
                    data-tabula-ai-prompt-editor-template
                    rows="2"
                    :maxlength="maxPromptLength"
                    required
                    class="w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                />
            </div>

            <div
                v-if="editorParams.length > 0"
                class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-2.5"
            >
                <p class="text-[11px] font-semibold text-tabula-muted">
                    Parameters ({{ editorParams.length }})
                </p>
                <div
                    v-for="row in editorParams"
                    :key="row.key"
                    :data-tabula-ai-prompt-editor-param="row.key"
                    class="grid items-center gap-2 rounded border border-tabula-border bg-tabula-surface p-2 text-xs sm:grid-cols-12"
                >
                    <span class="font-mono text-[11px] font-semibold text-tabula-accent sm:col-span-2">
                        {{ '{' + row.key + '}' }}
                    </span>
                    <input
                        v-model="row.label"
                        type="text"
                        :aria-label="`Label for ${row.key}`"
                        placeholder="Label"
                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text sm:col-span-3"
                    />
                    <select
                        v-model="row.type"
                        :aria-label="`Type for ${row.key}`"
                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text sm:col-span-2"
                    >
                        <option value="string">string</option>
                        <option value="number">number</option>
                        <option value="date">date</option>
                        <option value="enum">enum</option>
                    </select>
                    <input
                        v-model="row.defaultValue"
                        type="text"
                        :aria-label="`Default for ${row.key}`"
                        placeholder="Default"
                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text sm:col-span-3"
                    />
                    <label class="inline-flex items-center gap-1.5 text-[11px] text-tabula-text sm:col-span-2">
                        <input
                            v-model="row.required"
                            type="checkbox"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent"
                        />
                        <span>Required</span>
                    </label>

                    <div
                        v-if="row.type === 'enum'"
                        class="flex flex-wrap items-center gap-2 pt-1 sm:col-span-12"
                    >
                        <select
                            v-if="availableSelectFilters.length > 0"
                            v-model="row.filterKey"
                            :aria-label="`Options source for ${row.key}`"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text"
                        >
                            <option value="">Custom options</option>
                            <option
                                v-for="filter in availableSelectFilters"
                                :key="filter.key"
                                :value="filter.key"
                            >
                                Filter: {{ filter.label }}
                            </option>
                        </select>
                        <input
                            v-if="row.filterKey === ''"
                            v-model="row.optionsText"
                            type="text"
                            :aria-label="`Options for ${row.key}`"
                            placeholder="paid:Paid, unpaid:Unpaid"
                            class="min-h-8 min-w-44 flex-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text placeholder:text-tabula-muted"
                        />
                    </div>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                <div class="flex flex-wrap items-center gap-3">
                    <label
                        v-if="props.table.ai.canSharePrompts.value"
                        class="inline-flex items-center gap-1.5 text-xs text-tabula-text"
                    >
                        <input
                            :checked="editorScope === 'team'"
                            data-tabula-ai-prompt-editor-share
                            type="checkbox"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onShareToggle"
                        />
                        <span>{{ translate(schema, plugin.t, 'ai.prompts_share_with_team') }}</span>
                    </label>

                    <label class="inline-flex items-center gap-1.5 text-xs text-tabula-text">
                        <input
                            v-model="editorPinned"
                            data-tabula-ai-prompt-editor-pinned
                            type="checkbox"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                        <span>Pin quick-pick</span>
                    </label>
                </div>

                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        data-tabula-ai-prompt-editor-cancel
                        class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="closeEditor"
                    >
                        {{ translate(schema, plugin.t, 'actions.cancel') }}
                    </button>
                    <button
                        type="submit"
                        data-tabula-ai-prompt-editor-save
                        :disabled="isSavingEditor"
                        class="inline-flex min-h-8 items-center rounded-md bg-tabula-accent px-3 py-1 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        {{ translate(schema, plugin.t, 'ai.prompts_save') }}
                    </button>
                </div>
            </div>
        </form>

        <div v-else class="mt-2.5 space-y-2.5">
            <div class="flex flex-wrap items-center gap-2">
                <div class="relative min-w-44 flex-1">
                    <span class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-2.5 text-tabula-muted">
                        <component :is="searchIcon" class="h-3.5 w-3.5" />
                    </span>
                    <input
                        ref="searchInputEl"
                        type="search"
                        data-tabula-ai-prompts-search
                        :value="searchQuery"
                        :placeholder="translate(schema, plugin.t, 'ai.prompts_search_placeholder')"
                        :aria-label="translate(schema, plugin.t, 'ai.prompts_search_placeholder')"
                        class="min-h-8 w-full rounded-md border border-tabula-border bg-tabula-surface ps-8 pe-2.5 py-1 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @input="onSearchInput"
                    />
                </div>

                <div
                    role="group"
                    aria-label="Filter prompt scopes"
                    class="inline-flex flex-wrap rounded-md border border-tabula-border bg-tabula-surface-subtle p-0.5"
                >
                    <button
                        v-for="opt in scopeOptions"
                        :key="opt.key"
                        type="button"
                        :data-tabula-ai-prompts-scope="opt.key"
                        :aria-pressed="activeScope === opt.key"
                        class="min-h-7 rounded px-2 text-[11px] font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            activeScope === opt.key
                                ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                                : 'text-tabula-muted hover:text-tabula-text'
                        "
                        @click="activeScope = opt.key"
                    >
                        {{ opt.label }}
                    </button>
                </div>
            </div>

            <p
                v-if="props.table.ai.promptLibraryError.value"
                role="alert"
                data-tabula-ai-prompts-error
                class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
            >
                {{ props.table.ai.promptLibraryError.value }}
            </p>

            <p
                v-if="
                    props.table.ai.promptLibraryStatus.value === 'loading' &&
                    props.table.ai.promptTemplates.value.length === 0
                "
                class="py-4 text-center text-xs text-tabula-muted"
            >
                {{ translate(schema, plugin.t, 'accessibility.loading') }}
            </p>

            <p
                v-else-if="filteredTemplates.length === 0"
                data-tabula-ai-prompts-empty
                class="py-4 text-center text-xs text-tabula-muted"
            >
                {{ translate(schema, plugin.t, 'ai.prompts_empty') }}
            </p>

            <div v-else class="max-h-64 space-y-1.5 overflow-y-auto">
                <div
                    v-for="tpl in filteredTemplates"
                    :key="tpl.id"
                    class="flex items-start justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface p-2 transition-colors hover:border-tabula-accent/60"
                >
                    <button
                        type="button"
                        :data-tabula-ai-prompt-item="tpl.id"
                        class="min-w-0 flex-1 text-start focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onSelectTemplate(tpl)"
                    >
                        <div class="flex flex-wrap items-center gap-1.5">
                            <component
                                :is="pinIcon"
                                v-if="tpl.is_pinned"
                                class="h-3 w-3 shrink-0 text-tabula-accent"
                            />
                            <span class="text-xs font-semibold text-tabula-text">
                                {{ tpl.title }}
                            </span>
                            <span
                                v-if="tpl.category"
                                class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted"
                            >
                                {{ tpl.category }}
                            </span>
                            <span class="rounded bg-tabula-accent/10 px-1.5 py-0.5 text-[10px] font-medium text-tabula-accent">
                                {{ scopeLabel(tpl) }}
                            </span>
                            <span
                                v-if="tpl.target === 'summarize'"
                                class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted"
                            >
                                {{ translate(schema, plugin.t, 'ai.summarize_label') }}
                            </span>
                            <span
                                v-if="tpl.parameters.length > 0"
                                class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted"
                            >
                                {{
                                    translate(schema, plugin.t, 'ai.prompts_inputs_count', {
                                        count: tpl.parameters.length,
                                    })
                                }}
                            </span>
                        </div>
                        <p
                            v-if="tpl.description"
                            class="mt-0.5 line-clamp-2 text-[11px] text-tabula-muted"
                        >
                            {{ tpl.description }}
                        </p>
                    </button>

                    <div
                        v-if="tpl.can_edit || tpl.can_delete"
                        class="flex shrink-0 items-center gap-1"
                    >
                        <template v-if="confirmDeleteId === tpl.id">
                            <span class="text-[11px] text-tabula-muted">
                                {{ translate(schema, plugin.t, 'ai.prompts_delete_confirm') }}
                            </span>
                            <button
                                type="button"
                                :data-tabula-ai-prompt-delete-confirm="tpl.id"
                                class="inline-flex min-h-8 items-center rounded border border-tabula-danger bg-rose-50 px-2 py-0.5 text-[11px] font-medium text-tabula-danger hover:opacity-90 dark:bg-rose-950/40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="confirmDelete(tpl.id)"
                            >
                                {{ translate(schema, plugin.t, 'actions.confirm') }}
                            </button>
                            <button
                                type="button"
                                :data-tabula-ai-prompt-delete-cancel="tpl.id"
                                class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="confirmDeleteId = null"
                            >
                                {{ translate(schema, plugin.t, 'actions.cancel') }}
                            </button>
                        </template>
                        <template v-else>
                            <button
                                v-if="tpl.can_edit"
                                type="button"
                                :data-tabula-ai-prompt-edit="tpl.id"
                                :aria-label="`${translate(schema, plugin.t, 'ai.prompts_edit')}: ${tpl.title}`"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="openEditEditor(tpl)"
                            >
                                <component :is="pencilIcon" class="h-3.5 w-3.5" />
                            </button>
                            <button
                                v-if="tpl.can_delete"
                                type="button"
                                :data-tabula-ai-prompt-delete="tpl.id"
                                :aria-label="`${translate(schema, plugin.t, 'ai.prompts_delete')}: ${tpl.title}`"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:bg-rose-50 hover:text-tabula-danger dark:hover:bg-rose-950/40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="confirmDeleteId = tpl.id"
                            >
                                <component :is="trashIcon" class="h-3.5 w-3.5" />
                            </button>
                        </template>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
