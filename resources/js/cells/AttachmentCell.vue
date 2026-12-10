<script setup lang="ts">
import { computed, shallowRef, useTemplateRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { CellComponentProps } from '../types/components'
import type { AttachmentCellSchemaProps } from '../types/schema'
import type { AttachmentCellValue, AttachmentItem } from '../types/wire'
import {
    buildAttachmentAcceptAttribute,
    coerceAttachmentCellValue,
    formatAttachmentAccessibleLabel,
    hasExternalFileDrag,
    resolveAttachmentIconName,
} from '../utils/attachments'
import { sanitizeSafeUrl } from '../utils/url'
import { useTabulaCellEnv } from './cellEnv'

const props = defineProps<
    CellComponentProps<
        AttachmentCellValue | unknown,
        Partial<AttachmentCellSchemaProps>
    >
>()

const cellEnv = useTabulaCellEnv()
const plugin = useTabulaContext()

const fileInputRef = useTemplateRef<HTMLInputElement>('fileInputEl')
const brokenThumbIds = shallowRef<ReadonlySet<string>>(new Set())
const isDragOver = shallowRef(false)

const cellId = computed(() => `${props.row._key}:${props.column.key}`)

const cellValue = computed<AttachmentCellValue | null>(() =>
    coerceAttachmentCellValue(props.value, props.componentProps),
)

const items = computed<readonly AttachmentItem[]>(() => cellValue.value?.items ?? [])
const totalCount = computed(() => cellValue.value?.count ?? items.value.length)

const maxInline = computed(() => Math.max(1, props.componentProps.max_inline_thumbnails ?? 3))
const visibleItems = computed(() => items.value.slice(0, maxInline.value))
const overflowCount = computed(() => Math.max(0, totalCount.value - visibleItems.value.length))
const showThumbnails = computed(() => props.componentProps.show_thumbnails !== false)

const isRowLocked = computed(() => cellEnv.isRowLockedByOther?.(props.row) === true)

const canUpload = computed(() => {
    if (isRowLocked.value || !cellEnv.uploadAttachments) {
        return false
    }
    if (cellValue.value !== null) {
        return cellValue.value.can_upload && props.componentProps.allow_upload !== false
    }
    return props.componentProps.allow_upload === true
})

const isUploading = computed(
    () =>
        props.isBusy ||
        cellEnv.uploadingAttachmentKeys?.value.has(cellId.value) === true,
)

const displayError = computed(
    () => cellEnv.attachmentErrors?.value[cellId.value] ?? props.error ?? null,
)

const emptyText = computed(
    () =>
        props.componentProps.empty_text ||
        translate(cellEnv.schema?.value, plugin.t, 'attachments.empty'),
)

const acceptAttribute = computed(() =>
    buildAttachmentAcceptAttribute(props.componentProps.accepted_mimes),
)

const plusIcon = computed(() => resolveIcon('plus', cellEnv.icons))
const lockIcon = computed(() => resolveIcon('lock', cellEnv.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', cellEnv.icons))

watch(
    () => [props.row._key, items.value.map((item) => `${item.id}:${item.thumbnail_url ?? ''}`).join('|')],
    () => {
        brokenThumbIds.value = new Set()
        isDragOver.value = false
    },
)

function resolveSafeThumbUrl(item: AttachmentItem): string {
    if (!showThumbnails.value || item.scan_status !== 'clean' || brokenThumbIds.value.has(item.id)) {
        return ''
    }
    return sanitizeSafeUrl(item.thumbnail_url)
}

function markThumbBroken(itemId: string): void {
    const next = new Set(brokenThumbIds.value)
    next.add(itemId)
    brokenThumbIds.value = next
}

function itemIcon(item: AttachmentItem) {
    return resolveIcon(resolveAttachmentIconName(item.preview_kind), cellEnv.icons)
}

function itemTitle(item: AttachmentItem): string {
    return formatAttachmentAccessibleLabel(item, cellEnv.schema?.value, plugin.t)
}

async function onOpenDrawer(index: number): Promise<void> {
    if (!cellEnv.openAttachmentDrawer) {
        return
    }
    await cellEnv.openAttachmentDrawer(props.row._key, props.column.key, index)
}

function triggerFilePicker(): void {
    if (!canUpload.value || isUploading.value) {
        return
    }
    fileInputRef.value?.click()
}

async function onFileInputChange(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement | null
    const files = input?.files
    if (!files || files.length === 0 || !cellEnv.uploadAttachments) {
        return
    }
    try {
        await cellEnv.uploadAttachments(props.row._key, props.column.key, files)
    } finally {
        if (input) {
            input.value = ''
        }
    }
}

function onCellDragEnter(event: DragEvent): void {
    if (!canUpload.value || !hasExternalFileDrag(event)) {
        return
    }
    event.preventDefault()
    event.stopPropagation()
    isDragOver.value = true
}

function onCellDragOver(event: DragEvent): void {
    if (!canUpload.value || !hasExternalFileDrag(event)) {
        return
    }
    event.preventDefault()
    event.stopPropagation()
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'copy'
    }
    isDragOver.value = true
}

function onCellDragLeave(event: DragEvent): void {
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

async function onCellDrop(event: DragEvent): Promise<void> {
    if (!canUpload.value || !hasExternalFileDrag(event)) {
        isDragOver.value = false
        return
    }
    event.preventDefault()
    event.stopPropagation()
    isDragOver.value = false
    const files = event.dataTransfer?.files
    if (!files || files.length === 0 || !cellEnv.uploadAttachments) {
        return
    }
    await cellEnv.uploadAttachments(props.row._key, props.column.key, files)
}
</script>

<template>
    <div
        data-tabula-attachment-cell
        :data-tabula-attachment-column="props.column.key"
        :data-tabula-attachment-drop-active="isDragOver ? 'true' : undefined"
        class="inline-flex max-w-full flex-col gap-1 rounded transition-colors"
        :class="[
            isDragOver
                ? [
                      'ring-2 ring-tabula-accent bg-tabula-accent/10 px-1.5 py-0.5',
                      cellEnv.ui?.value?.attachmentDropzone,
                  ]
                : '',
            cellEnv.ui?.value?.attachmentCell,
        ]"
        @dragenter="onCellDragEnter"
        @dragover="onCellDragOver"
        @dragleave="onCellDragLeave"
        @drop="onCellDrop"
    >
        <div class="flex flex-wrap items-center gap-1.5">
            <template v-if="visibleItems.length > 0">
                <button
                    v-for="(item, index) in visibleItems"
                    :key="item.id"
                    type="button"
                    data-tabula-stop-row-click
                    :data-tabula-attachment-item="item.id"
                    :data-tabula-attachment-scan-status="
                        item.scan_status !== 'clean' ? item.scan_status : undefined
                    "
                    :aria-label="itemTitle(item)"
                    :title="itemTitle(item)"
                    class="group relative inline-flex h-7 w-7 shrink-0 items-center justify-center overflow-hidden rounded border border-tabula-border bg-tabula-surface-subtle text-tabula-muted transition hover:border-tabula-accent hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-1"
                    :class="
                        item.scan_status === 'quarantined' || item.scan_status === 'failed'
                            ? 'border-red-300 bg-red-50 text-red-700 dark:border-red-800 dark:bg-red-950/40 dark:text-red-300'
                            : item.scan_status === 'pending'
                              ? 'border-amber-300 bg-amber-50 text-amber-700 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200'
                              : ''
                    "
                    @click.stop="onOpenDrawer(index)"
                >
                    <img
                        v-if="resolveSafeThumbUrl(item) !== ''"
                        :src="resolveSafeThumbUrl(item)"
                        :alt="item.name"
                        loading="lazy"
                        class="h-full w-full object-cover"
                        @error="markThumbBroken(item.id)"
                    />
                    <component
                        :is="itemIcon(item)"
                        v-else
                        class="h-3.5 w-3.5 shrink-0"
                    />
                    <span
                        v-if="item.scan_status !== 'clean'"
                        aria-hidden="true"
                        class="absolute bottom-0 end-0 inline-flex h-3.5 w-3.5 items-center justify-center rounded-tl bg-tabula-surface/95 text-[9px] shadow-xs"
                    >
                        <component
                            :is="item.scan_status === 'quarantined' || item.scan_status === 'failed' ? alertIcon : lockIcon"
                            class="h-2.5 w-2.5"
                            :class="
                                item.scan_status === 'quarantined' || item.scan_status === 'failed'
                                    ? 'text-red-600 dark:text-red-400'
                                    : 'text-amber-600 dark:text-amber-400'
                            "
                        />
                    </span>
                </button>

                <button
                    v-if="overflowCount > 0"
                    type="button"
                    data-tabula-stop-row-click
                    data-tabula-attachment-overflow
                    :aria-label="
                        translate(cellEnv.schema?.value, plugin.t, 'attachments.open_gallery', {
                            count: totalCount,
                        })
                    "
                    class="inline-flex h-7 items-center justify-center rounded border border-tabula-border bg-tabula-surface-subtle px-1.5 text-xs font-medium text-tabula-text transition hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click.stop="onOpenDrawer(maxInline)"
                >
                    +{{ overflowCount }}
                </button>
            </template>

            <span
                v-else
                data-tabula-attachment-empty
                class="text-xs text-tabula-muted"
            >
                {{ emptyText }}
            </span>

            <button
                v-if="canUpload"
                type="button"
                data-tabula-stop-row-click
                data-tabula-attachment-upload-btn
                :disabled="isUploading || isRowLocked"
                :aria-label="translate(cellEnv.schema?.value, plugin.t, 'attachments.upload_short')"
                :title="translate(cellEnv.schema?.value, plugin.t, 'attachments.upload')"
                class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded border border-dashed border-tabula-border bg-tabula-surface text-tabula-muted transition hover:border-tabula-accent hover:bg-tabula-accent/5 hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                @click.stop="triggerFilePicker"
            >
                <span
                    v-if="isUploading"
                    aria-hidden="true"
                    class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-current border-t-transparent motion-reduce:animate-none"
                />
                <component :is="plusIcon" v-else class="h-3.5 w-3.5" />
            </button>

            <input
                v-if="canUpload"
                ref="fileInputEl"
                type="file"
                data-tabula-stop-row-click
                data-tabula-attachment-file-input
                class="sr-only"
                tabindex="-1"
                aria-hidden="true"
                :disabled="isUploading || isRowLocked"
                :multiple="props.componentProps.multiple !== false"
                :accept="acceptAttribute"
                @click.stop
                @change="onFileInputChange"
            />
        </div>

        <p
            v-if="displayError"
            data-tabula-attachment-error
            role="alert"
            class="text-[11px] font-medium text-tabula-danger"
        >
            {{ displayError }}
        </p>
    </div>
</template>
