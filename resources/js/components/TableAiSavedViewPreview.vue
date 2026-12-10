<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { buildProposalChipKey } from '../composables/useTableAi'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiProposedChip } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))

const modalRef = useTemplateRef<HTMLElement>('modalEl')
const promptInputRef = useTemplateRef<HTMLTextAreaElement>('promptInputEl')

const localPrompt = shallowRef(props.table.ai.savedViewPrompt.value)

watch(
    () => props.table.ai.savedViewPrompt.value,
    (nextPrompt) => {
        if (nextPrompt !== localPrompt.value) {
            localPrompt.value = nextPrompt
        }
    },
    { immediate: true, flush: 'sync' },
)

useDialogFocusTrap(
    computed(() => props.open),
    modalRef,
    () => onClose(),
)

watch(
    () => props.open,
    (isOpen) => {
        props.table.registerActiveOverlay('ai-saved-view', isOpen)
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('ai-saved-view', false)
})

const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)

const isGenerating = computed<boolean>(
    () => props.table.ai.savedViewStatus.value === 'loading',
)

const isSaving = computed<boolean>(
    () => props.table.ai.savedViewStatus.value === 'saving',
)

const proposal = computed(() => props.table.ai.savedViewProposal.value)
const draft = computed(() => props.table.ai.savedViewDraft.value)

const activeView = computed(() => {
    const activeId = props.table.activeViewId.value
    if (!activeId) {
        return null
    }
    return props.table.views.value.find((view) => view.id === activeId) ?? null
})

const targetView = computed(() => {
    const targetId = proposal.value?.target_view_id
    if (!targetId) {
        return null
    }
    return props.table.views.value.find((view) => view.id === targetId) ?? null
})

const existingGroups = computed<string[]>(() => {
    const seen = new Set<string>()
    for (const view of props.table.views.value) {
        const groupName = view.group?.trim()
        if (groupName) {
            seen.add(groupName)
        }
    }
    return Array.from(seen)
})

const groupDatalistId = computed<string>(
    () => `tabula-ai-saved-view-groups-${props.table.schema.value.name}`,
)

const canShare = computed<boolean>(
    () =>
        Boolean(proposal.value?.permissions.can_share) &&
        props.table.schema.value.capabilities.shared_views,
)

const canLock = computed<boolean>(
    () => canShare.value && Boolean(proposal.value?.permissions.can_lock),
)

const convertedNoticeText = computed<string>(() => {
    const current = proposal.value
    if (!current?.converted_from_update) {
        return ''
    }
    const s = props.table.schema.value
    const blockedName = current.blocked_target?.name ?? current.name
    const reason = current.blocked_target?.reason
    if (reason === 'preset') {
        return translate(s, plugin.t, 'ai.saved_view_preset_notice', { name: blockedName })
    }
    if (reason === 'not_owner') {
        return translate(s, plugin.t, 'ai.saved_view_not_owner_notice', { name: blockedName })
    }
    return translate(s, plugin.t, 'ai.saved_view_locked_notice', { name: blockedName })
})

const hasWarningsBanner = computed<boolean>(() => {
    const current = proposal.value
    if (!current) {
        return false
    }
    return (
        current.warnings.length > 0 ||
        current.dropped_fields.length > 0 ||
        current.ambiguities.length > 0 ||
        (current.formatting_dropped_rules?.length ?? 0) > 0
    )
})

const operationBadgeText = computed<string>(() => {
    const current = proposal.value
    const s = props.table.schema.value
    if (!current) {
        return ''
    }
    if (current.converted_from_update) {
        return translate(s, plugin.t, 'ai.saved_view_save_copy')
    }
    if (current.operation === 'update') {
        const label = targetView.value?.name ?? current.name
        return `${translate(s, plugin.t, 'ai.saved_view_update')}: ${label}`
    }
    return translate(s, plugin.t, 'ai.saved_view_save')
})

const confirmButtonLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isSaving.value) {
        return translate(s, plugin.t, 'actions.processing')
    }
    if (proposal.value?.converted_from_update) {
        return translate(s, plugin.t, 'ai.saved_view_save_copy')
    }
    if (proposal.value?.operation === 'update') {
        return translate(s, plugin.t, 'ai.saved_view_update')
    }
    return translate(s, plugin.t, 'ai.saved_view_save')
})

const liveAnnouncement = computed<string>(() => {
    const status = props.table.ai.savedViewStatus.value
    const s = props.table.schema.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_saved_view')
    }
    if (status === 'saving') {
        return translate(s, plugin.t, 'actions.processing')
    }
    if (status === 'saved' && props.table.ai.lastSavedView.value !== null) {
        return translate(s, plugin.t, 'ai.saved_view_saved', {
            name: props.table.ai.lastSavedView.value.name,
        })
    }
    if (status === 'proposal' && proposal.value !== null) {
        if (proposal.value.converted_from_update) {
            return `${convertedNoticeText.value} ${proposal.value.explanation}`.trim()
        }
        return proposal.value.explanation
    }
    if (status === 'error' && props.table.ai.savedViewError.value) {
        return props.table.ai.savedViewError.value
    }
    return ''
})

function isChipExcluded(chip: AiProposedChip): boolean {
    return props.table.ai.excludedSavedViewChipKeys.value.has(buildProposalChipKey(chip))
}

function onToggleChip(chip: AiProposedChip): void {
    props.table.ai.toggleSavedViewProposalChip(buildProposalChipKey(chip))
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLTextAreaElement || target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = maxPromptLength.value
    const value =
        maxLen > 0 && target.value.length > maxLen
            ? target.value.slice(0, maxLen)
            : target.value
    if (value !== target.value) {
        target.value = value
    }
    localPrompt.value = value
    props.table.ai.setSavedViewPrompt(value)
}

function onPromptKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault()
        onGenerate()
    }
}

function onGenerate(): void {
    if (localPrompt.value.trim() === '' || isGenerating.value || isSaving.value) {
        return
    }
    void props.table.ai.submitAiSavedView(localPrompt.value)
}

function onNameInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.updateSavedViewDraft({ name: target.value })
    }
}

function onGroupInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.updateSavedViewDraft({ group: target.value })
    }
}

function onDefaultChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.updateSavedViewDraft({ is_default: target.checked })
    }
}

function onSharedChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.updateSavedViewDraft({ is_shared: target.checked })
    }
}

function onLockedChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.updateSavedViewDraft({ is_locked: target.checked })
    }
}

function onApplyAfterChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        props.table.ai.updateSavedViewDraft({ apply_after_save: target.checked })
    }
}

function onRefine(): void {
    promptInputRef.value?.focus()
}

async function onConfirm(): Promise<void> {
    if (isSaving.value || !draft.value || draft.value.name.trim() === '') {
        return
    }
    const saved = await props.table.ai.confirmAiSavedView()
    if (saved !== null) {
        emit('close')
    }
}

function onCancel(): void {
    if (isSaving.value) {
        return
    }
    props.table.ai.discardAiSavedViewProposal()
    emit('close')
}

function onClose(): void {
    if (isSaving.value) {
        return
    }
    if (props.table.ai.savedViewStatus.value !== 'saved') {
        props.table.ai.discardAiSavedViewProposal()
    }
    emit('close')
}
</script>

<template>
    <p class="sr-only" role="status" aria-live="polite">
        {{ liveAnnouncement }}
    </p>

    <div
        v-if="props.open"
        data-tabula-ai-saved-view-backdrop
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="modalEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-ai-saved-view-title"
            data-tabula-ai-saved-view-modal
            class="flex max-h-[90vh] w-full max-w-xl flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[props.ui?.modal, props.ui?.aiSavedViewModal]"
        >
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex min-w-0 items-center gap-2">
                    <component :is="sparklesIcon" class="h-4 w-4 shrink-0 text-tabula-accent" />
                    <h3 id="tabula-ai-saved-view-title" class="truncate text-base font-semibold">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.saved_view_title') }}
                    </h3>
                </div>
                <button
                    type="button"
                    data-tabula-ai-saved-view-close
                    :aria-label="
                        translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')
                    "
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div class="flex-1 space-y-4 overflow-y-auto p-5">
                <form class="space-y-2" @submit.prevent="onGenerate">
                    <div class="flex items-center justify-between gap-2 text-xs text-tabula-muted">
                        <span>
                            <template v-if="activeView !== null">
                                Active view: <strong class="font-medium text-tabula-text">{{ activeView.name }}</strong>
                            </template>
                            <template v-else>
                                No active view — will create a new view
                            </template>
                        </span>
                        <span class="tabular-nums">{{ localPrompt.length }}/{{ maxPromptLength }}</span>
                    </div>

                    <textarea
                        ref="promptInputEl"
                        rows="2"
                        data-tabula-ai-saved-view-prompt
                        :value="localPrompt"
                        :maxlength="maxPromptLength"
                        :placeholder="
                            translate(props.table.schema.value, plugin.t, 'ai.saved_view_placeholder')
                        "
                        :aria-label="
                            translate(props.table.schema.value, plugin.t, 'ai.saved_view_title')
                        "
                        class="w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @input="onPromptInput"
                        @keydown="onPromptKeydown"
                    />

                    <div class="flex items-center justify-between gap-2">
                        <span v-if="isGenerating" class="text-xs text-tabula-muted">
                            {{ translate(props.table.schema.value, plugin.t, 'ai.loading_saved_view') }}
                        </span>
                        <span v-else />

                        <button
                            type="submit"
                            data-tabula-ai-saved-view-submit
                            :disabled="localPrompt.trim() === '' || isGenerating || isSaving"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                            <span>
                                {{
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.saved_view_generate',
                                    )
                                }}
                            </span>
                        </button>
                    </div>
                </form>

                <div
                    v-if="props.table.ai.savedViewError.value"
                    role="alert"
                    data-tabula-ai-saved-view-error
                    class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
                >
                    <p class="font-medium">
                        {{ props.table.ai.savedViewError.value }}
                    </p>
                    <p
                        v-if="props.table.ai.savedViewErrorDetail.value"
                        class="mt-1 break-words font-mono text-[11px] opacity-90"
                    >
                        {{ props.table.ai.savedViewErrorDetail.value }}
                    </p>
                </div>

                <div
                    v-if="proposal !== null && draft !== null"
                    data-tabula-ai-saved-view-preview
                    class="space-y-4 rounded-tabula border border-tabula-border bg-tabula-surface-subtle/50 p-4"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <span
                            class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[11px] font-semibold"
                            :class="
                                proposal.converted_from_update
                                    ? 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200'
                                    : 'bg-tabula-accent/15 text-tabula-accent'
                            "
                        >
                            <component v-if="proposal.converted_from_update" :is="lockIcon" class="h-3 w-3" />
                            <span>{{ operationBadgeText }}</span>
                        </span>
                        <span
                            class="inline-flex items-center rounded-full bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-muted"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.confidence', {
                                    percent: Math.round(proposal.confidence * 100),
                                })
                            }}
                        </span>
                    </div>

                    <div
                        v-if="proposal.converted_from_update"
                        data-tabula-ai-saved-view-converted-banner
                        class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <component :is="lockIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>{{ convertedNoticeText }}</span>
                    </div>

                    <p v-if="proposal.explanation" class="text-xs leading-relaxed text-tabula-text">
                        {{ proposal.explanation }}
                    </p>

                    <div
                        v-if="hasWarningsBanner"
                        data-tabula-ai-saved-view-warnings
                        class="space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <p v-if="proposal.dropped_fields.length > 0" class="flex items-start gap-1.5 font-medium">
                            <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>
                                {{
                                    translate(props.table.schema.value, plugin.t, 'ai.dropped_fields_notice', {
                                        fields: proposal.dropped_fields.join(', '),
                                    })
                                }}
                            </span>
                        </p>
                        <p
                            v-if="(proposal.formatting_dropped_rules?.length ?? 0) > 0"
                            class="flex items-start gap-1.5 font-medium"
                        >
                            <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>
                                {{
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.saved_view_formatting.invalid_subset_warning',
                                    )
                                }}
                            </span>
                        </p>
                        <ul v-if="proposal.warnings.length > 0" class="list-disc space-y-0.5 ps-5">
                            <li v-for="(warning, idx) in proposal.warnings" :key="`w-${idx}`">
                                {{ warning }}
                            </li>
                        </ul>
                        <ul v-if="proposal.ambiguities.length > 0" class="list-disc space-y-0.5 ps-5">
                            <li v-for="(amb, idx) in proposal.ambiguities" :key="`a-${idx}`">
                                {{ amb }}
                            </li>
                        </ul>
                    </div>

                    <form class="space-y-3" novalidate @submit.prevent="onConfirm">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="flex flex-col gap-1">
                                <label
                                    :for="`tabula-ai-saved-view-name-${props.table.schema.value.name}`"
                                    class="text-xs font-medium text-tabula-muted"
                                >
                                    Name
                                </label>
                                <input
                                    :id="`tabula-ai-saved-view-name-${props.table.schema.value.name}`"
                                    type="text"
                                    required
                                    maxlength="120"
                                    data-tabula-ai-saved-view-name
                                    :value="draft.name"
                                    :placeholder="
                                        translate(props.table.schema.value, plugin.t, 'views.name_placeholder')
                                    "
                                    class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @input="onNameInput"
                                />
                            </div>

                            <div class="flex flex-col gap-1">
                                <label
                                    :for="`tabula-ai-saved-view-group-${props.table.schema.value.name}`"
                                    class="text-xs font-medium text-tabula-muted"
                                >
                                    Folder / Group
                                </label>
                                <input
                                    :id="`tabula-ai-saved-view-group-${props.table.schema.value.name}`"
                                    type="text"
                                    maxlength="80"
                                    :list="groupDatalistId"
                                    data-tabula-ai-saved-view-group
                                    :value="draft.group"
                                    placeholder="e.g. Finance"
                                    class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @input="onGroupInput"
                                />
                                <datalist :id="groupDatalistId">
                                    <option
                                        v-for="groupName in existingGroups"
                                        :key="groupName"
                                        :value="groupName"
                                    />
                                </datalist>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                            <label class="inline-flex min-h-8 items-center gap-2 text-xs font-medium text-tabula-text">
                                <input
                                    type="checkbox"
                                    data-tabula-ai-saved-view-default
                                    :checked="draft.is_default"
                                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @change="onDefaultChange"
                                />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'views.set_default') }}</span>
                            </label>

                            <label
                                v-if="canShare"
                                class="inline-flex min-h-8 items-center gap-2 text-xs font-medium text-tabula-text"
                            >
                                <input
                                    type="checkbox"
                                    data-tabula-ai-saved-view-shared
                                    :checked="draft.is_shared"
                                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @change="onSharedChange"
                                />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'views.share') }}</span>
                            </label>

                            <label
                                v-if="canLock"
                                class="inline-flex min-h-8 items-center gap-2 text-xs font-medium text-tabula-text"
                            >
                                <input
                                    type="checkbox"
                                    data-tabula-ai-saved-view-locked
                                    :checked="draft.is_locked"
                                    :disabled="!draft.is_shared"
                                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                                    @change="onLockedChange"
                                />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'views.locked') }}</span>
                            </label>

                            <label class="inline-flex min-h-8 items-center gap-2 text-xs font-medium text-tabula-text">
                                <input
                                    type="checkbox"
                                    data-tabula-ai-saved-view-apply-after
                                    :checked="draft.apply_after_save"
                                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @change="onApplyAfterChange"
                                />
                                <span>
                                    {{
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            'ai.saved_view_apply_after',
                                        )
                                    }}
                                </span>
                            </label>
                        </div>

                        <div
                            v-if="proposal.applied_chips.length > 0"
                            data-tabula-ai-saved-view-state-chips
                            class="space-y-1.5"
                        >
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                                {{
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.saved_view_filter_changes',
                                    )
                                }}
                            </p>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <button
                                    v-for="chip in proposal.applied_chips"
                                    :key="buildProposalChipKey(chip)"
                                    type="button"
                                    :data-tabula-ai-saved-view-chip="buildProposalChipKey(chip)"
                                    :aria-pressed="!isChipExcluded(chip)"
                                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    :class="
                                        isChipExcluded(chip)
                                            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
                                            : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text'
                                    "
                                    @click="onToggleChip(chip)"
                                >
                                    <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                                    <span>{{ chip.value_label }}</span>
                                </button>
                            </div>
                        </div>

                        <div
                            v-if="proposal.column_chips.length > 0"
                            data-tabula-ai-saved-view-column-chips
                            class="space-y-1.5"
                        >
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                                {{
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.saved_view_column_changes',
                                    )
                                }}
                            </p>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <button
                                    v-for="chip in proposal.column_chips"
                                    :key="buildProposalChipKey(chip)"
                                    type="button"
                                    :data-tabula-ai-saved-view-chip="buildProposalChipKey(chip)"
                                    :aria-pressed="!isChipExcluded(chip)"
                                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    :class="
                                        isChipExcluded(chip)
                                            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
                                            : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text'
                                    "
                                    @click="onToggleChip(chip)"
                                >
                                    <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                                    <span>{{ chip.value_label }}</span>
                                </button>
                            </div>
                        </div>

                        <div
                            v-if="(proposal.formatting_chips?.length ?? 0) > 0"
                            data-tabula-ai-saved-view-formatting-chips
                            class="space-y-1.5"
                        >
                            <p class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                                {{
                                    translate(
                                        props.table.schema.value,
                                        plugin.t,
                                        'ai.saved_view_formatting.chip_label',
                                    )
                                }}
                            </p>
                            <div class="flex flex-wrap items-center gap-1.5">
                                <button
                                    v-for="chip in proposal.formatting_chips ?? []"
                                    :key="buildProposalChipKey(chip)"
                                    type="button"
                                    :data-tabula-ai-saved-view-chip="buildProposalChipKey(chip)"
                                    :aria-pressed="!isChipExcluded(chip)"
                                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    :class="
                                        isChipExcluded(chip)
                                            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
                                            : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text'
                                    "
                                    @click="onToggleChip(chip)"
                                >
                                    <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                                    <span>{{ chip.value_label }}</span>
                                </button>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-tabula-border pt-3">
                            <span
                                v-if="proposal.operation === 'create' && proposal.quota.max > 0"
                                class="text-[11px] tabular-nums text-tabula-muted"
                            >
                                {{ proposal.quota.used }} / {{ proposal.quota.max }} saved views used
                            </span>
                            <span v-else />

                            <div class="flex flex-wrap items-center gap-2">
                                <button
                                    type="button"
                                    data-tabula-ai-saved-view-cancel
                                    :disabled="isSaving"
                                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onCancel"
                                >
                                    {{
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            'ai.saved_view_discard',
                                        )
                                    }}
                                </button>
                                <button
                                    type="button"
                                    data-tabula-ai-saved-view-refine
                                    :disabled="isSaving"
                                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onRefine"
                                >
                                    {{
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            'ai.saved_view_refine',
                                        )
                                    }}
                                </button>
                                <button
                                    type="submit"
                                    data-tabula-ai-saved-view-confirm
                                    :disabled="isSaving || draft.name.trim() === ''"
                                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                >
                                    <component :is="checkIcon" class="h-3.5 w-3.5" />
                                    <span>{{ confirmButtonLabel }}</span>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</template>
