<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, inject, ref, shallowRef } from 'vue'
import {
    DataTable,
    type FrontendActionEvent,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { ActionsShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ActionsCells = TabulaCellRecord<ActionsShowcaseTableCells>
type QuickCreatePositionMode = 'top' | 'bottom'
type CohortMatchingMode = 'columns' | 'closure'

const props = defineProps<{
    actionsTable: TableInitialPayload<ActionsCells>
    transport?: TableTransport<TableRow<ActionsCells>> | undefined
}>()

interface RecordedFrontendAction {
    id: number
    action: string
    event: string
    scope: FrontendActionEvent<ActionsCells>['scope']
    dataJson: string
    timestamp: string
}

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingControls = shallowRef(false)
const recordedEvents = ref<RecordedFrontendAction[]>([])
let nextEventId = 1

function readQueryParam(name: string): string | null {
    if (typeof window === 'undefined') {
        return null
    }
    return new URLSearchParams(window.location.search).get(name)
}

const activeQuickCreatePosition = computed<QuickCreatePositionMode>(() => {
    const schemaPos = props.actionsTable.schema.quick_create?.position
    if (schemaPos === 'top' || schemaPos === 'bottom') {
        return schemaPos
    }
    return readQueryParam('quick_create_position') === 'top' ? 'top' : 'bottom'
})

const activeRowActionsMenu = computed<boolean>(
    () => props.actionsTable.schema.row_actions_menu?.enabled === true,
)

const activeCohortMode = computed<CohortMatchingMode>(() => {
    const selection = props.actionsTable.schema.selection
    if (selection?.enabled) {
        return (selection.match_columns ?? []).length === 0 ? 'closure' : 'columns'
    }
    return readQueryParam('cohort') === 'closure' ? 'closure' : 'columns'
})

const tableInstanceKey = computed(
    () =>
        `${activeQuickCreatePosition.value}:${activeRowActionsMenu.value ? '1' : '0'}:${activeCohortMode.value}`,
)

function updateActionControls(next: {
    quickCreatePosition?: QuickCreatePositionMode
    rowActionsMenu?: boolean
    cohort?: CohortMatchingMode
}): void {
    if (isSwitchingControls.value) {
        return
    }

    const nextPosition = next.quickCreatePosition ?? activeQuickCreatePosition.value
    const nextMenu = next.rowActionsMenu ?? activeRowActionsMenu.value
    const nextCohort = next.cohort ?? activeCohortMode.value

    if (
        nextPosition === activeQuickCreatePosition.value &&
        nextMenu === activeRowActionsMenu.value &&
        nextCohort === activeCohortMode.value
    ) {
        return
    }

    queryClient?.removeQueries({
        queryKey: [props.actionsTable.endpoints.get],
    })

    isSwitchingControls.value = true
    router.get(
        '/demo/actions',
        {
            quick_create_position: nextPosition,
            row_actions_menu: nextMenu ? '1' : '0',
            cohort: nextCohort,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingControls.value = false
            },
        },
    )
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    if (active) {
        return `${base} bg-indigo-600 text-white shadow-2xs`
    }

    return `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}

function onFrontendAction(event: FrontendActionEvent<ActionsCells>): void {
    const entry: RecordedFrontendAction = {
        id: nextEventId++,
        action: event.action,
        event: event.event,
        scope: event.scope,
        dataJson: JSON.stringify(event.data),
        timestamp: new Date().toLocaleTimeString(),
    }

    recordedEvents.value = [entry, ...recordedEvents.value].slice(0, 5)
}

function dismissEvent(id: number): void {
    recordedEvents.value = recordedEvents.value.filter((entry) => entry.id !== id)
}

function clearEvents(): void {
    recordedEvents.value = []
}
</script>

<template>
    <Head title="Actions & Bulk — Tabula Showcase" />

    <section class="space-y-6">
        <header class="space-y-1.5">
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="inline-flex items-center rounded-md bg-indigo-50 px-2 py-0.5 font-mono text-xs font-medium text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                >
                    M2 Actions
                </span>
                <span class="text-xs font-medium text-slate-600">
                    5 Action Primitives · Workflow ActionGroup · Queued Bulk Audit · Cohorts · Quick Create
                </span>
            </div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                Actions &amp; Cohort Bulk Operations
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Demonstrates Function, Route, Frontend, Modal (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">demo:order-payload-modal</code>), and Download actions, the labeled <strong>Workflow ActionGroup</strong> (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">ApprovalAction</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">RelationAction</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">PipelineAction</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">JobAction</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">MailAction</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">NotificationAction</code>, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">WebhookAction</code>), <strong>Queued Bulk Audit</strong> (<code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">ExecutionMode::Queued</code>), cohort matching, undoable mutations, <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-xs text-slate-800">EmptyState::action</code>, and quick create.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.actions" />

        <section
            aria-label="Action showcase configuration controls"
            class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:px-5"
        >
            <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">
                        Quick Create Position
                    </span>
                    <div
                        role="group"
                        aria-label="Quick create position"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            type="button"
                            data-action-control="quick_create_position"
                            data-action-value="bottom"
                            :aria-pressed="activeQuickCreatePosition === 'bottom'"
                            :disabled="isSwitchingControls"
                            :class="getSwitcherButtonClasses(activeQuickCreatePosition === 'bottom')"
                            @click="updateActionControls({ quickCreatePosition: 'bottom' })"
                        >
                            Bottom
                        </button>
                        <button
                            type="button"
                            data-action-control="quick_create_position"
                            data-action-value="top"
                            :aria-pressed="activeQuickCreatePosition === 'top'"
                            :disabled="isSwitchingControls"
                            :class="getSwitcherButtonClasses(activeQuickCreatePosition === 'top')"
                            @click="updateActionControls({ quickCreatePosition: 'top' })"
                        >
                            Top
                        </button>
                    </div>
                </div>

                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">
                        Row Actions Layout
                    </span>
                    <div
                        role="group"
                        aria-label="Row actions layout"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            type="button"
                            data-action-control="row_actions_menu"
                            data-action-value="0"
                            :aria-pressed="!activeRowActionsMenu"
                            :disabled="isSwitchingControls"
                            :class="getSwitcherButtonClasses(!activeRowActionsMenu)"
                            @click="updateActionControls({ rowActionsMenu: false })"
                        >
                            Inline + Ellipsis
                        </button>
                        <button
                            type="button"
                            data-action-control="row_actions_menu"
                            data-action-value="1"
                            :aria-pressed="activeRowActionsMenu"
                            :disabled="isSwitchingControls"
                            :class="getSwitcherButtonClasses(activeRowActionsMenu)"
                            @click="updateActionControls({ rowActionsMenu: true })"
                        >
                            Single Menu (rowActionsMenu)
                        </button>
                    </div>
                </div>

                <div class="space-y-1.5">
                    <span class="block text-xs font-medium text-slate-600">
                        Selection Cohort Rule
                    </span>
                    <div
                        role="group"
                        aria-label="Selection cohort rule"
                        class="inline-flex flex-wrap items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-1"
                    >
                        <button
                            type="button"
                            data-action-control="cohort"
                            data-action-value="columns"
                            :aria-pressed="activeCohortMode === 'columns'"
                            :disabled="isSwitchingControls"
                            :class="getSwitcherButtonClasses(activeCohortMode === 'columns')"
                            @click="updateActionControls({ cohort: 'columns' })"
                        >
                            Columns (status + currency)
                        </button>
                        <button
                            type="button"
                            data-action-control="cohort"
                            data-action-value="closure"
                            :aria-pressed="activeCohortMode === 'closure'"
                            :disabled="isSwitchingControls"
                            :class="getSwitcherButtonClasses(activeCohortMode === 'closure')"
                            @click="updateActionControls({ cohort: 'closure' })"
                        >
                            Closure (currency + tier band)
                        </button>
                    </div>
                </div>
            </div>

            <span
                v-if="isSwitchingControls"
                role="status"
                aria-live="polite"
                class="inline-flex items-center gap-2 rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1 text-xs font-medium text-indigo-800"
            >
                <span class="size-2 animate-pulse rounded-full bg-indigo-600" aria-hidden="true" />
                Updating controls…
            </span>
        </section>

        <aside
            aria-label="Ellipsis row actions and cross-page pinned selections"
            data-testid="actions-ux-callout"
            class="rounded-xl border border-indigo-200/80 bg-indigo-50/60 px-4 py-3 text-xs text-slate-700 shadow-2xs sm:px-5"
        >
            <div class="flex flex-col gap-1.5 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-5 sm:gap-y-1.5">
                <p>
                    <strong class="font-semibold text-indigo-950">Row <code class="rounded bg-white px-1 py-0.5 font-mono text-[11px] text-indigo-900 ring-1 ring-inset ring-indigo-200/80">⋯</code> ellipsis menu &amp; Workflow ActionGroup:</strong>
                    <span class="ms-1">
                        Click the <code class="font-mono text-slate-800">⋯</code> trigger for secondary actions or select rows to run <strong>Queued Bulk Audit</strong> and the <strong>Workflow</strong> group (Approval, Sync Tags, Fulfillment Pipeline, Audit Job, Summary Mail, Order Notice, Outbound Webhook).
                    </span>
                </p>
                <p>
                    <strong class="font-semibold text-indigo-950">Auto-pinned selections (<code class="font-mono text-indigo-900">pinSelectedRows</code>):</strong>
                    <span class="ms-1">
                        Checking rows automatically pins selected rows to the top across paginated pages without reducing the page row count.
                    </span>
                </p>
            </div>
        </aside>

        <section
            v-if="recordedEvents.length > 0"
            role="status"
            aria-live="polite"
            aria-label="Frontend action event log"
            data-testid="frontend-action-strip"
            class="rounded-xl border border-indigo-200 bg-indigo-50/70 p-4 shadow-2xs"
        >
            <div class="flex flex-wrap items-center justify-between gap-2 pb-2.5">
                <div class="flex items-center gap-2">
                    <span class="size-2 rounded-full bg-indigo-600" aria-hidden="true" />
                    <h2 class="text-xs font-semibold uppercase tracking-wide text-indigo-950">
                        Frontend Action Events
                    </h2>
                </div>
                <button
                    type="button"
                    class="inline-flex min-h-7 items-center rounded border border-indigo-200 bg-white px-2.5 py-0.5 text-xs font-medium text-indigo-800 transition-colors hover:bg-indigo-100"
                    @click="clearEvents"
                >
                    Clear log
                </button>
            </div>

            <ul class="space-y-2">
                <li
                    v-for="entry in recordedEvents"
                    :key="entry.id"
                    class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-indigo-200/80 bg-white px-3 py-2 text-xs"
                >
                    <div class="flex min-w-0 flex-wrap items-center gap-2">
                        <span class="rounded bg-indigo-100 px-1.5 py-0.5 font-mono font-semibold text-indigo-900">
                            {{ entry.action }}
                        </span>
                        <span class="font-mono text-slate-700">
                            event={{ entry.event }}
                        </span>
                        <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-slate-700">
                            scope={{ entry.scope }}
                        </span>
                        <code class="truncate rounded bg-slate-50 px-1.5 py-0.5 font-mono text-[11px] text-slate-700">
                            {{ entry.dataJson }}
                        </code>
                    </div>

                    <div class="flex shrink-0 items-center gap-2">
                        <span class="font-mono text-[11px] text-slate-500">
                            {{ entry.timestamp }}
                        </span>
                        <button
                            type="button"
                            aria-label="Dismiss frontend action event"
                            class="inline-flex min-h-6 items-center rounded px-1.5 text-slate-500 hover:bg-slate-100 hover:text-slate-900"
                            @click="dismissEvent(entry.id)"
                        >
                            Dismiss
                        </button>
                    </div>
                </li>
            </ul>
        </section>

        <DataTable
            :key="tableInstanceKey"
            :initial="props.actionsTable"
            :transport="props.transport"
            @action="onFrontendAction"
        />
    </section>
</template>
