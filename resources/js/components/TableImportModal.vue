<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, defineAsyncComponent, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ImportDetectedSheet, ImportPreviewError } from '../types/wire'
import { computeProgressPercent } from '../utils/progress'

const TableAiImportSuggestions = defineAsyncComponent(
    () => import('@tabula/components/TableAiImportSuggestions.vue'),
)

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
const downloadIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const uploadIcon = computed(() => resolveIcon('upload', plugin.icons))

const dialogRef = useTemplateRef<HTMLElement>('importDialogEl')
const selectedFile = shallowRef<File | null>(null)
const skipInvalid = shallowRef(true)

useDialogFocusTrap(
    computed(() => props.open),
    dialogRef,
    () => emit('close'),
)

watch(
    () => props.open,
    (isOpen) => {
        props.table.registerActiveOverlay('import-modal', isOpen)
        if (isOpen) {
            skipInvalid.value = props.table.importState.value.skipInvalidRows
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('import-modal', false)
})

const acceptAttr = computed(() => {
    const formats = props.table.schema.value.imports?.formats ?? ['csv', 'xlsx']
    return formats.map((fmt) => (fmt.startsWith('.') ? fmt : `.${fmt}`)).join(',')
})

const importColumns = computed(() => props.table.schema.value.imports?.columns ?? [])

const supportsXlsxImport = computed(
    () => props.table.schema.value.imports?.formats.includes('xlsx') ?? false,
)

const detectedSheets = computed<readonly ImportDetectedSheet[]>(
    () => props.table.importState.value.preview?.detected_sheets ?? [],
)

const showDetectedSheets = computed(() => detectedSheets.value.length > 1)

const showCsvCompanionNotice = computed(() => {
    const preview = props.table.importState.value.preview
    const companionCount = props.table.schema.value.imports?.companion_sheets?.length ?? 0
    return preview !== null && companionCount > 0 && preview.detected_delimiter !== 'xlsx'
})

const visiblePreviewErrors = computed<readonly ImportPreviewError[]>(() =>
    (props.table.importState.value.preview?.errors ?? []).slice(0, 25),
)

const progressPercent = computed(() => {
    const state = props.table.importState.value
    return computeProgressPercent(state.processedRows, state.totalRows)
})

function getActiveSlotHeaders(colKey: string): readonly string[] | null {
    const headers = props.table.importState.value.slotMappings[colKey]
    return headers && headers.length >= 1 ? headers : null
}

function getDetectedSlotHeaders(colKey: string): readonly string[] | null {
    const headers = props.table.importState.value.preview?.detected_slot_mappings?.[colKey]
    return headers && headers.length >= 1 ? headers : null
}

function formatSlotSummary(colKey: string): string {
    const headers = getActiveSlotHeaders(colKey)
    if (!headers) {
        return ''
    }
    const first = headers[0] ?? ''
    const last = headers[headers.length - 1] ?? ''
    const range = headers.length === 1 ? first : `${first} – ${last}`
    return translate(props.table.schema.value, plugin.t, 'imports.slot_columns_merged', {
        count: headers.length,
        range,
        first,
        last,
    })
}

function switchToSingleColumnMapping(colKey: string): void {
    const next = { ...props.table.importState.value.slotMappings }
    delete next[colKey]
    props.table.setImportSlotMappings(next)
}

function restoreSlotMapping(colKey: string): void {
    const detected = getDetectedSlotHeaders(colKey)
    if (!detected) {
        return
    }
    props.table.setImportSlotMappings({
        ...props.table.importState.value.slotMappings,
        [colKey]: [...detected],
    })
}

function formatErrorLocation(err: ImportPreviewError): string {
    return err.sheet ? `${err.sheet}!Row ${err.row}` : `Row ${err.row}`
}

function sheetBadgeClass(role: ImportDetectedSheet['role']): string {
    if (role === 'primary') {
        return 'border-tabula-accent/40 bg-tabula-accent/10 text-tabula-text'
    }
    if (role === 'lookup' || role === 'ignored') {
        return 'border-tabula-border bg-tabula-surface text-tabula-muted'
    }
    return 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
}

function onFileChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    selectedFile.value = target.files?.[0] ?? null
}

async function onPreview(): Promise<void> {
    if (!selectedFile.value) {
        return
    }
    await props.table.uploadImportPreview(selectedFile.value)
}

function onMappingChange(colKey: string, event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    props.table.setImportMapping({
        ...props.table.importState.value.mapping,
        [colKey]: target.value,
    })
}

async function onCommit(): Promise<void> {
    await props.table.commitImport(skipInvalid.value)
}

function onReset(): void {
    selectedFile.value = null
    props.table.resetImport()
}

function onClose(): void {
    props.table.cancelImportPolling()
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-import-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="importDialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-import-modal-title"
            class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
            :class="props.ui?.modal"
        >
            <div class="flex items-start justify-between gap-3">
                <h3 id="tabula-import-modal-title" class="text-base font-semibold">
                    {{ translate(props.table.schema.value, plugin.t, 'imports.label') }}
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

            <p
                v-if="props.table.importState.value.error"
                role="alert"
                class="mt-3 rounded-md bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
            >
                {{ props.table.importState.value.error }}
            </p>

            <ul
                v-if="Object.keys(props.table.importState.value.validationErrors).length > 0"
                role="alert"
                class="mt-2 list-disc space-y-1 rounded-md bg-rose-50 px-6 py-2 text-xs text-tabula-danger dark:bg-rose-950/40"
            >
                <li
                    v-for="(messages, fieldKey) in props.table.importState.value.validationErrors"
                    :key="fieldKey"
                >
                    <span class="font-medium">{{ fieldKey }}:</span> {{ messages[0] }}
                </li>
            </ul>

            <!-- Step 1: Upload & Template -->
            <div v-if="props.table.importState.value.step === 'upload'" data-tabula-import-step="upload" class="mt-4 space-y-4">
                <div class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3">
                    <div class="text-xs text-tabula-muted">
                        <p class="font-medium text-tabula-text">Start with a template</p>
                        <p v-if="props.table.schema.value.imports">
                            Max {{ props.table.schema.value.imports.max_rows }} rows ({{ props.table.schema.value.imports.max_file_size_kb }} KB)
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-tabula-import-template
                            class="inline-flex min-h-8 items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="props.table.downloadImportTemplate()"
                        >
                            <component :is="downloadIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'imports.download_template') }}</span>
                        </button>
                        <button
                            v-if="supportsXlsxImport"
                            type="button"
                            data-tabula-import-template-xlsx
                            class="inline-flex min-h-8 items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="props.table.downloadImportTemplate('xlsx')"
                        >
                            <component :is="downloadIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'imports.download_template_xlsx') }}</span>
                        </button>
                    </div>
                </div>

                <div class="flex flex-col gap-1.5">
                    <label :for="`tabula-import-file-${props.table.schema.value.name}`" class="text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.upload') }}
                    </label>
                    <input
                        :id="`tabula-import-file-${props.table.schema.value.name}`"
                        type="file"
                        :accept="acceptAttr"
                        data-tabula-import-file
                        class="block w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs text-tabula-text file:me-3 file:rounded file:border-0 file:bg-tabula-surface-subtle file:px-2.5 file:py-1 file:text-xs file:font-medium file:text-tabula-text"
                        @change="onFileChange"
                    />
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onClose"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                    </button>
                    <button
                        type="button"
                        data-tabula-import-preview-btn
                        :disabled="selectedFile === null || props.table.importState.value.status === 'uploading'"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onPreview"
                    >
                        <component :is="uploadIcon" class="h-3.5 w-3.5" />
                        <span>
                            {{
                                props.table.importState.value.status === 'uploading'
                                    ? translate(props.table.schema.value, plugin.t, 'actions.processing')
                                    : translate(props.table.schema.value, plugin.t, 'imports.preview')
                            }}
                        </span>
                    </button>
                </div>
            </div>

            <!-- Step 2: Preview & Column Mapping -->
            <div
                v-else-if="props.table.importState.value.step === 'preview' && props.table.importState.value.preview"
                data-tabula-import-step="preview"
                class="mt-4 space-y-4"
            >
                <div
                    data-tabula-import-summary
                    class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3 text-xs"
                >
                    <div class="flex flex-wrap items-center gap-3">
                        <span class="font-medium text-emerald-700 dark:text-emerald-300">
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.valid_rows', {
                                    count: String(props.table.importState.value.preview.valid_rows),
                                })
                            }}
                        </span>
                        <span
                            v-if="props.table.importState.value.preview.invalid_rows > 0"
                            class="font-medium text-tabula-danger"
                        >
                            {{
                                translate(props.table.schema.value, plugin.t, 'imports.invalid_rows', {
                                    count: String(props.table.importState.value.preview.invalid_rows),
                                })
                            }}
                        </span>
                        <span class="text-tabula-muted">
                            {{ props.table.importState.value.preview.detected_encoding }} · "{{ props.table.importState.value.preview.detected_delimiter }}"
                        </span>
                    </div>

                    <button
                        v-if="props.table.importState.value.errorReportUrl"
                        type="button"
                        data-tabula-import-error-report
                        class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-danger hover:bg-rose-50 dark:hover:bg-rose-950/30"
                        @click="props.table.downloadImportErrorReport()"
                    >
                        <component :is="downloadIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'imports.download_errors') }}</span>
                    </button>
                </div>

                <div
                    v-if="showDetectedSheets"
                    data-tabula-import-sheets
                    class="space-y-1.5 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
                >
                    <p class="text-xs font-semibold text-tabula-text">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.workbook_sheets') }}
                    </p>
                    <div class="flex flex-wrap gap-1.5">
                        <span
                            v-for="sheet in detectedSheets"
                            :key="sheet.name"
                            :data-tabula-import-sheet="sheet.name"
                            class="inline-flex items-center gap-1.5 rounded-md border px-2 py-1 text-xs"
                            :class="sheetBadgeClass(sheet.role)"
                        >
                            <span class="font-medium">{{ sheet.name }}</span>
                            <span class="text-tabula-muted">
                                · {{ translate(props.table.schema.value, plugin.t, `imports.sheet_roles.${sheet.role}`) }}
                            </span>
                            <template v-if="sheet.role !== 'lookup' && sheet.role !== 'ignored'">
                                <span class="text-emerald-700 dark:text-emerald-300">
                                    · {{ translate(props.table.schema.value, plugin.t, 'imports.valid_rows', { count: String(sheet.valid_rows) }) }}
                                </span>
                                <span v-if="sheet.invalid_rows > 0" class="font-medium text-tabula-danger">
                                    · {{ translate(props.table.schema.value, plugin.t, 'imports.invalid_rows', { count: String(sheet.invalid_rows) }) }}
                                </span>
                            </template>
                        </span>
                    </div>
                </div>

                <p
                    v-if="showCsvCompanionNotice"
                    data-tabula-import-csv-notice
                    role="status"
                    class="rounded-md border border-amber-300/70 bg-amber-50/70 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/60 dark:bg-amber-950/30 dark:text-amber-200"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'imports.csv_child_sheet_notice') }}
                </p>

                <TableAiImportSuggestions
                    v-if="props.table.ai?.canImportAssist.value"
                    :table="props.table"
                    :ui="props.ui"
                />

                <div v-if="importColumns.length > 0" class="space-y-2">
                    <p class="text-xs font-semibold text-tabula-text">Column mapping</p>
                    <div class="space-y-2 rounded-md border border-tabula-border p-3">
                        <div
                            v-for="col in importColumns"
                            :key="col.key"
                            class="grid grid-cols-1 items-center gap-2 sm:grid-cols-2"
                        >
                            <label
                                :for="getActiveSlotHeaders(col.key) === null ? `tabula-import-map-${col.key}` : undefined"
                                class="text-xs font-medium text-tabula-text"
                            >
                                {{ col.label }}
                                <span v-if="col.required" class="text-tabula-danger">*</span>
                            </label>
                            <div
                                v-if="getActiveSlotHeaders(col.key) !== null"
                                :data-tabula-import-slot-group="col.key"
                                class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-accent/40 bg-tabula-accent/10 px-2.5 py-1 text-xs"
                            >
                                <span class="font-medium text-tabula-text">
                                    {{ formatSlotSummary(col.key) }}
                                </span>
                                <button
                                    type="button"
                                    :data-tabula-import-slot-toggle="col.key"
                                    class="shrink-0 font-medium text-tabula-accent underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="switchToSingleColumnMapping(col.key)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.use_single_column_mapping') }}
                                </button>
                            </div>
                            <div v-else class="flex items-center gap-2">
                                <select
                                    :id="`tabula-import-map-${col.key}`"
                                    :data-tabula-import-map="col.key"
                                    :value="props.table.importState.value.mapping[col.key] ?? ''"
                                    class="min-h-8 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text"
                                    @change="onMappingChange(col.key, $event)"
                                >
                                    <option value="">— Unmapped —</option>
                                    <option
                                        v-for="header in props.table.importState.value.preview.headers"
                                        :key="header"
                                        :value="header"
                                    >
                                        {{ header }}
                                    </option>
                                </select>
                                <button
                                    v-if="getDetectedSlotHeaders(col.key) !== null"
                                    type="button"
                                    :data-tabula-import-slot-restore="col.key"
                                    class="shrink-0 text-xs font-medium text-tabula-accent underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="restoreSlotMapping(col.key)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.use_slot_mapping') }}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div
                    v-if="visiblePreviewErrors.length > 0"
                    data-tabula-import-errors
                    class="max-h-48 overflow-y-auto rounded-md border border-rose-200 dark:border-rose-900/60"
                >
                    <table class="w-full border-collapse text-start text-xs">
                        <thead class="sticky top-0 bg-rose-50 text-tabula-danger dark:bg-rose-950/60">
                            <tr>
                                <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.error_location') }}
                                </th>
                                <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.error_field') }}
                                </th>
                                <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">
                                    {{ translate(props.table.schema.value, plugin.t, 'imports.error_message') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-rose-100 bg-tabula-surface dark:divide-rose-950/60">
                            <tr
                                v-for="(err, idx) in visiblePreviewErrors"
                                :key="`${idx}-${err.sheet ?? ''}-${err.row}-${err.field}`"
                            >
                                <td class="whitespace-nowrap px-2.5 py-1.5 font-mono text-[11px] text-tabula-text">
                                    {{ formatErrorLocation(err) }}
                                </td>
                                <td class="whitespace-nowrap px-2.5 py-1.5 font-medium text-tabula-text">
                                    {{ err.field }}
                                </td>
                                <td class="px-2.5 py-1.5 text-tabula-muted">
                                    {{ err.message }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <label class="flex items-center gap-2 text-xs font-medium text-tabula-text">
                    <input
                        v-model="skipInvalid"
                        type="checkbox"
                        data-tabula-import-skip-invalid
                        class="h-4 w-4 rounded border-tabula-border text-tabula-accent"
                    />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'imports.skip_invalid') }}</span>
                </label>

                <div class="flex items-center justify-between gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                        @click="onReset"
                    >
                        Back
                    </button>
                    <button
                        type="button"
                        data-tabula-import-commit-btn
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onCommit"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'imports.commit') }}
                    </button>
                </div>
            </div>

            <!-- Step 3: Commit & Progress / Completed / Failed -->
            <div v-else data-tabula-import-step="result" class="mt-4 space-y-4">
                <div
                    v-if="props.table.importState.value.step === 'committing'"
                    role="status"
                    class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
                >
                    <p class="text-xs font-medium text-tabula-text">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.processing') }}
                        <span v-if="props.table.importState.value.totalRows !== null">
                            ({{ props.table.importState.value.processedRows }} / {{ props.table.importState.value.totalRows }})
                        </span>
                    </p>
                    <div class="h-2 w-full overflow-hidden rounded-full bg-tabula-border">
                        <div
                            class="h-full bg-tabula-accent transition-all"
                            :style="{ width: `${progressPercent}%` }"
                        />
                    </div>
                </div>

                <div
                    v-else-if="props.table.importState.value.step === 'completed'"
                    data-tabula-import-completed
                    role="status"
                    class="space-y-2 rounded-md border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-100"
                >
                    <p class="font-semibold">
                        {{ translate(props.table.schema.value, plugin.t, 'imports.completed') }}
                    </p>
                    <p>
                        Imported: {{ props.table.importState.value.imported }} ·
                        Updated: {{ props.table.importState.value.updated }} ·
                        Skipped: {{ props.table.importState.value.skipped }}
                    </p>
                    <button
                        v-if="props.table.importState.value.errorReportUrl"
                        type="button"
                        data-tabula-import-error-report
                        class="inline-flex min-h-8 items-center gap-1 rounded border border-current px-2.5 py-1 font-medium"
                        @click="props.table.downloadImportErrorReport()"
                    >
                        <component :is="downloadIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'imports.download_errors') }}</span>
                    </button>
                </div>

                <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                        @click="onReset"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'quick_create.reset') }}
                    </button>
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90"
                        @click="onClose"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'actions.close') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
