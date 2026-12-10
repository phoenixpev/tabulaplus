<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatDate, formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { TableFrozenSnapshotsSchema } from '../types/schema'
import type { FrozenSnapshotSummary } from '../types/wire'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    initialSignOffId?: string | null | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'clear-initial-sign-off': []
}>()

const plugin = useTabulaContext()

const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const archiveIcon = computed(() => resolveIcon('archive', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const searchIcon = computed(() => resolveIcon('search', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))

const modalRef = useTemplateRef<HTMLElement>('frozenModalEl')

useDialogFocusTrap(
    computed(() => props.open),
    modalRef,
    () => onClose(),
)

const frozenSnapshots = computed(() => props.table.frozenSnapshots)
const frozenConfig = computed<TableFrozenSnapshotsSchema | null | undefined>(
    () => props.table.schema.value.frozen_snapshots,
)
const canView = computed<boolean>(() => frozenConfig.value?.can_view !== false)
const canCreate = computed<boolean>(() => frozenConfig.value?.can_create !== false)

const activeTab = shallowRef<'list' | 'capture'>(
    !canView.value && canCreate.value ? 'capture' : 'list',
)
const showCaptureStatus = shallowRef(false)
const searchFilter = shallowRef('')
const statusFilter = shallowRef('')

const activeSignOffId = shallowRef<string | null>(null)
const signOffRole = shallowRef<string>('')
const attestationNote = shallowRef('')
const localSignOffError = shallowRef<string | null>(null)

const periodLabel = shallowRef('')
const description = shallowRef('')
const retentionDaysInput = shallowRef<string>('')
const localCaptureError = shallowRef<string | null>(null)

const activeScopeSummary = computed<readonly { label: string; value: string }[]>(() => {
    const state = props.table.queryState.value
    const items: { label: string; value: string }[] = []
    if (state.search.trim() !== '') {
        items.push({ label: 'Search', value: state.search })
    }
    if (state.tab !== null && state.tab !== '') {
        items.push({ label: 'Tab', value: state.tab })
    }
    const filterEntries = Object.entries(state.filters)
    if (filterEntries.length > 0) {
        items.push({
            label: 'Filters',
            value: filterEntries.map(([key]) => key).join(', '),
        })
    }
    if (state.sort.length > 0) {
        items.push({
            label: 'Sort',
            value: state.sort.map((clause) => `${clause.column}:${clause.direction}`).join(', '),
        })
    }
    return items
})

function resetCaptureForm(): void {
    periodLabel.value = ''
    description.value = ''
    const defaultRetention = frozenConfig.value?.default_retention_days
    retentionDaysInput.value =
        typeof defaultRetention === 'number' && Number.isFinite(defaultRetention)
            ? String(defaultRetention)
            : ''
    localCaptureError.value = null
}

function openInlineSignOff(snapshotId: string): void {
    activeSignOffId.value = snapshotId
    const roles = frozenConfig.value?.sign_off_roles ?? []
    signOffRole.value = roles[0] ?? ''
    attestationNote.value = ''
    localSignOffError.value = null
}

function closeInlineSignOff(): void {
    activeSignOffId.value = null
    signOffRole.value = ''
    attestationNote.value = ''
    localSignOffError.value = null
}

function onClose(): void {
    emit('clear-initial-sign-off')
    emit('close')
}

watch([canView, canCreate], ([viewAllowed, createAllowed]) => {
    if (!viewAllowed && createAllowed && activeTab.value === 'list') {
        activeTab.value = 'capture'
    } else if (viewAllowed && !createAllowed && activeTab.value === 'capture') {
        activeTab.value = 'list'
    }
})

watch(
    () => props.open,
    (isOpen, wasOpen) => {
        props.table.registerActiveOverlay('frozen-snapshots-modal', isOpen)
        if (!isOpen) {
            return
        }
        if (!wasOpen) {
            frozenSnapshots.value?.clearError()
            localCaptureError.value = null
            localSignOffError.value = null
            resetCaptureForm()
            showCaptureStatus.value = Boolean(frozenSnapshots.value?.isCapturing.value)

            if (!canView.value && canCreate.value) {
                activeTab.value = 'capture'
                closeInlineSignOff()
                return
            }

            if (props.initialSignOffId && canView.value) {
                activeTab.value = 'list'
                openInlineSignOff(props.initialSignOffId)
            } else {
                activeTab.value = canView.value ? 'list' : 'capture'
                closeInlineSignOff()
            }

            if (canView.value) {
                void frozenSnapshots.value?.fetchSnapshots({
                    ...(statusFilter.value !== '' ? { status: statusFilter.value } : {}),
                    ...(searchFilter.value.trim() !== '' ? { search: searchFilter.value.trim() } : {}),
                })
            }
        }
    },
    { immediate: true },
)

watch(
    () => props.initialSignOffId,
    (nextId) => {
        if (props.open && nextId && canView.value) {
            activeTab.value = 'list'
            openInlineSignOff(nextId)
        }
    },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('frozen-snapshots-modal', false)
})

function formatTimestampUtc(value: string | null): string {
    if (!value) {
        return ''
    }
    const formatted = formatDate(
        value,
        {
            locale: props.table.schema.value.locale || 'en',
            timezone: 'UTC',
            format: 'datetime',
        },
        plugin.formatters,
    )
    return formatted === value ? value : `${formatted} UTC`
}

function formatDateOnlyUtc(value: string | null): string {
    if (!value) {
        return ''
    }
    return formatDate(
        value,
        {
            locale: props.table.schema.value.locale || 'en',
            timezone: 'UTC',
            format: 'date',
        },
        plugin.formatters,
    )
}

function formatCount(val: number): string {
    return formatNumber(
        val,
        { locale: props.table.schema.value.locale || 'en', decimals: 0 },
        plugin.formatters,
    )
}

function getLockLabel(snap: FrozenSnapshotSummary): string | null {
    if (!snap.is_locked) {
        return null
    }
    if (snap.is_permanently_locked) {
        return translate(
            props.table.schema.value,
            plugin.t,
            'frozen_snapshots.permanently_locked',
        )
    }
    if (snap.locked_until) {
        return translate(props.table.schema.value, plugin.t, 'frozen_snapshots.locked_until', {
            date: formatDateOnlyUtc(snap.locked_until),
        })
    }
    return translate(
        props.table.schema.value,
        plugin.t,
        'frozen_snapshots.delete_locked_tooltip',
    )
}

function getStatusBadgeClass(status: FrozenSnapshotSummary['status']): string {
    switch (status) {
        case 'signed_off':
            return 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950/60 dark:text-emerald-200'
        case 'partially_signed':
            return 'bg-sky-100 text-sky-900 dark:bg-sky-950/60 dark:text-sky-200'
        case 'ready':
            return 'bg-tabula-surface-subtle text-tabula-text border border-tabula-border'
        case 'failed':
            return 'bg-rose-100 text-rose-900 dark:bg-rose-950/60 dark:text-rose-200'
        default:
            return 'bg-amber-100 text-amber-900 dark:bg-amber-950/60 dark:text-amber-200'
    }
}

async function onFilterSubmit(): Promise<void> {
    if (!canView.value) {
        return
    }
    await frozenSnapshots.value?.fetchSnapshots({
        ...(statusFilter.value !== '' ? { status: statusFilter.value } : {}),
        ...(searchFilter.value.trim() !== '' ? { search: searchFilter.value.trim() } : {}),
    })
}

async function onOpenArchive(snap: FrozenSnapshotSummary): Promise<void> {
    if (!frozenSnapshots.value) {
        return
    }
    await frozenSnapshots.value.openSnapshot(snap.id)
    if (frozenSnapshots.value.isArchiveMode.value && !frozenSnapshots.value.error.value) {
        onClose()
    }
}

async function onSubmitSignOff(snapshotId: string): Promise<void> {
    if (!frozenSnapshots.value) {
        return
    }
    localSignOffError.value = null
    const requireNote = frozenConfig.value?.require_attestation_note === true
    const trimmedNote = attestationNote.value.trim()
    if (requireNote && trimmedNote === '') {
        localSignOffError.value = translate(
            props.table.schema.value,
            plugin.t,
            'frozen_snapshots.attestation_note_required',
        )
        return
    }

    const updated = await frozenSnapshots.value.signOffSnapshot(snapshotId, {
        ...(signOffRole.value !== '' ? { sign_off_role: signOffRole.value } : {}),
        attestation_note: trimmedNote !== '' ? trimmedNote : null,
    })

    if (updated !== null) {
        closeInlineSignOff()
        emit('clear-initial-sign-off')
    }
}

async function onDeleteSnapshot(snap: FrozenSnapshotSummary): Promise<void> {
    if (!frozenSnapshots.value || snap.is_locked || !snap.can_delete) {
        return
    }
    await frozenSnapshots.value.deleteSnapshot(snap.id)
}

async function onSubmitCapture(): Promise<void> {
    if (!frozenSnapshots.value) {
        return
    }
    localCaptureError.value = null
    const requirePeriodLabel = frozenConfig.value?.require_period_label !== false
    const trimmedLabel = periodLabel.value.trim()
    if (requirePeriodLabel && trimmedLabel === '') {
        localCaptureError.value = translate(
            props.table.schema.value,
            plugin.t,
            'frozen_snapshots.period_label_required',
        )
        return
    }

    const trimmedDesc = description.value.trim()
    let parsedRetention: number | null | undefined = undefined
    if (frozenConfig.value?.is_permanently_locked !== true && retentionDaysInput.value.trim() !== '') {
        const numeric = Number(retentionDaysInput.value.trim())
        if (!Number.isFinite(numeric) || numeric < 0) {
            localCaptureError.value = 'Retention lock days must be 0 or greater.'
            return
        }
        parsedRetention = Math.floor(numeric)
    }

    showCaptureStatus.value = true
    const created = await frozenSnapshots.value.captureSnapshot({
        period_label: trimmedLabel,
        description: trimmedDesc !== '' ? trimmedDesc : null,
        ...(parsedRetention !== undefined ? { retention_days: parsedRetention } : {}),
    })

    if (created !== null) {
        resetCaptureForm()
        if (canView.value) {
            activeTab.value = 'list'
            await frozenSnapshots.value.fetchSnapshots({
                ...(statusFilter.value !== '' ? { status: statusFilter.value } : {}),
                ...(searchFilter.value.trim() !== '' ? { search: searchFilter.value.trim() } : {}),
            })
        }
    }
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-frozen-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
    >
        <div
            ref="frozenModalEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-frozen-modal-title"
            class="flex max-h-[88vh] w-full max-w-3xl flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-2xl"
            :class="[props.ui?.modal, props.ui?.frozenModal]"
        >
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex items-center gap-2">
                    <component :is="archiveIcon" class="h-4 w-4 text-tabula-accent" />
                    <h3 id="tabula-frozen-modal-title" class="text-base font-semibold">
                        {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.label') }}
                    </h3>
                </div>

                <button
                    type="button"
                    data-tabula-frozen-modal-close
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div
                role="tablist"
                :aria-label="translate(props.table.schema.value, plugin.t, 'frozen_snapshots.label')"
                class="flex items-center gap-1 border-b border-tabula-border bg-tabula-surface-subtle/40 px-5 pt-2"
            >
                <button
                    v-if="canView"
                    type="button"
                    role="tab"
                    data-tabula-frozen-tab="list"
                    :aria-selected="activeTab === 'list'"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-t-md border-b-2 px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeTab === 'list'
                            ? 'border-tabula-accent text-tabula-accent bg-tabula-surface'
                            : 'border-transparent text-tabula-muted hover:text-tabula-text'
                    "
                    @click="activeTab = 'list'"
                >
                    <span>{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.archives_tab') }}</span>
                </button>

                <button
                    v-if="canCreate"
                    type="button"
                    role="tab"
                    data-tabula-frozen-tab="capture"
                    :aria-selected="activeTab === 'capture'"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-t-md border-b-2 px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeTab === 'capture'
                            ? 'border-tabula-accent text-tabula-accent bg-tabula-surface'
                            : 'border-transparent text-tabula-muted hover:text-tabula-text'
                    "
                    @click="activeTab = 'capture'"
                >
                    <component :is="plusIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.freeze_period') }}</span>
                </button>
            </div>

            <div class="flex-1 overflow-y-auto p-5">
                <p
                    v-if="frozenSnapshots?.error.value"
                    role="alert"
                    data-tabula-frozen-error
                    class="mb-4 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-900 dark:bg-rose-950/40"
                >
                    {{ frozenSnapshots.error.value }}
                </p>

                <template v-if="canView && activeTab === 'list'">
                    <form
                        class="mb-4 flex flex-wrap items-center gap-2"
                        @submit.prevent="onFilterSubmit"
                    >
                        <div class="relative min-w-44 flex-1">
                            <label
                                :for="`tabula-frozen-search-${props.table.schema.value.name}`"
                                class="sr-only"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'search.placeholder') }}
                            </label>
                            <component
                                :is="searchIcon"
                                class="pointer-events-none absolute start-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-tabula-muted"
                            />
                            <input
                                :id="`tabula-frozen-search-${props.table.schema.value.name}`"
                                v-model="searchFilter"
                                type="search"
                                data-tabula-frozen-search
                                :placeholder="translate(props.table.schema.value, plugin.t, 'search.placeholder')"
                                :aria-label="translate(props.table.schema.value, plugin.t, 'search.placeholder')"
                                class="min-h-8 w-full rounded-md border border-tabula-border bg-tabula-surface pe-3 ps-8 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                        </div>

                        <label
                            :for="`tabula-frozen-status-filter-${props.table.schema.value.name}`"
                            class="sr-only"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.filter_status') }}
                        </label>
                        <select
                            :id="`tabula-frozen-status-filter-${props.table.schema.value.name}`"
                            v-model="statusFilter"
                            data-tabula-frozen-status-filter
                            :aria-label="translate(props.table.schema.value, plugin.t, 'frozen_snapshots.filter_status')"
                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onFilterSubmit"
                        >
                            <option value="">{{ translate(props.table.schema.value, plugin.t, 'filters.all') }}</option>
                            <option value="ready">{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.status.ready') }}</option>
                            <option value="partially_signed">{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.status.partially_signed') }}</option>
                            <option value="signed_off">{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.status.signed_off') }}</option>
                            <option value="pending">{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.status.pending') }}</option>
                            <option value="failed">{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.status.failed') }}</option>
                        </select>

                        <button
                            type="submit"
                            class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'filters.apply') }}
                        </button>
                    </form>

                    <p
                        v-if="frozenSnapshots?.isLoadingList.value"
                        class="py-8 text-center text-xs text-tabula-muted"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'accessibility.loading') }}
                    </p>

                    <p
                        v-else-if="!frozenSnapshots || frozenSnapshots.snapshots.value.length === 0"
                        data-tabula-frozen-empty
                        class="py-8 text-center text-xs text-tabula-muted"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.empty') }}
                    </p>

                    <ul v-else class="space-y-3">
                        <li
                            v-for="snap in frozenSnapshots.snapshots.value"
                            :key="snap.id"
                            :data-tabula-frozen-item="snap.id"
                            class="rounded-tabula border border-tabula-border bg-tabula-surface p-3.5"
                        >
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0 flex-1 space-y-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-semibold text-tabula-text">
                                            {{ snap.period_label }}
                                        </span>

                                        <span
                                            :data-tabula-frozen-status="snap.status"
                                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium"
                                            :class="getStatusBadgeClass(snap.status)"
                                        >
                                            {{ translate(props.table.schema.value, plugin.t, `frozen_snapshots.status.${snap.status}`) }}
                                        </span>

                                        <span
                                            v-if="getLockLabel(snap)"
                                            data-tabula-frozen-item-lock
                                            class="inline-flex items-center gap-1 rounded border border-tabula-border bg-tabula-surface-subtle px-1.5 py-0.5 text-[11px] text-tabula-muted"
                                        >
                                            <component :is="lockIcon" class="h-3 w-3 shrink-0" />
                                            <span>{{ getLockLabel(snap) }}</span>
                                        </span>
                                    </div>

                                    <p v-if="snap.description" class="text-xs text-tabula-muted">
                                        {{ snap.description }}
                                    </p>

                                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px] text-tabula-muted">
                                        <span>{{ formatCount(snap.row_count) }} rows</span>
                                        <span>{{ formatTimestampUtc(snap.frozen_at) }}</span>
                                        <span v-if="snap.created_by_name">{{ snap.created_by_name }}</span>
                                        <span>
                                            Sign-offs: {{ snap.sign_offs.length }}/{{ snap.required_sign_offs }}
                                        </span>
                                    </div>

                                    <p
                                        v-if="snap.error_message && snap.status === 'failed'"
                                        class="text-xs text-tabula-danger"
                                    >
                                        {{ snap.error_message }}
                                    </p>

                                    <div v-if="snap.sign_offs.length > 0" class="flex flex-wrap gap-1.5 pt-1">
                                        <span
                                            v-for="item in snap.sign_offs"
                                            :key="item.id"
                                            class="inline-flex items-center gap-1 rounded bg-emerald-50 px-2 py-0.5 text-[11px] text-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200"
                                        >
                                            <component :is="checkIcon" class="h-3 w-3 shrink-0" />
                                            <span>{{ item.signer_name }}</span>
                                            <span v-if="item.sign_off_role">({{ item.sign_off_role }})</span>
                                        </span>
                                    </div>
                                </div>

                                <div class="flex flex-wrap items-center gap-1.5">
                                    <button
                                        type="button"
                                        :data-tabula-frozen-open-archive="snap.id"
                                        :disabled="
                                            snap.status === 'pending' ||
                                            snap.status === 'capturing' ||
                                            snap.status === 'failed' ||
                                            frozenSnapshots.isLoadingArchive.value
                                        "
                                        class="inline-flex min-h-8 items-center rounded-md bg-tabula-accent px-2.5 py-1 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="onOpenArchive(snap)"
                                    >
                                        {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.open_archive') }}
                                    </button>

                                    <button
                                        v-if="
                                            frozenConfig?.can_sign_off !== false &&
                                            snap.status !== 'pending' &&
                                            snap.status !== 'capturing' &&
                                            snap.status !== 'failed'
                                        "
                                        type="button"
                                        :data-tabula-frozen-item-signoff="snap.id"
                                        :disabled="!snap.can_sign_off"
                                        class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="
                                            activeSignOffId === snap.id
                                                ? closeInlineSignOff()
                                                : openInlineSignOff(snap.id)
                                        "
                                    >
                                        <component :is="checkIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                                        <span>{{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.sign_off') }}</span>
                                    </button>

                                    <button
                                        v-if="frozenConfig?.can_delete === true || snap.can_delete"
                                        type="button"
                                        :data-tabula-frozen-delete="snap.id"
                                        :disabled="snap.is_locked || !snap.can_delete || frozenSnapshots.isDeleting.value"
                                        :title="
                                            snap.is_locked
                                                ? translate(props.table.schema.value, plugin.t, 'frozen_snapshots.delete_locked_tooltip')
                                                : translate(props.table.schema.value, plugin.t, 'frozen_snapshots.delete')
                                        "
                                        :aria-label="
                                            snap.is_locked
                                                ? translate(props.table.schema.value, plugin.t, 'frozen_snapshots.delete_locked_tooltip')
                                                : `${translate(props.table.schema.value, plugin.t, 'frozen_snapshots.delete')} ${snap.period_label}`
                                        "
                                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-danger disabled:cursor-not-allowed disabled:opacity-45 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="onDeleteSnapshot(snap)"
                                    >
                                        <component :is="trashIcon" class="h-3.5 w-3.5" />
                                    </button>
                                </div>
                            </div>

                            <form
                                v-if="activeSignOffId === snap.id"
                                data-tabula-frozen-signoff-form
                                class="mt-3 space-y-2.5 border-t border-tabula-border pt-3"
                                novalidate
                                @submit.prevent="onSubmitSignOff(snap.id)"
                            >
                                <p
                                    v-if="frozenConfig?.disallow_creator_sign_off"
                                    class="text-[11px] text-tabula-muted"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.maker_checker_notice') }}
                                </p>

                                <p
                                    v-if="localSignOffError"
                                    role="alert"
                                    class="rounded-md bg-rose-50 px-2.5 py-1.5 text-xs text-tabula-danger dark:bg-rose-950/40"
                                >
                                    {{ localSignOffError }}
                                </p>

                                <div
                                    v-if="(frozenConfig?.sign_off_roles?.length ?? 0) > 0"
                                    class="flex flex-col gap-1"
                                >
                                    <label
                                        :for="`tabula-frozen-role-${snap.id}`"
                                        class="text-xs font-medium text-tabula-muted"
                                    >
                                        {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.sign_off_role') }}
                                    </label>
                                    <select
                                        :id="`tabula-frozen-role-${snap.id}`"
                                        v-model="signOffRole"
                                        data-tabula-frozen-signoff-role
                                        class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    >
                                        <option
                                            v-for="role in frozenConfig?.sign_off_roles ?? []"
                                            :key="role"
                                            :value="role"
                                        >
                                            {{ role }}
                                        </option>
                                    </select>
                                </div>

                                <div class="flex flex-col gap-1">
                                    <label
                                        :for="`tabula-frozen-note-${snap.id}`"
                                        class="text-xs font-medium text-tabula-muted"
                                    >
                                        {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.attestation_note') }}
                                        <span v-if="frozenConfig?.require_attestation_note" class="text-tabula-danger">*</span>
                                    </label>
                                    <textarea
                                        :id="`tabula-frozen-note-${snap.id}`"
                                        v-model="attestationNote"
                                        data-tabula-frozen-attestation-note
                                        rows="2"
                                        :placeholder="translate(props.table.schema.value, plugin.t, 'frozen_snapshots.attestation_note_placeholder')"
                                        class="rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    />
                                </div>

                                <div class="flex items-center justify-end gap-2">
                                    <button
                                        type="button"
                                        data-tabula-frozen-signoff-cancel
                                        class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                        @click="closeInlineSignOff"
                                    >
                                        {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                                    </button>
                                    <button
                                        type="submit"
                                        data-tabula-frozen-signoff-submit
                                        :disabled="frozenSnapshots.isSigningOff.value"
                                        class="inline-flex min-h-8 items-center rounded-md bg-tabula-accent px-3 py-1 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    >
                                        {{
                                            frozenSnapshots.isSigningOff.value
                                                ? translate(props.table.schema.value, plugin.t, 'actions.processing')
                                                : translate(props.table.schema.value, plugin.t, 'frozen_snapshots.sign_off')
                                        }}
                                    </button>
                                </div>
                            </form>
                        </li>
                    </ul>
                </template>

                <template v-else-if="canCreate && activeTab === 'capture'">
                    <form
                        data-tabula-frozen-capture-form
                        class="space-y-4"
                        novalidate
                        @submit.prevent="onSubmitCapture"
                    >
                        <p
                            v-if="localCaptureError"
                            role="alert"
                            data-tabula-frozen-capture-error
                            class="rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
                        >
                            {{ localCaptureError }}
                        </p>

                        <div
                            v-if="frozenSnapshots?.isCapturing.value || (showCaptureStatus && frozenSnapshots?.captureJobStatus.value)"
                            role="status"
                            aria-live="polite"
                            data-tabula-frozen-capture-progress
                            class="rounded-md border border-sky-200 bg-sky-50 px-3 py-2 text-xs text-sky-900 dark:border-sky-800 dark:bg-sky-950/40 dark:text-sky-200"
                        >
                            <template v-if="frozenSnapshots.captureJobStatus.value === 'capturing'">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.capture_in_progress') }}
                            </template>
                            <template v-else-if="frozenSnapshots.captureJobStatus.value === 'pending'">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.capture_queued') }}
                            </template>
                            <template v-else-if="frozenSnapshots.captureJobStatus.value === 'failed'">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.capture_failed') }}
                            </template>
                            <template v-else-if="frozenSnapshots.isCapturing.value">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.capture_in_progress') }}
                            </template>
                            <template v-else>
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.capture_completed') }}
                            </template>
                        </div>

                        <div class="flex flex-col gap-1">
                            <label
                                :for="`tabula-frozen-period-label-${props.table.schema.value.name}`"
                                class="text-xs font-medium text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.period_label') }}
                                <span v-if="frozenConfig?.require_period_label !== false" class="text-tabula-danger">*</span>
                            </label>
                            <input
                                :id="`tabula-frozen-period-label-${props.table.schema.value.name}`"
                                v-model="periodLabel"
                                data-tabula-frozen-period-label
                                type="text"
                                maxlength="160"
                                :required="frozenConfig?.require_period_label !== false"
                                :placeholder="translate(props.table.schema.value, plugin.t, 'frozen_snapshots.period_label_placeholder')"
                                class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                        </div>

                        <div class="flex flex-col gap-1">
                            <label
                                :for="`tabula-frozen-description-${props.table.schema.value.name}`"
                                class="text-xs font-medium text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.description') }}
                            </label>
                            <textarea
                                :id="`tabula-frozen-description-${props.table.schema.value.name}`"
                                v-model="description"
                                data-tabula-frozen-description
                                rows="3"
                                maxlength="2000"
                                :placeholder="translate(props.table.schema.value, plugin.t, 'frozen_snapshots.description_placeholder')"
                                class="rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                        </div>

                        <div
                            v-if="frozenConfig?.is_permanently_locked !== true"
                            class="flex flex-col gap-1"
                        >
                            <label
                                :for="`tabula-frozen-retention-${props.table.schema.value.name}`"
                                class="text-xs font-medium text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.retention_days') }}
                            </label>
                            <input
                                :id="`tabula-frozen-retention-${props.table.schema.value.name}`"
                                v-model="retentionDaysInput"
                                data-tabula-frozen-retention-days
                                type="number"
                                min="0"
                                step="1"
                                class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                        </div>

                        <div
                            class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-3 text-xs space-y-1"
                        >
                            <div class="font-medium text-tabula-text">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.active_scope_preview') }}
                            </div>
                            <p v-if="activeScopeSummary.length === 0" class="text-tabula-muted">
                                All unfiltered rows (default query state)
                            </p>
                            <ul v-else class="space-y-0.5 text-tabula-muted">
                                <li v-for="entry in activeScopeSummary" :key="entry.label">
                                    <span class="font-medium text-tabula-text">{{ entry.label }}:</span>
                                    {{ entry.value }}
                                </li>
                            </ul>

                            <div class="flex flex-wrap gap-3 pt-1 text-[11px] text-tabula-muted">
                                <span v-if="frozenConfig?.is_permanently_locked">
                                    {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.permanently_locked') }}
                                </span>
                                <span v-else-if="frozenConfig?.default_retention_days !== null && frozenConfig?.default_retention_days !== undefined">
                                    Default lock: {{ frozenConfig.default_retention_days }} days
                                </span>
                                <span v-if="frozenConfig?.max_rows">
                                    Max rows: {{ formatCount(frozenConfig.max_rows) }}
                                </span>
                            </div>
                        </div>

                        <div class="flex items-center justify-end gap-2 pt-2">
                            <button
                                type="button"
                                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="canView ? (activeTab = 'list') : onClose()"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                            </button>
                            <button
                                type="submit"
                                data-tabula-frozen-capture-submit
                                :disabled="frozenSnapshots?.isCapturing.value"
                                class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            >
                                {{
                                    frozenSnapshots?.isCapturing.value
                                        ? translate(props.table.schema.value, plugin.t, 'actions.processing')
                                        : translate(props.table.schema.value, plugin.t, 'frozen_snapshots.freeze_period')
                                }}
                            </button>
                        </div>
                    </form>
                </template>
            </div>
        </div>
    </div>
</template>
