<script setup lang="ts">
import { computed, onScopeDispose, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface TruncatedTextCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    max_length?: number | undefined
    show_tooltip?: boolean | undefined
    expandable?: boolean | undefined
    info_button?: boolean | undefined
    full_text_display?: 'hover' | 'popover' | 'modal' | undefined
    modal_title?: string | null | undefined
}

const props = defineProps<CellComponentProps<unknown, TruncatedTextCellProps>>()
const env = useTabulaCellEnv()

const expanded = shallowRef(false)
const copied = shallowRef(false)
const isHoverOpen = shallowRef(false)
const isPopoverOpen = shallowRef(false)
const isModalOpen = shallowRef(false)
const rootRef = useTemplateRef<HTMLElement>('truncatedRootEl')
const modalDialogRef = useTemplateRef<HTMLElement>('modalDialogEl')
const tooltipId = useId()
const modalTitleId = useId()
let copyTimer: ReturnType<typeof setTimeout> | undefined

useDialogFocusTrap(isModalOpen, modalDialogRef, () => {
    isModalOpen.value = false
})

function closeAllOverlays(): void {
    isHoverOpen.value = false
    isPopoverOpen.value = false
    isModalOpen.value = false
}

function handleDocumentClick(event: MouseEvent): void {
    if (!isPopoverOpen.value) {
        return
    }
    const target = event.target
    if (target instanceof Node && rootRef.value?.contains(target)) {
        return
    }
    isPopoverOpen.value = false
}

function handleDocumentKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && isPopoverOpen.value) {
        event.preventDefault()
        isPopoverOpen.value = false
        rootRef.value?.querySelector<HTMLElement>('[data-tabula-truncated-info]')?.focus()
    }
}

watch(isPopoverOpen, (open) => {
    if (typeof document === 'undefined') {
        return
    }
    if (open) {
        document.addEventListener('click', handleDocumentClick)
        document.addEventListener('keydown', handleDocumentKeydown)
    } else {
        document.removeEventListener('click', handleDocumentClick)
        document.removeEventListener('keydown', handleDocumentKeydown)
    }
})

watch(
    () => [props.row._key, props.componentProps.full_text_display] as const,
    () => {
        closeAllOverlays()
    },
)

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
    }
    if (typeof document !== 'undefined') {
        document.removeEventListener('click', handleDocumentClick)
        document.removeEventListener('keydown', handleDocumentKeydown)
    }
})

const rawText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const isEmpty = computed(() => rawText.value === '')
const maxLength = computed(() => Math.max(1, props.componentProps.max_length ?? 40))
const isTruncated = computed(() => !isEmpty.value && rawText.value.length > maxLength.value)
const infoButtonEnabled = computed(() => props.componentProps.info_button !== false)
const fullTextDisplay = computed<'hover' | 'popover' | 'modal'>(
    () => props.componentProps.full_text_display ?? 'hover',
)
const modalTitle = computed(() => props.componentProps.modal_title || props.column.label)

const displayedText = computed(() => {
    if (isEmpty.value) {
        return props.componentProps.empty_text ?? '—'
    }
    if (!isTruncated.value || expanded.value) {
        return rawText.value
    }
    return `${rawText.value.slice(0, maxLength.value)}…`
})

const tooltipText = computed(() => {
    if (isEmpty.value || props.componentProps.show_tooltip === false) {
        return undefined
    }
    return isTruncated.value ? rawText.value : undefined
})

const checkIcon = computed(() => resolveIcon('check', env.icons))
const copyIcon = computed(() => resolveIcon('copy', env.icons))
const infoIcon = computed(() => resolveIcon('info', env.icons))
const closeIcon = computed(() => resolveIcon('x', env.icons))

function onInfoClick(): void {
    if (fullTextDisplay.value === 'popover') {
        isPopoverOpen.value = !isPopoverOpen.value
        return
    }
    if (fullTextDisplay.value === 'modal') {
        isModalOpen.value = true
        return
    }
    isHoverOpen.value = !isHoverOpen.value
}

function onInfoHoverEnter(): void {
    if (fullTextDisplay.value === 'hover') {
        isHoverOpen.value = true
    }
}

function onInfoHoverLeave(): void {
    if (fullTextDisplay.value === 'hover') {
        isHoverOpen.value = false
    }
}

function onInfoKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        event.stopPropagation()
        closeAllOverlays()
    }
}

async function copyText(): Promise<void> {
    if (rawText.value === '' || typeof navigator === 'undefined' || !navigator.clipboard) {
        return
    }
    try {
        await navigator.clipboard.writeText(rawText.value)
        copied.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copied.value = false
            copyTimer = undefined
        }, 1500)
    } catch {
        // Ignore clipboard denial errors gracefully.
    }
}
</script>

<template>
    <span
        class="inline-flex max-w-full flex-wrap items-center gap-1.5"
        :class="[
            componentProps.monospace ? 'font-mono text-xs' : '',
            isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
        ]"
    >
        <span :title="tooltipText" class="break-words">{{ displayedText }}</span>

        <span
            v-if="isTruncated && infoButtonEnabled"
            ref="truncatedRootEl"
            data-tabula-truncated-root
            class="relative inline-flex items-center"
        >
            <button
                type="button"
                data-tabula-stop-row-click
                data-tabula-truncated-info
                aria-label="Show full text"
                :aria-describedby="fullTextDisplay === 'hover' && isHoverOpen ? tooltipId : undefined"
                :aria-haspopup="fullTextDisplay !== 'hover' ? 'dialog' : undefined"
                :aria-expanded="
                    fullTextDisplay === 'popover'
                        ? isPopoverOpen
                        : fullTextDisplay === 'modal'
                          ? isModalOpen
                          : undefined
                "
                class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full border border-tabula-border bg-tabula-surface-subtle text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                @click.stop="onInfoClick"
                @mouseenter="onInfoHoverEnter"
                @mouseleave="onInfoHoverLeave"
                @focus="onInfoHoverEnter"
                @blur="onInfoHoverLeave"
                @keydown="onInfoKeydown"
            >
                <component :is="infoIcon" class="h-3.5 w-3.5" />
            </button>

            <div
                v-if="fullTextDisplay === 'hover' && isHoverOpen"
                :id="tooltipId"
                role="tooltip"
                data-tabula-truncated-tooltip
                data-tabula-stop-row-click
                class="absolute bottom-full start-0 z-40 mb-1.5 w-72 max-w-[80vw] rounded-md border border-tabula-border bg-tabula-surface p-2.5 text-start text-xs text-tabula-text shadow-lg whitespace-pre-wrap break-words"
                @mouseenter="onInfoHoverEnter"
                @mouseleave="onInfoHoverLeave"
            >
                {{ rawText }}
            </div>

            <div
                v-if="fullTextDisplay === 'popover' && isPopoverOpen"
                data-tabula-truncated-popover
                data-tabula-stop-row-click
                role="dialog"
                :aria-label="modalTitle"
                class="absolute start-0 top-full z-40 mt-1.5 w-80 max-w-[85vw] rounded-tabula border border-tabula-border bg-tabula-surface p-3 text-start text-xs text-tabula-text shadow-xl"
                @click.stop
            >
                <div class="mb-2 flex items-center justify-between gap-2 border-b border-tabula-border pb-1.5">
                    <span class="font-semibold text-tabula-text">{{ modalTitle }}</span>
                    <div class="flex items-center gap-1">
                        <button
                            type="button"
                            data-tabula-stop-row-click
                            data-tabula-truncated-copy
                            :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click.stop="copyText"
                        >
                            <component
                                :is="checkIcon"
                                v-if="copied"
                                class="h-3 w-3 text-emerald-600 dark:text-emerald-400"
                            />
                            <component :is="copyIcon" v-else class="h-3 w-3" />
                            <span class="ms-1">{{ copied ? 'Copied' : 'Copy' }}</span>
                        </button>
                        <button
                            type="button"
                            data-tabula-stop-row-click
                            data-tabula-truncated-close
                            aria-label="Close"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click.stop="isPopoverOpen = false"
                        >
                            <component :is="closeIcon" class="h-3.5 w-3.5" />
                        </button>
                    </div>
                </div>
                <p class="max-h-60 overflow-y-auto whitespace-pre-wrap break-words text-tabula-text">
                    {{ rawText }}
                </p>
            </div>
        </span>

        <button
            v-if="componentProps.expandable && isTruncated"
            type="button"
            data-tabula-stop-row-click
            :aria-expanded="expanded"
            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded px-1.5 text-xs font-medium text-tabula-accent hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
            @click.stop="expanded = !expanded"
        >
            {{ expanded ? 'Show less' : 'Show more' }}
        </button>

        <button
            v-if="componentProps.copyable && !isEmpty"
            type="button"
            data-tabula-stop-row-click
            :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
            @click.stop="copyText"
        >
            <component
                :is="checkIcon"
                v-if="copied"
                class="h-3 w-3 text-emerald-600 dark:text-emerald-400"
            />
            <component :is="copyIcon" v-else class="h-3 w-3" />
        </button>

        <div
            v-if="fullTextDisplay === 'modal' && isModalOpen"
            data-tabula-stop-row-click
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
            @click.stop="isModalOpen = false"
        >
            <div
                ref="modalDialogEl"
                role="dialog"
                aria-modal="true"
                :aria-labelledby="modalTitleId"
                data-tabula-truncated-modal
                data-tabula-stop-row-click
                class="w-full max-w-lg rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
                @click.stop
            >
                <div class="flex items-start justify-between gap-3 border-b border-tabula-border pb-2.5">
                    <h3 :id="modalTitleId" class="text-sm font-semibold text-tabula-text">
                        {{ modalTitle }}
                    </h3>
                    <div class="flex items-center gap-1.5">
                        <button
                            type="button"
                            data-tabula-stop-row-click
                            data-tabula-truncated-copy
                            :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
                            class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border px-2 py-1 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click.stop="copyText"
                        >
                            <component
                                :is="checkIcon"
                                v-if="copied"
                                class="h-3.5 w-3.5 text-emerald-600 dark:text-emerald-400"
                            />
                            <component :is="copyIcon" v-else class="h-3.5 w-3.5" />
                            <span>{{ copied ? 'Copied' : 'Copy' }}</span>
                        </button>
                        <button
                            type="button"
                            data-tabula-stop-row-click
                            data-tabula-truncated-close
                            aria-label="Close"
                            class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click.stop="isModalOpen = false"
                        >
                            <component :is="closeIcon" class="h-4 w-4" />
                        </button>
                    </div>
                </div>
                <p class="mt-3 max-h-[60vh] overflow-y-auto whitespace-pre-wrap break-words text-sm text-tabula-text">
                    {{ rawText }}
                </p>
            </div>
        </div>
    </span>
</template>
