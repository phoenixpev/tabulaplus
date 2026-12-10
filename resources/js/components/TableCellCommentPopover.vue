<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { formatDate, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { CommentItem } from '../types/wire'
import {
    getAuthorInitials,
    parseCommentSegments,
    resolveCommentColumnLabel,
    sanitizeCommentAvatarUrl,
} from '../utils/commentMentions'
import TableMentionTextarea from './TableMentionTextarea.vue'

const POPOVER_WIDTH_PX = 340
const POPOVER_MAX_HEIGHT_PX = 420
const VIEWPORT_MARGIN_PX = 8

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const popoverRef = useTemplateRef<HTMLElement>('popoverEl')
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const checkCircleIcon = computed(() => resolveIcon('checkCircle', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))

const commentsApi = computed(() => props.table.comments)
const commentsConfig = computed(() => commentsApi.value.config.value)
const popover = computed(() => commentsApi.value.activePopover.value)
const schema = computed(() => props.table.schema.value)

const draftBody = shallowRef('')
const replyingToId = shallowRef<string | null>(null)
const replyDraft = shallowRef('')
const editingId = shallowRef<string | null>(null)
const editDraft = shallowRef('')
const confirmDeleteId = shallowRef<string | null>(null)
const liveAnnouncement = shallowRef('')

let previousActiveElement: HTMLElement | null = null
let focusSeq = 0
let disposed = false
let targetRevision = 0

function focusPopoverTarget(): void {
    const container = popoverRef.value
    if (!container) {
        return
    }
    if (commentsConfig.value?.can_create) {
        const composerInput = container.querySelector<HTMLElement>(
            '[data-tabula-comment-composer="popover"] [data-tabula-mention-input]:not([disabled])',
        )
        if (composerInput) {
            composerInput.focus()
            return
        }
    }
    const closeButton = container.querySelector<HTMLElement>(
        '[data-tabula-cell-popover-close]:not([disabled])',
    )
    if (closeButton) {
        closeButton.focus()
        return
    }
    container.focus()
}

function dismissPopover(shouldRestoreFocus: boolean): void {
    const restoreTarget = shouldRestoreFocus ? previousActiveElement : null
    previousActiveElement = null
    focusSeq++
    commentsApi.value.closeComments()
    if (restoreTarget && restoreTarget.isConnected && typeof restoreTarget.focus === 'function') {
        restoreTarget.focus()
    }
}

watch(
    () => (popover.value ? `${popover.value.rowKey}:${popover.value.columnKey}` : null),
    async (nextKey, prevKey) => {
        targetRevision++
        draftBody.value = ''
        replyingToId.value = null
        replyDraft.value = ''
        editingId.value = null
        editDraft.value = ''
        confirmDeleteId.value = null
        liveAnnouncement.value = ''

        const seq = ++focusSeq
        if (nextKey === null) {
            previousActiveElement = null
            return
        }

        if (typeof document !== 'undefined') {
            const active = document.activeElement
            if (active instanceof HTMLElement && active !== document.body) {
                if (prevKey === null || prevKey === undefined) {
                    previousActiveElement = active
                } else if (!popoverRef.value?.contains(active)) {
                    previousActiveElement = active
                }
            }
        }

        await nextTick()
        if (disposed || seq !== focusSeq || popover.value === null) {
            return
        }
        focusPopoverTarget()
    },
    { immediate: true, flush: 'sync' },
)

onScopeDispose(() => {
    disposed = true
    focusSeq++
    previousActiveElement = null
})

useOutsideDismiss(
    () => popover.value !== null,
    {
        immediate: true,
        isInside: (target) =>
            target instanceof Element &&
            (target.closest('[data-tabula-cell-comment-popover]') !== null ||
                target.closest('[data-tabula-cell-comment-indicator]') !== null),
        onDismiss: (reason, event) => {
            if (reason === 'escape') {
                if (event.defaultPrevented) {
                    return
                }
                event.preventDefault()
                dismissPopover(true)
                return
            }
            dismissPopover(false)
        },
    },
)

const columnLabel = computed<string>(() => {
    if (!popover.value) {
        return ''
    }
    return (
        resolveCommentColumnLabel(schema.value, popover.value.columnKey) ?? popover.value.columnKey
    )
})

const popoverStyle = computed<Record<string, string>>((): Record<string, string> => {
    const current = popover.value
    if (!current) {
        return {}
    }
    const vw = typeof window !== 'undefined' && window.innerWidth > 0 ? window.innerWidth : 1024
    const vh = typeof window !== 'undefined' && window.innerHeight > 0 ? window.innerHeight : 768
    const rect = current.anchorRect

    const preferredLeft =
        schema.value.dir === 'rtl' ? rect.left + rect.width - POPOVER_WIDTH_PX : rect.left
    const maxLeft = Math.max(VIEWPORT_MARGIN_PX, vw - POPOVER_WIDTH_PX - VIEWPORT_MARGIN_PX)
    const clampedLeft = Math.max(VIEWPORT_MARGIN_PX, Math.min(preferredLeft, maxLeft))

    const belowTop = rect.top + rect.height + 6
    const aboveTop = rect.top - POPOVER_MAX_HEIGHT_PX - 6
    const rawTop =
        belowTop + POPOVER_MAX_HEIGHT_PX <= vh - VIEWPORT_MARGIN_PX
            ? belowTop
            : aboveTop >= VIEWPORT_MARGIN_PX
              ? aboveTop
              : belowTop
    const maxTop = Math.max(VIEWPORT_MARGIN_PX, vh - POPOVER_MAX_HEIGHT_PX - VIEWPORT_MARGIN_PX)
    const clampedTop = Math.max(VIEWPORT_MARGIN_PX, Math.min(rawTop, maxTop))

    return {
        top: `${Math.round(clampedTop)}px`,
        left: `${Math.round(clampedLeft)}px`,
    }
})

function formatTimestamp(iso: string): string {
    return formatDate(
        iso,
        {
            format: 'relative',
            locale: schema.value.locale,
            timezone: schema.value.timezone,
        },
        plugin.formatters,
    )
}

function isSameTarget(rowKey: string, columnKey: string, rev: number): boolean {
    return (
        rev === targetRevision &&
        popover.value?.rowKey === rowKey &&
        popover.value?.columnKey === columnKey
    )
}

async function onCreateCellComment(payload: { body: string; mentionIds: string[] }): Promise<void> {
    const current = popover.value
    if (!current) {
        return
    }
    const { rowKey, columnKey } = current
    const rev = targetRevision
    const created = await commentsApi.value.createComment({
        rowKey,
        columnKey,
        body: payload.body,
        mentionIds: payload.mentionIds,
    })
    if (created !== null && isSameTarget(rowKey, columnKey, rev)) {
        draftBody.value = ''
        liveAnnouncement.value = translate(schema.value, plugin.t, 'comments.status_posted')
    }
}

async function onCreateReply(
    thread: CommentItem,
    payload: { body: string; mentionIds: string[] },
): Promise<void> {
    const current = popover.value
    if (!current) {
        return
    }
    const { rowKey, columnKey } = current
    const rev = targetRevision
    const created = await commentsApi.value.createComment({
        rowKey,
        columnKey,
        parentId: thread.id,
        body: payload.body,
        mentionIds: payload.mentionIds,
    })
    if (created !== null && isSameTarget(rowKey, columnKey, rev)) {
        replyingToId.value = null
        replyDraft.value = ''
        liveAnnouncement.value = translate(schema.value, plugin.t, 'comments.status_posted')
    }
}

async function onSaveEdit(
    comment: CommentItem,
    payload: { body: string; mentionIds: string[] },
): Promise<void> {
    const current = popover.value
    if (!current) {
        return
    }
    const { rowKey, columnKey } = current
    const rev = targetRevision
    const updated = await commentsApi.value.updateComment(
        rowKey,
        comment.id,
        payload.body,
        payload.mentionIds,
    )
    if (updated !== null && isSameTarget(rowKey, columnKey, rev)) {
        editingId.value = null
        editDraft.value = ''
        liveAnnouncement.value = translate(schema.value, plugin.t, 'comments.status_updated')
    }
}

async function onConfirmDelete(commentId: string): Promise<void> {
    const current = popover.value
    if (!current) {
        return
    }
    const { rowKey, columnKey } = current
    const rev = targetRevision
    const deleted = await commentsApi.value.deleteComment(rowKey, commentId)
    if (deleted && isSameTarget(rowKey, columnKey, rev)) {
        confirmDeleteId.value = null
        liveAnnouncement.value = translate(schema.value, plugin.t, 'comments.status_deleted')
    }
}

async function onToggleResolve(thread: CommentItem): Promise<void> {
    const current = popover.value
    if (!current) {
        return
    }
    const { rowKey, columnKey } = current
    const rev = targetRevision
    const updated = thread.is_resolved
        ? await commentsApi.value.reopenThread(rowKey, thread.id)
        : await commentsApi.value.resolveThread(rowKey, thread.id)
    if (updated !== null && isSameTarget(rowKey, columnKey, rev)) {
        liveAnnouncement.value = translate(
            schema.value,
            plugin.t,
            updated.is_resolved ? 'comments.status_resolved' : 'comments.status_reopened',
        )
    }
}
</script>

<template>
    <div
        v-if="popover !== null"
        ref="popoverEl"
        data-tabula-cell-comment-popover
        role="dialog"
        aria-modal="false"
        tabindex="-1"
        :aria-label="translate(schema, plugin.t, 'comments.cell_title', { column: columnLabel })"
        :style="popoverStyle"
        class="fixed z-50 flex max-h-[420px] w-[340px] max-w-[calc(100vw-16px)] flex-col rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl transition-opacity motion-reduce:transition-none"
        :class="props.ui?.commentsPopover"
        @click.stop
        @keydown.escape.prevent.stop="dismissPopover(true)"
    >
        <!-- Header -->
        <div class="flex items-center justify-between gap-2 border-b border-tabula-border px-3.5 py-2.5">
            <h4 class="truncate text-xs font-semibold text-tabula-text">
                {{ translate(schema, plugin.t, 'comments.cell_title', { column: columnLabel }) }}
            </h4>
            <div class="flex shrink-0 items-center gap-1.5">
                <button
                    type="button"
                    data-tabula-comments-view-all
                    class="text-[11px] font-medium text-tabula-accent hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="commentsApi.promotePopoverToDrawer(null)"
                >
                    {{ translate(schema, plugin.t, 'comments.view_all_row') }}
                </button>
                <button
                    type="button"
                    data-tabula-cell-popover-close
                    :aria-label="translate(schema, plugin.t, 'actions.close')"
                    class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="dismissPopover(true)"
                >
                    <component :is="closeIcon" class="h-3.5 w-3.5" />
                </button>
            </div>
        </div>

        <p class="sr-only" role="status" aria-live="polite" data-tabula-comments-live>
            {{ liveAnnouncement }}
        </p>

        <!-- Body -->
        <div class="flex-1 space-y-2.5 overflow-y-auto px-3.5 py-2.5">
            <div
                v-if="commentsApi.error.value !== null"
                role="alert"
                data-tabula-comments-error
                class="rounded border border-rose-300 bg-rose-50 px-2.5 py-1.5 text-[11px] text-rose-800 dark:border-rose-700 dark:bg-rose-950/50 dark:text-rose-200"
            >
                {{ commentsApi.error.value }}
            </div>

            <div v-if="commentsApi.isLoading.value" class="py-4 text-center text-xs text-tabula-muted">
                {{ translate(schema, plugin.t, 'comments.loading') }}
            </div>

            <div
                v-else-if="commentsApi.threads.value.length === 0"
                class="py-4 text-center text-xs text-tabula-muted"
            >
                {{ translate(schema, plugin.t, 'comments.empty') }}
            </div>

            <article
                v-for="thread in commentsApi.threads.value"
                v-else
                :key="thread.id"
                :data-tabula-comment-thread="thread.id"
                class="rounded-md border border-tabula-border p-2.5 text-start"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="flex min-w-0 items-center gap-1.5">
                        <img
                            v-if="sanitizeCommentAvatarUrl(thread.author.avatar_url) !== null"
                            :src="sanitizeCommentAvatarUrl(thread.author.avatar_url)!"
                            :alt="thread.author.label"
                            class="h-5 w-5 shrink-0 rounded-full object-cover"
                        />
                        <span
                            v-else
                            aria-hidden="true"
                            class="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-tabula-surface-subtle text-[9px] font-semibold text-tabula-muted"
                        >
                            {{ getAuthorInitials(thread.author.label) }}
                        </span>
                        <span class="truncate text-xs font-semibold text-tabula-text">
                            {{ thread.author.label }}
                        </span>
                        <time :datetime="thread.created_at" class="shrink-0 text-[10px] text-tabula-muted">
                            {{ formatTimestamp(thread.created_at) }}
                        </time>
                    </div>

                    <div class="flex shrink-0 items-center gap-1">
                        <button
                            v-if="commentsConfig?.allow_resolve && thread.can_resolve"
                            type="button"
                            :data-tabula-comment-resolve="!thread.is_resolved ? thread.id : undefined"
                            :data-tabula-comment-reopen="thread.is_resolved ? thread.id : undefined"
                            class="inline-flex min-h-6 items-center gap-1 rounded border border-tabula-border px-1.5 py-0.5 text-[10px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onToggleResolve(thread)"
                        >
                            <component :is="checkCircleIcon" class="h-3 w-3 shrink-0" />
                            <span>
                                {{
                                    translate(
                                        schema,
                                        plugin.t,
                                        thread.is_resolved ? 'comments.reopen' : 'comments.resolve',
                                    )
                                }}
                            </span>
                        </button>
                        <button
                            v-if="thread.can_edit"
                            type="button"
                            :data-tabula-comment-edit="thread.id"
                            :aria-label="translate(schema, plugin.t, 'comments.edit')"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="((editingId = thread.id), (editDraft = thread.body))"
                        >
                            <component :is="pencilIcon" class="h-3 w-3" />
                        </button>
                        <template v-if="thread.can_delete">
                            <template v-if="confirmDeleteId === thread.id">
                                <button
                                    type="button"
                                    :data-tabula-comment-delete-confirm="thread.id"
                                    class="inline-flex min-h-6 items-center rounded border border-tabula-danger bg-rose-50 px-1.5 py-0.5 text-[10px] font-medium text-tabula-danger dark:bg-rose-950/40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="onConfirmDelete(thread.id)"
                                >
                                    {{ translate(schema, plugin.t, 'actions.confirm') }}
                                </button>
                                <button
                                    type="button"
                                    :data-tabula-comment-delete-cancel="thread.id"
                                    class="inline-flex min-h-6 items-center rounded border border-tabula-border px-1.5 py-0.5 text-[10px] text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="confirmDeleteId = null"
                                >
                                    {{ translate(schema, plugin.t, 'comments.cancel') }}
                                </button>
                            </template>
                            <button
                                v-else
                                type="button"
                                :data-tabula-comment-delete="thread.id"
                                :aria-label="translate(schema, plugin.t, 'comments.delete')"
                                class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:text-tabula-danger focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="confirmDeleteId = thread.id"
                            >
                                <component :is="trashIcon" class="h-3 w-3" />
                            </button>
                        </template>
                    </div>
                </div>

                <div v-if="editingId === thread.id" class="mt-2">
                    <TableMentionTextarea
                        v-model="editDraft"
                        :schema="schema"
                        :row-key="popover.rowKey"
                        :mentions-enabled="Boolean(commentsConfig?.mentions_enabled)"
                        :max-length="commentsConfig?.max_body_length ?? 2000"
                        :max-mentions="commentsConfig?.max_mentions ?? 10"
                        :search-candidates="commentsApi.searchMentionCandidates"
                        :initial-mentions="thread.mentions"
                        :is-submitting="commentsApi.isSubmitting.value"
                        :submit-label="translate(schema, plugin.t, 'comments.save')"
                        :show-cancel="true"
                        :rows="2"
                        autofocus
                        @submit="onSaveEdit(thread, $event)"
                        @cancel="editingId = null"
                    />
                </div>
                <p
                    v-else
                    data-tabula-comment-body
                    class="mt-1.5 whitespace-pre-wrap break-words text-xs text-tabula-text"
                >
                    <template
                        v-for="(seg, idx) in parseCommentSegments(thread.body, thread.mentions)"
                        :key="idx"
                    >
                        <span
                            v-if="seg.type === 'mention'"
                            data-tabula-comment-mention
                            :title="seg.mention?.label"
                            class="inline-flex items-center rounded bg-tabula-accent/10 px-1 py-0.5 text-[11px] font-medium text-tabula-accent"
                        >{{ seg.text }}</span>
                        <template v-else>{{ seg.text }}</template>
                    </template>
                </p>

                <div
                    v-if="thread.replies.length > 0"
                    class="mt-2 space-y-1.5 border-s-2 border-tabula-border ps-2.5"
                >
                    <div
                        v-for="reply in thread.replies"
                        :key="reply.id"
                        :data-tabula-comment-reply-item="reply.id"
                        class="text-xs"
                    >
                        <span class="font-semibold text-tabula-text">{{ reply.author.label }}: </span>
                        <span class="whitespace-pre-wrap break-words text-tabula-text">
                            <template
                                v-for="(seg, idx) in parseCommentSegments(reply.body, reply.mentions)"
                                :key="idx"
                            >
                                <span
                                    v-if="seg.type === 'mention'"
                                    data-tabula-comment-mention
                                    :title="seg.mention?.label"
                                    class="inline-flex items-center rounded bg-tabula-accent/10 px-1 py-0.5 text-[11px] font-medium text-tabula-accent"
                                >{{ seg.text }}</span>
                                <template v-else>{{ seg.text }}</template>
                            </template>
                        </span>
                    </div>
                </div>

                <div v-if="commentsConfig?.allow_replies && commentsConfig.can_create" class="mt-1.5">
                    <button
                        v-if="replyingToId !== thread.id"
                        type="button"
                        :data-tabula-comment-reply="thread.id"
                        class="text-[11px] font-medium text-tabula-accent hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="((replyingToId = thread.id), (replyDraft = ''))"
                    >
                        {{ translate(schema, plugin.t, 'comments.reply') }}
                    </button>
                    <div v-else class="mt-1.5">
                        <TableMentionTextarea
                            v-model="replyDraft"
                            :schema="schema"
                            :row-key="popover.rowKey"
                            :mentions-enabled="Boolean(commentsConfig?.mentions_enabled)"
                            :max-length="commentsConfig?.max_body_length ?? 2000"
                            :max-mentions="commentsConfig?.max_mentions ?? 10"
                            :search-candidates="commentsApi.searchMentionCandidates"
                            :placeholder="translate(schema, plugin.t, 'comments.add_reply')"
                            :submit-label="translate(schema, plugin.t, 'comments.reply')"
                            :is-submitting="commentsApi.isSubmitting.value"
                            :show-cancel="true"
                            :rows="2"
                            autofocus
                            @submit="onCreateReply(thread, $event)"
                            @cancel="replyingToId = null"
                        />
                    </div>
                </div>
            </article>
        </div>

        <!-- Compact Composer -->
        <div
            v-if="commentsConfig?.can_create"
            class="border-t border-tabula-border bg-tabula-surface-subtle/40 px-3.5 py-2.5"
        >
            <TableMentionTextarea
                v-model="draftBody"
                :schema="schema"
                :row-key="popover.rowKey"
                :mentions-enabled="commentsConfig.mentions_enabled"
                :max-length="commentsConfig.max_body_length"
                :max-mentions="commentsConfig.max_mentions"
                :search-candidates="commentsApi.searchMentionCandidates"
                :is-submitting="commentsApi.isSubmitting.value"
                :rows="2"
                autofocus
                composer-attr="popover"
                @submit="onCreateCellComment"
            />
        </div>
    </div>
</template>
