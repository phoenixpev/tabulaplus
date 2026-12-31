<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, ref, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { resolveHttpErrorMessage, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { SavedViewSchema } from '../types/wire'
import { copyTextToClipboard } from '../utils/clipboard'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'open-schedule': [viewId: string]
    'open-alerts': [viewId: string]
    'open-ai-saved-view': []
    'open-frozen-snapshots': []
}>()

const plugin = useTabulaContext()

const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const copyIcon = computed(() => resolveIcon('copy', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const bellIcon = computed(() => resolveIcon('bell', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const archiveIcon = computed(() => resolveIcon('archive', plugin.icons))

const isModalOpen = shallowRef(false)
const editingViewId = shallowRef<string | null>(null)
const formName = ref('')
const formGroup = ref('')
const formIsDefault = ref(false)
const formIsShared = ref(false)
const formIsLocked = ref(false)
const formError = shallowRef<string | null>(null)
const barError = shallowRef<string | null>(null)

const snapshotStatus = shallowRef<'idle' | 'copying' | 'copied' | 'error'>('idle')
const snapshotUrl = shallowRef<string | null>(null)
let snapshotResetTimer: ReturnType<typeof setTimeout> | undefined

const viewModalRef = useTemplateRef<HTMLElement>('viewModalEl')

useDialogFocusTrap(
    isModalOpen,
    viewModalRef,
    () => closeViewModal(),
)

const isArchiveMode = computed<boolean>(
    () => tableState.frozenSnapshots?.isArchiveMode.value === true,
)

const visibleBarError = computed<string | null>(() => {
    if (isModalOpen.value || isArchiveMode.value) {
        return null
    }
    if (barError.value !== null && barError.value.trim() !== '') {
        return barError.value
    }
    if (snapshotStatus.value === 'error') {
        return translate(tableState.schema.value, plugin.t, 'errors.generic')
    }
    return null
})

watch(
    () => tableState.viewError.value,
    (nextError) => {
        if (isModalOpen.value) {
            return
        }
        barError.value = nextError
    },
    { immediate: true, flush: 'sync' },
)

watch(isModalOpen, (open) => {
    tableState.registerActiveOverlay('views-modal', open)
})

watch(
    isArchiveMode,
    (active) => {
        if (active) {
            if (isModalOpen.value) {
                closeViewModal()
            }
            clearBarError()
        }
    },
    { flush: 'sync' },
)

onScopeDispose(() => {
    tableState.registerActiveOverlay('views-modal', false)
    clearSnapshotResetTimer()
})

const showViewsBar = computed(() => {
    const caps = tableState.schema.value.capabilities
    return (
        caps.saved_views ||
        caps.shareable_snapshots ||
        caps.frozen_snapshots === true ||
        tableState.views.value.length > 0 ||
        Boolean(tableState.ai?.canSavedViews.value)
    )
})

const presetViews = computed(() =>
    tableState.views.value.filter((view) => view.is_preset),
)

const savedViews = computed(() =>
    tableState.views.value.filter((view) => !view.is_preset),
)

function clearSnapshotResetTimer(): void {
    if (snapshotResetTimer !== undefined) {
        clearTimeout(snapshotResetTimer)
        snapshotResetTimer = undefined
    }
}

function clearBarError(): void {
    barError.value = null
    if (snapshotStatus.value === 'error') {
        snapshotStatus.value = 'idle'
    }
}

function prepareToolbarMutation(): void {
    clearBarError()
    clearSnapshotResetTimer()
    if (snapshotStatus.value === 'copied') {
        snapshotStatus.value = 'idle'
    }
}

function onApplyView(viewId: string | null): void {
    clearBarError()
    tableState.applyView(viewId)
}

function openCreateModal(): void {
    if (isArchiveMode.value) {
        return
    }
    clearBarError()
    editingViewId.value = null
    formName.value = ''
    formGroup.value = ''
    formIsDefault.value = false
    formIsShared.value = false
    formIsLocked.value = false
    formError.value = null
    isModalOpen.value = true
}

function openEditModal(view: SavedViewSchema): void {
    if (isArchiveMode.value || !view.can_edit || view.is_preset) {
        return
    }
    clearBarError()
    editingViewId.value = view.id
    formName.value = view.name
    formGroup.value = view.group ?? ''
    formIsDefault.value = view.is_default
    formIsShared.value = view.is_shared
    formIsLocked.value = view.is_locked
    formError.value = null
    isModalOpen.value = true
}

function closeViewModal(): void {
    isModalOpen.value = false
    editingViewId.value = null
    formError.value = null
}

async function submitViewModal(): Promise<void> {
    if (isArchiveMode.value) {
        return
    }
    const trimmedName = formName.value.trim()
    if (trimmedName === '') {
        formError.value = 'Please enter a view name.'
        return
    }

    formError.value = null
    const trimmedGroup = formGroup.value.trim()
    const payload = {
        name: trimmedName,
        group: trimmedGroup !== '' ? trimmedGroup : null,
        is_default: formIsDefault.value,
        ...(tableState.schema.value.capabilities.shared_views
            ? {
                  is_shared: formIsShared.value,
                  is_locked: formIsShared.value && formIsLocked.value,
              }
            : {}),
    }

    const result =
        editingViewId.value !== null
            ? await tableState.updateView(editingViewId.value, payload)
            : await tableState.saveView(payload)

    if (result !== null) {
        closeViewModal()
    } else if (tableState.viewError.value) {
        formError.value = tableState.viewError.value
    }
}

async function onDuplicateView(view: SavedViewSchema): Promise<void> {
    if (isArchiveMode.value) {
        return
    }
    prepareToolbarMutation()
    try {
        const result = await tableState.duplicateView(view.id)
        if (result === null && tableState.viewError.value) {
            barError.value = tableState.viewError.value
        }
    } catch (err) {
        barError.value = resolveHttpErrorMessage(
            err,
            tableState.schema.value,
            plugin.t,
            'errors.generic',
        )
    }
}

async function onDeleteView(view: SavedViewSchema): Promise<void> {
    if (isArchiveMode.value || !view.can_edit || view.is_preset) {
        return
    }
    prepareToolbarMutation()
    try {
        const deleted = await tableState.deleteView(view.id)
        if (!deleted && tableState.viewError.value) {
            barError.value = tableState.viewError.value
        }
    } catch (err) {
        barError.value = resolveHttpErrorMessage(
            err,
            tableState.schema.value,
            plugin.t,
            'errors.generic',
        )
    }
}

async function onCopySnapshot(): Promise<void> {
    if (isArchiveMode.value) {
        return
    }
    prepareToolbarMutation()
    snapshotStatus.value = 'copying'
    try {
        const res = await tableState.createShareableSnapshot()
        if (!res) {
            snapshotStatus.value = 'error'
            barError.value =
                tableState.viewError.value ??
                translate(tableState.schema.value, plugin.t, 'errors.generic')
            return
        }
        snapshotUrl.value = res.url
        await copyTextToClipboard(res.url)
        snapshotStatus.value = 'copied'

        snapshotResetTimer = setTimeout(() => {
            snapshotStatus.value = 'idle'
        }, 2500)
    } catch (err) {
        snapshotStatus.value = 'error'
        barError.value = resolveHttpErrorMessage(
            err,
            tableState.schema.value,
            plugin.t,
            'errors.generic',
        )
    }
}
</script>

<template>
    <div
        v-if="showViewsBar"
        data-tabula-views-bar
        class="flex flex-wrap items-center justify-between gap-2 border-b border-tabula-border bg-tabula-surface-subtle/50 px-4 py-2 sm:px-5"
    >
        <div class="flex flex-wrap items-center gap-1.5">
            <template v-if="!isArchiveMode">
                <span class="me-1 text-xs font-medium text-tabula-muted">
                    {{ translate(tableState.schema.value, plugin.t, 'views.label') }}:
                </span>

            <button
                type="button"
                data-tabula-view-reset
                :aria-pressed="tableState.activeViewId.value === null"
                class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    tableState.activeViewId.value === null
                        ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                        : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                "
                @click="onApplyView(null)"
            >
                Default
            </button>

            <div
                v-for="view in presetViews"
                :key="view.id"
                :data-tabula-view-item="view.id"
                class="inline-flex items-center rounded-md border text-xs transition-colors"
                :class="
                    tableState.activeViewId.value === view.id
                        ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                        : 'border-tabula-border bg-tabula-surface text-tabula-text'
                "
            >
                <button
                    type="button"
                    :data-tabula-view="view.id"
                    :aria-pressed="tableState.activeViewId.value === view.id"
                    class="inline-flex min-h-8 items-center gap-1.5 px-2.5 py-1 font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onApplyView(view.id)"
                >
                    <span v-if="view.group" class="text-[10px] text-tabula-muted">{{ view.group }} /</span>
                    <span>{{ view.name }}</span>
                </button>
                <button
                    v-if="tableState.schema.value.capabilities.saved_views"
                    type="button"
                    :data-tabula-view-duplicate="view.id"
                    :title="translate(tableState.schema.value, plugin.t, 'views.duplicate')"
                    :aria-label="`${translate(tableState.schema.value, plugin.t, 'views.duplicate')} ${view.name}`"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center gap-1 border-s border-tabula-border px-2 text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDuplicateView(view)"
                >
                    <component :is="copyIcon" class="h-3.5 w-3.5" />
                    <span>Duplicate</span>
                </button>
                <button
                    v-if="tableState.schema.value.capabilities.scheduled_reports === true"
                    type="button"
                    :data-tabula-view-schedule="view.id"
                    :title="translate(tableState.schema.value, plugin.t, 'scheduled_reports.label')"
                    :aria-label="`${translate(tableState.schema.value, plugin.t, 'scheduled_reports.label')} ${view.name}`"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center border-s border-tabula-border text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-schedule', view.id)"
                >
                    <component :is="clockIcon" class="h-3.5 w-3.5" />
                </button>
                <button
                    v-if="tableState.schema.value.capabilities.table_alerts === true"
                    type="button"
                    :data-tabula-view-alert="view.id"
                    :title="translate(tableState.schema.value, plugin.t, 'alerts.label')"
                    :aria-label="`${translate(tableState.schema.value, plugin.t, 'alerts.label')} ${view.name}`"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center border-s border-tabula-border text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-alerts', view.id)"
                >
                    <component :is="bellIcon" class="h-3.5 w-3.5" />
                </button>
            </div>

            <div
                v-for="view in savedViews"
                :key="view.id"
                :data-tabula-view-item="view.id"
                class="inline-flex items-center rounded-md border text-xs transition-colors"
                :class="
                    tableState.activeViewId.value === view.id
                        ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                        : 'border-tabula-border bg-tabula-surface text-tabula-text'
                "
            >
                <button
                    type="button"
                    :data-tabula-view="view.id"
                    :aria-pressed="tableState.activeViewId.value === view.id"
                    class="inline-flex min-h-8 items-center gap-1.5 px-2.5 py-1 font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onApplyView(view.id)"
                >
                    <component
                        :is="lockIcon"
                        v-if="view.is_locked"
                        data-tabula-view-locked
                        class="h-3 w-3 shrink-0 text-tabula-muted"
                        :aria-label="translate(tableState.schema.value, plugin.t, 'views.locked')"
                    />
                    <span v-if="view.group" class="text-[10px] text-tabula-muted">{{ view.group }} /</span>
                    <span>{{ view.name }}</span>
                    <span
                        v-if="view.is_shared"
                        class="rounded bg-tabula-surface-subtle px-1 py-0.5 text-[10px] text-tabula-muted"
                    >
                        Team
                    </span>
                </button>

                <button
                    v-if="tableState.schema.value.capabilities.saved_views"
                    type="button"
                    :data-tabula-view-duplicate="view.id"
                    :title="translate(tableState.schema.value, plugin.t, 'views.duplicate')"
                    :aria-label="`${translate(tableState.schema.value, plugin.t, 'views.duplicate')} ${view.name}`"
                    class="inline-flex min-h-8 items-center gap-1 border-s border-tabula-border px-2 text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDuplicateView(view)"
                >
                    <component :is="copyIcon" class="h-3.5 w-3.5" />
                    <span>Duplicate</span>
                </button>

                <button
                    type="button"
                    :data-tabula-view-edit="view.id"
                    :disabled="!view.can_edit"
                    :title="translate(tableState.schema.value, plugin.t, 'views.update')"
                    :aria-label="`${translate(tableState.schema.value, plugin.t, 'views.update')} ${view.name}`"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center border-s border-tabula-border text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="openEditModal(view)"
                >
                    <component :is="pencilIcon" class="h-3.5 w-3.5" />
                </button>

                <button
                    v-if="tableState.schema.value.capabilities.scheduled_reports === true"
                    type="button"
                    :data-tabula-view-schedule="view.id"
                    :title="translate(tableState.schema.value, plugin.t, 'scheduled_reports.label')"
                    :aria-label="`${translate(tableState.schema.value, plugin.t, 'scheduled_reports.label')} ${view.name}`"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center border-s border-tabula-border text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-schedule', view.id)"
                >
                    <component :is="clockIcon" class="h-3.5 w-3.5" />
                </button>

                <button
                    v-if="tableState.schema.value.capabilities.table_alerts === true"
                    type="button"
                    :data-tabula-view-alert="view.id"
                    :title="translate(tableState.schema.value, plugin.t, 'alerts.label')"
                    :aria-label="`${translate(tableState.schema.value, plugin.t, 'alerts.label')} ${view.name}`"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center border-s border-tabula-border text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('open-alerts', view.id)"
                >
                    <component :is="bellIcon" class="h-3.5 w-3.5" />
                </button>

                <button
                    type="button"
                    :data-tabula-view-delete="view.id"
                    :disabled="!view.can_edit"
                    :title="translate(tableState.schema.value, plugin.t, 'views.delete')"
                    :aria-label="`${translate(tableState.schema.value, plugin.t, 'views.delete')} ${view.name}`"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center border-s border-tabula-border text-tabula-muted hover:text-tabula-danger disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDeleteView(view)"
                >
                    <component :is="trashIcon" class="h-3.5 w-3.5" />
                </button>
            </div>
            </template>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <span
                v-if="snapshotStatus === 'copied'"
                role="status"
                data-tabula-snapshot-copied
                :data-snapshot-url="snapshotUrl ?? undefined"
                class="text-xs font-medium text-emerald-700 dark:text-emerald-300"
            >
                Link copied
            </span>

            <button
                v-if="tableState.schema.value.capabilities.shareable_snapshots"
                type="button"
                data-tabula-copy-snapshot-btn
                :disabled="snapshotStatus === 'copying'"
                class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onCopySnapshot"
            >
                <component :is="copyIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>Copy link</span>
            </button>

            <button
                v-if="tableState.schema.value.capabilities.saved_views"
                type="button"
                data-tabula-save-view-btn
                class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="openCreateModal"
            >
                <component :is="plusIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                <span>{{ translate(tableState.schema.value, plugin.t, 'views.save') }}</span>
            </button>

            <button
                v-if="tableState.schema.value.capabilities.frozen_snapshots === true"
                type="button"
                data-tabula-frozen-open
                :aria-pressed="isArchiveMode"
                class="inline-flex min-h-8 items-center gap-1 rounded-md border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    isArchiveMode
                        ? 'border-amber-400 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200'
                        : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                "
                @click="emit('open-frozen-snapshots')"
            >
                <component :is="archiveIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
                <span>{{ translate(tableState.schema.value, plugin.t, 'frozen_snapshots.label') }}</span>
                <span
                    v-if="isArchiveMode"
                    class="rounded bg-amber-200/70 px-1 py-0.5 text-[10px] font-semibold text-amber-950 dark:bg-amber-900/70 dark:text-amber-100"
                >
                    Archive
                </span>
            </button>

            <button
                v-if="tableState.ai?.canSavedViews.value"
                type="button"
                data-tabula-ai-saved-view-trigger
                class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="emit('open-ai-saved-view')"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>{{ translate(tableState.schema.value, plugin.t, 'ai.saved_view_label') }}</span>
            </button>
        </div>

        <div
            v-if="visibleBarError !== null"
            role="alert"
            data-tabula-views-error
            class="flex w-full basis-full items-center justify-between gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-start text-xs text-rose-900 dark:border-rose-800/60 dark:bg-rose-950/40 dark:text-rose-100"
        >
            <div class="flex min-w-0 items-center gap-2">
                <component :is="alertIcon" aria-hidden="true" class="h-4 w-4 shrink-0 text-rose-700 dark:text-rose-300" />
                <span class="min-w-0 break-words font-medium">{{ visibleBarError }}</span>
            </div>
            <button
                type="button"
                data-tabula-views-error-dismiss
                :aria-label="translate(tableState.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded text-rose-800 hover:bg-rose-100 hover:text-rose-950 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:text-rose-200 dark:hover:bg-rose-900/60 dark:hover:text-rose-50"
                @click="clearBarError"
            >
                <component :is="closeIcon" aria-hidden="true" class="h-3.5 w-3.5" />
            </button>
        </div>
    </div>

    <div
        v-if="isModalOpen"
        data-tabula-views-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @keydown.escape.prevent.stop="closeViewModal()"
    >
        <div
            ref="viewModalEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-view-modal-title"
            class="w-full max-w-md rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
            :class="ui?.modal"
        >
            <div class="flex items-start justify-between gap-3">
                <h3 id="tabula-view-modal-title" class="text-base font-semibold">
                    {{
                        editingViewId !== null
                            ? translate(tableState.schema.value, plugin.t, 'views.update')
                            : translate(tableState.schema.value, plugin.t, 'views.save')
                    }}
                </h3>
                <button
                    type="button"
                    :aria-label="translate(tableState.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="closeViewModal"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <form class="mt-4 space-y-3" novalidate @submit.prevent="submitViewModal">
                <p
                    v-if="formError"
                    role="alert"
                    class="rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
                >
                    {{ formError }}
                </p>

                <div class="flex flex-col gap-1">
                    <label :for="`tabula-view-name-${tableState.schema.value.name}`" class="text-xs font-medium text-tabula-muted">
                        Name
                    </label>
                    <input
                        :id="`tabula-view-name-${tableState.schema.value.name}`"
                        v-model="formName"
                        type="text"
                        required
                        :placeholder="translate(tableState.schema.value, plugin.t, 'views.name_placeholder')"
                        class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                </div>

                <div class="flex flex-col gap-1">
                    <label :for="`tabula-view-group-${tableState.schema.value.name}`" class="text-xs font-medium text-tabula-muted">
                        Folder / Group (optional)
                    </label>
                    <input
                        :id="`tabula-view-group-${tableState.schema.value.name}`"
                        v-model="formGroup"
                        type="text"
                        placeholder="e.g. Finance"
                        class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                </div>

                <label class="flex items-center gap-2 text-xs font-medium text-tabula-text">
                    <input
                        v-model="formIsDefault"
                        type="checkbox"
                        class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    />
                    <span>{{ translate(tableState.schema.value, plugin.t, 'views.set_default') }}</span>
                </label>

                <template v-if="tableState.schema.value.capabilities.shared_views">
                    <label class="flex items-center gap-2 text-xs font-medium text-tabula-text">
                        <input
                            v-model="formIsShared"
                            type="checkbox"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'views.share') }}</span>
                    </label>

                    <label class="flex items-center gap-2 text-xs font-medium text-tabula-text">
                        <input
                            v-model="formIsLocked"
                            type="checkbox"
                            :disabled="!formIsShared"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:opacity-50"
                        />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'views.locked') }}</span>
                    </label>
                </template>

                <div class="flex items-center justify-end gap-2 pt-2">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="closeViewModal"
                    >
                        {{ translate(tableState.schema.value, plugin.t, 'actions.cancel') }}
                    </button>
                    <button
                        type="submit"
                        data-tabula-save-view-submit
                        :disabled="tableState.isSavingView.value"
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    >
                        {{
                            tableState.isSavingView.value
                                ? translate(tableState.schema.value, plugin.t, 'actions.processing')
                                : editingViewId !== null
                                  ? translate(tableState.schema.value, plugin.t, 'views.update')
                                  : translate(tableState.schema.value, plugin.t, 'views.save')
                        }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
