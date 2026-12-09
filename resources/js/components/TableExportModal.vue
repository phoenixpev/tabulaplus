<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    onScopeDispose,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { isExportReasonSatisfied } from '../composables/useTableExport'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    ExportGovernanceHintSchema,
    ExportGovernanceSchema,
    ExportReasonSchema,
    RedactionStrategy,
    XlsxMultiSelectMode,
} from '../types/schema'
import type { AiExportPrefill } from '../types/wire'
import { computeProgressPercent } from '../utils/progress'
import { sanitizeSafeUrl } from '../utils/url'

const TableExportGovernancePanel = defineAsyncComponent(
    () => import('@tabula/components/TableExportGovernancePanel.vue'),
)

const REDACTION_BADGE_KEYS: Record<Exclude<RedactionStrategy, 'allow'>, string> = {
    mask: 'exports.governance.redaction_mask',
    partial_mask: 'exports.governance.redaction_partial_mask',
    hash: 'exports.governance.redaction_hash',
    omit: 'exports.governance.redaction_omit',
    static: 'exports.governance.redaction_static',
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    prefill?: AiExportPrefill | null | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'clear-prefill': []
    'schedule-export': [payload: { format: string; columns: string[] }]
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const downloadIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const dialogRef = useTemplateRef<HTMLElement>('exportDialogEl')
const selectedFormat = shallowRef<string>('csv')
const selectedXlsxLayout = shallowRef<XlsxMultiSelectMode | undefined>(undefined)
const selectedScope = shallowRef<'filtered' | 'selected' | 'page'>('filtered')
const selectedColumns = ref<string[]>([])
const reasonCode = shallowRef('')
const reasonNote = shallowRef('')
const isPrefillBannerVisible = shallowRef(false)
const showedSelectedScopeFallback = shallowRef(false)
const hasPrefillXlsxLayout = shallowRef(false)

const rawGovernance = computed<ExportGovernanceSchema | ExportGovernanceHintSchema | null>(
    () => props.table.schema.value.exports?.governance ?? null,
)

function isFullGovernanceSchema(
    value: ExportGovernanceSchema | ExportGovernanceHintSchema | null,
): value is ExportGovernanceSchema {
    return (
        value !== null &&
        typeof value === 'object' &&
        'column_redactions' in value &&
        value.column_redactions !== null &&
        typeof value.column_redactions === 'object'
    )
}

function isFullReasonSchema(
    value: ExportReasonSchema | { required: boolean; [key: string]: unknown } | null | undefined,
): value is ExportReasonSchema {
    return (
        value !== null &&
        value !== undefined &&
        typeof value === 'object' &&
        'presets' in value &&
        Array.isArray(value.presets)
    )
}

const governance = computed<ExportGovernanceSchema | null>(() =>
    isFullGovernanceSchema(rawGovernance.value) ? rawGovernance.value : null,
)

function getColumnRedaction(key: string): Exclude<RedactionStrategy, 'allow'> | null {
    const strategy = governance.value?.column_redactions[key]
    return strategy && strategy !== 'allow' ? strategy : null
}

function isColumnOmitted(key: string): boolean {
    return governance.value?.column_redactions[key] === 'omit'
}

function getColumnRedactionLabel(key: string): string {
    const strategy = getColumnRedaction(key)
    if (!strategy) {
        return ''
    }
    return translate(props.table.schema.value, plugin.t, REDACTION_BADGE_KEYS[strategy])
}

const formats = computed(
    () =>
        props.table.schema.value.exports?.formats ?? [
            { key: 'csv', label: 'CSV' },
            { key: 'xlsx', label: 'Excel (XLSX)' },
        ],
)

const xlsxLayouts = computed(() => props.table.schema.value.exports?.xlsx_layouts ?? [])

const defaultXlsxLayout = computed<XlsxMultiSelectMode | undefined>(
    () => props.table.schema.value.exports?.default_xlsx_layout ?? xlsxLayouts.value[0]?.key,
)

const showXlsxLayoutSelector = computed(
    () => selectedFormat.value === 'xlsx' && xlsxLayouts.value.length > 1,
)

const allowColumnSelection = computed(
    () => props.table.schema.value.exports?.allow_column_selection ?? true,
)

const allowScopeSelection = computed(
    () => props.table.schema.value.exports?.allow_scope_selection ?? true,
)

const estimatedExportRowCount = computed<number | null>(() => {
    if (selectedScope.value === 'selected') {
        return props.table.selectedCount.value
    }
    if (selectedScope.value === 'page') {
        return props.table.rows.value.length
    }
    const total = props.table.meta.value.total
    return typeof total === 'number' ? total : null
})

const requiresDlpReason = computed<boolean>(() =>
    Boolean(rawGovernance.value?.reason?.required),
)

const isReasonValid = computed<boolean>(() => {
    const reason = governance.value?.reason
    if (!isFullReasonSchema(reason)) {
        return true
    }
    return isExportReasonSatisfied(reason, reasonCode.value, reasonNote.value)
})

const hasInlineReasonFieldErrors = computed<boolean>(() => {
    const fieldErrors = props.table.exportState.value.fieldErrors
    if (!fieldErrors) {
        return false
    }
    return Boolean(
        (fieldErrors['reason_code'] && fieldErrors['reason_code'].length > 0) ||
            (fieldErrors['reason_note'] && fieldErrors['reason_note'].length > 0),
    )
})

function getVisibleColumnIds(): string[] {
    return props.table.table
        .getVisibleLeafColumns()
        .map((col) => col.id)
        .filter((id) => !isColumnOmitted(id))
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
            const intersected = prefill.columns.filter(
                (key) => validKeys.has(key) && !isColumnOmitted(key),
            )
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
        hasPrefillXlsxLayout.value = true
    } else {
        selectedXlsxLayout.value = defaultXlsxLayout.value
        hasPrefillXlsxLayout.value = false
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
            hasPrefillXlsxLayout.value = false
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
            } else {
                selectedColumns.value = selectedColumns.value.filter(
                    (id) => !isColumnOmitted(id),
                )
            }
            selectedXlsxLayout.value = defaultXlsxLayout.value
        }
    },
    { immediate: true },
)

watch(
    () => governance.value?.column_redactions,
    () => {
        if (selectedColumns.value.some((id) => isColumnOmitted(id))) {
            selectedColumns.value = selectedColumns.value.filter((id) => !isColumnOmitted(id))
        }
    },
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
    if (isColumnOmitted(key)) {
        return
    }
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
    hasPrefillXlsxLayout.value = false
    emit('clear-prefill')
}

async function onStartExport(): Promise<void> {
    const reasonConfig = isFullReasonSchema(governance.value?.reason)
        ? governance.value.reason
        : null
    const includeXlsxLayout =
        selectedXlsxLayout.value !== undefined &&
        (showXlsxLayoutSelector.value ||
            (selectedFormat.value === 'xlsx' &&
                hasPrefillXlsxLayout.value &&
                xlsxLayouts.value.length > 0))

    await props.table.startExport({
        format: selectedFormat.value,
        scope: selectedScope.value,
        ...(allowColumnSelection.value ? { columns: selectedColumns.value } : {}),
        ...(includeXlsxLayout ? { xlsxLayout: selectedXlsxLayout.value } : {}),
        ...(reasonConfig
            ? {
                  ...(reasonConfig.presets.length > 0 || reasonCode.value !== ''
                      ? { reasonCode: reasonCode.value || null }
                      : {}),
                  reasonNote: reasonNote.value || null,
              }
            : {}),
    })
}

function onClose(): void {
    props.table.cancelExportPolling()
    isPrefillBannerVisible.value = false
    showedSelectedScopeFallback.value = false
    hasPrefillXlsxLayout.value = false
    emit('clear-prefill')
    emit('close')
}

function onScheduleExport(): void {
    props.table.cancelExportPolling()
    isPrefillBannerVisible.value = false
    showedSelectedScopeFallback.value = false
    hasPrefillXlsxLayout.value = false
    emit('schedule-export', {
        format: selectedFormat.value,
        columns: allowColumnSelection.value ? [...selectedColumns.value] : [],
    })
    emit('clear-prefill')
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-export-modal
        :dir="props.table.schema.value.dir"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="exportDialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-export-modal-title"
            class="max-h-[90vh] w-full max-w-lg overflow-y-auto rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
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

                <fieldset
                    v-if="showXlsxLayoutSelector"
                    data-tabula-export-layout-group
                    class="space-y-1.5"
                >
                    <legend class="block text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'exports.xlsx_layout') }}
                    </legend>
                    <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-2">
                        <label
                            v-for="layout in xlsxLayouts"
                            :key="layout.key"
                            class="flex cursor-pointer items-start gap-2 rounded-md border px-2.5 py-2 text-xs transition-colors"
                            :class="
                                selectedXlsxLayout === layout.key
                                    ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                    : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                            "
                        >
                            <input
                                v-model="selectedXlsxLayout"
                                type="radio"
                                :name="`tabula-export-layout-${props.table.schema.value.name}`"
                                :value="layout.key"
                                :data-tabula-export-layout="layout.key"
                                class="mt-0.5 h-3.5 w-3.5 shrink-0 text-tabula-accent"
                            />
                            <span class="min-w-0">
                                <span class="block font-medium">
                                    {{
                                        layout.label ||
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            `exports.layouts.${layout.key}`,
                                        )
                                    }}
                                </span>
                                <span
                                    v-if="layout.description"
                                    class="mt-0.5 block text-[11px] font-normal text-tabula-muted"
                                >
                                    {{ layout.description }}
                                </span>
                            </span>
                        </label>
                    </div>
                </fieldset>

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
                            class="flex items-center gap-2 text-xs text-tabula-text"
                            :class="isColumnOmitted(col.key) ? 'cursor-not-allowed opacity-60' : 'cursor-pointer'"
                        >
                            <input
                                type="checkbox"
                                :checked="!isColumnOmitted(col.key) && selectedColumns.includes(col.key)"
                                :disabled="isColumnOmitted(col.key)"
                                :aria-describedby="
                                    getColumnRedaction(col.key)
                                        ? `tabula-export-col-redaction-${col.key}`
                                        : undefined
                                "
                                :data-tabula-export-col="col.key"
                                class="h-4 w-4 rounded border-tabula-border text-tabula-accent"
                                @change="toggleColumn(col.key)"
                            />
                            <span class="truncate">{{ col.label }}</span>
                            <span
                                v-if="getColumnRedaction(col.key)"
                                :id="`tabula-export-col-redaction-${col.key}`"
                                :data-tabula-export-redaction-badge="getColumnRedaction(col.key)"
                                class="ms-auto shrink-0 rounded px-1.5 py-0.5 text-[10px] font-medium"
                                :class="
                                    isColumnOmitted(col.key)
                                        ? 'border border-tabula-border bg-tabula-surface-subtle text-tabula-muted'
                                        : 'border border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-100'
                                "
                            >
                                {{ getColumnRedactionLabel(col.key) }}
                            </span>
                        </label>
                    </div>
                </div>

                <TableExportGovernancePanel
                    v-if="governance"
                    v-model:reason-code="reasonCode"
                    v-model:reason-note="reasonNote"
                    :schema="props.table.schema.value"
                    :governance="governance"
                    :export-state="props.table.exportState.value"
                    :quota-buckets="props.table.dynamic.value.export_quota"
                    :selected-scope="selectedScope"
                    :selected-columns="selectedColumns"
                    :estimated-row-count="estimatedExportRowCount"
                    :allow-column-selection="allowColumnSelection"
                    @check-status="props.table.checkExportStatus()"
                />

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
                    v-else-if="
                        props.table.exportState.value.status === 'failed' &&
                        props.table.exportState.value.error &&
                        !(governance && (props.table.exportState.value.quotaExceeded || hasInlineReasonFieldErrors))
                    "
                    role="alert"
                    class="rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
                >
                    {{ props.table.exportState.value.error }}
                </p>

                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-tabula-border pt-3">
                    <button
                        v-if="props.table.schema.value.capabilities.scheduled_reports === true"
                        type="button"
                        data-tabula-export-to-schedule
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md px-2 py-1.5 text-xs font-medium text-tabula-accent hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onScheduleExport"
                    >
                        <component :is="clockIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'scheduled_reports.schedule_from_export') }}</span>
                    </button>

                    <div class="ms-auto flex items-center gap-2">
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
                                props.table.exportState.value.status === 'pending_approval' ||
                                (allowColumnSelection && selectedColumns.length === 0) ||
                                !isReasonValid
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
    </div>
</template>
