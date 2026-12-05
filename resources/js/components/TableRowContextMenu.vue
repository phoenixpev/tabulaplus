<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ActionSchema } from '../types/schema'
import type { TableRow } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    row: TableRow<TCells> | null
    x: number
    y: number
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const plugin = useTabulaContext()
const pinIcon = computed(() => resolveIcon('pin', plugin.icons))
const eyeIcon = computed(() => resolveIcon('eye', plugin.icons))

interface ContextActionEntry {
    action: ActionSchema
    label: string
    groupLabel?: string | undefined
}

const authorizedActions = computed<ContextActionEntry[]>(() => {
    const row = props.row
    if (!row) {
        return []
    }
    const allowed = row._actions
    const out: ContextActionEntry[] = []

    for (const item of props.table.schema.value.row_actions) {
        if (item.type === 'group') {
            for (const child of item.actions) {
                if (allowed === undefined || allowed.includes(child.key)) {
                    out.push({
                        action: child,
                        label: row._action_meta?.[child.key]?.label ?? child.label,
                        groupLabel: item.label,
                    })
                }
            }
            continue
        }
        if (allowed === undefined || allowed.includes(item.key)) {
            out.push({
                action: item,
                label: row._action_meta?.[item.key]?.label ?? item.label,
            })
        }
    }
    return out
})

const canOpenDetails = computed<boolean>(() => {
    if (!props.row || props.row._expandable === false) {
        return false
    }
    const schema = props.table.schema.value
    return schema.capabilities.row_expanding || schema.row_component !== null
})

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
    if (!row) {
        return
    }
    if (props.table.schema.value.row_component?.presentation === 'slide_over') {
        await props.table.openRowDrawer(row._key)
    } else {
        await props.table.toggleRowExpanded(row._key)
    }
}

function handlePin(position: 'top' | 'bottom' | false): void {
    const row = props.row
    emit('close')
    if (row) {
        props.table.pinRow(row._key, position)
    }
}

function onDocumentClick(event: MouseEvent): void {
    const target = event.target
    if (target instanceof Element && target.closest('[data-tabula-context-menu]')) {
        return
    }
    emit('close')
}

function onDocumentKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') {
        emit('close')
    }
}

watch(
    () => props.row !== null,
    (isOpen) => {
        if (typeof document === 'undefined') {
            return
        }
        if (isOpen) {
            document.addEventListener('click', onDocumentClick)
            document.addEventListener('keydown', onDocumentKeydown)
        } else {
            document.removeEventListener('click', onDocumentClick)
            document.removeEventListener('keydown', onDocumentKeydown)
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    if (typeof document !== 'undefined') {
        document.removeEventListener('click', onDocumentClick)
        document.removeEventListener('keydown', onDocumentKeydown)
    }
})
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
            v-for="entry in authorizedActions"
            :key="entry.action.key"
            type="button"
            role="menuitem"
            :data-tabula-context-item="entry.action.key"
            class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-start hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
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
