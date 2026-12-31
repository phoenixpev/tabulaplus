<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    onScopeDispose,
    ref,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type ComponentPublicInstance,
} from 'vue'
import { useClipboardCopy } from '../composables/useClipboardCopy'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { isExportReasonSatisfied } from '../composables/useTableExport'
import { useTableFeeds } from '../composables/useTableFeeds'
import { formatDate, translate, translateWithFallback } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { createDefaultHttpClient } from '../transports/httpClient'
import { getServerTableRuntimeBridge } from '../transports/types'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    ExportGovernanceHintSchema,
    ExportGovernanceSchema,
    ExportReasonSchema,
    FeedFormat,
    PdfOrientation,
    PdfPaperSize,
    RedactionStrategy,
    XlsxMultiSelectMode,
} from '../types/schema'
import type { TableHttpClient } from '../types/transport'
import type { AiExportPrefill, FeedStatus } from '../types/wire'
import { isElementRtl, resolveEffectiveDir } from '../utils/dom'
import { computeProgressPercent } from '../utils/progress'
import { cleanFilterMap } from '../utils/queryState'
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
const copyIcon = computed(() => resolveIcon('copy', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const hasExports = computed<boolean>(() => props.table.schema.value.capabilities.exports === true)
const feedsSchema = computed(() => props.table.schema.value.feeds ?? null)
const hasFeeds = computed<boolean>(
    () =>
        props.table.schema.value.capabilities.feeds === true &&
        feedsSchema.value != null,
)
const showTabs = computed<boolean>(() => hasExports.value && hasFeeds.value)
const canCreateFeed = computed<boolean>(() => feedsSchema.value?.can_create !== false)

const fallbackHttpClient = plugin.httpClient ?? createDefaultHttpClient()
const feedsHttpClient = computed<TableHttpClient>(
    () => getServerTableRuntimeBridge<TCells>(props.table)?.httpClient ?? fallbackHttpClient,
)
const feedsController = useTableFeeds({
    endpoints: () => props.table.endpoints.value,
    schema: () => props.table.schema.value,
    httpClient: feedsHttpClient,
    pluginTranslator: plugin.t,
})

const feedUrlCopy = useClipboardCopy()
const webcalUrlCopy = useClipboardCopy()

const modalTitleId = useId()
const exportTabId = useId()
const feedsTabId = useId()
const exportPanelId = useId()
const feedsPanelId = useId()
const formatGroupName = useId()
const layoutGroupName = useId()
const scopeGroupName = useId()
const pdfPaperId = useId()
const pdfOrientationId = useId()
const redactionIdPrefix = useId()
const feedNameId = useId()
const feedFormatId = useId()
const feedTtlId = useId()
const feedIcsHelpId = useId()

const activeTab = shallowRef<'export' | 'feeds'>(
    !hasExports.value && hasFeeds.value ? 'feeds' : 'export',
)
const exportTabBtnRef = useTemplateRef<HTMLButtonElement>('exportTabBtnEl')
const feedsTabBtnRef = useTemplateRef<HTMLButtonElement>('feedsTabBtnEl')
const feedNameInputRef = useTemplateRef<HTMLInputElement>('feedNameInputEl')

const pendingRevokeFeedId = shallowRef<string | null>(null)
const feedsAnnouncement = shallowRef('')
const revokeBtnRefs = new Map<string, HTMLButtonElement>()
const confirmRevokeBtnRefs = new Map<string, HTMLButtonElement>()
const feedItemRefs = new Map<string, HTMLElement>()

const dialogRef = useTemplateRef<HTMLElement>('exportDialogEl')
const selectedFormat = shallowRef<string>('csv')
const selectedXlsxLayout = shallowRef<XlsxMultiSelectMode | undefined>(undefined)
const selectedPdfPaper = shallowRef<PdfPaperSize>('a4')
const selectedPdfOrientation = shallowRef<PdfOrientation>('auto')
const selectedScope = shallowRef<'filtered' | 'selected' | 'page'>('filtered')
const selectedColumns = ref<string[]>([])
const reasonCode = shallowRef('')
const reasonNote = shallowRef('')
const isPrefillBannerVisible = shallowRef(false)
const showedSelectedScopeFallback = shallowRef(false)
const hasPrefillXlsxLayout = shallowRef(false)

const feedName = shallowRef('')
const feedFormat = shallowRef<FeedFormat>('csv')
const feedTtlDays = shallowRef<number>(90)
const feedColumns = ref<string[]>([])

const availableFeedFormats = computed<readonly FeedFormat[]>(
    () => feedsSchema.value?.formats ?? ['ics', 'csv', 'json'],
)
const isIcsUnavailable = computed<boolean>(
    () => feedsSchema.value?.has_calendar_source === false,
)
const isSelectedFeedFormatDisabled = computed<boolean>(
    () => feedFormat.value === 'ics' && isIcsUnavailable.value,
)
const canSubmitFeed = computed<boolean>(
    () =>
        canCreateFeed.value &&
        !feedsController.isCreating.value &&
        feedName.value.trim() !== '' &&
        !isSelectedFeedFormatDisabled.value &&
        availableFeedFormats.value.length > 0,
)

const FEED_STATUS_LABEL_KEYS: Record<FeedStatus, string> = {
    active: 'feeds.status_active',
    expired: 'feeds.status_expired',
    revoked: 'feeds.status_revoked',
}

const FEED_STATUS_CLASSES: Record<FeedStatus, string> = {
    active: 'border-emerald-300 bg-emerald-50 text-emerald-900 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-100',
    expired: 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100',
    revoked: 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted',
}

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

const pdfSchema = computed(() => props.table.schema.value.exports?.pdf ?? null)

const showPdfOptions = computed<boolean>(
    () => selectedFormat.value === 'pdf' && Boolean(pdfSchema.value?.allow_orientation_selection),
)

const modalTitleKey = computed<string>(() =>
    !hasExports.value && hasFeeds.value ? 'feeds.tab_label' : 'exports.label',
)

const isPdfOverMaxRows = computed<boolean>(() => {
    if (selectedFormat.value !== 'pdf' || !pdfSchema.value) {
        return false
    }
    const count = estimatedExportRowCount.value
    return count !== null && count > pdfSchema.value.max_rows
})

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

function resolveDefaultFeedFormat(): FeedFormat {
    const fmts = availableFeedFormats.value
    if (isIcsUnavailable.value) {
        return fmts.find((fmt) => fmt !== 'ics') ?? fmts[0] ?? 'ics'
    }
    return fmts[0] ?? 'csv'
}

function resetFeedForm(): void {
    feedName.value = ''
    feedFormat.value = resolveDefaultFeedFormat()
    feedTtlDays.value = feedsSchema.value?.default_ttl_days ?? 90
    feedColumns.value = getVisibleColumnIds()
}

function selectTab(tab: 'export' | 'feeds'): void {
    if (tab === 'export' && !hasExports.value) {
        return
    }
    if (tab === 'feeds' && !hasFeeds.value) {
        return
    }
    const changed = activeTab.value !== tab
    activeTab.value = tab
    if (tab === 'feeds' && changed && props.open) {
        void feedsController.fetchFeeds()
    }
}

function onTabKeyDown(event: KeyboardEvent): void {
    if (!showTabs.value) {
        return
    }
    const targetEl = event.currentTarget instanceof Element ? event.currentTarget : dialogRef.value
    const isRtl = isElementRtl(targetEl)
    let nextTab: 'export' | 'feeds' | null = null

    if (event.key === 'Home') {
        nextTab = 'export'
    } else if (event.key === 'End') {
        nextTab = 'feeds'
    } else if (event.key === 'ArrowRight') {
        nextTab = isRtl
            ? activeTab.value === 'feeds'
                ? 'export'
                : 'feeds'
            : activeTab.value === 'export'
              ? 'feeds'
              : 'export'
    } else if (event.key === 'ArrowLeft') {
        nextTab = isRtl
            ? activeTab.value === 'export'
                ? 'feeds'
                : 'export'
            : activeTab.value === 'feeds'
              ? 'export'
              : 'feeds'
    }

    if (nextTab === null) {
        return
    }
    event.preventDefault()
    selectTab(nextTab)
    if (nextTab === 'export') {
        exportTabBtnRef.value?.focus()
    } else {
        feedsTabBtnRef.value?.focus()
    }
}

function toggleFeedColumn(key: string): void {
    if (isColumnOmitted(key)) {
        return
    }
    if (feedColumns.value.includes(key)) {
        feedColumns.value = feedColumns.value.filter((col) => col !== key)
    } else {
        feedColumns.value = [...feedColumns.value, key]
    }
}

function formatFeedExpiry(iso: string): string {
    return formatDate(
        iso,
        {
            locale: props.table.schema.value.locale,
            timezone: props.table.schema.value.timezone,
            format: 'date',
        },
        plugin.formatters,
    )
}

async function onCreateFeed(): Promise<void> {
    if (!canSubmitFeed.value) {
        return
    }
    feedUrlCopy.reset()
    webcalUrlCopy.reset()
    const maxTtl = feedsSchema.value?.max_ttl_days ?? 365
    const rawTtl = Number.isFinite(feedTtlDays.value)
        ? Math.floor(feedTtlDays.value)
        : (feedsSchema.value?.default_ttl_days ?? 90)
    const clampedTtl = Math.min(maxTtl, Math.max(1, rawTtl))

    const created = await feedsController.createFeed({
        name: feedName.value.trim(),
        format: feedFormat.value,
        ttl_days: clampedTtl,
        ...(feedColumns.value.length > 0 ? { columns: [...feedColumns.value] } : {}),
        query: {
            filters: cleanFilterMap(props.table.queryState.value.filters),
            search: props.table.queryState.value.search,
            sort: [...props.table.queryState.value.sort],
            tab: props.table.queryState.value.tab,
            timezone: props.table.schema.value.timezone,
        },
    })

    if (created) {
        feedName.value = ''
    }
}

function setRevokeBtnRef(
    feedId: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLButtonElement) {
        revokeBtnRefs.set(feedId, el)
    } else {
        revokeBtnRefs.delete(feedId)
    }
}

function setConfirmRevokeBtnRef(
    feedId: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLButtonElement) {
        confirmRevokeBtnRefs.set(feedId, el)
    } else {
        confirmRevokeBtnRefs.delete(feedId)
    }
}

function setFeedItemRef(
    feedId: string,
    el: Element | ComponentPublicInstance | null,
): void {
    if (el instanceof HTMLElement) {
        feedItemRefs.set(feedId, el)
    } else {
        feedItemRefs.delete(feedId)
    }
}

async function requestRevokeFeed(feedId: string): Promise<void> {
    pendingRevokeFeedId.value = feedId
    await nextTick()
    confirmRevokeBtnRefs.get(feedId)?.focus()
}

async function cancelRevokeFeed(feedId: string): Promise<void> {
    pendingRevokeFeedId.value = null
    await nextTick()
    revokeBtnRefs.get(feedId)?.focus()
}

async function onConfirmRevokeFeed(feedId: string): Promise<void> {
    feedsAnnouncement.value = ''
    const ok = await feedsController.revokeFeed(feedId)
    if (ok) {
        pendingRevokeFeedId.value = null
        feedsAnnouncement.value = translate(
            props.table.schema.value,
            plugin.t,
            'feeds.revoked',
        )
        await nextTick()
        feedItemRefs.get(feedId)?.focus()
    }
}

async function onDismissCreatedBanner(): Promise<void> {
    feedsController.clearLastCreated()
    await nextTick()
    if (canCreateFeed.value && feedNameInputRef.value) {
        feedNameInputRef.value.focus()
    } else if (feedsTabBtnRef.value) {
        feedsTabBtnRef.value.focus()
    } else {
        dialogRef.value?.focus()
    }
}

async function onCopyFeedUrl(): Promise<void> {
    const url = feedsController.lastCreated.value?.feedUrl
    if (!url) {
        return
    }
    await feedUrlCopy.copy(url)
}

async function onCopyWebcalUrl(): Promise<void> {
    const url = feedsController.lastCreated.value?.webcalUrl
    if (!url) {
        return
    }
    await webcalUrlCopy.copy(url)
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
            feedsController.clearLastCreated()
            feedUrlCopy.reset()
            webcalUrlCopy.reset()
            pendingRevokeFeedId.value = null
            feedsAnnouncement.value = ''
            return
        }

        if (!wasOpen) {
            resetFeedForm()
        }

        if (prefill != null && hasExports.value && (!wasOpen || prefill !== prevPrefill)) {
            activeTab.value = 'export'
            selectedPdfPaper.value = pdfSchema.value?.default_paper ?? 'a4'
            selectedPdfOrientation.value = pdfSchema.value?.default_orientation ?? 'auto'
            applyPrefillToForm(prefill)
            return
        }

        if (prefill == null) {
            isPrefillBannerVisible.value = false
            showedSelectedScopeFallback.value = false
            hasPrefillXlsxLayout.value = false
        }

        if (!wasOpen) {
            activeTab.value = !hasExports.value && hasFeeds.value ? 'feeds' : 'export'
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
            selectedPdfPaper.value = pdfSchema.value?.default_paper ?? 'a4'
            selectedPdfOrientation.value = pdfSchema.value?.default_orientation ?? 'auto'
            if (activeTab.value === 'feeds' && hasFeeds.value) {
                void feedsController.fetchFeeds()
            }
        }
    },
    { immediate: true },
)

watch(
    () => feedsController.lastCreated.value,
    (next) => {
        if (next === null) {
            feedUrlCopy.reset()
            webcalUrlCopy.reset()
        }
    },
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
    revokeBtnRefs.clear()
    confirmRevokeBtnRefs.clear()
    feedItemRefs.clear()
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
        ...(showPdfOptions.value
            ? {
                  pdfPaper: selectedPdfPaper.value,
                  pdfOrientation: selectedPdfOrientation.value,
              }
            : {}),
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
    feedsController.clearLastCreated()
    feedUrlCopy.reset()
    webcalUrlCopy.reset()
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
        :dir="resolveEffectiveDir(props.table.schema.value.dir)"
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="exportDialogEl"
            tabindex="-1"
            role="dialog"
            aria-modal="true"
            :aria-labelledby="modalTitleId"
            class="flex max-h-[90vh] w-full max-w-lg flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl focus-visible:outline-2 focus-visible:outline-tabula-accent"
            :class="props.ui?.modal"
        >
            <div class="flex shrink-0 items-start justify-between gap-3 px-5 pt-5">
                <h3 :id="modalTitleId" class="text-base font-semibold">
                    {{ translate(props.table.schema.value, plugin.t, modalTitleKey) }}
                </h3>
                <button
                    type="button"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" aria-hidden="true" />
                </button>
            </div>

            <div
                v-if="showTabs"
                role="tablist"
                :aria-label="translate(props.table.schema.value, plugin.t, 'exports.label')"
                class="mt-3 flex shrink-0 items-center gap-1 border-b border-tabula-border px-5"
                @keydown="onTabKeyDown"
            >
                <button
                    :id="exportTabId"
                    ref="exportTabBtnEl"
                    type="button"
                    role="tab"
                    data-tabula-export-tab="export"
                    :aria-controls="exportPanelId"
                    :aria-selected="activeTab === 'export'"
                    :tabindex="activeTab === 'export' ? 0 : -1"
                    class="inline-flex min-h-9 items-center gap-1.5 border-b-2 px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeTab === 'export'
                            ? 'border-tabula-accent text-tabula-accent'
                            : 'border-transparent text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectTab('export')"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'feeds.download_tab_label') }}
                </button>
                <button
                    :id="feedsTabId"
                    ref="feedsTabBtnEl"
                    type="button"
                    role="tab"
                    data-tabula-export-tab="feeds"
                    :aria-controls="feedsPanelId"
                    :aria-selected="activeTab === 'feeds'"
                    :tabindex="activeTab === 'feeds' ? 0 : -1"
                    class="inline-flex min-h-9 items-center gap-1.5 border-b-2 px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        activeTab === 'feeds'
                            ? 'border-tabula-accent text-tabula-accent'
                            : 'border-transparent text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectTab('feeds')"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'feeds.tab_label') }}
                </button>
            </div>

            <div
                v-if="hasExports && activeTab === 'export'"
                :id="exportPanelId"
                :role="showTabs ? 'tabpanel' : undefined"
                :aria-labelledby="showTabs ? exportTabId : undefined"
                class="flex min-h-0 flex-1 flex-col overflow-hidden"
            >
                <div class="flex-1 space-y-4 overflow-y-auto overscroll-contain px-5 py-4">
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

                <fieldset class="space-y-1.5">
                    <legend class="block text-xs font-medium text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'exports.format') }}
                    </legend>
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
                                :name="formatGroupName"
                                :value="fmt.key"
                                :data-tabula-export-format="fmt.key"
                                class="h-3.5 w-3.5 text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                            <span>{{ fmt.label }}</span>
                        </label>
                    </div>
                </fieldset>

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
                                :name="layoutGroupName"
                                :value="layout.key"
                                :data-tabula-export-layout="layout.key"
                                class="mt-0.5 h-3.5 w-3.5 shrink-0 text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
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

                <fieldset
                    v-if="showPdfOptions"
                    data-tabula-export-pdf-options
                    class="grid grid-cols-1 gap-3 sm:grid-cols-2"
                >
                    <legend class="sr-only">
                        {{ translateWithFallback(props.table.schema.value, plugin.t, 'exports.pdf.options', 'PDF options') }}
                    </legend>
                    <div class="space-y-1">
                        <label
                            :for="pdfPaperId"
                            class="block text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'exports.pdf.paper') }}
                        </label>
                        <select
                            :id="pdfPaperId"
                            v-model="selectedPdfPaper"
                            data-tabula-export-pdf-paper
                            class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            <option value="a4">A4</option>
                            <option value="letter">Letter</option>
                            <option value="legal">Legal</option>
                        </select>
                    </div>
                    <div class="space-y-1">
                        <label
                            :for="pdfOrientationId"
                            class="block text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'exports.pdf.orientation') }}
                        </label>
                        <select
                            :id="pdfOrientationId"
                            v-model="selectedPdfOrientation"
                            data-tabula-export-pdf-orientation
                            class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            <option value="auto">
                                {{ translate(props.table.schema.value, plugin.t, 'exports.pdf.orientation_auto') }}
                            </option>
                            <option value="portrait">
                                {{ translate(props.table.schema.value, plugin.t, 'exports.pdf.orientation_portrait') }}
                            </option>
                            <option value="landscape">
                                {{ translate(props.table.schema.value, plugin.t, 'exports.pdf.orientation_landscape') }}
                            </option>
                        </select>
                    </div>
                </fieldset>

                <p
                    v-if="isPdfOverMaxRows && pdfSchema"
                    data-tabula-export-pdf-max-rows-warning
                    role="status"
                    class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
                >
                    <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>
                        {{
                            translate(props.table.schema.value, plugin.t, 'exports.pdf.max_rows_exceeded', {
                                count: String(estimatedExportRowCount ?? 0),
                                max: String(pdfSchema.max_rows),
                            })
                        }}
                    </span>
                </p>

                <fieldset v-if="allowScopeSelection" class="space-y-1.5">
                    <legend class="block text-xs font-medium text-tabula-muted">Rows</legend>
                    <div class="flex flex-col gap-1.5 sm:flex-row sm:flex-wrap">
                        <label class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded border border-tabula-border px-2.5 py-1 text-xs">
                            <input
                                v-model="selectedScope"
                                type="radio"
                                :name="scopeGroupName"
                                value="filtered"
                                data-tabula-export-scope="filtered"
                                class="h-3.5 w-3.5 text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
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
                                :name="scopeGroupName"
                                value="selected"
                                data-tabula-export-scope="selected"
                                :disabled="props.table.selectedCount.value === 0"
                                class="h-3.5 w-3.5 text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="showedSelectedScopeFallback = false"
                            />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'exports.scope_selected') }} ({{ props.table.selectedCount.value }})</span>
                        </label>

                        <label class="inline-flex min-h-8 cursor-pointer items-center gap-2 rounded border border-tabula-border px-2.5 py-1 text-xs">
                            <input
                                v-model="selectedScope"
                                type="radio"
                                :name="scopeGroupName"
                                value="page"
                                data-tabula-export-scope="page"
                                class="h-3.5 w-3.5 text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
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
                </fieldset>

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
                                        ? `${redactionIdPrefix}-${col.key}`
                                        : undefined
                                "
                                :data-tabula-export-col="col.key"
                                class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="toggleColumn(col.key)"
                            />
                            <span class="truncate">{{ col.label }}</span>
                            <span
                                v-if="getColumnRedaction(col.key)"
                                :id="`${redactionIdPrefix}-${col.key}`"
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
                    <div
                        role="progressbar"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        :aria-valuenow="progressPercent"
                        :aria-label="translate(props.table.schema.value, plugin.t, 'exports.queued')"
                        class="h-2 w-full overflow-hidden rounded-full bg-tabula-border"
                    >
                        <div
                            class="h-full bg-tabula-accent transition-[width] motion-reduce:transition-none"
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
                    class="rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                >
                    {{ props.table.exportState.value.error }}
                </p>

                </div>

                <div class="flex shrink-0 flex-wrap items-center justify-between gap-2 border-t border-tabula-border bg-tabula-surface px-5 py-3">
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
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                            @click="onStartExport"
                        >
                            <component :is="downloadIcon" class="h-3.5 w-3.5" aria-hidden="true" />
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

            <div
                v-else-if="hasFeeds && activeTab === 'feeds'"
                :id="feedsPanelId"
                data-tabula-feeds-panel
                :role="showTabs ? 'tabpanel' : undefined"
                :aria-labelledby="showTabs ? feedsTabId : undefined"
                :aria-busy="feedsController.isLoading.value ? 'true' : undefined"
                class="flex min-h-0 flex-1 flex-col overflow-hidden"
            >
                <div class="flex-1 space-y-4 overflow-y-auto overscroll-contain px-5 py-4">
                <p class="sr-only" role="status" aria-live="polite" data-tabula-feed-status>
                    {{ feedsAnnouncement }}
                </p>

                <div
                    v-if="feedsController.lastCreated.value"
                    data-tabula-feed-created-banner
                    role="status"
                    aria-live="polite"
                    class="space-y-2 rounded-md border border-emerald-300 bg-emerald-50 p-3 text-xs text-emerald-950 dark:border-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-100"
                >
                    <div class="flex items-start justify-between gap-2">
                        <p class="font-medium">
                            {{ translate(props.table.schema.value, plugin.t, 'feeds.one_time_url_notice') }}
                        </p>
                        <button
                            type="button"
                            :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-emerald-900/70 hover:bg-emerald-100 hover:text-emerald-950 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:text-emerald-200 dark:hover:bg-emerald-900/50"
                            @click="onDismissCreatedBanner"
                        >
                            <component :is="closeIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                    </div>
                    <input
                        type="text"
                        readonly
                        data-tabula-feed-created-url
                        :value="feedsController.lastCreated.value.feedUrl"
                        :aria-label="translateWithFallback(props.table.schema.value, plugin.t, 'feeds.url_label', 'Feed URL')"
                        class="min-h-8 w-full rounded border border-emerald-300 bg-white px-2.5 py-1 font-mono text-[11px] text-slate-900 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-emerald-700 dark:bg-slate-950 dark:text-slate-100"
                        @focus="($event.target as HTMLInputElement).select()"
                    />
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            data-tabula-feed-copy-url
                            class="inline-flex min-h-8 items-center gap-1.5 rounded bg-emerald-700 px-2.5 py-1 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onCopyFeedUrl"
                        >
                            <component
                                :is="feedUrlCopy.copied.value ? checkIcon : copyIcon"
                                class="h-3.5 w-3.5"
                            />
                            <span>
                                {{
                                    feedUrlCopy.copied.value
                                        ? translate(props.table.schema.value, plugin.t, 'feeds.copied')
                                        : translate(props.table.schema.value, plugin.t, 'feeds.copy_url')
                                }}
                            </span>
                        </button>
                        <button
                            v-if="feedsController.lastCreated.value.webcalUrl"
                            type="button"
                            data-tabula-feed-copy-webcal
                            class="inline-flex min-h-8 items-center gap-1.5 rounded border border-emerald-700/40 bg-white px-2.5 py-1 text-xs font-medium text-emerald-900 hover:bg-emerald-100 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:bg-slate-900 dark:text-emerald-100 dark:hover:bg-emerald-900/40"
                            @click="onCopyWebcalUrl"
                        >
                            <component
                                :is="webcalUrlCopy.copied.value ? checkIcon : copyIcon"
                                class="h-3.5 w-3.5"
                            />
                            <span>
                                {{
                                    webcalUrlCopy.copied.value
                                        ? translate(props.table.schema.value, plugin.t, 'feeds.copied')
                                        : translate(props.table.schema.value, plugin.t, 'feeds.copy_webcal')
                                }}
                            </span>
                        </button>
                    </div>
                </div>

                <form
                    v-if="canCreateFeed"
                    data-tabula-feed-form
                    class="space-y-3 rounded-md border border-tabula-border bg-tabula-surface-subtle/40 p-3"
                    @submit.prevent="onCreateFeed"
                >
                    <div class="space-y-1">
                        <label
                            :for="feedNameId"
                            class="block text-xs font-medium text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'feeds.name') }}
                        </label>
                        <input
                            :id="feedNameId"
                            ref="feedNameInputEl"
                            v-model="feedName"
                            type="text"
                            data-tabula-feed-name
                            required
                            maxlength="160"
                            :placeholder="translate(props.table.schema.value, plugin.t, 'feeds.name_placeholder')"
                            class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        />
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="space-y-1">
                            <label
                                :for="feedFormatId"
                                class="block text-xs font-medium text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'feeds.format') }}
                            </label>
                            <select
                                :id="feedFormatId"
                                v-model="feedFormat"
                                data-tabula-feed-format
                                :aria-describedby="isIcsUnavailable ? feedIcsHelpId : undefined"
                                class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            >
                                <option
                                    v-for="fmt in availableFeedFormats"
                                    :key="fmt"
                                    :value="fmt"
                                    :disabled="fmt === 'ics' && isIcsUnavailable"
                                >
                                    {{ fmt.toUpperCase() }}
                                </option>
                            </select>
                        </div>

                        <div class="space-y-1">
                            <label
                                :for="feedTtlId"
                                class="block text-xs font-medium text-tabula-muted"
                            >
                                {{ translate(props.table.schema.value, plugin.t, 'feeds.ttl_days') }}
                            </label>
                            <input
                                :id="feedTtlId"
                                v-model.number="feedTtlDays"
                                type="number"
                                data-tabula-feed-ttl
                                min="1"
                                :max="feedsSchema?.max_ttl_days ?? 365"
                                class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            />
                        </div>
                    </div>

                    <p
                        v-if="isIcsUnavailable && availableFeedFormats.includes('ics')"
                        :id="feedIcsHelpId"
                        class="text-[11px] text-tabula-muted"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'feeds.ics_unavailable') }}
                    </p>

                    <div class="space-y-1.5">
                        <span class="block text-xs font-medium text-tabula-muted">
                            {{ translate(props.table.schema.value, plugin.t, 'feeds.columns') }}
                        </span>
                        <div class="grid max-h-28 grid-cols-2 gap-1.5 overflow-y-auto rounded-md border border-tabula-border bg-tabula-surface p-2">
                            <label
                                v-for="col in props.table.schema.value.columns"
                                :key="`feed-col-${col.key}`"
                                class="flex items-center gap-2 text-xs text-tabula-text"
                                :class="isColumnOmitted(col.key) ? 'cursor-not-allowed opacity-60' : 'cursor-pointer'"
                            >
                                <input
                                    type="checkbox"
                                    :checked="!isColumnOmitted(col.key) && feedColumns.includes(col.key)"
                                    :disabled="isColumnOmitted(col.key)"
                                    :data-tabula-feed-col="col.key"
                                    class="h-4 w-4 rounded border-tabula-border text-tabula-accent"
                                    @change="toggleFeedColumn(col.key)"
                                />
                                <span class="truncate">{{ col.label }}</span>
                            </label>
                        </div>
                    </div>

                    <div class="flex justify-end">
                        <button
                            type="submit"
                            data-tabula-feed-submit
                            :disabled="!canSubmitFeed"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                        >
                            <component :is="plusIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'feeds.create') }}</span>
                        </button>
                    </div>
                </form>

                <div
                    v-if="feedsController.error.value"
                    role="alert"
                    data-tabula-feed-error
                    class="flex items-start justify-between gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                >
                    <div class="flex items-start gap-2">
                        <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        <span>{{ feedsController.error.value }}</span>
                    </div>
                    <button
                        type="button"
                        data-tabula-feed-retry
                        :disabled="feedsController.isLoading.value"
                        class="inline-flex min-h-6 shrink-0 items-center rounded border border-rose-300 bg-white/80 px-2 py-0.5 text-[11px] font-medium text-rose-800 hover:bg-rose-100 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-rose-700 dark:bg-rose-950/60 dark:text-rose-200 dark:hover:bg-rose-900/60"
                        @click="void feedsController.fetchFeeds()"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'errors.retry') }}
                    </button>
                </div>

                <div
                    v-if="feedsController.isLoading.value"
                    role="status"
                    class="rounded-md border border-tabula-border bg-tabula-surface-subtle p-4 text-center text-xs text-tabula-muted"
                >
                    {{ translateWithFallback(props.table.schema.value, plugin.t, 'feeds.loading', 'Loading live data feeds...') }}
                </div>

                <div
                    v-else-if="feedsController.feeds.value.length === 0 && !feedsController.error.value"
                    data-tabula-feed-empty
                    class="rounded-md border border-dashed border-tabula-border p-4 text-center text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'feeds.empty') }}
                </div>

                <ul
                    v-else-if="feedsController.feeds.value.length > 0"
                    data-tabula-feed-list
                    role="list"
                    class="divide-y divide-tabula-border rounded-md border border-tabula-border"
                >
                    <li
                        v-for="feed in feedsController.feeds.value"
                        :key="feed.id"
                        :ref="(el) => setFeedItemRef(feed.id, el)"
                        tabindex="-1"
                        data-tabula-feed-item
                        class="flex flex-wrap items-center justify-between gap-2 p-3 text-xs focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        <div class="min-w-0 flex-1 space-y-1">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <span class="truncate font-medium text-tabula-text">
                                    {{ feed.name }}
                                </span>
                                <span class="rounded border border-tabula-border bg-tabula-surface-subtle px-1.5 py-0.5 font-mono text-[10px] uppercase text-tabula-muted">
                                    {{ feed.format }}
                                </span>
                                <span
                                    class="rounded border px-1.5 py-0.5 text-[10px] font-medium"
                                    :class="FEED_STATUS_CLASSES[feed.status]"
                                >
                                    {{
                                        translate(
                                            props.table.schema.value,
                                            plugin.t,
                                            FEED_STATUS_LABEL_KEYS[feed.status],
                                        )
                                    }}
                                </span>
                            </div>
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-0.5 text-[11px] text-tabula-muted">
                                <span class="font-mono">{{ feed.token_prefix }}…</span>
                                <span>
                                    {{
                                        translate(props.table.schema.value, plugin.t, 'feeds.access_count', {
                                            count: String(feed.access_count),
                                        })
                                    }}
                                </span>
                                <span>
                                    {{
                                        translate(props.table.schema.value, plugin.t, 'feeds.expires_at', {
                                            date: formatFeedExpiry(feed.expires_at),
                                        })
                                    }}
                                </span>
                            </div>
                        </div>

                        <template v-if="feed.status !== 'revoked'">
                            <div
                                v-if="pendingRevokeFeedId === feed.id"
                                :data-tabula-feed-revoke-confirm-group="feed.id"
                                class="inline-flex items-center gap-1.5"
                            >
                                <button
                                    :ref="(el) => setConfirmRevokeBtnRef(feed.id, el)"
                                    type="button"
                                    data-tabula-feed-confirm-revoke
                                    :disabled="feedsController.revokingIds.value.has(feed.id)"
                                    :aria-label="`${translateWithFallback(props.table.schema.value, plugin.t, 'feeds.confirm_revoke', 'Confirm revoke')} ${feed.name}`"
                                    class="inline-flex min-h-8 items-center gap-1 rounded-md bg-rose-700 px-2.5 py-1 text-xs font-medium text-white hover:bg-rose-800 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-rose-600 dark:text-white dark:hover:bg-rose-700"
                                    @click="onConfirmRevokeFeed(feed.id)"
                                >
                                    <span>{{ translateWithFallback(props.table.schema.value, plugin.t, 'feeds.confirm_revoke', 'Confirm revoke') }}</span>
                                </button>
                                <button
                                    type="button"
                                    data-tabula-feed-cancel-revoke
                                    :disabled="feedsController.revokingIds.value.has(feed.id)"
                                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="cancelRevokeFeed(feed.id)"
                                >
                                    {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                                </button>
                            </div>
                            <button
                                v-else
                                :ref="(el) => setRevokeBtnRef(feed.id, el)"
                                type="button"
                                data-tabula-feed-revoke
                                :disabled="feedsController.revokingIds.value.has(feed.id)"
                                :aria-label="`${translate(props.table.schema.value, plugin.t, 'feeds.revoke')} ${feed.name}`"
                                class="inline-flex min-h-8 items-center gap-1 rounded-md border border-rose-300 bg-tabula-surface px-2.5 py-1 text-xs font-medium text-rose-800 hover:bg-rose-50 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-rose-800 dark:text-rose-200 dark:hover:bg-rose-950/40"
                                @click="requestRevokeFeed(feed.id)"
                            >
                                <component :is="trashIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                                <span>{{ translate(props.table.schema.value, plugin.t, 'feeds.revoke') }}</span>
                            </button>
                        </template>
                    </li>
                </ul>

                </div>

                <div class="flex shrink-0 justify-end border-t border-tabula-border bg-tabula-surface px-5 py-3">
                    <button
                        type="button"
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onClose"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'actions.close') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
