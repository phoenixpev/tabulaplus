<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { FrozenSnapshotDiffChange } from '../types/wire'

type DiffFilterTab = 'all' | 'modified' | 'added' | 'removed'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const plugin = useTabulaContext()

const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const scaleIcon = computed(() => resolveIcon('scale', plugin.icons))
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))

const modalRef = useTemplateRef<HTMLElement>('diffModalEl')

useDialogFocusTrap(
    computed(() => props.open),
    modalRef,
    () => onClose(),
)

const frozenSnapshots = computed(() => props.table.frozenSnapshots)
const activeSnapshot = computed(() => frozenSnapshots.value?.activeSnapshot.value ?? null)
const diff = computed(() => frozenSnapshots.value?.diffResult.value ?? null)

const activeFilter = shallowRef<DiffFilterTab>('all')

watch(
    () => props.open,
    (isOpen) => {
        props.table.registerActiveOverlay('frozen-diff-modal', isOpen)
        if (!isOpen) {
            activeFilter.value = 'all'
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('frozen-diff-modal', false)
})

function onClose(): void {
    emit('close')
}

function formatCount(val: number): string {
    return formatNumber(
        val,
        { locale: props.table.schema.value.locale || 'en', decimals: 0 },
        plugin.formatters,
    )
}

function formatDiffVal(val: unknown): string {
    if (val === null || val === undefined || val === '') {
        return '—'
    }
    if (typeof val === 'string' || typeof val === 'number' || typeof val === 'boolean') {
        return String(val)
    }
    try {
        return JSON.stringify(val)
    } catch {
        return String(val)
    }
}

interface SummaryDeltaRow {
    column: string
    key: string
    label: string
    frozen: number | string | null
    live: number | string | null
    delta: number | null
    deltaPercent: number | null
}

const flattenedSummaryDeltas = computed<readonly SummaryDeltaRow[]>(() => {
    const current = diff.value
    if (!current) {
        return []
    }
    const items: SummaryDeltaRow[] = []
    for (const [column, metrics] of Object.entries(current.summary_deltas)) {
        for (const metric of metrics) {
            items.push({
                column,
                key: metric.key,
                label: metric.label,
                frozen: metric.frozen,
                live: metric.live,
                delta: metric.delta,
                deltaPercent: metric.delta_percent ?? null,
            })
        }
    }
    return items
})

const displayedChanges = computed<readonly FrozenSnapshotDiffChange[]>(() => {
    const current = diff.value
    if (!current) {
        return []
    }
    if (activeFilter.value === 'all') {
        return current.changes
    }
    return current.changes.filter((entry) => entry.type === activeFilter.value)
})

function resolveSnapshotId(): string | null {
    return diff.value?.snapshot_id ?? activeSnapshot.value?.id ?? null
}

async function onSelectFilter(filter: DiffFilterTab): Promise<void> {
    activeFilter.value = filter
    const snapshotId = resolveSnapshotId()
    if (!snapshotId || !frozenSnapshots.value) {
        return
    }
    await frozenSnapshots.value.loadLiveDiff(snapshotId, 1, filter)
}

async function onChangePage(page: number): Promise<void> {
    const snapshotId = resolveSnapshotId()
    if (!snapshotId || !frozenSnapshots.value || page < 1) {
        return
    }
    await frozenSnapshots.value.loadLiveDiff(snapshotId, page, activeFilter.value)
}

function getChangeBadgeClass(type: FrozenSnapshotDiffChange['type']): string {
    switch (type) {
        case 'added':
            return 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950/60 dark:text-emerald-200'
        case 'removed':
            return 'bg-rose-100 text-rose-900 dark:bg-rose-950/60 dark:text-rose-200'
        default:
            return 'bg-amber-100 text-amber-900 dark:bg-amber-950/60 dark:text-amber-200'
    }
}

function getCellEntries(change: FrozenSnapshotDiffChange): readonly [string, unknown][] {
    const source = change.type === 'removed' ? change.frozen_cells : (change.live_cells ?? change.frozen_cells)
    if (!source) {
        return []
    }
    return Object.entries(source)
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-frozen-diff-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
    >
        <div
            ref="diffModalEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-frozen-diff-title"
            class="flex max-h-[88vh] w-full max-w-4xl flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-2xl"
            :class="[props.ui?.modal, props.ui?.frozenDiffModal]"
        >
            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex items-center gap-2">
                    <component :is="scaleIcon" class="h-4 w-4 text-tabula-accent" />
                    <div>
                        <h3 id="tabula-frozen-diff-title" class="text-base font-semibold">
                            {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_title') }}
                        </h3>
                        <p v-if="activeSnapshot" class="text-xs text-tabula-muted">
                            {{ activeSnapshot.period_label }}
                        </p>
                    </div>
                </div>

                <button
                    type="button"
                    data-tabula-frozen-diff-close
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div class="flex-1 space-y-4 overflow-y-auto p-5">
                <p
                    v-if="frozenSnapshots?.error.value"
                    role="alert"
                    data-tabula-frozen-diff-error
                    class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-900 dark:bg-rose-950/40"
                >
                    {{ frozenSnapshots.error.value }}
                </p>

                <template v-if="diff">
                    <div
                        data-tabula-frozen-diff-counts
                        class="grid grid-cols-2 gap-2 sm:grid-cols-4"
                    >
                        <div class="rounded-md border border-tabula-border bg-tabula-surface-subtle/40 px-3 py-2">
                            <div class="text-[11px] text-tabula-muted">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_added') }}
                            </div>
                            <div data-tabula-diff-count="added" class="text-sm font-semibold text-emerald-700 dark:text-emerald-300">
                                {{ formatCount(diff.added_count) }}
                            </div>
                        </div>

                        <div class="rounded-md border border-tabula-border bg-tabula-surface-subtle/40 px-3 py-2">
                            <div class="text-[11px] text-tabula-muted">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_removed') }}
                            </div>
                            <div data-tabula-diff-count="removed" class="text-sm font-semibold text-rose-700 dark:text-rose-300">
                                {{ formatCount(diff.removed_count) }}
                            </div>
                        </div>

                        <div class="rounded-md border border-tabula-border bg-tabula-surface-subtle/40 px-3 py-2">
                            <div class="text-[11px] text-tabula-muted">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_modified') }}
                            </div>
                            <div data-tabula-diff-count="modified" class="text-sm font-semibold text-amber-700 dark:text-amber-300">
                                {{ formatCount(diff.modified_count) }}
                            </div>
                        </div>

                        <div class="rounded-md border border-tabula-border bg-tabula-surface-subtle/40 px-3 py-2">
                            <div class="text-[11px] text-tabula-muted">
                                {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_unchanged') }}
                            </div>
                            <div data-tabula-diff-count="unchanged" class="text-sm font-semibold text-tabula-text">
                                {{ formatCount(diff.unchanged_count) }}
                            </div>
                        </div>
                    </div>

                    <div
                        v-if="flattenedSummaryDeltas.length > 0"
                        data-tabula-frozen-diff-summary-deltas
                        class="rounded-tabula border border-tabula-border bg-tabula-surface-subtle/40 p-3"
                    >
                        <h4 class="mb-2 text-xs font-semibold text-tabula-text">
                            {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_summary_deltas') }}
                        </h4>
                        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                            <div
                                v-for="item in flattenedSummaryDeltas"
                                :key="`${item.column}:${item.key}`"
                                class="rounded border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
                            >
                                <div class="font-medium text-tabula-text">
                                    {{ item.column }} · {{ item.label }}
                                </div>
                                <div class="mt-1 flex flex-wrap items-center gap-x-2 text-[11px] text-tabula-muted">
                                    <span>
                                        {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_frozen_value') }}:
                                        {{ formatDiffVal(item.frozen) }}
                                    </span>
                                    <span>→</span>
                                    <span>
                                        {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_live_value') }}:
                                        {{ formatDiffVal(item.live) }}
                                    </span>
                                </div>
                                <div v-if="item.delta !== null" class="mt-0.5 text-[11px] font-semibold text-tabula-accent">
                                    Δ {{ item.delta > 0 ? `+${item.delta}` : item.delta }}
                                    <span v-if="item.deltaPercent !== null">({{ item.deltaPercent }}%)</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div role="tablist" class="flex flex-wrap items-center gap-1 border-b border-tabula-border pb-2">
                        <button
                            v-for="tab in (['all', 'modified', 'added', 'removed'] as const)"
                            :key="tab"
                            type="button"
                            role="tab"
                            :data-tabula-frozen-diff-filter="tab"
                            :aria-selected="activeFilter === tab"
                            class="inline-flex min-h-8 items-center rounded-md border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            :class="
                                activeFilter === tab
                                    ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                    : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                            "
                            @click="onSelectFilter(tab)"
                        >
                            {{ translate(props.table.schema.value, plugin.t, `frozen_snapshots.diff_${tab}`) }}
                        </button>
                    </div>

                    <p
                        v-if="frozenSnapshots?.isLoadingDiff.value"
                        class="py-6 text-center text-xs text-tabula-muted"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'accessibility.loading') }}
                    </p>

                    <p
                        v-else-if="displayedChanges.length === 0"
                        data-tabula-frozen-diff-empty
                        class="py-6 text-center text-xs text-tabula-muted"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'frozen_snapshots.diff_no_changes') }}
                    </p>

                    <div v-else class="overflow-x-auto rounded-tabula border border-tabula-border">
                        <table data-tabula-frozen-diff-table class="w-full border-collapse text-start text-xs">
                            <thead>
                                <tr class="border-b border-tabula-border bg-tabula-surface-subtle text-tabula-muted">
                                    <th scope="col" class="px-3 py-2 font-semibold">Change</th>
                                    <th scope="col" class="px-3 py-2 font-semibold">Record</th>
                                    <th scope="col" class="px-3 py-2 font-semibold">Values</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-tabula-border">
                                <tr
                                    v-for="(change, idx) in displayedChanges"
                                    :key="`${change.row_fp}:${idx}`"
                                    :data-tabula-frozen-diff-row="change.row_ref ?? change.row_fp"
                                    :data-tabula-frozen-diff-type="change.type"
                                >
                                    <td class="px-3 py-2 align-top">
                                        <span
                                            class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium"
                                            :class="getChangeBadgeClass(change.type)"
                                        >
                                            {{ translate(props.table.schema.value, plugin.t, `frozen_snapshots.diff_${change.type}`) }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 align-top font-mono text-[11px] text-tabula-muted">
                                        {{ change.row_ref ?? change.row_fp }}
                                    </td>
                                    <td class="px-3 py-2 align-top">
                                        <ul
                                            v-if="change.type === 'modified' && change.changed_columns.length > 0"
                                            class="space-y-1"
                                        >
                                            <li
                                                v-for="colDiff in change.changed_columns"
                                                :key="colDiff.column"
                                                class="flex flex-wrap items-center gap-1.5"
                                            >
                                                <span class="font-medium text-tabula-muted">{{ colDiff.column }}:</span>
                                                <span class="line-through text-tabula-muted">{{ formatDiffVal(colDiff.frozen) }}</span>
                                                <span>→</span>
                                                <span class="font-medium text-tabula-accent">{{ formatDiffVal(colDiff.live) }}</span>
                                            </li>
                                        </ul>

                                        <div v-else class="flex flex-wrap gap-x-3 gap-y-1 text-[11px]">
                                            <span
                                                v-for="[colKey, cellVal] in getCellEntries(change)"
                                                :key="colKey"
                                            >
                                                <span class="font-medium text-tabula-muted">{{ colKey }}:</span>
                                                {{ formatDiffVal(cellVal) }}
                                            </span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <div
                        v-if="diff.meta.last_page > 1"
                        class="flex items-center justify-between gap-2 pt-1 text-xs text-tabula-muted"
                    >
                        <span>
                            {{
                                translate(props.table.schema.value, plugin.t, 'pagination.page_of', {
                                    page: diff.meta.current_page,
                                    last_page: diff.meta.last_page,
                                })
                            }}
                        </span>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                data-tabula-frozen-diff-prev
                                :disabled="!diff.meta.has_previous || diff.meta.current_page <= 1 || frozenSnapshots?.isLoadingDiff.value"
                                class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-45 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onChangePage(diff.meta.current_page - 1)"
                            >
                                <component :is="prevIcon" class="h-3.5 w-3.5" />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'pagination.previous') }}</span>
                            </button>
                            <button
                                type="button"
                                data-tabula-frozen-diff-next
                                :disabled="!diff.meta.has_more || diff.meta.current_page >= diff.meta.last_page || frozenSnapshots?.isLoadingDiff.value"
                                class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-45 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onChangePage(diff.meta.current_page + 1)"
                            >
                                <span>{{ translate(props.table.schema.value, plugin.t, 'pagination.next') }}</span>
                                <component :is="nextIcon" class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                </template>

                <p
                    v-else-if="frozenSnapshots?.isLoadingDiff.value"
                    class="py-8 text-center text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'accessibility.loading') }}
                </p>
            </div>
        </div>
    </div>
</template>
