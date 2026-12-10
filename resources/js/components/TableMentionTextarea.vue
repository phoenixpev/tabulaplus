<script setup lang="ts">
import {
    computed,
    nextTick,
    onMounted,
    onScopeDispose,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue'
import { translate } from '../formatters'
import { useTabulaContext } from '../plugin'
import type { TableSchema } from '../types/schema'
import type { CommentMentionItem, MentionCandidateItem } from '../types/wire'
import {
    applyMentionSelection,
    extractActiveMentionIds,
    extractMentionTrigger,
    getAuthorInitials,
    sanitizeCommentAvatarUrl,
    seedMentionCandidateMap,
    type MentionTriggerMatch,
} from '../utils/commentMentions'

const props = withDefaults(
    defineProps<{
        modelValue: string
        schema: TableSchema
        rowKey: string
        mentionsEnabled: boolean
        maxLength: number
        maxMentions: number
        searchCandidates: (
            rowKey: string,
            query: string,
            signal?: AbortSignal,
        ) => Promise<readonly MentionCandidateItem[]>
        placeholder?: string | undefined
        ariaLabel?: string | undefined
        rows?: number | undefined
        disabled?: boolean | undefined
        isSubmitting?: boolean | undefined
        submitLabel?: string | undefined
        cancelLabel?: string | undefined
        showCancel?: boolean | undefined
        initialMentions?: readonly CommentMentionItem[] | undefined
        autofocus?: boolean | undefined
        composerAttr?: string | undefined
    }>(),
    {
        rows: 3,
        disabled: false,
        isSubmitting: false,
        showCancel: false,
        autofocus: false,
    },
)

const emit = defineEmits<{
    'update:modelValue': [value: string]
    submit: [payload: { body: string; mentionIds: string[] }]
    cancel: []
}>()

const plugin = useTabulaContext()
const listboxId = `tabula-mention-listbox-${useId()}`
const textareaRef = useTemplateRef<HTMLTextAreaElement>('textareaEl')

const activeTrigger = shallowRef<MentionTriggerMatch | null>(null)
const candidates = shallowRef<readonly MentionCandidateItem[]>([])
const activeIndex = shallowRef(0)
const isSearching = shallowRef(false)
const hasCompletedSearch = shallowRef(false)

let selectedByHandle = seedMentionCandidateMap(props.initialMentions)
let debounceTimer: ReturnType<typeof setTimeout> | null = null
let searchController: AbortController | null = null
let searchSeq = 0

watch(
    () => props.initialMentions,
    (nextMentions) => {
        selectedByHandle = seedMentionCandidateMap(nextMentions)
    },
)

onMounted(async () => {
    if (props.autofocus) {
        await nextTick()
        textareaRef.value?.focus()
    }
})

function clearPendingSearch(): void {
    if (debounceTimer !== null) {
        clearTimeout(debounceTimer)
        debounceTimer = null
    }
    if (searchController !== null) {
        searchController.abort()
        searchController = null
    }
}

function closeDropdown(): void {
    searchSeq++
    clearPendingSearch()
    activeTrigger.value = null
    candidates.value = []
    activeIndex.value = 0
    isSearching.value = false
    hasCompletedSearch.value = false
}

onScopeDispose(() => {
    clearPendingSearch()
})

const isDropdownOpen = computed<boolean>(
    () =>
        props.mentionsEnabled &&
        activeTrigger.value !== null &&
        (isSearching.value || hasCompletedSearch.value || candidates.value.length > 0),
)

const isListboxOpen = computed<boolean>(
    () => isDropdownOpen.value && candidates.value.length > 0,
)

const activeOptionId = computed<string | undefined>(() => {
    if (!isListboxOpen.value) {
        return undefined
    }
    const candidate = candidates.value[activeIndex.value]
    return candidate ? `${listboxId}-opt-${activeIndex.value}` : undefined
})

const liveAnnouncement = computed<string>(() => {
    if (!isListboxOpen.value || isSearching.value) {
        return ''
    }
    return translate(props.schema, plugin.t, 'comments.mentions_count', {
        count: candidates.value.length,
    })
})

const canSubmit = computed<boolean>(
    () =>
        !props.disabled &&
        !props.isSubmitting &&
        props.modelValue.trim() !== '' &&
        props.modelValue.length <= props.maxLength,
)

function scheduleTriggerSearch(value: string, caret: number): void {
    if (!props.mentionsEnabled || props.disabled) {
        closeDropdown()
        return
    }

    const trigger = extractMentionTrigger(value, caret)
    if (!trigger) {
        closeDropdown()
        return
    }

    activeTrigger.value = trigger
    clearPendingSearch()
    const seq = ++searchSeq
    isSearching.value = true

    debounceTimer = setTimeout(() => {
        debounceTimer = null
        const controller = new AbortController()
        searchController = controller
        void props
            .searchCandidates(props.rowKey, trigger.query, controller.signal)
            .then((results) => {
                if (seq !== searchSeq || controller.signal.aborted) {
                    return
                }
                candidates.value = results
                activeIndex.value = 0
                hasCompletedSearch.value = true
                isSearching.value = false
            })
            .catch(() => {
                if (seq !== searchSeq) {
                    return
                }
                candidates.value = []
                hasCompletedSearch.value = true
                isSearching.value = false
            })
            .finally(() => {
                if (searchController === controller) {
                    searchController = null
                }
            })
    }, 200)
}

function onInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLTextAreaElement)) {
        return
    }
    const raw = target.value
    const clamped = props.maxLength > 0 && raw.length > props.maxLength ? raw.slice(0, props.maxLength) : raw
    if (clamped !== raw) {
        target.value = clamped
    }
    emit('update:modelValue', clamped)
    scheduleTriggerSearch(clamped, target.selectionStart ?? clamped.length)
}

function onCaretSync(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLTextAreaElement) || !props.mentionsEnabled) {
        return
    }
    const caret = target.selectionStart ?? target.value.length
    const trigger = extractMentionTrigger(target.value, caret)
    if (!trigger) {
        if (activeTrigger.value !== null) {
            closeDropdown()
        }
        return
    }
    if (
        activeTrigger.value === null ||
        activeTrigger.value.start !== trigger.start ||
        activeTrigger.value.query !== trigger.query
    ) {
        scheduleTriggerSearch(target.value, caret)
    }
}

async function selectCandidate(candidate: MentionCandidateItem): Promise<void> {
    const trigger = activeTrigger.value
    if (!trigger) {
        return
    }
    const { nextText, nextCaret } = applyMentionSelection(
        props.modelValue,
        trigger,
        candidate.handle,
    )
    if (props.maxLength > 0 && nextText.length > props.maxLength) {
        closeDropdown()
        return
    }

    selectedByHandle.set(candidate.handle.toLowerCase(), {
        id: candidate.id,
        handle: candidate.handle,
    })
    emit('update:modelValue', nextText)
    closeDropdown()

    await nextTick()
    const el = textareaRef.value
    if (el) {
        el.focus()
        if (typeof el.setSelectionRange === 'function') {
            el.setSelectionRange(nextCaret, nextCaret)
        }
    }
}

function onKeydown(event: KeyboardEvent): void {
    if (isDropdownOpen.value) {
        if (event.key === 'ArrowDown' && candidates.value.length > 0) {
            event.preventDefault()
            activeIndex.value = (activeIndex.value + 1) % candidates.value.length
            return
        }
        if (event.key === 'ArrowUp' && candidates.value.length > 0) {
            event.preventDefault()
            activeIndex.value =
                (activeIndex.value - 1 + candidates.value.length) % candidates.value.length
            return
        }
        if (
            (event.key === 'Enter' || event.key === 'Tab') &&
            !event.ctrlKey &&
            !event.metaKey &&
            !event.shiftKey &&
            candidates.value.length > 0
        ) {
            const chosen = candidates.value[activeIndex.value]
            if (chosen) {
                event.preventDefault()
                event.stopPropagation()
                void selectCandidate(chosen)
                return
            }
        }
        if (event.key === 'Escape') {
            event.preventDefault()
            event.stopPropagation()
            closeDropdown()
            return
        }
    }

    if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
        event.preventDefault()
        onSubmit()
    }
}

function onSubmit(): void {
    if (!canSubmit.value) {
        return
    }
    closeDropdown()
    const mentionIds = extractActiveMentionIds(
        props.modelValue,
        selectedByHandle,
        props.maxMentions,
    )
    emit('submit', {
        body: props.modelValue,
        mentionIds,
    })
}
</script>

<template>
    <div class="relative text-start" :data-tabula-comment-composer="props.composerAttr ?? ''">
        <div class="relative">
            <textarea
                ref="textareaEl"
                data-tabula-mention-input
                role="combobox"
                aria-autocomplete="list"
                :aria-expanded="isListboxOpen ? 'true' : 'false'"
                :aria-controls="isListboxOpen ? listboxId : undefined"
                :aria-activedescendant="activeOptionId"
                :aria-label="
                    props.ariaLabel ??
                    translate(props.schema, plugin.t, 'comments.add_comment')
                "
                :placeholder="
                    props.placeholder ??
                    translate(props.schema, plugin.t, 'comments.add_comment')
                "
                :rows="props.rows"
                :value="props.modelValue"
                :maxlength="props.maxLength"
                :disabled="props.disabled || props.isSubmitting"
                class="w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0 disabled:cursor-not-allowed disabled:opacity-60"
                @input="onInput"
                @click="onCaretSync"
                @keyup="onCaretSync"
                @keydown="onKeydown"
            />

            <div
                v-if="isDropdownOpen"
                data-tabula-mention-dropdown
                class="absolute bottom-full start-0 z-30 mb-1 max-h-48 w-full overflow-y-auto rounded-md border border-tabula-border bg-tabula-surface py-1 shadow-lg"
            >
                <p
                    v-if="candidates.length === 0"
                    role="status"
                    data-tabula-mention-status
                    class="px-3 py-2 text-xs text-tabula-muted"
                >
                    {{
                        translate(
                            props.schema,
                            plugin.t,
                            isSearching ? 'search.searching' : 'comments.mentions_none',
                        )
                    }}
                </p>
                <ul
                    v-else
                    :id="listboxId"
                    role="listbox"
                    data-tabula-mention-listbox
                    :aria-label="translate(props.schema, plugin.t, 'comments.mentions_suggestions')"
                >
                    <li
                        v-for="(candidate, idx) in candidates"
                        :id="`${listboxId}-opt-${idx}`"
                        :key="candidate.id"
                        role="option"
                        :aria-selected="idx === activeIndex ? 'true' : 'false'"
                        :data-tabula-mention-option="candidate.handle"
                        class="flex cursor-pointer items-center gap-2 px-3 py-1.5 text-start text-xs transition-colors"
                        :class="
                            idx === activeIndex
                                ? 'bg-tabula-accent/10 text-tabula-text'
                                : 'text-tabula-text hover:bg-tabula-surface-subtle'
                        "
                        @mousedown.prevent="selectCandidate(candidate)"
                    >
                        <img
                            v-if="sanitizeCommentAvatarUrl(candidate.avatar_url) !== null"
                            :src="sanitizeCommentAvatarUrl(candidate.avatar_url)!"
                            :alt="candidate.label"
                            class="h-6 w-6 shrink-0 rounded-full object-cover"
                        />
                        <span
                            v-else
                            aria-hidden="true"
                            class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-tabula-surface-subtle text-[10px] font-semibold text-tabula-muted"
                        >
                            {{ getAuthorInitials(candidate.label) }}
                        </span>

                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-medium text-tabula-text">
                                {{ candidate.label }}
                            </span>
                            <span class="block truncate text-[11px] text-tabula-muted">
                                @{{ candidate.handle }}
                                <template v-if="candidate.subtitle"> · {{ candidate.subtitle }}</template>
                            </span>
                        </span>
                    </li>
                </ul>
            </div>
        </div>

        <p class="sr-only" role="status" aria-live="polite" data-tabula-mention-live>
            {{ liveAnnouncement }}
        </p>

        <div class="mt-2 flex items-center justify-between gap-2">
            <span class="text-[11px] tabular-nums text-tabula-muted" data-tabula-comment-char-count>
                {{ props.modelValue.length }}/{{ props.maxLength }}
            </span>

            <div class="flex items-center gap-1.5">
                <button
                    v-if="props.showCancel"
                    type="button"
                    data-tabula-comment-composer-cancel
                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('cancel')"
                >
                    {{ props.cancelLabel ?? translate(props.schema, plugin.t, 'comments.cancel') }}
                </button>
                <button
                    type="button"
                    data-tabula-comment-submit
                    :disabled="!canSubmit"
                    class="inline-flex min-h-8 items-center rounded-md bg-tabula-accent px-3 py-1 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onSubmit"
                >
                    {{ props.submitLabel ?? translate(props.schema, plugin.t, 'comments.post') }}
                </button>
            </div>
        </div>
    </div>
</template>
