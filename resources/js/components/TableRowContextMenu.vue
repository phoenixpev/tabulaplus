<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ActionSchema } from '../types/schema'
import type { TableRow } from '../types/wire'
import {
    getVisibleRowActionEntries,
    isRowHistoryActionVisible,
    openRowDetail,
    resolveRowActionDisabledReason,
} from './rowHelpers'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    row: TableRow<TCells> | null
    x: number
    y: number
    columnKey?: string | null | undefined
    anchorEl?: HTMLElement | null | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const plugin = useTabulaContext()
const pinIcon = computed(() => resolveIcon('pin', plugin.icons))
const eyeIcon = computed(() => resolveIcon('eye', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const messageSquareIcon = computed(() => resolveIcon('messageSquare', plugin.icons))

const commentsConfig = computed(() =>
    props.table.schema.value.capabilities.comments && props.table.schema.value.comments?.enabled
        ? props.table.schema.value.comments
        : null,
)

const commentableColumnLabel = computed<string | null>(() => {
    const cfg = commentsConfig.value
    const colKey = props.columnKey
    if (!cfg || !cfg.allow_cell_comments || !colKey) {
        return null
    }
    if (!cfg.commentable_columns.includes(colKey)) {
        return null
    }
    return (
        props.table.schema.value.columns.find((col) => col.key === colKey)?.label ?? colKey
    )
})

const rowCommentTotal = computed<number>(() => props.row?._comments?.total ?? 0)
const rowCommentUnresolved = computed<number>(() => props.row?._comments?.unresolved ?? 0)

const authorizedActions = computed(() => {
    const row = props.row
    if (!row) {
        return []
    }
    return getVisibleRowActionEntries(props.table.schema.value.row_actions, row)
})

const canOpenDetails = computed<boolean>(() => {
    if (!props.row || props.row._expandable === false) {
        return false
    }
    const schema = props.table.schema.value
    return schema.capabilities.row_expanding || schema.row_component !== null
})

const canViewHistory = computed<boolean>(() =>
    Boolean(props.row) &&
    isRowHistoryActionVisible(
        props.table.schema.value,
        props.table.endpoints.value,
        'context_menu',
    ),
)

const canPinRows = computed<boolean>(
    () => props.table.schema.value.capabilities.row_pinning,
)

const isPinnedTop = computed<boolean>(() =>
    props.row ? props.table.rowPinning.value.top.includes(props.row._key) : false,
)

const isPinnedBottom = computed<boolean>(() =>
    props.row ? props.table.rowPinning.value.bottom.includes(props.row._key) : false,
)

async function handleAction(action: ActionSchema): Promise<void> {
    const row = props.row
    emit('close')
    if (row) {
        await props.table.triggerAction(action, 'row', row)
    }
}

async function handleOpenDetails(): Promise<void> {
    const row = props.row
    emit('close')
    if (row) {
        await openRowDetail(props.table, props.table.schema.value, row)
    }
}

function handleOpenHistory(): void {
    const row = props.row
    emit('close')
    if (row) {
        void props.table.changeHistory.openDrawer(row._key)
    }
}

function handlePin(position: 'top' | 'bottom' | false): void {
    const row = props.row
    emit('close')
    if (row) {
        props.table.pinRow(row._key, position)
    }
}

async function handleOpenRowComments(): Promise<void> {
    const row = props.row
    emit('close')
    if (row) {
        await props.table.comments?.openRowComments(row._key, null)
    }
}

async function handleOpenCellComment(): Promise<void> {
    const row = props.row
    const colKey = props.columnKey
    const anchor = props.anchorEl
    emit('close')
    if (!row || !colKey) {
        return
    }
    if (anchor) {
        await props.table.comments?.openCellPopover(row._key, colKey, anchor)
        return
    }
    await props.table.comments?.openRowComments(row._key, colKey)
}

useOutsideDismiss(
    () => props.row !== null,
    {
        immediate: true,
        isInside: (target) =>
            target instanceof Element && target.closest('[data-tabula-context-menu]') !== null,
        onDismiss: () => {
            emit('close')
        },
    },
)
</script>

<template>
    <div
        v-if="props.row !== null"
        data-tabula-context-menu
        role="menu"
        :aria-label="`Actions for row ${props.row._key}`"
        :style="{
            top: `${Math.max(8, props.y)}px`,
            left: `${Math.max(8, props.x)}px`,
        }"
        class="fixed z-50 min-w-48 rounded-tabula border border-tabula-border bg-tabula-surface py-1 text-start text-xs text-tabula-text shadow-xl"
        :class="props.ui?.contextMenu"
        @click.stop
        @keydown.escape.prevent.stop="emit('close')"
    >
        <button
            v-if="canOpenDetails"
            type="button"
            role="menuitem"
            data-tabula-context-item="details"
            class="flex w-full items-center gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
            @click="handleOpenDetails"
        >
            <component :is="eyeIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
            <span>Open details</span>
        </button>

        <button
            v-if="canViewHistory"
            type="button"
            role="menuitem"
            data-tabula-context-item="change_history"
            class="flex w-full items-center gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
            @click="handleOpenHistory"
        >
            <component :is="clockIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
            <span>{{ translate(props.table.schema.value, plugin.t, 'history.view_history') }}</span>
        </button>

        <button
            v-for="entry in authorizedActions"
            :key="entry.action.key"
            type="button"
            role="menuitem"
            :data-tabula-context-item="entry.action.key"
            :disabled="resolveRowActionDisabledReason(entry.action, props.row) !== null"
            :title="
                resolveRowActionDisabledReason(entry.action, props.row) ??
                (entry.action.icon_only ? entry.label : undefined)
            "
            class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
            :class="entry.action.variant === 'danger' ? 'text-tabula-danger' : 'text-tabula-text'"
            @click="handleAction(entry.action)"
        >
            <span class="flex items-center gap-2">
                <component
                    :is="resolveIcon(entry.action.icon, plugin.icons)"
                    v-if="entry.action.icon"
                    class="h-3.5 w-3.5 shrink-0"
                />
                <span>{{ entry.label }}</span>
            </span>
            <span v-if="entry.groupLabel" class="text-[10px] text-tabula-muted">
                {{ entry.groupLabel }}
            </span>
        </button>

        <template v-if="commentsConfig !== null">
            <div class="my-1 border-t border-tabula-border" />
            <button
                type="button"
                role="menuitem"
                data-tabula-context-item="comments"
                class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="handleOpenRowComments"
            >
                <span class="flex items-center gap-2">
                    <component :is="messageSquareIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'comments.context_row') }}</span>
                </span>
                <span
                    v-if="rowCommentTotal > 0"
                    class="rounded-full px-1.5 py-0.5 text-[10px] font-medium"
                    :class="
                        rowCommentUnresolved > 0
                            ? 'bg-amber-100 text-amber-800 dark:bg-amber-950/60 dark:text-amber-200'
                            : 'bg-tabula-surface-subtle text-tabula-muted'
                    "
                >
                    {{ rowCommentTotal }}
                </span>
            </button>
            <button
                v-if="commentableColumnLabel !== null"
                type="button"
                role="menuitem"
                data-tabula-context-item="cell-comment"
                class="flex w-full items-center gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="handleOpenCellComment"
            >
                <component :is="messageSquareIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
                <span>
                    {{
                        translate(props.table.schema.value, plugin.t, 'comments.context_cell', {
                            column: commentableColumnLabel,
                        })
                    }}
                </span>
            </button>
        </template>

        <template v-if="canPinRows">
            <div class="my-1 border-t border-tabula-border" />
            <button
                v-if="isPinnedTop || isPinnedBottom"
                type="button"
                role="menuitem"
                data-tabula-context-item="unpin"
                class="flex w-full items-center gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle"
                @click="handlePin(false)"
            >
                <component :is="pinIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'pin.unpin') }}</span>
            </button>
            <template v-else>
                <button
                    type="button"
                    role="menuitem"
                    data-tabula-context-item="pin-top"
                    class="flex w-full items-center gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle"
                    @click="handlePin('top')"
                >
                    <component :is="pinIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'pin.top') }}</span>
                </button>
                <button
                    type="button"
                    role="menuitem"
                    data-tabula-context-item="pin-bottom"
                    class="flex w-full items-center gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle"
                    @click="handlePin('bottom')"
                >
                    <component :is="pinIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'pin.bottom') }}</span>
                </button>
            </template>
        </template>
    </div>
</template>
