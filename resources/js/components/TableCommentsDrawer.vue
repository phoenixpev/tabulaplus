<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatDate, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    CommentsStatusFilter,
    DataTableUiClasses,
    UseServerTableReturn,
} from '../types/components'
import type { CommentItem, TableRow } from '../types/wire'
import {
    getAuthorInitials,
    parseCommentSegments,
    resolveCommentColumnLabel,
    sanitizeCommentAvatarUrl,
} from '../utils/commentMentions'
import { DRAWER_WIDTH_CLASSES } from '../utils/styles'
import TableMentionTextarea from './TableMentionTextarea.vue'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const messageSquareIcon = computed(() => resolveIcon('messageSquare', plugin.icons))
const checkCircleIcon = computed(() => resolveIcon('checkCircle', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))

const drawerRef = useTemplateRef<HTMLElement>('drawerEl')

const commentsApi = computed(() => props.table.comments)
const commentsConfig = computed(() => commentsApi.value.config.value)
const activeRowKey = computed(() => commentsApi.value.activeDrawerRowKey.value)
const isOpen = computed(() => activeRowKey.value !== null)
const schema = computed(() => props.table.schema.value)

const draftBody = shallowRef('')
const replyingToId = shallowRef<string | null>(null)
const replyDraft = shallowRef('')
const editingId = shallowRef<string | null>(null)
const editDraft = shallowRef('')
const confirmDeleteId = shallowRef<string | null>(null)
const collapsedReplyThreadIds = shallowRef<ReadonlySet<string>>(new Set())
const liveAnnouncement = shallowRef('')

let targetRevision = 0

watch(
    activeRowKey,
    () => {
        targetRevision++
        draftBody.value = ''
        replyingToId.value = null
        replyDraft.value = ''
        editingId.value = null
        editDraft.value = ''
        confirmDeleteId.value = null
        collapsedReplyThreadIds.value = new Set()
        liveAnnouncement.value = ''
    },
    { flush: 'sync' },
)

function closeDrawer(): void {
    commentsApi.value.closeComments()
}

useDialogFocusTrap(isOpen, drawerRef, closeDrawer)

const currentIndex = computed<number>(() => {
    if (!activeRowKey.value) {
        return -1
    }
    return props.table.rows.value.findIndex((row) => row._key === activeRowKey.value)
})

const canPrev = computed(() => currentIndex.value > 0)
const canNext = computed(
    () => currentIndex.value >= 0 && currentIndex.value < props.table.rows.value.length - 1,
)

const activeRow = computed<TableRow<TCells> | null>(() => {
    if (!activeRowKey.value) {
        return null
    }
    return props.table.rows.value.find((row) => row._key === activeRowKey.value) ?? null
})

const widthClass = computed<string>(() => {
    const width = commentsConfig.value?.drawer_width ?? 'lg'
    return DRAWER_WIDTH_CLASSES[width] ?? 'max-w-lg'
})

const activeColumnFilter = computed(() => commentsApi.value.activeColumnFilter.value)
const activeStatusFilter = computed(() => commentsApi.value.activeStatusFilter.value)

const activeColumnLabel = computed<string | null>(() =>
    resolveCommentColumnLabel(schema.value, activeColumnFilter.value),
)

const drawerTitle = computed<string>(() => {
    if (activeColumnLabel.value) {
        return translate(schema.value, plugin.t, 'comments.cell_title', {
            column: activeColumnLabel.value,
        })
    }
    return translate(schema.value, plugin.t, 'comments.title')
})

const composerTargetColumn = computed<string | null>(() => {
    const colFilter = activeColumnFilter.value
    if (!colFilter || colFilter === '__row__') {
        return null
    }
    return commentsConfig.value?.commentable_columns.includes(colFilter) ? colFilter : null
})

const statusTabs: ReadonlyArray<{ key: CommentsStatusFilter; labelKey: string }> = [
    { key: 'all', labelKey: 'comments.filter_all' },
    { key: 'unresolved', labelKey: 'comments.filter_unresolved' },
    { key: 'resolved', labelKey: 'comments.filter_resolved' },
]

function navigateRow(direction: 'prev' | 'next'): void {
    const idx = currentIndex.value
    if (idx < 0) {
        return
    }
    const target = props.table.rows.value[direction === 'prev' ? idx - 1 : idx + 1]
    if (!target) {
        return
    }
    void commentsApi.value.openRowComments(target._key, activeColumnFilter.value)
}

function formatCommentTimestamp(iso: string): string {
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

function formatAbsoluteTimestamp(iso: string): string {
    return formatDate(
        iso,
        {
            format: 'datetime',
            locale: schema.value.locale,
            timezone: schema.value.timezone,
        },
        plugin.formatters,
    )
}

function startReply(threadId: string): void {
    editingId.value = null
    confirmDeleteId.value = null
    replyingToId.value = replyingToId.value === threadId ? null : threadId
    replyDraft.value = ''
}

function startEdit(comment: CommentItem): void {
    replyingToId.value = null
    confirmDeleteId.value = null
    editingId.value = comment.id
    editDraft.value = comment.body
}

function toggleRepliesCollapsed(threadId: string): void {
    const next = new Set(collapsedReplyThreadIds.value)
    if (next.has(threadId)) {
        next.delete(threadId)
    } else {
        next.add(threadId)
    }
    collapsedReplyThreadIds.value = next
}

function isSameTarget(rowKey: string, rev: number): boolean {
    return rev === targetRevision && activeRowKey.value === rowKey
}

async function onCreateRootComment(payload: { body: string; mentionIds: string[] }): Promise<void> {
    const targetRowKey = activeRowKey.value
    if (!targetRowKey) {
        return
    }
    const rev = targetRevision
    const created = await commentsApi.value.createComment({
        rowKey: targetRowKey,
        columnKey: composerTargetColumn.value,
        body: payload.body,
        mentionIds: payload.mentionIds,
    })
    if (created !== null && isSameTarget(targetRowKey, rev)) {
        draftBody.value = ''
        if (activeStatusFilter.value === 'resolved') {
            await commentsApi.value.setStatusFilter('all')
        }
        if (isSameTarget(targetRowKey, rev)) {
            liveAnnouncement.value = translate(schema.value, plugin.t, 'comments.status_posted')
        }
    }
}

async function onCreateReply(
    thread: CommentItem,
    payload: { body: string; mentionIds: string[] },
): Promise<void> {
    const targetRowKey = activeRowKey.value
    if (!targetRowKey) {
        return
    }
    const rev = targetRevision
    const created = await commentsApi.value.createComment({
        rowKey: targetRowKey,
        columnKey: thread.column_key,
        parentId: thread.id,
        body: payload.body,
        mentionIds: payload.mentionIds,
    })
    if (created !== null && isSameTarget(targetRowKey, rev)) {
        replyingToId.value = null
        replyDraft.value = ''
        liveAnnouncement.value = translate(schema.value, plugin.t, 'comments.status_posted')
    }
}

async function onSaveEdit(
    comment: CommentItem,
    payload: { body: string; mentionIds: string[] },
): Promise<void> {
    const targetRowKey = activeRowKey.value
    if (!targetRowKey) {
        return
    }
    const rev = targetRevision
    const updated = await commentsApi.value.updateComment(
        targetRowKey,
        comment.id,
        payload.body,
        payload.mentionIds,
    )
    if (updated !== null && isSameTarget(targetRowKey, rev)) {
        editingId.value = null
        editDraft.value = ''
        liveAnnouncement.value = translate(schema.value, plugin.t, 'comments.status_updated')
    }
}

async function onConfirmDelete(commentId: string): Promise<void> {
    const targetRowKey = activeRowKey.value
    if (!targetRowKey) {
        return
    }
    const rev = targetRevision
    const deleted = await commentsApi.value.deleteComment(targetRowKey, commentId)
    if (deleted && isSameTarget(targetRowKey, rev)) {
        confirmDeleteId.value = null
        liveAnnouncement.value = translate(schema.value, plugin.t, 'comments.status_deleted')
    }
}

async function onToggleResolve(thread: CommentItem): Promise<void> {
    const targetRowKey = activeRowKey.value
    if (!targetRowKey) {
        return
    }
    const rev = targetRevision
    const updated = thread.is_resolved
        ? await commentsApi.value.reopenThread(targetRowKey, thread.id)
        : await commentsApi.value.resolveThread(targetRowKey, thread.id)
    if (updated !== null && isSameTarget(targetRowKey, rev)) {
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
        v-if="activeRowKey !== null"
        data-tabula-comments-drawer
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50 transition-opacity motion-reduce:transition-none"
        @click.self="closeDrawer"
        @keydown.escape.prevent.stop="closeDrawer"
    >
        <div
            ref="drawerEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-comments-drawer-title"
            class="flex h-full w-full flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl transition-transform motion-reduce:transition-none"
            :class="[widthClass, props.ui?.commentsDrawer ?? props.ui?.modal]"
        >
            <!-- Header -->
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex min-w-0 items-center gap-2">
                    <component :is="messageSquareIcon" class="h-4 w-4 shrink-0 text-tabula-accent" />
                    <div class="min-w-0">
                        <h3 id="tabula-comments-drawer-title" class="truncate text-base font-semibold">
                            {{ drawerTitle }}
                        </h3>
                        <p v-if="activeRow?._ref" class="truncate text-xs text-tabula-muted">
                            {{ activeRow._ref }}
                        </p>
                    </div>
                </div>

                <div class="flex shrink-0 items-center gap-1">
                    <button
                        type="button"
                        data-tabula-comments-drawer-prev
                        :disabled="!canPrev"
                        :aria-label="translate(schema, plugin.t, 'accessibility.previous_row')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="navigateRow('prev')"
                    >
                        <component :is="prevIcon" class="h-4 w-4 rtl:rotate-180" />
                    </button>
                    <button
                        type="button"
                        data-tabula-comments-drawer-next
                        :disabled="!canNext"
                        :aria-label="translate(schema, plugin.t, 'accessibility.next_row')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="navigateRow('next')"
                    >
                        <component :is="nextIcon" class="h-4 w-4 rtl:rotate-180" />
                    </button>
                    <button
                        type="button"
                        data-tabula-comments-drawer-close
                        :aria-label="translate(schema, plugin.t, 'accessibility.close_drawer')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="closeDrawer"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <!-- Filter Bar -->
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-tabula-border bg-tabula-surface-subtle/50 px-5 py-2.5">
                <div class="flex items-center gap-1" role="group" :aria-label="translate(schema, plugin.t, 'filters.label')">
                    <button
                        v-for="tab in statusTabs"
                        :key="tab.key"
                        type="button"
                        :data-tabula-comments-status="tab.key"
                        :aria-pressed="activeStatusFilter === tab.key ? 'true' : 'false'"
                        class="inline-flex min-h-7 items-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            activeStatusFilter === tab.key
                                ? 'bg-tabula-accent text-white'
                                : 'text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text'
                        "
                        @click="commentsApi.setStatusFilter(tab.key)"
                    >
                        {{ translate(schema, plugin.t, tab.labelKey) }}
                    </button>
                </div>

                <div v-if="commentsConfig?.allow_cell_comments || activeColumnFilter !== null" class="flex flex-wrap items-center gap-1">
                    <button
                        type="button"
                        data-tabula-comments-scope="all"
                        :aria-pressed="activeColumnFilter === null ? 'true' : 'false'"
                        class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            activeColumnFilter === null
                                ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                        "
                        @click="commentsApi.setColumnFilter(null)"
                    >
                        {{ translate(schema, plugin.t, 'comments.scope_all') }}
                    </button>
                    <button
                        type="button"
                        data-tabula-comments-scope="__row__"
                        :aria-pressed="activeColumnFilter === '__row__' ? 'true' : 'false'"
                        class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            activeColumnFilter === '__row__'
                                ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                        "
                        @click="commentsApi.setColumnFilter('__row__')"
                    >
                        {{ translate(schema, plugin.t, 'comments.scope_row') }}
                    </button>
                    <button
                        v-if="activeColumnLabel !== null"
                        type="button"
                        data-tabula-comments-scope-clear
                        class="inline-flex min-h-7 items-center gap-1 rounded-full border border-tabula-accent bg-tabula-accent/10 px-2.5 py-0.5 text-[11px] font-medium text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="commentsApi.setColumnFilter(null)"
                    >
                        <span>{{ translate(schema, plugin.t, 'comments.cell_badge', { column: activeColumnLabel }) }}</span>
                        <component :is="closeIcon" class="h-3 w-3" />
                    </button>
                </div>
            </div>

            <p class="sr-only" role="status" aria-live="polite" data-tabula-comments-live>
                {{ liveAnnouncement }}
            </p>

            <!-- Thread List -->
            <div class="flex-1 space-y-3 overflow-y-auto px-5 py-4">
                <div
                    v-if="commentsApi.error.value !== null"
                    role="alert"
                    data-tabula-comments-error
                    class="rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-700 dark:bg-rose-950/50 dark:text-rose-200"
                >
                    {{ commentsApi.error.value }}
                </div>

                <div
                    v-if="commentsApi.isLoading.value"
                    data-tabula-comments-loading
                    class="py-6 text-center text-xs text-tabula-muted"
                >
                    {{ translate(schema, plugin.t, 'comments.loading') }}
                </div>

                <div
                    v-else-if="commentsApi.threads.value.length === 0"
                    data-tabula-comments-empty
                    class="rounded-lg border border-dashed border-tabula-border px-4 py-8 text-center text-xs text-tabula-muted"
                >
                    {{ translate(schema, plugin.t, 'comments.empty') }}
                </div>

                <article
                    v-for="thread in commentsApi.threads.value"
                    v-else
                    :key="thread.id"
                    :data-tabula-comment-thread="thread.id"
                    class="rounded-lg border p-3.5 text-start"
                    :class="
                        thread.is_resolved
                            ? 'border-tabula-border bg-tabula-surface-subtle/40'
                            : 'border-tabula-border bg-tabula-surface'
                    "
                >
                    <!-- Thread Header -->
                    <div class="flex items-start justify-between gap-2">
                        <div class="flex min-w-0 items-center gap-2">
                            <img
                                v-if="sanitizeCommentAvatarUrl(thread.author.avatar_url) !== null"
                                :src="sanitizeCommentAvatarUrl(thread.author.avatar_url)!"
                                :alt="thread.author.label"
                                class="h-7 w-7 shrink-0 rounded-full object-cover"
                            />
                            <span
                                v-else
                                aria-hidden="true"
                                class="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-tabula-surface-subtle text-[11px] font-semibold text-tabula-muted"
                            >
                                {{ getAuthorInitials(thread.author.label) }}
                            </span>

                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="truncate text-xs font-semibold text-tabula-text">
                                        {{ thread.author.label }}
                                    </span>
                                    <span v-if="thread.author.handle" class="text-[11px] text-tabula-muted">
                                        @{{ thread.author.handle }}
                                    </span>
                                    <time
                                        :datetime="thread.created_at"
                                        :title="formatAbsoluteTimestamp(thread.created_at)"
                                        class="text-[11px] text-tabula-muted"
                                    >
                                        {{ formatCommentTimestamp(thread.created_at) }}
                                    </time>
                                    <span v-if="thread.edited_at" class="text-[11px] italic text-tabula-muted">
                                        ({{ translate(schema, plugin.t, 'comments.edited') }})
                                    </span>
                                </div>

                                <div class="mt-0.5 flex flex-wrap items-center gap-1.5">
                                    <button
                                        v-if="thread.column_key !== null"
                                        type="button"
                                        data-tabula-comment-cell-pill
                                        class="inline-flex items-center rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="commentsApi.setColumnFilter(thread.column_key)"
                                    >
                                        {{
                                            translate(schema, plugin.t, 'comments.cell_badge', {
                                                column:
                                                    resolveCommentColumnLabel(
                                                        schema,
                                                        thread.column_key,
                                                        thread.column_label,
                                                    ) ?? thread.column_key,
                                            })
                                        }}
                                    </button>
                                    <span
                                        v-if="thread.is_resolved"
                                        data-tabula-comment-resolved-badge
                                        class="inline-flex items-center gap-1 rounded-full border border-emerald-300 bg-emerald-50 px-2 py-0.5 text-[10px] font-medium text-emerald-800 dark:border-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-200"
                                    >
                                        <component :is="checkCircleIcon" class="h-3 w-3 shrink-0" />
                                        <span>
                                            {{
                                                thread.resolved_by
                                                    ? translate(schema, plugin.t, 'comments.resolved_by', {
                                                          name: thread.resolved_by.label,
                                                      })
                                                    : translate(schema, plugin.t, 'comments.resolved_badge')
                                            }}
                                        </span>
                                    </span>
                                </div>
                            </div>
                        </div>

                        <!-- Root Thread Actions -->
                        <div class="flex shrink-0 items-center gap-1">
                            <button
                                v-if="commentsConfig?.allow_resolve && thread.can_resolve"
                                type="button"
                                :data-tabula-comment-resolve="!thread.is_resolved ? thread.id : undefined"
                                :data-tabula-comment-reopen="thread.is_resolved ? thread.id : undefined"
                                class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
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
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="startEdit(thread)"
                            >
                                <component :is="pencilIcon" class="h-3.5 w-3.5" />
                            </button>
                            <template v-if="thread.can_delete">
                                <template v-if="confirmDeleteId === thread.id">
                                    <button
                                        type="button"
                                        :data-tabula-comment-delete-confirm="thread.id"
                                        class="inline-flex min-h-7 items-center rounded border border-tabula-danger bg-rose-50 px-2 py-0.5 text-[11px] font-medium text-tabula-danger dark:bg-rose-950/40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="onConfirmDelete(thread.id)"
                                    >
                                        {{ translate(schema, plugin.t, 'actions.confirm') }}
                                    </button>
                                    <button
                                        type="button"
                                        :data-tabula-comment-delete-cancel="thread.id"
                                        class="inline-flex min-h-7 items-center rounded border border-tabula-border px-2 py-0.5 text-[11px] text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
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
                                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:bg-rose-50 hover:text-tabula-danger dark:hover:bg-rose-950/40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="confirmDeleteId = thread.id"
                                >
                                    <component :is="trashIcon" class="h-3.5 w-3.5" />
                                </button>
                            </template>
                        </div>
                    </div>

                    <!-- Thread Body or Edit Composer -->
                    <div v-if="editingId === thread.id" class="mt-2.5">
                        <TableMentionTextarea
                            v-model="editDraft"
                            :schema="schema"
                            :row-key="activeRowKey"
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
                            composer-attr="edit"
                            @submit="onSaveEdit(thread, $event)"
                            @cancel="editingId = null"
                        />
                    </div>
                    <p
                        v-else
                        data-tabula-comment-body
                        class="mt-2 whitespace-pre-wrap break-words text-sm text-tabula-text"
                    >
                        <template
                            v-for="(seg, idx) in parseCommentSegments(thread.body, thread.mentions)"
                            :key="idx"
                        >
                            <span
                                v-if="seg.type === 'mention'"
                                data-tabula-comment-mention
                                :title="seg.mention?.label"
                                class="inline-flex items-center rounded bg-tabula-accent/10 px-1 py-0.5 text-xs font-medium text-tabula-accent"
                            >{{ seg.text }}</span>
                            <template v-else>{{ seg.text }}</template>
                        </template>
                    </p>

                    <!-- Reply Toggle + Collapsible Replies -->
                    <div
                        v-if="
                            thread.replies.length > 0 ||
                            (commentsConfig?.allow_replies && commentsConfig.can_create)
                        "
                        class="mt-2.5 flex items-center gap-3 text-xs"
                    >
                        <button
                            v-if="commentsConfig?.allow_replies && commentsConfig.can_create"
                            type="button"
                            :data-tabula-comment-reply="thread.id"
                            class="font-medium text-tabula-accent hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="startReply(thread.id)"
                        >
                            {{ translate(schema, plugin.t, 'comments.reply') }}
                        </button>
                        <button
                            v-if="thread.replies.length > 0"
                            type="button"
                            :data-tabula-comment-toggle-replies="thread.id"
                            class="text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="toggleRepliesCollapsed(thread.id)"
                        >
                            {{ thread.replies.length }}
                            {{ thread.replies.length === 1 ? 'reply' : 'replies' }}
                        </button>
                    </div>

                    <!-- Depth-1 Replies -->
                    <div
                        v-if="thread.replies.length > 0 && !collapsedReplyThreadIds.has(thread.id)"
                        class="mt-2.5 space-y-2.5 border-s-2 border-tabula-border ps-3"
                    >
                        <div
                            v-for="reply in thread.replies"
                            :key="reply.id"
                            :data-tabula-comment-reply-item="reply.id"
                            class="rounded-md bg-tabula-surface-subtle/60 p-2.5 text-start"
                        >
                            <div class="flex items-start justify-between gap-2">
                                <div class="flex min-w-0 items-center gap-1.5">
                                    <span class="truncate text-xs font-semibold text-tabula-text">
                                        {{ reply.author.label }}
                                    </span>
                                    <span v-if="reply.author.handle" class="text-[11px] text-tabula-muted">
                                        @{{ reply.author.handle }}
                                    </span>
                                    <time
                                        :datetime="reply.created_at"
                                        :title="formatAbsoluteTimestamp(reply.created_at)"
                                        class="text-[11px] text-tabula-muted"
                                    >
                                        {{ formatCommentTimestamp(reply.created_at) }}
                                    </time>
                                    <span v-if="reply.edited_at" class="text-[11px] italic text-tabula-muted">
                                        ({{ translate(schema, plugin.t, 'comments.edited') }})
                                    </span>
                                </div>

                                <div class="flex shrink-0 items-center gap-1">
                                    <button
                                        v-if="reply.can_edit"
                                        type="button"
                                        :data-tabula-comment-edit="reply.id"
                                        :aria-label="translate(schema, plugin.t, 'comments.edit')"
                                        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="startEdit(reply)"
                                    >
                                        <component :is="pencilIcon" class="h-3 w-3" />
                                    </button>
                                    <template v-if="reply.can_delete">
                                        <template v-if="confirmDeleteId === reply.id">
                                            <button
                                                type="button"
                                                :data-tabula-comment-delete-confirm="reply.id"
                                                class="inline-flex min-h-6 items-center rounded border border-tabula-danger bg-rose-50 px-1.5 py-0.5 text-[10px] font-medium text-tabula-danger dark:bg-rose-950/40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                @click="onConfirmDelete(reply.id)"
                                            >
                                                {{ translate(schema, plugin.t, 'actions.confirm') }}
                                            </button>
                                            <button
                                                type="button"
                                                :data-tabula-comment-delete-cancel="reply.id"
                                                class="inline-flex min-h-6 items-center rounded border border-tabula-border px-1.5 py-0.5 text-[10px] text-tabula-muted focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                                @click="confirmDeleteId = null"
                                            >
                                                {{ translate(schema, plugin.t, 'comments.cancel') }}
                                            </button>
                                        </template>
                                        <button
                                            v-else
                                            type="button"
                                            :data-tabula-comment-delete="reply.id"
                                            :aria-label="translate(schema, plugin.t, 'comments.delete')"
                                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border text-tabula-muted hover:text-tabula-danger focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                            @click="confirmDeleteId = reply.id"
                                        >
                                            <component :is="trashIcon" class="h-3 w-3" />
                                        </button>
                                    </template>
                                </div>
                            </div>

                            <div v-if="editingId === reply.id" class="mt-2">
                                <TableMentionTextarea
                                    v-model="editDraft"
                                    :schema="schema"
                                    :row-key="activeRowKey"
                                    :mentions-enabled="Boolean(commentsConfig?.mentions_enabled)"
                                    :max-length="commentsConfig?.max_body_length ?? 2000"
                                    :max-mentions="commentsConfig?.max_mentions ?? 10"
                                    :search-candidates="commentsApi.searchMentionCandidates"
                                    :initial-mentions="reply.mentions"
                                    :is-submitting="commentsApi.isSubmitting.value"
                                    :submit-label="translate(schema, plugin.t, 'comments.save')"
                                    :show-cancel="true"
                                    :rows="2"
                                    autofocus
                                    composer-attr="edit-reply"
                                    @submit="onSaveEdit(reply, $event)"
                                    @cancel="editingId = null"
                                />
                            </div>
                            <p
                                v-else
                                data-tabula-comment-body
                                class="mt-1 whitespace-pre-wrap break-words text-xs text-tabula-text"
                            >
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
                            </p>
                        </div>
                    </div>

                    <!-- Inline Reply Composer -->
                    <div v-if="replyingToId === thread.id" class="mt-2.5 border-s-2 border-tabula-accent ps-3">
                        <TableMentionTextarea
                            v-model="replyDraft"
                            :schema="schema"
                            :row-key="activeRowKey"
                            :mentions-enabled="Boolean(commentsConfig?.mentions_enabled)"
                            :max-length="commentsConfig?.max_body_length ?? 2000"
                            :max-mentions="commentsConfig?.max_mentions ?? 10"
                            :search-candidates="commentsApi.searchMentionCandidates"
                            :placeholder="translate(schema, plugin.t, 'comments.add_reply')"
                            :aria-label="translate(schema, plugin.t, 'comments.add_reply')"
                            :submit-label="translate(schema, plugin.t, 'comments.reply')"
                            :is-submitting="commentsApi.isSubmitting.value"
                            :show-cancel="true"
                            :rows="2"
                            autofocus
                            composer-attr="reply"
                            @submit="onCreateReply(thread, $event)"
                            @cancel="replyingToId = null"
                        />
                    </div>
                </article>

                <div v-if="commentsApi.hasMore.value" class="pt-1 text-center">
                    <button
                        type="button"
                        data-tabula-comments-load-more
                        :disabled="commentsApi.isLoadingMore.value"
                        class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="commentsApi.loadMore()"
                    >
                        {{ translate(schema, plugin.t, 'comments.load_more') }}
                    </button>
                </div>
            </div>

            <!-- Bottom Composer -->
            <div
                v-if="commentsConfig?.can_create"
                class="border-t border-tabula-border bg-tabula-surface-subtle/40 px-5 py-3.5"
            >
                <p v-if="composerTargetColumn !== null" class="mb-1.5 text-[11px] font-medium text-tabula-muted">
                    {{
                        translate(schema, plugin.t, 'comments.cell_title', {
                            column: resolveCommentColumnLabel(schema, composerTargetColumn) ?? composerTargetColumn,
                        })
                    }}
                </p>
                <TableMentionTextarea
                    v-model="draftBody"
                    :schema="schema"
                    :row-key="activeRowKey"
                    :mentions-enabled="commentsConfig.mentions_enabled"
                    :max-length="commentsConfig.max_body_length"
                    :max-mentions="commentsConfig.max_mentions"
                    :search-candidates="commentsApi.searchMentionCandidates"
                    :is-submitting="commentsApi.isSubmitting.value"
                    composer-attr="root"
                    @submit="onCreateRootComment"
                />
            </div>
        </div>
    </div>
</template>
