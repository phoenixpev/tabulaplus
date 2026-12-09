<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, ref, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { XlsxMultiSelectMode } from '../types/schema'
import type { AiExportPrefill } from '../types/wire'
import { computeProgressPercent } from '../utils/progress'
import { sanitizeSafeUrl } from '../utils/url'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    prefill?: AiExportPrefill | null | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'clear-prefill': []
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const downloadIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const dialogRef = useTemplateRef<HTMLElement>('exportDialogEl')
const selectedFormat = shallowRef<string>('csv')
const selectedScope = shallowRef<'filtered' | 'selected' | 'page'>('filtered')
const selectedColumns = ref<string[]>([])
const selectedXlsxLayout = shallowRef<XlsxMultiSelectMode | undefined>(undefined)
const isPrefillBannerVisible = shallowRef(false)
const showedSelectedScopeFallback = shallowRef(false)

const formats = computed(
    () =>
        props.table.schema.value.exports?.formats ?? [
            { key: 'csv', label: 'CSV' },
            { key: 'xlsx', label: 'Excel (XLSX)' },
        ],
)

const allowColumnSelection = computed(
    () => props.table.schema.value.exports?.allow_column_selection ?? true,
)

const allowScopeSelection = computed(
    () => props.table.schema.value.exports?.allow_scope_selection ?? true,
)

const xlsxLayouts = computed(() => props.table.schema.value.exports?.xlsx_layouts ?? [])

const defaultXlsxLayout = computed<XlsxMultiSelectMode | undefined>(
    () => props.table.schema.value.exports?.default_xlsx_layout ?? xlsxLayouts.value[0]?.key,
)

const requiresDlpReason = computed<boolean>(() =>
    Boolean(props.table.schema.value.exports?.governance?.reason?.required),
)

function getVisibleColumnIds(): string[] {
    return props.table.table.getVisibleLeafColumns().map((col) => col.id)
}

function applyPrefillToForm(prefill: AiExportPrefill): void {
    isPrefillBannerVisible.value = true
    showedSelectedScopeFallback.value = false

    const availableFormats = formats.value
    if (availableFormats.some((f) => f.key === prefill.format)) {
        selectedFormat.value = prefill.format
    } else if (
        availableFormats.length > 0 &&
        !availableFormats.some((f) => f.key === selectedFormat.value)
    ) {
        selectedFormat.value = availableFormats[0]?.key ?? 'csv'
    }

    if (allowScopeSelection.value) {
        if (prefill.scope === 'selected' && props.table.selectedCount.value === 0) {
            selectedScope.value = 'filtered'
            showedSelectedScopeFallback.value = true
        } else {
            selectedScope.value = prefill.scope
        }
    } else {
        selectedScope.value = 'filtered'
    }

    if (allowColumnSelection.value) {
        if (prefill.columns && prefill.columns.length > 0) {
            const validKeys = new Set(props.table.schema.value.columns.map((col) => col.key))
            const intersected = prefill.columns.filter((key) => validKeys.has(key))
            selectedColumns.value =
                intersected.length > 0 ? intersected : getVisibleColumnIds()
        } else {
            selectedColumns.value = getVisibleColumnIds()
        }
    }

    if (
        selectedFormat.value === 'xlsx' &&
        prefill.xlsx_layout != null &&
        xlsxLayouts.value.some((layout) => layout.key === prefill.xlsx_layout)
    ) {
        selectedXlsxLayout.value = prefill.xlsx_layout
    } else {
        selectedXlsxLayout.value = defaultXlsxLayout.value
    }
}

useDialogFocusTrap(
    computed(() => props.open),
    dialogRef,
    () => onClose(),
)

watch(
    [() => props.open, () => props.prefill],
    ([isOpen, prefill], prev) => {
        const wasOpen = prev?.[0] ?? false
        const prevPrefill = prev?.[1] ?? null

        props.table.registerActiveOverlay('export-modal', isOpen)
        if (!isOpen) {
            return
        }

        if (prefill != null && (!wasOpen || prefill !== prevPrefill)) {
            applyPrefillToForm(prefill)
            return
        }

        if (prefill == null) {
            isPrefillBannerVisible.value = false
            showedSelectedScopeFallback.value = false
        }

        if (!wasOpen) {
            const availableFormats = formats.value
            if (
                availableFormats.length > 0 &&
                !availableFormats.some((f) => f.key === selectedFormat.value)
            ) {
                selectedFormat.value = availableFormats[0]?.key ?? 'csv'
            }
            if (selectedColumns.value.length === 0) {
                selectedColumns.value = getVisibleColumnIds()
            }
            if (
                xlsxLayouts.value.length > 0 &&
                (selectedXlsxLayout.value === undefined ||
                    !xlsxLayouts.value.some((l) => l.key === selectedXlsxLayout.value))
            ) {
                selectedXlsxLayout.value = defaultXlsxLayout.value
            }
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('export-modal', false)
})

const progressPercent = computed(() => {
    const state = props.table.exportState.value
    return computeProgressPercent(state.processedRows, state.totalRows)
})

const safeReadyUrl = computed(() =>
    sanitizeSafeUrl(props.table.exportState.value.downloadUrl),
)

function toggleColumn(key: string): void {
    if (selectedColumns.value.includes(key)) {
        selectedColumns.value = selectedColumns.value.filter((col) => col !== key)
    } else {
        selectedColumns.value = [...selectedColumns.value, key]
    }
}

function onResetPrefill(): void {
    selectedFormat.value = formats.value[0]?.key ?? 'csv'
    selectedScope.value = 'filtered'
    selectedColumns.value = getVisibleColumnIds()
    selectedXlsxLayout.value = defaultXlsxLayout.value
    isPrefillBannerVisible.value = false
    showedSelectedScopeFallback.value = false
    emit('clear-prefill')
}

async function onStartExport(): Promise<void> {
    const includeXlsxLayout =
        selectedFormat.value === 'xlsx' &&
        selectedXlsxLayout.value !== undefined &&
        xlsxLayouts.value.length > 0

    await props.table.startExport({
        format: selectedFormat.value,
        scope: selectedScope.value,
        ...(allowColumnSelection.value ? { columns: selectedColumns.value } : {}),
        ...(includeXlsxLayout ? { xlsx_layout: selectedXlsxLayout.value } : {}),
    })
}

function onClose(): void {
    props.table.cancelExportPolling()
    isPrefillBannerVisible.value = false
    showedSelectedScopeFallback.value = false
    emit('clear-prefill')
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-export-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="exportDialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-export-modal-title"
            class="w-full max-w-lg rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
            :class="props.ui?.modal"
        >
            <div class="flex items-start justify-between gap-3">
                <h3 id="tabula-export-modal-title" class="text-base font-semibold">
                    {{ translate(props.table.schema.value, plugin.t, 'exports.label') }}
                </h3>
                <button
                    type="button"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div class="mt-4 space-y-4">
                <div
                    v-if="isPrefillBannerVisible"
                    data-tabula-ai-prefill-banner
                    role="status"
                    class="rounded-md border border-tabula-accent/40 bg-tabula-accent/10 px-3 py-2 text-xs text-tabula-text"
                >
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex items-center gap-1.5 font-medium">
                            <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-accent" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'ai.prefill_modal_banner') }}</span>
                        </div>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                data-tabula-ai-prefill-reset
                                class="inline-flex min-h-7 items-center rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onResetPrefill"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'ai.prefill_reset') }}
                            </button>
                            <button
                                type="button"
                                :aria-label="translate(props.table.schema.value, plugin.t, 'ai.dismiss')"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="isPrefillBannerVisible = false"
                            >
                                <component :is="closeIcon" class="h-3.5 w-3.5" />
                            </button>
                        </div>
                    </div>
                    <p
                        v-if="requiresDlpReason"
                        data-tabula-ai-prefill-dlp-notice
                        class="mt-1 text-[11px] text-amber-800 dark:text-amber-200"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'ai.prefill_modal_banner_dlp_reason') }}
                    </p>
                </div>

                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'exports.format') }}
                    </span>
                    <div class="flex flex-wrap gap-2">
                        <label
                            v-for="fmt in formats"
                            :key="fmt.key"
                            class="inline-flex min-h-9 cursor-pointer items-center gap-2 rounded-md border px-3 py-1.5 text-xs font-medium"
                            :class="
                                selectedFormat === fmt.key
                                    ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                    : 'border-tabula-border bg-tabula-surface text-tabula-text'
                            "
                        >
                            <input
                                v-model="selectedFormat"
                                type="radio"
                                :value="fmt.key"
                                :data-tabula-export-format="fmt.key"
                                class="h-3.5 w-3.5 text-tabula-accent"
                            />
                            <span>{{ fmt.label }}</span>
                        </label>
                    </div>
                </div>

                <div
                    v-if="selectedFormat === 'xlsx' && xlsxLayouts.length > 1"
                    data-tabula-export-layout-group
                    class="space-y-1.5"
                >
                    <span class="block text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'exports.xlsx_layout') }}
                    </span>
                    <div class="flex flex-col gap-1.5 sm:flex-row sm:flex-wrap">
                        <label
                            v-for="layoutOpt in xlsxLayouts"
                            :key="layoutOpt.key"
                            class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded border px-2.5 py-1 text-xs"
                            :class="
                                selectedXlsxLayout === layoutOpt.key
                                    ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                    : 'border-tabula-border bg-tabula-surface text-tabula-text'
                            "
                        >
                            <input
                                v-model="selectedXlsxLayout"
                                type="radio"
                                :value="layoutOpt.key"
                                :data-tabula-export-layout="layoutOpt.key"
                                class="h-3.5 w-3.5 text-tabula-accent"
                            />
                            <span>{{ layoutOpt.label }}</span>
                        </label>
                    </div>
                </div>

                <div v-if="allowScopeSelection" class="space-y-1.5">
                    <span class="block text-xs font-medium text-tabula-muted">Rows</span>
                    <div class="flex flex-col gap-1.5 sm:flex-row sm:flex-wrap">
                        <label class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded border border-tabula-border px-2.5 py-1 text-xs">
                            <input
                                v-model="selectedScope"
                                type="radio"
                                value="filtered"
                                data-tabula-export-scope="filtered"
                                class="h-3.5 w-3.5 text-tabula-accent"
                                @change="showedSelectedScopeFallback = false"
                            />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'exports.scope_filtered') }}</span>
                        </label>

                        <label
                            class="inline-flex min-h-8 items-center gap-2 rounded border border-tabula-border px-2.5 py-1 text-xs"
                            :class="props.table.selectedCount.value === 0 ? 'cursor-not-allowed opacity-50' : 'cursor-pointer'"
                        >
                            <input
                                v-model="selectedScope"
                                type="radio"
                                value="selected"
                                data-tabula-export-scope="selected"
                                :disabled="props.table.selectedCount.value === 0"
                                class="h-3.5 w-3.5 text-tabula-accent"
                                @change="showedSelectedScopeFallback = false"
                            />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'exports.scope_selected') }} ({{ props.table.selectedCount.value }})</span>
                        </label>

                        <label class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded border border-tabula-border px-2.5 py-1 text-xs">
                            <input
                                v-model="selectedScope"
                                type="radio"
                                value="page"
                                data-tabula-export-scope="page"
                                class="h-3.5 w-3.5 text-tabula-accent"
                                @change="showedSelectedScopeFallback = false"
                            />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'exports.scope_page') }}</span>
                        </label>
                    </div>
                    <p
                        v-if="showedSelectedScopeFallback"
                        data-tabula-ai-prefill-scope-fallback
                        class="text-[11px] text-amber-700 dark:text-amber-300"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'ai.prefill_selected_scope_fallback') }}
                    </p>
                </div>

                <div v-if="allowColumnSelection" class="space-y-1.5">
                    <span class="block text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'exports.columns') }}
                    </span>
                    <div class="grid max-h-40 grid-cols-2 gap-1.5 overflow-y-auto rounded-md border border-tabula-border p-2.5">
                        <label
                            v-for="col in props.table.schema.value.columns"
                            :key="col.key"
                            class="flex cursor-pointer items-center gap-2 text-xs text-tabula-text"
                        >
                            <input
                                type="checkbox"
                                :checked="selectedColumns.includes(col.key)"
                                :data-tabula-export-col="col.key"
                                class="h-4 w-4 rounded border-tabula-border text-tabula-accent"
                                @change="toggleColumn(col.key)"
                            />
                            <span class="truncate">{{ col.label }}</span>
                        </label>
                    </div>
                </div>

                <div
                    v-if="props.table.exportState.value.status === 'queued'"
                    data-tabula-export-progress
                    role="status"
                    class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
                >
                    <p class="text-xs font-medium text-tabula-text">
                        {{
                            translate(props.table.schema.value, plugin.t, 'exports.processing', {
                                processed: String(props.table.exportState.value.processedRows),
                                total: String(props.table.exportState.value.totalRows ?? '?'),
                            })
                        }}
                    </p>
                    <div class="h-2 w-full overflow-hidden rounded-full bg-tabula-border">
                        <div
                            class="h-full bg-tabula-accent transition-all"
                            :style="{ width: `${progressPercent}%` }"
                        />
                    </div>
                </div>

                <div
                    v-else-if="props.table.exportState.value.status === 'ready'"
                    data-tabula-export-ready
                    role="status"
                    class="flex items-center justify-between gap-3 rounded-md border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-100"
                >
                    <span class="font-medium">
                        {{ translate(props.table.schema.value, plugin.t, 'exports.ready') }}
                    </span>
                    <button
                        v-if="safeReadyUrl"
                        type="button"
                        data-tabula-export-download
                        class="inline-flex min-h-8 items-center gap-1.5 rounded bg-emerald-700 px-3 py-1 font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="props.table.downloadReadyExport()"
                    >
                        <component :is="downloadIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'exports.download') }}</span>
                    </button>
                </div>

                <p
                    v-else-if="props.table.exportState.value.status === 'failed' && props.table.exportState.value.error"
                    role="alert"
                    class="rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
                >
                    {{ props.table.exportState.value.error }}
                </p>

                <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onClose"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'actions.close') }}
                    </button>
                    <button
                        type="button"
                        data-tabula-export-submit
                        :disabled="
                            props.table.exportState.value.status === 'downloading' ||
                            props.table.exportState.value.status === 'queued' ||
                            (allowColumnSelection && selectedColumns.length === 0)
                        "
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                        @click="onStartExport"
                    >
                        <component :is="downloadIcon" class="h-3.5 w-3.5" />
                        <span>
                            {{
                                props.table.exportState.value.status === 'downloading'
                                    ? translate(props.table.schema.value, plugin.t, 'actions.processing')
                                    : translate(props.table.schema.value, plugin.t, 'exports.label')
                            }}
                        </span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
