<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    nextTick,
    onScopeDispose,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatDate, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AttachmentItem } from '../types/wire'
import {
    buildAttachmentAcceptAttribute,
    formatAttachmentAccessibleLabel,
    formatFileSize,
    hasExternalFileDrag,
    isActiveContentMime,
    resolveAttachmentIconName,
} from '../utils/attachments'
import { isAbortError } from '../utils/http'
import { sanitizeSafeUrl } from '../utils/url'

const MAX_TEXT_PREVIEW_CHARS = 200_000

const { table: tableState, ui } = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()

const dialogRef = useTemplateRef<HTMLElement>('dialogEl')
const fileInputRef = useTemplateRef<HTMLInputElement>('fileInputEl')
const deleteBtnRef = useTemplateRef<HTMLButtonElement>('deleteBtnEl')
const deleteConfirmBtnRef = useTemplateRef<HTMLButtonElement>('deleteConfirmBtnEl')
const deleteCancelBtnRef = useTemplateRef<HTMLButtonElement>('deleteCancelBtnEl')
const closeBtnRef = useTemplateRef<HTMLButtonElement>('closeBtnEl')

const drawer = computed(() => tableState.attachmentDrawer.value)
const isOpen = computed(() => drawer.value !== null)

const items = computed<readonly AttachmentItem[]>(() => drawer.value?.items ?? [])
const selectedIndex = computed(() => {
    const active = drawer.value
    if (!active || active.items.length === 0) {
        return 0
    }
    return Math.min(active.items.length - 1, Math.max(0, active.selectedIndex))
})
const currentItem = computed<AttachmentItem | null>(
    () => items.value[selectedIndex.value] ?? null,
)

const confirmDeleteId = shallowRef<string | null>(null)
const isDragOver = shallowRef(false)
const brokenFilmstripIds = shallowRef<ReadonlySet<string>>(new Set())
const mediaPreviewFailed = shallowRef(false)
const textContent = shallowRef<string | null>(null)
const isLoadingText = shallowRef(false)
const textPreviewError = shallowRef<string | null>(null)
const blockedServerBanner = shallowRef<{
    kind: 'quarantined' | 'pending' | 'failed'
    message: string
} | null>(null)

let textFetchController: AbortController | null = null
let textFetchSeq = 0

function abortTextFetch(): void {
    textFetchSeq++
    if (textFetchController !== null) {
        textFetchController.abort()
        textFetchController = null
    }
}

useDialogFocusTrap(isOpen, dialogRef, () => tableState.closeAttachmentDrawer())

const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const downloadIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const uploadIcon = computed(() => resolveIcon('upload', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const externalLinkIcon = computed(() => resolveIcon('externalLink', plugin.icons))
const paperclipIcon = computed(() => resolveIcon('paperclip', plugin.icons))

const safePreviewUrl = computed(() => sanitizeSafeUrl(currentItem.value?.preview_url))
const safeDownloadUrl = computed(() => sanitizeSafeUrl(currentItem.value?.download_url))
const acceptAttribute = computed(() =>
    buildAttachmentAcceptAttribute(drawer.value?.schemaProps.accepted_mimes),
)

const canPrev = computed(() => selectedIndex.value > 0)
const canNext = computed(
    () => items.value.length > 0 && selectedIndex.value < items.value.length - 1,
)

function filmstripLabel(item: AttachmentItem): string {
    return formatAttachmentAccessibleLabel(item, tableState.schema.value, plugin.t)
}

const liveAnnouncement = computed<string>(() => {
    const active = drawer.value
    if (!active) {
        return ''
    }
    if (active.deletingId !== null) {
        return translate(tableState.schema.value, plugin.t, 'attachments.deleting')
    }
    if (active.uploadProgress !== null) {
        return translate(tableState.schema.value, plugin.t, 'attachments.uploading')
    }
    if (active.isLoading && items.value.length === 0) {
        return translate(tableState.schema.value, plugin.t, 'attachments.loading')
    }
    const item = currentItem.value
    if (!item) {
        return translate(tableState.schema.value, plugin.t, 'attachments.empty')
    }
    return `${filmstripLabel(item)} (${selectedIndex.value + 1} / ${items.value.length})`
})

const previewMode = computed<
    | 'empty'
    | 'quarantined'
    | 'pending'
    | 'failed'
    | 'image'
    | 'pdf'
    | 'video'
    | 'audio'
    | 'text'
    | 'card'
>(() => {
    const item = currentItem.value
    if (!item) {
        return 'empty'
    }
    if (
        item.scan_status === 'quarantined' ||
        blockedServerBanner.value?.kind === 'quarantined'
    ) {
        return 'quarantined'
    }
    if (blockedServerBanner.value?.kind === 'pending') {
        return 'pending'
    }
    if (blockedServerBanner.value?.kind === 'failed') {
        return 'failed'
    }
    if (!item.can_preview) {
        if (item.scan_status === 'pending') {
            return 'pending'
        }
        if (item.scan_status === 'failed') {
            return 'failed'
        }
        return 'card'
    }
    if (safePreviewUrl.value === '') {
        return 'card'
    }
    if (item.preview_kind === 'text') {
        return 'text'
    }
    if (isActiveContentMime(item.mime_type)) {
        return 'card'
    }
    if (item.preview_kind === 'image') {
        return mediaPreviewFailed.value ? 'card' : 'image'
    }
    if (item.preview_kind === 'pdf') {
        return 'pdf'
    }
    if (item.preview_kind === 'video') {
        return mediaPreviewFailed.value ? 'card' : 'video'
    }
    if (item.preview_kind === 'audio') {
        return mediaPreviewFailed.value ? 'card' : 'audio'
    }
    return 'card'
})

async function loadTextPreview(url: string): Promise<void> {
    abortTextFetch()
    const seq = textFetchSeq
    const controller = new AbortController()
    textFetchController = controller

    isLoadingText.value = true
    textPreviewError.value = null
    textContent.value = null
    blockedServerBanner.value = null

    try {
        const response = await fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'text/plain, text/*, application/json, */*',
            },
            signal: controller.signal,
        })
        if (seq !== textFetchSeq) {
            return
        }
        if (response.status === 423) {
            let code = ''
            let serverMsg = ''
            try {
                const payload = (await response.json()) as {
                    code?: string
                    message?: string
                }
                code = payload.code ?? ''
                serverMsg = payload.message ?? ''
            } catch {
                // Ignore non-JSON 423 response.
            }
            if (seq !== textFetchSeq) {
                return
            }
            if (code === 'attachment_quarantined') {
                blockedServerBanner.value = {
                    kind: 'quarantined',
                    message:
                        serverMsg ||
                        translate(tableState.schema.value, plugin.t, 'attachments.quarantined'),
                }
            } else if (code === 'attachment_scan_failed') {
                blockedServerBanner.value = {
                    kind: 'failed',
                    message:
                        serverMsg ||
                        translate(tableState.schema.value, plugin.t, 'attachments.scan_failed'),
                }
            } else {
                blockedServerBanner.value = {
                    kind: 'pending',
                    message:
                        serverMsg ||
                        translate(tableState.schema.value, plugin.t, 'attachments.scan_pending'),
                }
            }
            return
        }
        if (!response.ok) {
            textPreviewError.value = translate(
                tableState.schema.value,
                plugin.t,
                'attachments.text_preview_error',
            )
            return
        }
        const rawText = await response.text()
        if (seq !== textFetchSeq) {
            return
        }
        textContent.value =
            rawText.length > MAX_TEXT_PREVIEW_CHARS
                ? `${rawText.slice(0, MAX_TEXT_PREVIEW_CHARS)}\n…`
                : rawText
    } catch (err) {
        if (isAbortError(err) || seq !== textFetchSeq) {
            return
        }
        textPreviewError.value = translate(
            tableState.schema.value,
            plugin.t,
            'attachments.text_preview_error',
        )
    } finally {
        if (seq === textFetchSeq) {
            isLoadingText.value = false
        }
        if (textFetchController === controller) {
            textFetchController = null
        }
    }
}

watch(
    () => [
        drawer.value?.rowKey ?? null,
        drawer.value?.columnKey ?? null,
        currentItem.value?.id ?? null,
        currentItem.value?.preview_kind ?? null,
        currentItem.value?.can_preview ?? false,
        currentItem.value?.scan_status ?? null,
        safePreviewUrl.value,
    ] as const,
    ([rowKey, _colKey, itemId, kind, canPreview, scanStatus, previewUrl]) => {
        const activeEl = typeof document !== 'undefined' ? document.activeElement : null
        const hadDeleteConfirmFocus =
            confirmDeleteId.value !== null &&
            activeEl !== null &&
            (activeEl === deleteConfirmBtnRef.value || activeEl === deleteCancelBtnRef.value)

        confirmDeleteId.value = null
        mediaPreviewFailed.value = false
        blockedServerBanner.value = null
        textContent.value = null
        textPreviewError.value = null
        isLoadingText.value = false
        abortTextFetch()

        if (hadDeleteConfirmFocus) {
            void nextTick(() => {
                restoreFocusAfterDeleteUi()
            })
        }

        if (
            rowKey !== null &&
            itemId !== null &&
            kind === 'text' &&
            canPreview &&
            scanStatus === 'clean' &&
            previewUrl !== ''
        ) {
            void loadTextPreview(previewUrl)
        }
    },
    { immediate: true },
)

watch(
    () => [drawer.value?.rowKey ?? null, drawer.value?.columnKey ?? null],
    () => {
        brokenFilmstripIds.value = new Set()
        isDragOver.value = false
    },
)

function isTypingElement(target: EventTarget | null): boolean {
    if (!(target instanceof Element)) {
        return false
    }
    const tag = target.tagName.toLowerCase()
    if (tag === 'input' || tag === 'textarea' || tag === 'select') {
        return true
    }
    return target instanceof HTMLElement && target.isContentEditable
}

function handleNavigationKeydown(event: KeyboardEvent): void {
    if (!isOpen.value || event.defaultPrevented) {
        return
    }
    if (event.key === 'Escape') {
        event.preventDefault()
        event.stopPropagation()
        tableState.closeAttachmentDrawer()
        return
    }
    if (isTypingElement(event.target)) {
        return
    }
    const isRtl = tableState.schema.value.dir === 'rtl'
    if (event.key === 'ArrowLeft') {
        event.preventDefault()
        if (tableState.navigateAttachment) {
            tableState.navigateAttachment(isRtl ? 'next' : 'prev')
        } else {
            const delta = isRtl ? 1 : -1
            tableState.selectAttachmentIndex?.(selectedIndex.value + delta)
        }
    } else if (event.key === 'ArrowRight') {
        event.preventDefault()
        if (tableState.navigateAttachment) {
            tableState.navigateAttachment(isRtl ? 'prev' : 'next')
        } else {
            const delta = isRtl ? -1 : 1
            tableState.selectAttachmentIndex?.(selectedIndex.value + delta)
        }
    }
}

let documentKeyListenerAttached = false
watch(
    isOpen,
    (open) => {
        if (typeof document === 'undefined') {
            return
        }
        if (open && !documentKeyListenerAttached) {
            document.addEventListener('keydown', handleNavigationKeydown)
            documentKeyListenerAttached = true
        } else if (!open && documentKeyListenerAttached) {
            document.removeEventListener('keydown', handleNavigationKeydown)
            documentKeyListenerAttached = false
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    abortTextFetch()
    if (typeof document !== 'undefined' && documentKeyListenerAttached) {
        document.removeEventListener('keydown', handleNavigationKeydown)
        documentKeyListenerAttached = false
    }
})

function selectItem(index: number): void {
    if (tableState.selectAttachmentIndex) {
        tableState.selectAttachmentIndex(index)
        return
    }
    const active = drawer.value
    if (active) {
        void tableState.openAttachmentDrawer(active.rowKey, active.columnKey, index)
    }
}

function navigate(direction: 'prev' | 'next'): void {
    if (tableState.navigateAttachment) {
        tableState.navigateAttachment(direction)
        return
    }
    const delta = direction === 'prev' ? -1 : 1
    selectItem(selectedIndex.value + delta)
}

function formatUploadedAt(uploadedAt: string | null): string {
    if (!uploadedAt) {
        return ''
    }
    return formatDate(
        uploadedAt,
        {
            locale: tableState.schema.value.locale,
            timezone: tableState.schema.value.timezone,
            format: 'datetime',
            emptyText: '',
        },
        plugin.formatters,
    )
}

function resolveFilmstripThumb(item: AttachmentItem): string {
    if (item.scan_status !== 'clean' || brokenFilmstripIds.value.has(item.id)) {
        return ''
    }
    return sanitizeSafeUrl(item.thumbnail_url)
}

function markFilmstripThumbBroken(id: string): void {
    const next = new Set(brokenFilmstripIds.value)
    next.add(id)
    brokenFilmstripIds.value = next
}

function iconForItem(item: AttachmentItem) {
    return resolveIcon(resolveAttachmentIconName(item.preview_kind), plugin.icons)
}

function triggerUploadPicker(): void {
    if (drawer.value?.uploadProgress !== null) {
        return
    }
    fileInputRef.value?.click()
}

async function onUploadInputChange(event: Event): Promise<void> {
    const active = drawer.value
    const input = event.target as HTMLInputElement | null
    const files = input?.files
    if (!active || !files || files.length === 0) {
        return
    }
    try {
        await tableState.uploadAttachments(active.rowKey, active.columnKey, files)
    } finally {
        if (input) {
            input.value = ''
        }
    }
}

function onDrawerDragEnter(event: DragEvent): void {
    if (!drawer.value?.canUpload || !hasExternalFileDrag(event)) {
        return
    }
    event.preventDefault()
    event.stopPropagation()
    isDragOver.value = true
}

function onDrawerDragOver(event: DragEvent): void {
    if (!drawer.value?.canUpload || !hasExternalFileDrag(event)) {
        return
    }
    event.preventDefault()
    event.stopPropagation()
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'copy'
    }
    isDragOver.value = true
}

function onDrawerDragLeave(event: DragEvent): void {
    if (!isDragOver.value) {
        return
    }
    const container = event.currentTarget
    const related = event.relatedTarget
    if (
        container instanceof Element &&
        related instanceof Node &&
        container.contains(related)
    ) {
        return
    }
    isDragOver.value = false
}

async function onDrawerDrop(event: DragEvent): Promise<void> {
    const active = drawer.value
    if (!active?.canUpload || !hasExternalFileDrag(event)) {
        isDragOver.value = false
        return
    }
    event.preventDefault()
    event.stopPropagation()
    isDragOver.value = false
    const files = event.dataTransfer?.files
    if (!files || files.length === 0) {
        return
    }
    await tableState.uploadAttachments(active.rowKey, active.columnKey, files)
}

function restoreFocusAfterDeleteUi(): void {
    if (!isOpen.value) {
        return
    }
    const deleteBtn = deleteBtnRef.value
    if (deleteBtn && !deleteBtn.disabled) {
        deleteBtn.focus()
        return
    }
    closeBtnRef.value?.focus()
}

async function enterDeleteConfirm(id: string): Promise<void> {
    confirmDeleteId.value = id
    await nextTick()
    if (!isOpen.value || confirmDeleteId.value !== id) {
        return
    }
    const target = deleteCancelBtnRef.value ?? deleteConfirmBtnRef.value
    if (target && !target.disabled) {
        target.focus()
    }
}

async function cancelDeleteConfirm(): Promise<void> {
    confirmDeleteId.value = null
    await nextTick()
    restoreFocusAfterDeleteUi()
}

async function confirmDeleteCurrent(): Promise<void> {
    const active = drawer.value
    const item = currentItem.value
    if (!active || !item) {
        return
    }
    try {
        await tableState.deleteAttachment(active.rowKey, active.columnKey, item.id)
    } finally {
        confirmDeleteId.value = null
        await nextTick()
        const current = drawer.value
        if (
            current &&
            current.rowKey === active.rowKey &&
            current.columnKey === active.columnKey
        ) {
            restoreFocusAfterDeleteUi()
        }
    }
}
</script>

<template>
    <div
        v-if="drawer !== null"
        data-tabula-attachment-drawer
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50"
        @click.self="tableState.closeAttachmentDrawer()"
        @keydown="handleNavigationKeydown"
    >
        <div
            ref="dialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-attachment-drawer-title"
            class="flex h-full w-full max-w-2xl flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[
                ui?.attachmentDrawer,
                ui?.modal,
                isDragOver ? 'ring-2 ring-inset ring-tabula-accent' : '',
            ]"
            @dragenter="onDrawerDragEnter"
            @dragover="onDrawerDragOver"
            @dragleave="onDrawerDragLeave"
            @drop="onDrawerDrop"
        >
            <div
                data-tabula-attachment-live-region
                class="sr-only"
                aria-live="polite"
                aria-atomic="true"
            >
                {{ liveAnnouncement }}
            </div>

            <!-- Header -->
            <div class="flex items-start justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2">
                        <component :is="paperclipIcon" class="h-4 w-4 shrink-0 text-tabula-muted" />
                        <h3
                            id="tabula-attachment-drawer-title"
                            class="truncate text-base font-semibold"
                        >
                            {{ currentItem?.name ?? drawer.columnLabel }}
                        </h3>
                        <span
                            v-if="items.length > 0"
                            data-tabula-attachment-counter
                            class="shrink-0 rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-xs font-medium text-tabula-muted"
                        >
                            {{ selectedIndex + 1 }} / {{ items.length }}
                        </span>
                    </div>
                    <p
                        v-if="currentItem"
                        data-tabula-attachment-meta
                        class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-tabula-muted"
                    >
                        <span>{{ drawer.columnLabel }}</span>
                        <span>·</span>
                        <span>{{ formatFileSize(currentItem.size_bytes) }}</span>
                        <span>·</span>
                        <span class="font-mono text-[11px]">{{ currentItem.mime_type }}</span>
                        <template v-if="formatUploadedAt(currentItem.uploaded_at)">
                            <span>·</span>
                            <span>{{ formatUploadedAt(currentItem.uploaded_at) }}</span>
                        </template>
                    </p>
                </div>

                <div class="flex shrink-0 items-center gap-1">
                    <button
                        v-if="items.length > 1"
                        type="button"
                        data-tabula-attachment-prev
                        :disabled="!canPrev"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'attachments.previous_file')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="navigate('prev')"
                    >
                        <component :is="prevIcon" class="h-4 w-4 rtl:rotate-180" />
                    </button>
                    <button
                        v-if="items.length > 1"
                        type="button"
                        data-tabula-attachment-next
                        :disabled="!canNext"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'attachments.next_file')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="navigate('next')"
                    >
                        <component :is="nextIcon" class="h-4 w-4 rtl:rotate-180" />
                    </button>

                    <a
                        v-if="
                            currentItem &&
                            currentItem.can_download &&
                            currentItem.scan_status === 'clean' &&
                            safeDownloadUrl !== ''
                        "
                        data-tabula-attachment-download
                        :href="safeDownloadUrl"
                        :download="currentItem.name"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'attachments.download')"
                        class="inline-flex min-h-8 items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface px-2.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        <component :is="downloadIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'attachments.download') }}</span>
                    </a>

                    <template v-if="currentItem && drawer.canDelete && currentItem.can_delete">
                        <div
                            v-if="confirmDeleteId === currentItem.id"
                            class="inline-flex items-center gap-1"
                        >
                            <button
                                ref="deleteConfirmBtnEl"
                                type="button"
                                data-tabula-attachment-delete-confirm
                                :disabled="drawer.deletingId === currentItem.id"
                                class="inline-flex min-h-8 items-center rounded bg-tabula-danger px-2.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-danger"
                                @click="confirmDeleteCurrent"
                            >
                                {{
                                    drawer.deletingId === currentItem.id
                                        ? translate(tableState.schema.value, plugin.t, 'attachments.deleting')
                                        : translate(tableState.schema.value, plugin.t, 'attachments.confirm_delete')
                                }}
                            </button>
                            <button
                                ref="deleteCancelBtnEl"
                                type="button"
                                data-tabula-attachment-delete-cancel
                                :disabled="drawer.deletingId === currentItem.id"
                                class="inline-flex min-h-8 items-center rounded border border-tabula-border bg-tabula-surface px-2 text-xs font-medium text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="cancelDeleteConfirm"
                            >
                                {{ translate(tableState.schema.value, plugin.t, 'attachments.cancel_delete') }}
                            </button>
                        </div>
                        <button
                            v-else
                            ref="deleteBtnEl"
                            type="button"
                            data-tabula-attachment-delete
                            :disabled="drawer.deletingId === currentItem.id"
                            :aria-label="translate(tableState.schema.value, plugin.t, 'attachments.delete')"
                            class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-danger hover:bg-red-50 dark:hover:bg-red-950/30 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="enterDeleteConfirm(currentItem.id)"
                        >
                            <component :is="trashIcon" class="h-3.5 w-3.5" />
                        </button>
                    </template>

                    <button
                        ref="closeBtnEl"
                        type="button"
                        data-tabula-attachment-close
                        :aria-label="translate(tableState.schema.value, plugin.t, 'attachments.close')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="tableState.closeAttachmentDrawer()"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <!-- Action errors & upload bar -->
            <div
                v-if="drawer.error || drawer.uploadError || drawer.deleteError"
                role="alert"
                data-tabula-attachment-drawer-error
                class="border-b border-red-200 bg-red-50 px-5 py-2.5 text-xs font-medium text-red-700 dark:border-red-900 dark:bg-red-950/40 dark:text-red-300"
            >
                {{ drawer.uploadError || drawer.deleteError || drawer.error }}
            </div>

            <!-- Main Stage -->
            <div class="relative flex flex-1 flex-col overflow-auto bg-tabula-surface-subtle/40 p-5">
                <div
                    v-if="drawer.isLoading && items.length === 0"
                    data-tabula-attachment-loading
                    class="flex flex-1 flex-col items-center justify-center gap-2 text-sm text-tabula-muted"
                >
                    <span
                        aria-hidden="true"
                        class="h-6 w-6 animate-spin rounded-full border-2 border-tabula-accent border-t-transparent motion-reduce:animate-none"
                    />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'attachments.loading') }}</span>
                </div>

                <div
                    v-else-if="previewMode === 'empty'"
                    data-tabula-attachment-drawer-empty
                    class="flex flex-1 flex-col items-center justify-center gap-3 rounded-lg border border-dashed border-tabula-border p-8 text-center"
                >
                    <component :is="paperclipIcon" class="h-8 w-8 text-tabula-muted" />
                    <p class="text-sm text-tabula-muted">
                        {{ translate(tableState.schema.value, plugin.t, 'attachments.empty') }}
                    </p>
                </div>

                <div
                    v-else-if="previewMode === 'quarantined'"
                    data-tabula-attachment-quarantined
                    role="alert"
                    class="flex flex-1 flex-col items-center justify-center gap-3 rounded-lg border border-red-300 bg-red-50/80 p-8 text-center text-red-800 dark:border-red-800 dark:bg-red-950/30 dark:text-red-200"
                >
                    <component :is="alertIcon" class="h-9 w-9 text-red-600 dark:text-red-400" />
                    <p class="max-w-md text-sm font-medium">
                        {{
                            blockedServerBanner?.message ||
                            translate(tableState.schema.value, plugin.t, 'attachments.quarantined')
                        }}
                    </p>
                </div>

                <div
                    v-else-if="previewMode === 'pending'"
                    data-tabula-attachment-scan-pending
                    role="status"
                    class="flex flex-1 flex-col items-center justify-center gap-3 rounded-lg border border-amber-300 bg-amber-50/80 p-8 text-center text-amber-900 dark:border-amber-700 dark:bg-amber-950/30 dark:text-amber-200"
                >
                    <component :is="lockIcon" class="h-9 w-9 text-amber-600 dark:text-amber-400" />
                    <p class="max-w-md text-sm font-medium">
                        {{
                            blockedServerBanner?.message ||
                            translate(tableState.schema.value, plugin.t, 'attachments.scan_pending')
                        }}
                    </p>
                </div>

                <div
                    v-else-if="previewMode === 'failed'"
                    data-tabula-attachment-scan-failed
                    role="alert"
                    class="flex flex-1 flex-col items-center justify-center gap-3 rounded-lg border border-red-300 bg-red-50/80 p-8 text-center text-red-800 dark:border-red-800 dark:bg-red-950/30 dark:text-red-200"
                >
                    <component :is="alertIcon" class="h-9 w-9 text-red-600 dark:text-red-400" />
                    <p class="max-w-md text-sm font-medium">
                        {{
                            blockedServerBanner?.message ||
                            translate(tableState.schema.value, plugin.t, 'attachments.scan_failed')
                        }}
                    </p>
                </div>

                <div
                    v-else-if="previewMode === 'image' && currentItem"
                    class="flex flex-1 items-center justify-center overflow-hidden rounded-lg border border-tabula-border bg-tabula-surface p-3"
                >
                    <img
                        data-tabula-attachment-preview-image
                        :src="safePreviewUrl"
                        :alt="currentItem.name"
                        class="max-h-[65vh] max-w-full rounded object-contain"
                        @error="mediaPreviewFailed = true"
                    />
                </div>

                <div
                    v-else-if="previewMode === 'pdf' && currentItem"
                    class="flex flex-1 flex-col gap-2 overflow-hidden rounded-lg border border-tabula-border bg-tabula-surface"
                >
                    <iframe
                        data-tabula-attachment-preview-pdf
                        :src="safePreviewUrl"
                        :title="currentItem.name"
                        class="min-h-[60vh] w-full flex-1 border-0"
                    />
                    <div class="flex items-center justify-end gap-2 border-t border-tabula-border px-3 py-2 text-xs">
                        <a
                            :href="safePreviewUrl"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1 font-medium text-tabula-accent hover:underline"
                        >
                            <component :is="externalLinkIcon" class="h-3.5 w-3.5" />
                            <span>{{ translate(tableState.schema.value, plugin.t, 'attachments.open_in_new_tab') }}</span>
                        </a>
                    </div>
                </div>

                <div
                    v-else-if="previewMode === 'video' && currentItem"
                    class="flex flex-1 items-center justify-center rounded-lg border border-tabula-border bg-slate-950 p-2"
                >
                    <video
                        data-tabula-attachment-preview-video
                        :src="safePreviewUrl"
                        controls
                        preload="metadata"
                        class="max-h-[65vh] max-w-full rounded"
                        @error="mediaPreviewFailed = true"
                    />
                </div>

                <div
                    v-else-if="previewMode === 'audio' && currentItem"
                    class="flex flex-1 flex-col items-center justify-center gap-4 rounded-lg border border-tabula-border bg-tabula-surface p-6"
                >
                    <component :is="iconForItem(currentItem)" class="h-10 w-10 text-tabula-muted" />
                    <p class="text-sm font-medium text-tabula-text">{{ currentItem.name }}</p>
                    <audio
                        data-tabula-attachment-preview-audio
                        :src="safePreviewUrl"
                        controls
                        preload="metadata"
                        class="w-full max-w-md"
                        @error="mediaPreviewFailed = true"
                    />
                </div>

                <div
                    v-else-if="previewMode === 'text'"
                    class="flex flex-1 flex-col overflow-hidden rounded-lg border border-tabula-border bg-tabula-surface"
                >
                    <div
                        v-if="isLoadingText"
                        class="flex flex-1 items-center justify-center p-6 text-xs text-tabula-muted"
                    >
                        {{ translate(tableState.schema.value, plugin.t, 'attachments.loading_text') }}
                    </div>
                    <div
                        v-else-if="textPreviewError"
                        role="alert"
                        class="flex flex-1 items-center justify-center p-6 text-xs font-medium text-tabula-danger"
                    >
                        {{ textPreviewError }}
                    </div>
                    <pre
                        v-else
                        data-tabula-attachment-text-preview
                        class="flex-1 overflow-auto p-4 font-mono text-xs leading-relaxed text-tabula-text whitespace-pre-wrap break-words"
                    >{{ textContent ?? '' }}</pre>
                </div>

                <div
                    v-else-if="currentItem"
                    data-tabula-attachment-preview-card
                    class="flex flex-1 flex-col items-center justify-center gap-3 rounded-lg border border-tabula-border bg-tabula-surface p-8 text-center"
                >
                    <div class="inline-flex h-14 w-14 items-center justify-center rounded-xl border border-tabula-border bg-tabula-surface-subtle text-tabula-muted">
                        <component :is="iconForItem(currentItem)" class="h-7 w-7" />
                    </div>
                    <div class="space-y-1">
                        <p class="text-sm font-semibold text-tabula-text">{{ currentItem.name }}</p>
                        <p class="text-xs text-tabula-muted">
                            {{ formatFileSize(currentItem.size_bytes) }} · {{ currentItem.mime_type }}
                        </p>
                        <p class="text-xs text-tabula-muted">
                            {{ translate(tableState.schema.value, plugin.t, 'attachments.no_preview') }}
                        </p>
                    </div>
                    <a
                        v-if="currentItem.can_download && safeDownloadUrl !== ''"
                        data-tabula-attachment-card-download
                        :href="safeDownloadUrl"
                        :download="currentItem.name"
                        class="mt-1 inline-flex items-center gap-1.5 rounded bg-tabula-accent px-3.5 py-2 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        <component :is="downloadIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'attachments.download') }}</span>
                    </a>
                </div>
            </div>

            <!-- Filmstrip + Upload footer -->
            <div class="space-y-3 border-t border-tabula-border bg-tabula-surface px-5 py-3">
                <ul
                    v-if="items.length > 0"
                    :aria-label="translate(tableState.schema.value, plugin.t, 'attachments.preview_title')"
                    class="m-0 flex list-none items-center gap-2 overflow-x-auto p-0 py-0.5"
                >
                    <li
                        v-for="(item, idx) in items"
                        :key="item.id"
                        class="flex shrink-0"
                    >
                        <button
                            type="button"
                            :data-tabula-attachment-thumb="item.id"
                            :aria-current="idx === selectedIndex ? 'true' : undefined"
                            :aria-label="filmstripLabel(item)"
                            :title="filmstripLabel(item)"
                            class="relative inline-flex h-11 w-11 shrink-0 items-center justify-center overflow-hidden rounded border text-tabula-muted transition focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            :class="
                                idx === selectedIndex
                                    ? 'border-tabula-accent ring-2 ring-tabula-accent/30'
                                    : 'border-tabula-border bg-tabula-surface-subtle hover:border-tabula-accent/60'
                            "
                            @click="selectItem(idx)"
                        >
                            <img
                                v-if="resolveFilmstripThumb(item) !== ''"
                                :src="resolveFilmstripThumb(item)"
                                :alt="item.name"
                                loading="lazy"
                                class="h-full w-full object-cover"
                                @error="markFilmstripThumbBroken(item.id)"
                            />
                            <component :is="iconForItem(item)" v-else class="h-4 w-4" />
                        </button>
                    </li>
                </ul>

                <div
                    v-if="drawer.canUpload"
                    data-tabula-attachment-upload-bar
                    class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-dashed px-3 py-2 text-xs transition-colors"
                    :class="
                        isDragOver
                            ? ['border-tabula-accent bg-tabula-accent/10', ui?.attachmentDropzone]
                            : 'border-tabula-border bg-tabula-surface-subtle/60'
                    "
                >
                    <div class="flex items-center gap-2 text-tabula-muted">
                        <component :is="uploadIcon" class="h-4 w-4 shrink-0" />
                        <span v-if="drawer.uploadProgress !== null">
                            {{ translate(tableState.schema.value, plugin.t, 'attachments.uploading') }}
                            ({{ drawer.uploadProgress }}%)
                        </span>
                        <span v-else>
                            {{ translate(tableState.schema.value, plugin.t, 'attachments.drop_hint') }}
                            <template v-if="drawer.schemaProps.accepted_label">
                                · {{ drawer.schemaProps.accepted_label }}
                            </template>
                        </span>
                    </div>

                    <button
                        type="button"
                        data-tabula-attachment-drawer-upload-btn
                        :disabled="drawer.uploadProgress !== null"
                        class="inline-flex items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text hover:border-tabula-accent hover:text-tabula-accent disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="triggerUploadPicker"
                    >
                        <component :is="uploadIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'attachments.upload') }}</span>
                    </button>

                    <input
                        ref="fileInputEl"
                        type="file"
                        data-tabula-attachment-drawer-file-input
                        class="sr-only"
                        tabindex="-1"
                        aria-hidden="true"
                        :disabled="drawer.uploadProgress !== null"
                        :multiple="drawer.schemaProps.multiple !== false"
                        :accept="acceptAttribute"
                        @change="onUploadInputChange"
                    />
                </div>
            </div>
        </div>
    </div>
</template>
