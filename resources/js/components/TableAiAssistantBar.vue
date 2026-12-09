<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    getCurrentScope,
    nextTick,
    onBeforeUnmount,
    onMounted,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { buildProposalChipKey } from '../composables/useTableAi'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiVoiceInsertMode, UseAiVoiceInputReturn } from '../types/speech'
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
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const microphoneIcon = computed(() => resolveIcon('microphone', plugin.icons))
const stopIcon = computed(() => resolveIcon('stop', plugin.icons))

const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const localPrompt = shallowRef(props.table.ai.prompt.value)
const voicePrivacyDescriptionId = useId()
const componentScope = getCurrentScope()
const browserVoiceSupported = shallowRef<boolean>(false)
const voiceController = shallowRef<UseAiVoiceInputReturn | null>(null)
const hadExistingPromptAtVoiceStart = shallowRef<boolean>(false)
const lastAnnouncementSource = shallowRef<'query' | 'voice'>('query')
let voiceModulePromise: Promise<typeof import('../composables/useAiVoiceInput')> | null = null
let isUnmounted = false

function detectBrowserVoiceSupport(): boolean {
    if (typeof window === 'undefined') {
        return false
    }
    const w = window as {
        isSecureContext?: boolean | undefined
        SpeechRecognition?: unknown
        webkitSpeechRecognition?: unknown
    }
    if (w.isSecureContext === false) {
        return false
    }
    return typeof (w.SpeechRecognition ?? w.webkitSpeechRecognition) === 'function'
}

onMounted(() => {
    browserVoiceSupported.value = detectBrowserVoiceSupport()
})

watch(
    () => props.table.ai.prompt.value,
    (nextPrompt) => {
        if (nextPrompt !== localPrompt.value) {
            localPrompt.value = nextPrompt
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    () => props.open,
    async (isOpen) => {
        if (isOpen) {
            await nextTick()
            promptInputRef.value?.focus()
        }
    },
    { immediate: true },
)

const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)

const examplePrompts = computed<readonly string[]>(
    () => props.table.schema.value.ai?.example_prompts ?? [],
)

const isLoading = computed<boolean>(() => props.table.ai.queryStatus.value === 'loading')

const activeProposal = computed(() => props.table.ai.proposal.value)

const showVoiceButton = computed<boolean>(
    () => props.table.ai.canVoiceInput.value && browserVoiceSupported.value,
)

const isVoiceListening = computed<boolean>(
    () => voiceController.value?.isListening.value ?? false,
)
const voiceInterimTranscript = computed<string>(
    () => voiceController.value?.interimTranscript.value ?? '',
)
const voiceInsertMode = computed<AiVoiceInsertMode>(
    () => voiceController.value?.insertMode.value ?? 'append',
)
const voiceElapsedSeconds = computed<number>(
    () => voiceController.value?.elapsedSeconds.value ?? 0,
)
const voiceMaxDurationSeconds = computed<number>(
    () =>
        voiceController.value?.maxDurationSeconds.value ??
        Math.max(
            5,
            Math.min(60, Math.round(props.table.schema.value.ai?.voice_max_duration_seconds ?? 30)),
        ),
)
const voiceError = computed<string | null>(
    () => voiceController.value?.error.value ?? null,
)
const voiceNotice = computed<string | null>(
    () => voiceController.value?.notice.value ?? null,
)
const voiceAnnouncement = computed<string>(
    () => voiceController.value?.announcement.value ?? '',
)

async function ensureVoiceController(): Promise<UseAiVoiceInputReturn | null> {
    if (isUnmounted || !showVoiceButton.value || !props.open) {
        return null
    }
    if (voiceController.value !== null) {
        return voiceController.value
    }
    voiceModulePromise ??= import('../composables/useAiVoiceInput')
    const mod = await voiceModulePromise
    if (isUnmounted || voiceController.value !== null || !showVoiceButton.value || !props.open) {
        return voiceController.value
    }

    const createController = (): UseAiVoiceInputReturn =>
        mod.useAiVoiceInput({
            locale: () => props.table.schema.value.locale,
            maxPromptLength: () => maxPromptLength.value,
            maxDurationSeconds: () =>
                props.table.schema.value.ai?.voice_max_duration_seconds ?? 30,
            getCurrentPrompt: () => localPrompt.value,
            onTranscriptChange: (nextPrompt) => {
                localPrompt.value = nextPrompt
                props.table.ai.setPrompt(nextPrompt)
            },
            onComplete: (finalPrompt, spokenText) => {
                if (
                    props.table.schema.value.ai?.voice_auto_submit_to_preview === true &&
                    spokenText.trim() !== '' &&
                    finalPrompt.trim() !== '' &&
                    !isLoading.value
                ) {
                    // STRICT INVARIANT: ONLY submits to POST /ai/query preview; NEVER calls applyAiProposal().
                    void props.table.ai.submitAiQuery(finalPrompt)
                } else {
                    promptInputRef.value?.focus()
                }
            },
            translateKey: (key, params) =>
                translate(props.table.schema.value, plugin.t, key, params),
        })

    const controller =
        componentScope && componentScope.active
            ? (componentScope.run(createController) ?? createController())
            : createController()

    voiceController.value = controller
    return controller
}

watch(
    [() => props.open, showVoiceButton],
    ([isOpen, enabled]) => {
        if (!isOpen || !enabled) {
            voiceController.value?.abort()
            return
        }
        if (voiceController.value === null) {
            void ensureVoiceController()
        }
    },
    { immediate: true },
)

watch(
    isVoiceListening,
    (listening) => {
        if (!listening) {
            hadExistingPromptAtVoiceStart.value = false
        }
    },
    { flush: 'sync' },
)

onBeforeUnmount(() => {
    isUnmounted = true
    voiceController.value?.abort()
})

const allChipsExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current || current.applied_chips.length === 0) {
        return false
    }
    const excluded = props.table.ai.excludedChipKeys.value
    return current.applied_chips.every((chip) => excluded.has(buildProposalChipKey(chip)))
})

const queryAnnouncement = computed<string>(() => {
    const status = props.table.ai.queryStatus.value
    const s = props.table.schema.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_query')
    }
    if (status === 'proposal' && activeProposal.value !== null) {
        return activeProposal.value.explanation
    }
    if (status === 'applied') {
        return translate(s, plugin.t, 'ai.applied_notice')
    }
    if (status === 'error' && props.table.ai.queryError.value) {
        return props.table.ai.queryError.value
    }
    return ''
})

watch(
    queryAnnouncement,
    (next) => {
        if (next !== '') {
            lastAnnouncementSource.value = 'query'
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    voiceAnnouncement,
    (next) => {
        if (next !== '') {
            lastAnnouncementSource.value = 'voice'
        }
    },
    { flush: 'sync' },
)

const liveAnnouncement = computed<string>(() => {
    if (lastAnnouncementSource.value === 'voice') {
        return voiceAnnouncement.value || queryAnnouncement.value
    }
    return queryAnnouncement.value || voiceAnnouncement.value
})

function formatDuration(totalSeconds: number): string {
    const safe = Math.max(0, Math.floor(totalSeconds))
    const mins = Math.floor(safe / 60)
    const secs = safe % 60
    return `${mins}:${String(secs).padStart(2, '0')}`
}

function isChipExcluded(chip: AiProposedChip): boolean {
    return props.table.ai.excludedChipKeys.value.has(buildProposalChipKey(chip))
}

function onToggleChip(chip: AiProposedChip): void {
    props.table.ai.toggleProposalChip(buildProposalChipKey(chip))
}

function startVoiceWithController(ctrl: UseAiVoiceInputReturn): void {
    ctrl.setInsertMode('append')
    hadExistingPromptAtVoiceStart.value = localPrompt.value.trim() !== ''
    if (!ctrl.start()) {
        hadExistingPromptAtVoiceStart.value = false
    }
}

function onToggleVoice(): void {
    if (isLoading.value || !showVoiceButton.value) {
        return
    }
    const existing = voiceController.value
    if (existing !== null) {
        if (existing.isListening.value) {
            existing.stop()
        } else if (existing.status.value === 'stopping') {
            existing.abort()
        } else {
            startVoiceWithController(existing)
        }
        return
    }
    void ensureVoiceController().then((ctrl) => {
        if (ctrl && props.open && !isLoading.value && showVoiceButton.value) {
            startVoiceWithController(ctrl)
        }
    })
}

function onStopVoice(): void {
    voiceController.value?.stop()
}

function onToggleVoiceInsertMode(): void {
    const ctrl = voiceController.value
    if (!ctrl) {
        return
    }
    ctrl.setInsertMode(ctrl.insertMode.value === 'append' ? 'replace' : 'append')
}

function onDismissVoiceError(): void {
    voiceController.value?.clearError()
}

function isVoiceSessionActive(): boolean {
    const status = voiceController.value?.status.value
    return status === 'starting' || status === 'listening' || status === 'stopping'
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = maxPromptLength.value
    const value = maxLen > 0 && target.value.length > maxLen
        ? target.value.slice(0, maxLen)
        : target.value
    if (value !== target.value) {
        target.value = value
    }
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
    }
    localPrompt.value = value
    props.table.ai.setPrompt(value)
}

function onSubmit(): void {
    const promptToSubmit = localPrompt.value
    if (promptToSubmit.trim() === '' || isLoading.value) {
        return
    }
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
        localPrompt.value = promptToSubmit
        props.table.ai.setPrompt(promptToSubmit)
    }
    void props.table.ai.submitAiQuery(promptToSubmit)
}

function onSelectExample(example: string): void {
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
    }
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    localPrompt.value = clamped
    props.table.ai.setPrompt(clamped)
    void props.table.ai.submitAiQuery(clamped)
}

function onRefine(): void {
    promptInputRef.value?.focus()
}

function onDismissProposal(): void {
    props.table.ai.discardAiProposal()
}

function onEscape(): void {
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
        promptInputRef.value?.focus()
        return
    }
    onClose()
}

function onClose(): void {
    voiceController.value?.abort()
    if (isLoading.value || props.table.ai.queryStatus.value === 'proposal') {
        props.table.ai.discardAiProposal()
    }
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        role="region"
        :aria-label="translate(props.table.schema.value, plugin.t, 'ai.ask_label')"
        data-tabula-ai-assistant-bar
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiBar"
        @keydown.escape.prevent.stop="onEscape"
    >
        <p class="sr-only" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <form class="flex flex-wrap items-center gap-2" @submit.prevent="onSubmit">
            <div class="relative min-w-60 flex-1">
                <span
                    class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-accent"
                >
                    <component :is="sparklesIcon" class="h-4 w-4" />
                </span>
                <input
                    ref="promptInputEl"
                    type="text"
                    data-tabula-ai-prompt-input
                    :value="localPrompt"
                    :maxlength="maxPromptLength"
                    :placeholder="translate(props.table.schema.value, plugin.t, 'ai.ask_placeholder')"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'ai.ask_label')"
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-16 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    @input="onPromptInput"
                />
                <span
                    data-tabula-ai-char-count
                    class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                >
                    {{ localPrompt.length }}/{{ maxPromptLength }}
                </span>
            </div>

            <template v-if="showVoiceButton">
                <button
                    type="button"
                    data-tabula-ai-voice-toggle
                    :aria-pressed="isVoiceListening"
                    :aria-label="
                        isVoiceListening
                            ? translate(props.table.schema.value, plugin.t, 'ai.voice_stop')
                            : translate(props.table.schema.value, plugin.t, 'ai.voice_start')
                    "
                    :aria-describedby="voicePrivacyDescriptionId"
                    :title="translate(props.table.schema.value, plugin.t, 'ai.voice_privacy_notice')"
                    :disabled="isLoading"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center gap-1.5 rounded-md border px-2.5 py-1.5 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="[
                        isVoiceListening
                            ? 'border-rose-500/70 bg-rose-50 text-rose-700 hover:bg-rose-100 dark:border-rose-500/60 dark:bg-rose-950/50 dark:text-rose-300 dark:hover:bg-rose-950/70'
                            : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text',
                        props.ui?.aiVoiceToggle,
                    ]"
                    @click="onToggleVoice"
                >
                    <span
                        v-if="isVoiceListening"
                        class="h-2 w-2 rounded-full bg-rose-600 motion-safe:animate-pulse dark:bg-rose-400"
                        aria-hidden="true"
                    />
                    <component :is="isVoiceListening ? stopIcon : microphoneIcon" class="h-4 w-4" />
                </button>
                <span :id="voicePrivacyDescriptionId" class="sr-only">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.voice_privacy_notice') }}
                </span>
            </template>

            <button
                v-if="isLoading"
                type="button"
                data-tabula-ai-cancel
                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="props.table.ai.cancelAiRequests()"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.cancel') }}
            </button>
            <button
                v-else
                type="submit"
                data-tabula-ai-submit
                :disabled="localPrompt.trim() === ''"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.submit') }}</span>
            </button>

            <button
                type="button"
                data-tabula-ai-close
                :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onClose"
            >
                <component :is="closeIcon" class="h-4 w-4" />
            </button>
        </form>

        <div
            v-if="showVoiceButton && isVoiceListening"
            data-tabula-ai-voice-status
            class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-md border border-rose-200/80 bg-rose-50/70 px-3 py-2 text-xs text-tabula-text dark:border-rose-900/60 dark:bg-rose-950/30"
            :class="props.ui?.aiVoiceStatus"
        >
            <div class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                <span
                    class="h-2 w-2 shrink-0 rounded-full bg-rose-600 motion-safe:animate-pulse dark:bg-rose-400"
                    aria-hidden="true"
                />
                <span class="font-medium text-rose-700 dark:text-rose-300">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.voice_listening') }}
                </span>
                <span class="tabular-nums text-tabula-muted">
                    {{ formatDuration(voiceElapsedSeconds) }} / {{ formatDuration(voiceMaxDurationSeconds) }}
                </span>
                <span
                    v-if="voiceInterimTranscript"
                    data-tabula-ai-voice-interim
                    aria-hidden="true"
                    class="min-w-0 truncate italic text-tabula-muted"
                >
                    {{ voiceInterimTranscript }}
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="hadExistingPromptAtVoiceStart"
                    type="button"
                    data-tabula-ai-voice-mode
                    :aria-pressed="voiceInsertMode === 'replace'"
                    class="inline-flex min-h-7 items-center rounded-md border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onToggleVoiceInsertMode"
                >
                    {{
                        voiceInsertMode === 'replace'
                            ? translate(props.table.schema.value, plugin.t, 'ai.voice_mode_replace')
                            : translate(props.table.schema.value, plugin.t, 'ai.voice_mode_append')
                    }}
                </button>
                <button
                    type="button"
                    data-tabula-ai-voice-stop
                    class="inline-flex min-h-7 items-center gap-1 rounded-md border border-rose-300 bg-tabula-surface px-2.5 py-0.5 text-[11px] font-medium text-rose-700 hover:bg-rose-50 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-rose-800 dark:text-rose-300 dark:hover:bg-rose-950/50"
                    @click="onStopVoice"
                >
                    <component :is="stopIcon" class="h-3 w-3" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.voice_stop') }}</span>
                </button>
            </div>

            <p data-tabula-ai-voice-privacy class="w-full text-[11px] text-tabula-muted">
                {{ translate(props.table.schema.value, plugin.t, 'ai.voice_privacy_notice') }}
            </p>
        </div>

        <div
            v-if="showVoiceButton && voiceError"
            role="alert"
            data-tabula-ai-voice-error
            class="mt-2 flex items-start justify-between gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="min-w-0 flex-1 font-medium">
                {{ voiceError }}
            </p>
            <button
                type="button"
                data-tabula-ai-voice-error-dismiss
                :aria-label="translate(props.table.schema.value, plugin.t, 'ai.dismiss')"
                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded text-tabula-danger/80 hover:text-tabula-danger focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onDismissVoiceError"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5" />
            </button>
        </div>
        <p
            v-else-if="showVoiceButton && voiceNotice"
            data-tabula-ai-voice-notice
            class="mt-2 text-xs text-tabula-muted"
        >
            {{ voiceNotice }}
        </p>

        <div
            v-if="
                localPrompt.trim() === '' &&
                examplePrompts.length > 0 &&
                props.table.ai.queryStatus.value !== 'proposal'
            "
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="example in examplePrompts"
                :key="example"
                type="button"
                data-tabula-ai-example-prompt
                class="inline-flex min-h-7 items-center rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSelectExample(example)"
            >
                {{ example }}
            </button>
        </div>

        <p
            v-if="isLoading"
            data-tabula-ai-loading
            class="mt-2 text-xs text-tabula-muted"
        >
            {{ translate(props.table.schema.value, plugin.t, 'ai.loading_query') }}
        </p>

        <div
            v-if="props.table.ai.queryError.value"
            role="alert"
            data-tabula-ai-error
            class="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ props.table.ai.queryError.value }}
            </p>
            <p
                v-if="props.table.ai.queryErrorDetail.value"
                data-tabula-ai-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ props.table.ai.queryErrorDetail.value }}
            </p>
        </div>

        <div
            v-if="props.table.ai.queryStatus.value === 'proposal' && activeProposal !== null"
            data-tabula-ai-proposal
            class="mt-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-2xs"
            :class="props.ui?.aiProposal"
        >
            <div class="flex flex-wrap items-start justify-between gap-2">
                <p class="text-xs font-medium text-tabula-text">
                    {{ activeProposal.explanation }}
                </p>
                <span
                    data-tabula-ai-confidence
                    class="inline-flex shrink-0 items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                >
                    {{
                        translate(props.table.schema.value, plugin.t, 'ai.confidence', {
                            percent: Math.round(activeProposal.confidence * 100),
                        })
                    }}
                </span>
            </div>

            <div
                v-if="activeProposal.applied_chips.length > 0"
                class="mt-2.5 flex flex-wrap items-center gap-1.5"
            >
                <button
                    v-for="chip in activeProposal.applied_chips"
                    :key="buildProposalChipKey(chip)"
                    type="button"
                    :data-tabula-ai-proposal-chip="buildProposalChipKey(chip)"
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

            <div
                v-if="activeProposal.dropped_fields.length > 0 || activeProposal.ambiguities.length > 0"
                data-tabula-ai-dropped-warning
                class="mt-2.5 space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <p v-if="activeProposal.dropped_fields.length > 0" class="flex items-start gap-1.5 font-medium">
                    <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>
                        {{
                            translate(props.table.schema.value, plugin.t, 'ai.dropped_fields_notice', {
                                fields: activeProposal.dropped_fields.join(', '),
                            })
                        }}
                    </span>
                </p>
                <ul v-if="activeProposal.ambiguities.length > 0" class="list-disc space-y-0.5 ps-5">
                    <li v-for="(amb, idx) in activeProposal.ambiguities" :key="idx">
                        {{ amb }}
                    </li>
                </ul>
            </div>

            <div class="mt-3 flex flex-wrap items-center gap-2">
                <button
                    type="button"
                    data-tabula-ai-apply
                    :disabled="allChipsExcluded"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="props.table.ai.applyAiProposal()"
                >
                    <component :is="checkIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.apply') }}</span>
                </button>
                <button
                    type="button"
                    data-tabula-ai-refine
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onRefine"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.refine') }}
                </button>
                <button
                    type="button"
                    data-tabula-ai-dismiss
                    class="inline-flex min-h-9 items-center rounded-md px-2.5 py-1.5 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDismissProposal"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.dismiss') }}
                </button>
            </div>
        </div>

        <div
            v-else-if="props.table.ai.queryStatus.value === 'applied'"
            data-tabula-ai-applied-banner
            class="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
        >
            <div class="min-w-0 flex-1">
                <span class="font-medium text-tabula-text">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.applied_notice') }}
                </span>
                <span
                    v-if="props.table.ai.lastAppliedExplanation.value"
                    class="ms-2 text-tabula-muted"
                >
                    {{ props.table.ai.lastAppliedExplanation.value }}
                </span>
            </div>
            <button
                type="button"
                data-tabula-ai-undo
                class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="props.table.ai.undoLastAiQuery()"
            >
                <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.undo') }}</span>
            </button>
        </div>
    </div>
</template>
