<script setup lang="ts">
import {
    computed,
    defineAsyncComponent,
    ref,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatDate, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseTableHygieneReturn } from '../types/components'
import type {
    DuplicateClusterItem,
    HygieneIssueItem,
    HygieneSeverity,
} from '../types/hygiene'
import type { TableSchema } from '../types/schema'

const TableDuplicateClustersPanel = defineAsyncComponent(
    () => import('./TableDuplicateClustersPanel.vue'),
)

const {
    hygiene,
    schema,
    open = undefined,
    ui,
} = defineProps<{
    hygiene: UseTableHygieneReturn
    schema: TableSchema
    open?: boolean | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    reviewMerge: [
        payload: {
            cluster: DuplicateClusterItem
            rowKeys: string[]
            mergeActionKey: string | null
        },
    ]
    fixInline: [payload: { rowKey: string; column: string; issue: HygieneIssueItem }]
    fixAction: [payload: { rowKey: string; actionKey: string; issue: HygieneIssueItem }]
}>()

const plugin = useTabulaContext()
const titleId = useId()
const issuesTabId = useId()
const duplicatesTabId = useId()
const issuesPanelId = useId()
const duplicatesPanelId = useId()
const drawerRef = useTemplateRef<HTMLElement>('drawerEl')
const drawerTitleRef = useTemplateRef<HTMLElement>('drawerTitleEl')
const issuesTabRef = useTemplateRef<HTMLButtonElement>('issuesTabEl')
const duplicatesTabRef = useTemplateRef<HTMLButtonElement>('duplicatesTabEl')

const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const infoIcon = computed(() => resolveIcon('info', plugin.icons))
const checkCircleIcon = computed(() => resolveIcon('checkCircle', plugin.icons))
const chevronLeftIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))

const isOpen = computed(() => open ?? hygiene.isDrawerOpen.value)
const selectedSeverity = shallowRef<HygieneSeverity | ''>('')
const selectedRule = shallowRef<string>('')
const includeDismissed = shallowRef(false)
const mutatingClusterKeys = ref<Set<string>>(new Set())

const showIssuesTab = computed(
    () =>
        schema.capabilities.data_hygiene === true ||
        (schema.hygiene?.rules.length ?? 0) > 0 ||
        hygiene.rules.value.length > 0 ||
        hygiene.issues.value.length > 0 ||
        (hygiene.summary.value?.issues_count ?? 0) > 0,
)

const showDuplicatesTab = computed(
    () =>
        schema.capabilities.duplicate_detection === true ||
        schema.hygiene?.duplicate_detection === true ||
        hygiene.clusters.value.length > 0 ||
        (hygiene.summary.value?.duplicate_clusters_count ?? 0) > 0,
)

const visibleTabs = computed<Array<'issues' | 'duplicates'>>(() => {
    const tabs: Array<'issues' | 'duplicates'> = []
    if (showIssuesTab.value) {
        tabs.push('issues')
    }
    if (showDuplicatesTab.value) {
        tabs.push('duplicates')
    }
    if (tabs.length === 0) {
        tabs.push('issues')
    }
    return tabs
})

const currentTab = computed<'issues' | 'duplicates'>(() => {
    const raw = hygiene.activeTab.value
    if (raw === 'duplicates' && visibleTabs.value.includes('duplicates')) {
        return 'duplicates'
    }
    if (raw === 'issues' && visibleTabs.value.includes('issues')) {
        return 'issues'
    }
    return visibleTabs.value[0] ?? 'issues'
})

const canScan = computed(() => schema.hygiene?.can_scan !== false)
const canDismiss = computed(() => schema.hygiene?.can_dismiss_duplicates !== false)

const issuesCount = computed(
    () =>
        hygiene.summary.value?.issues_count ??
        hygiene.issuesMeta.value?.total ??
        hygiene.issues.value.length,
)

const duplicatesCount = computed(
    () =>
        hygiene.summary.value?.duplicate_clusters_count ??
        hygiene.clusters.value.filter((item) => !item.dismissed).length,
)

const isScanDeterminate = computed(() => {
    const progress = hygiene.scanProgress.value
    return progress !== null && progress.totalRows > 0
})

const scanPercent = computed(() => {
    const progress = hygiene.scanProgress.value
    if (!progress || progress.totalRows <= 0) {
        return 0
    }
    return Math.min(100, Math.max(0, Math.round((progress.processedRows / progress.totalRows) * 100)))
})

const scanProgressLabel = computed(() => {
    const progress = hygiene.scanProgress.value
    if (!progress) {
        return translate(schema, plugin.t, 'hygiene.scanning')
    }
    if (progress.totalRows > 0) {
        const clamped = Math.min(progress.processedRows, progress.totalRows)
        return `${clamped} / ${progress.totalRows} rows scanned (${scanPercent.value}%)`
    }
    return translate(schema, plugin.t, 'hygiene.scanning')
})

const SEVERITY_BADGE_CLASSES: Record<HygieneSeverity, string> = {
    error: 'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-700/60',
    warning:
        'bg-amber-50 text-amber-900 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
    info: 'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
}

const SEVERITY_LABELS: Record<HygieneSeverity, string> = {
    error: 'Error',
    warning: 'Warning',
    info: 'Info',
}

function severityIcon(severity: HygieneSeverity) {
    return severity === 'info' ? infoIcon.value : alertIcon.value
}

function handleClose(): void {
    hygiene.closeDrawer()
    emit('close')
}

useDialogFocusTrap(isOpen, drawerRef, () => handleClose())

function selectTab(tab: 'issues' | 'duplicates', moveFocus = false): void {
    if (currentTab.value !== tab || hygiene.activeTab.value !== tab) {
        hygiene.activeTab.value = tab
        if (tab === 'issues') {
            void hygiene.fetchHygiene({
                tab: 'issues',
                ...(selectedSeverity.value !== '' ? { severity: selectedSeverity.value } : {}),
                ...(selectedRule.value !== '' ? { rule: selectedRule.value } : {}),
                page: 1,
            })
        } else {
            void hygiene.fetchHygiene({
                tab: 'duplicates',
                include_dismissed: includeDismissed.value,
                page: 1,
            })
        }
    }
    if (moveFocus) {
        if (tab === 'issues') {
            issuesTabRef.value?.focus()
        } else {
            duplicatesTabRef.value?.focus()
        }
    }
}

function onTablistKeydown(event: KeyboardEvent): void {
    const tabs = visibleTabs.value
    if (tabs.length < 2) {
        return
    }
    const isRtl = schema.dir === 'rtl'
    const currentIndex = tabs.indexOf(currentTab.value)
    let nextIndex = -1

    if (event.key === 'ArrowRight') {
        nextIndex = (currentIndex + (isRtl ? -1 : 1) + tabs.length) % tabs.length
    } else if (event.key === 'ArrowLeft') {
        nextIndex = (currentIndex + (isRtl ? 1 : -1) + tabs.length) % tabs.length
    } else if (event.key === 'Home') {
        nextIndex = 0
    } else if (event.key === 'End') {
        nextIndex = tabs.length - 1
    } else {
        return
    }

    event.preventDefault()
    const nextTab = tabs[nextIndex]
    if (nextTab) {
        selectTab(nextTab, true)
    }
}

function setSeverityFilter(next: HygieneSeverity | ''): void {
    selectedSeverity.value = next
    void hygiene.fetchHygiene({
        tab: 'issues',
        ...(next !== '' ? { severity: next } : {}),
        ...(selectedRule.value !== '' ? { rule: selectedRule.value } : {}),
        page: 1,
    })
}

function onRuleFilterChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    selectedRule.value = target.value
    void hygiene.fetchHygiene({
        tab: 'issues',
        ...(selectedSeverity.value !== '' ? { severity: selectedSeverity.value } : {}),
        ...(target.value !== '' ? { rule: target.value } : {}),
        page: 1,
    })
}

function onIssuesPageChange(page: number): void {
    if (page < 1) {
        return
    }
    void hygiene.fetchHygiene({
        tab: 'issues',
        ...(selectedSeverity.value !== '' ? { severity: selectedSeverity.value } : {}),
        ...(selectedRule.value !== '' ? { rule: selectedRule.value } : {}),
        page,
    })
}

function onToggleIncludeDismissed(next: boolean): void {
    includeDismissed.value = next
    void hygiene.fetchHygiene({
        tab: 'duplicates',
        include_dismissed: next,
        page: 1,
    })
}

async function onDismissCluster(payload: { clusterKey: string; reason?: string | undefined }): Promise<void> {
    const nextSet = new Set(mutatingClusterKeys.value)
    nextSet.add(payload.clusterKey)
    mutatingClusterKeys.value = nextSet
    try {
        await hygiene.dismissCluster(payload.clusterKey, payload.reason)
    } finally {
        const updated = new Set(mutatingClusterKeys.value)
        updated.delete(payload.clusterKey)
        mutatingClusterKeys.value = updated
    }
}

async function onRestoreCluster(clusterKey: string): Promise<void> {
    const nextSet = new Set(mutatingClusterKeys.value)
    nextSet.add(clusterKey)
    mutatingClusterKeys.value = nextSet
    try {
        await hygiene.restoreCluster(clusterKey)
    } finally {
        const updated = new Set(mutatingClusterKeys.value)
        updated.delete(clusterKey)
        mutatingClusterKeys.value = updated
    }
}

function onDismissError(): void {
    hygiene.clearError()
    const activeTabEl =
        currentTab.value === 'duplicates' ? duplicatesTabRef.value : issuesTabRef.value
    if (activeTabEl) {
        activeTabEl.focus()
        return
    }
    drawerTitleRef.value?.focus()
}

watch(isOpen, (nextOpen, prevOpen) => {
    if (nextOpen && !prevOpen) {
        selectedSeverity.value = ''
        selectedRule.value = ''
        includeDismissed.value = false
    }
})
</script>

<template>
    <div
        v-if="isOpen"
        data-tabula-hygiene-drawer
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50"
        @click.self="handleClose"
        @keydown.escape.prevent.stop="handleClose"
    >
        <div
            ref="drawerEl"
            role="dialog"
            aria-modal="true"
            :aria-labelledby="titleId"
            class="flex h-full w-full max-w-2xl flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="ui?.hygieneDrawer ?? ui?.modal"
        >
            <!-- Header -->
            <div class="flex flex-wrap items-start justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="space-y-0.5">
                    <h3
                        :id="titleId"
                        ref="drawerTitleEl"
                        tabindex="-1"
                        class="text-base font-semibold focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        {{ translate(schema, plugin.t, 'hygiene.title') }}
                    </h3>
                    <p
                        v-if="hygiene.summary.value?.last_scanned_at"
                        class="text-[11px] text-tabula-muted"
                    >
                        Last scanned:
                        {{
                            formatDate(hygiene.summary.value.last_scanned_at, {
                                locale: schema.locale,
                                timezone: schema.timezone,
                                format: 'datetime',
                            })
                        }}
                        · {{ hygiene.summary.value.scanned_rows }} rows
                    </p>
                </div>

                <div class="flex shrink-0 items-center gap-2">
                    <button
                        v-if="canScan"
                        type="button"
                        data-tabula-hygiene-scan-btn
                        :disabled="hygiene.isScanning.value"
                        class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="void hygiene.triggerScan('all')"
                    >
                        <component
                            :is="refreshIcon"
                            class="h-3.5 w-3.5"
                            :class="hygiene.isScanning.value ? 'animate-spin motion-reduce:animate-none' : ''"
                        />
                        <span>
                            {{
                                hygiene.isScanning.value
                                    ? translate(schema, plugin.t, 'hygiene.scanning')
                                    : translate(schema, plugin.t, 'hygiene.scan_now')
                            }}
                        </span>
                    </button>

                    <button
                        type="button"
                        data-tabula-hygiene-drawer-close
                        :aria-label="translate(schema, plugin.t, 'accessibility.close_drawer')"
                        class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="handleClose"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <!-- WAI-ARIA Tablist -->
            <div
                role="tablist"
                :aria-label="translate(schema, plugin.t, 'hygiene.title')"
                class="flex items-center gap-2 border-b border-tabula-border px-5 py-2"
                @keydown="onTablistKeydown"
            >
                <button
                    v-if="visibleTabs.includes('issues')"
                    :id="issuesTabId"
                    ref="issuesTabEl"
                    type="button"
                    role="tab"
                    data-tabula-hygiene-tab="issues"
                    :aria-selected="currentTab === 'issues'"
                    :aria-controls="issuesPanelId"
                    :tabindex="currentTab === 'issues' ? 0 : -1"
                    class="inline-flex min-h-8 items-center gap-1.5 rounded-md px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        currentTab === 'issues'
                            ? 'bg-tabula-accent text-white dark:bg-indigo-600 dark:text-white'
                            : 'bg-tabula-surface-subtle text-tabula-text hover:bg-tabula-border/50'
                    "
                    @click="selectTab('issues')"
                >
                    <span>{{ translate(schema, plugin.t, 'hygiene.tab_issues') }}</span>
                    <span
                        class="rounded-full px-1.5 py-0.5 text-[10px] font-semibold"
                        :class="
                            currentTab === 'issues'
                                ? 'bg-white/20 text-white'
                                : 'bg-tabula-surface text-tabula-muted'
                        "
                    >
                        {{ issuesCount }}
                    </span>
                </button>

                <button
                    v-if="visibleTabs.includes('duplicates')"
                    :id="duplicatesTabId"
                    ref="duplicatesTabEl"
                    type="button"
                    role="tab"
                    data-tabula-hygiene-tab="duplicates"
                    :aria-selected="currentTab === 'duplicates'"
                    :aria-controls="duplicatesPanelId"
                    :tabindex="currentTab === 'duplicates' ? 0 : -1"
                    class="inline-flex min-h-8 items-center gap-1.5 rounded-md px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        currentTab === 'duplicates'
                            ? 'bg-tabula-accent text-white dark:bg-indigo-600 dark:text-white'
                            : 'bg-tabula-surface-subtle text-tabula-text hover:bg-tabula-border/50'
                    "
                    @click="selectTab('duplicates')"
                >
                    <span>{{ translate(schema, plugin.t, 'hygiene.tab_duplicates') }}</span>
                    <span
                        class="rounded-full px-1.5 py-0.5 text-[10px] font-semibold"
                        :class="
                            currentTab === 'duplicates'
                                ? 'bg-white/20 text-white'
                                : 'bg-tabula-surface text-tabula-muted'
                        "
                    >
                        {{ duplicatesCount }}
                    </span>
                </button>
            </div>

            <!-- Body -->
            <div class="flex-1 space-y-4 overflow-y-auto overscroll-contain p-5">
                <!-- Active Scan Progressbar -->
                <div
                    v-if="hygiene.isScanning.value"
                    data-tabula-hygiene-progress-banner
                    class="space-y-1.5 rounded-md border border-tabula-border bg-tabula-surface-subtle p-3"
                >
                    <p role="status" aria-live="polite" class="text-xs font-medium text-tabula-text">
                        {{ scanProgressLabel }}
                    </p>
                    <div
                        role="progressbar"
                        data-tabula-hygiene-progressbar
                        :aria-label="translate(schema, plugin.t, 'hygiene.scanning')"
                        aria-valuemin="0"
                        :aria-valuemax="isScanDeterminate ? hygiene.scanProgress.value?.totalRows : undefined"
                        :aria-valuenow="
                            isScanDeterminate
                                ? Math.min(
                                      hygiene.scanProgress.value?.processedRows ?? 0,
                                      hygiene.scanProgress.value?.totalRows ?? 0,
                                  )
                                : undefined
                        "
                        :aria-valuetext="scanProgressLabel"
                        class="h-2 w-full overflow-hidden rounded-full bg-tabula-border/60"
                    >
                        <div
                            v-if="isScanDeterminate"
                            class="h-full rounded-full bg-tabula-accent transition-[width] duration-300 motion-reduce:transition-none"
                            :style="{ width: `${scanPercent}%` }"
                        />
                        <div
                            v-else
                            class="h-full w-2/3 animate-pulse rounded-full bg-tabula-accent motion-reduce:animate-none"
                        />
                    </div>
                </div>

                <!-- Truncation Notice Banner -->
                <div
                    v-if="hygiene.summary.value?.truncated"
                    data-tabula-hygiene-truncated
                    role="status"
                    class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
                >
                    <component :is="alertIcon" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>
                        {{
                            translate(schema, plugin.t, 'hygiene.truncated_notice', {
                                scanned: hygiene.summary.value.scanned_rows,
                            })
                        }}
                    </span>
                </div>

                <!-- Error Alert -->
                <div
                    v-if="hygiene.error.value"
                    data-tabula-hygiene-error
                    role="alert"
                    class="flex items-start justify-between gap-2 rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:border-rose-800 dark:bg-rose-950/40 dark:text-rose-200"
                >
                    <span>{{ hygiene.error.value }}</span>
                    <div class="flex shrink-0 items-center gap-1.5">
                        <button
                            type="button"
                            data-tabula-hygiene-retry
                            :disabled="hygiene.isLoading.value"
                            class="inline-flex min-h-6 items-center rounded border border-rose-300 bg-white/80 px-2 py-0.5 text-[11px] font-medium text-rose-800 hover:bg-rose-100 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-rose-700 dark:bg-rose-950/60 dark:text-rose-200 dark:hover:bg-rose-900/60"
                            @click="void hygiene.refresh()"
                        >
                            {{ translate(schema, plugin.t, 'errors.retry') }}
                        </button>
                        <button
                            type="button"
                            aria-label="Dismiss error"
                            class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded hover:bg-rose-100 dark:hover:bg-rose-900/40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onDismissError"
                        >
                            <component :is="closeIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <!-- Issues Tabpanel -->
                <div
                    v-if="currentTab === 'issues'"
                    :id="issuesPanelId"
                    role="tabpanel"
                    :aria-labelledby="issuesTabId"
                    :aria-busy="hygiene.isLoading.value ? 'true' : undefined"
                    data-tabula-hygiene-issues
                    class="space-y-3"
                >
                    <!-- Severity & Rule Filter Bar -->
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-tabula-border pb-3">
                        <div class="flex flex-wrap items-center gap-1.5" role="group" aria-label="Filter by severity">
                            <button
                                type="button"
                                data-tabula-hygiene-severity="all"
                                :aria-pressed="selectedSeverity === ''"
                                class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="
                                    selectedSeverity === ''
                                        ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                        : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                                "
                                @click="setSeverityFilter('')"
                            >
                                All ({{ hygiene.summary.value?.issues_count ?? issuesCount }})
                            </button>
                            <button
                                type="button"
                                data-tabula-hygiene-severity="error"
                                :aria-pressed="selectedSeverity === 'error'"
                                class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="
                                    selectedSeverity === 'error'
                                        ? 'border-rose-400 bg-rose-50 text-rose-900 dark:border-rose-600 dark:bg-rose-950/60 dark:text-rose-100'
                                        : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                                "
                                @click="setSeverityFilter('error')"
                            >
                                Error ({{ hygiene.summary.value?.errors_count ?? 0 }})
                            </button>
                            <button
                                type="button"
                                data-tabula-hygiene-severity="warning"
                                :aria-pressed="selectedSeverity === 'warning'"
                                class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="
                                    selectedSeverity === 'warning'
                                        ? 'border-amber-400 bg-amber-50 text-amber-950 dark:border-amber-600 dark:bg-amber-950/60 dark:text-amber-100'
                                        : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                                "
                                @click="setSeverityFilter('warning')"
                            >
                                Warning ({{ hygiene.summary.value?.warnings_count ?? 0 }})
                            </button>
                            <button
                                type="button"
                                data-tabula-hygiene-severity="info"
                                :aria-pressed="selectedSeverity === 'info'"
                                class="inline-flex min-h-7 items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="
                                    selectedSeverity === 'info'
                                        ? 'border-sky-400 bg-sky-50 text-sky-900 dark:border-sky-600 dark:bg-sky-950/60 dark:text-sky-100'
                                        : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                                "
                                @click="setSeverityFilter('info')"
                            >
                                Info ({{ hygiene.summary.value?.info_count ?? 0 }})
                            </button>
                        </div>

                        <div v-if="hygiene.rules.value.length > 0" class="flex items-center gap-1.5">
                            <label :for="`tabula-hygiene-rule-${titleId}`" class="sr-only">
                                Filter by rule
                            </label>
                            <select
                                :id="`tabula-hygiene-rule-${titleId}`"
                                :value="selectedRule"
                                data-tabula-hygiene-rule-filter
                                class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="onRuleFilterChange"
                            >
                                <option value="">All rules</option>
                                <option
                                    v-for="rule in hygiene.rules.value"
                                    :key="rule.key"
                                    :value="rule.key"
                                >
                                    {{ rule.label }} ({{ rule.issue_count }})
                                </option>
                            </select>
                        </div>
                    </div>

                    <p
                        v-if="hygiene.isLoading.value && hygiene.issues.value.length === 0"
                        role="status"
                        data-tabula-hygiene-issues-loading
                        class="py-8 text-center text-xs text-tabula-muted"
                    >
                        {{ translate(schema, plugin.t, 'actions.processing') }}
                    </p>

                    <div
                        v-else-if="hygiene.issues.value.length === 0 && !hygiene.error.value"
                        data-tabula-hygiene-issues-empty
                        class="rounded-md border border-dashed border-tabula-border bg-tabula-surface-subtle/50 p-6 text-center"
                    >
                        <component
                            :is="checkCircleIcon"
                            class="mx-auto mb-2 h-5 w-5 text-tabula-muted"
                            aria-hidden="true"
                        />
                        <p class="text-xs text-tabula-muted">
                            {{ translate(schema, plugin.t, 'hygiene.empty') }}
                        </p>
                    </div>

                    <ul v-else-if="hygiene.issues.value.length > 0" class="space-y-2.5">
                        <li
                            v-for="issue in hygiene.issues.value"
                            :key="`${issue.row_key}:${issue.rule_key}:${issue.column ?? ''}`"
                            :data-tabula-hygiene-issue="`${issue.row_key}:${issue.rule_key}`"
                            class="flex flex-wrap items-start justify-between gap-3 rounded-md border border-tabula-border bg-tabula-surface p-3"
                        >
                            <div class="min-w-0 flex-1 space-y-1">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span
                                        :data-tabula-hygiene-severity-badge="issue.severity"
                                        class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset"
                                        :class="SEVERITY_BADGE_CLASSES[issue.severity]"
                                    >
                                        <component :is="severityIcon(issue.severity)" class="h-3 w-3" />
                                        <span>{{ SEVERITY_LABELS[issue.severity] }}</span>
                                    </span>
                                    <span class="text-xs font-semibold text-tabula-text">
                                        {{ issue.rule_label }}
                                    </span>
                                    <span
                                        v-if="issue.column"
                                        class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[11px] font-medium text-tabula-muted"
                                    >
                                        {{ issue.column }}
                                    </span>
                                </div>
                                <p class="text-xs font-medium text-tabula-text">
                                    {{ issue.display_label || issue.row_key }}
                                </p>
                                <p class="text-xs text-tabula-muted">
                                    {{ issue.message }}
                                </p>
                            </div>

                            <div class="flex shrink-0 flex-wrap items-center gap-1.5">
                                <button
                                    v-if="issue.fix_inline_column"
                                    type="button"
                                    :data-tabula-hygiene-fix-inline="`${issue.row_key}:${issue.fix_inline_column}`"
                                    :aria-label="`Fix ${issue.fix_inline_column} on ${issue.display_label || issue.row_key}`"
                                    class="inline-flex min-h-8 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                    @click="
                                        emit('fixInline', {
                                            rowKey: issue.row_key,
                                            column: issue.fix_inline_column,
                                            issue,
                                        })
                                    "
                                >
                                    Fix
                                </button>
                                <button
                                    v-if="issue.fix_action"
                                    type="button"
                                    :data-tabula-hygiene-fix-action="`${issue.row_key}:${issue.fix_action}`"
                                    :aria-label="`Run fix action ${issue.fix_action} on ${issue.display_label || issue.row_key}`"
                                    class="inline-flex min-h-8 items-center rounded-md bg-tabula-accent px-2.5 py-1 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 dark:bg-indigo-600 dark:text-white"
                                    @click="
                                        emit('fixAction', {
                                            rowKey: issue.row_key,
                                            actionKey: issue.fix_action,
                                            issue,
                                        })
                                    "
                                >
                                    {{ issue.fix_inline_column ? 'Run fix' : 'Fix' }}
                                </button>
                            </div>
                        </li>
                    </ul>

                    <!-- Issues Pagination -->
                    <div
                        v-if="
                            hygiene.issuesMeta.value &&
                            (hygiene.issuesMeta.value.current_page > 1 ||
                                hygiene.issuesMeta.value.has_more)
                        "
                        class="flex items-center justify-between gap-2 border-t border-tabula-border pt-3 text-xs text-tabula-muted"
                    >
                        <span>
                            Page {{ hygiene.issuesMeta.value.current_page }} ·
                            {{ hygiene.issuesMeta.value.total }} total
                        </span>
                        <div class="flex items-center gap-1.5">
                            <button
                                type="button"
                                data-tabula-hygiene-prev-page
                                :disabled="hygiene.isLoading.value || hygiene.issuesMeta.value.current_page <= 1"
                                :aria-label="translate(schema, plugin.t, 'pagination.previous')"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onIssuesPageChange(hygiene.issuesMeta.value.current_page - 1)"
                            >
                                <component :is="chevronLeftIcon" class="h-4 w-4 rtl:rotate-180" />
                            </button>
                            <button
                                type="button"
                                data-tabula-hygiene-next-page
                                :disabled="hygiene.isLoading.value || !hygiene.issuesMeta.value.has_more"
                                :aria-label="translate(schema, plugin.t, 'pagination.next')"
                                class="inline-flex min-h-8 min-w-8 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onIssuesPageChange(hygiene.issuesMeta.value.current_page + 1)"
                            >
                                <component :is="chevronRightIcon" class="h-4 w-4 rtl:rotate-180" />
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Duplicates Tabpanel -->
                <div
                    v-else-if="currentTab === 'duplicates'"
                    :id="duplicatesPanelId"
                    role="tabpanel"
                    :aria-labelledby="duplicatesTabId"
                    :tabindex="hygiene.clusters.value.length === 0 ? 0 : undefined"
                >
                    <TableDuplicateClustersPanel
                        :clusters="hygiene.clusters.value"
                        :schema="schema"
                        :can-dismiss="canDismiss"
                        :is-loading="hygiene.isLoading.value"
                        :is-scanning="hygiene.isScanning.value"
                        :include-dismissed="includeDismissed"
                        :has-error="Boolean(hygiene.error.value)"
                        :mutating-cluster-keys="mutatingClusterKeys"
                        :ui="ui"
                        @review-merge="emit('reviewMerge', $event)"
                        @dismiss="onDismissCluster"
                        @restore="onRestoreCluster"
                        @toggle-include-dismissed="onToggleIncludeDismissed"
                    />
                </div>
            </div>
        </div>
    </div>
</template>
