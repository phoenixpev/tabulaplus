<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3'
import { VUE_QUERY_CLIENT, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import {
    DataTable,
    type FrontendActionEvent,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import { computed, inject, ref, shallowRef } from 'vue'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { ActionsShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ActionsCells = TabulaCellRecord<ActionsShowcaseTableCells>
type QuickCreatePositionMode = 'bottom' | 'top'

interface RecordedFrontendAction {
    id: number
    action: string
    event: string
    scope: string
    dataJson: string
    timestamp: string
}

const props = defineProps<{
    actionsTable: TableInitialPayload<ActionsCells>
    transport?: TableTransport<TableRow<ActionsCells>> | undefined
}>()

const queryClient: QueryClient | null =
    inject<QueryClient | null>(VUE_QUERY_CLIENT, null) !== null ? useQueryClient() : null

const isSwitchingControls = shallowRef(false)
const recordedEvents = ref<RecordedFrontendAction[]>([])
const latestEventAnnouncement = shallowRef('')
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

const tableInstanceKey = computed(
    () => `${activeQuickCreatePosition.value}:${activeRowActionsMenu.value ? '1' : '0'}`,
)

function updateActionControls(next: {
    quickCreatePosition?: QuickCreatePositionMode
    rowActionsMenu?: boolean
}): void {
    if (isSwitchingControls.value) {
        return
    }

    const nextPosition = next.quickCreatePosition ?? activeQuickCreatePosition.value
    const nextMenu = next.rowActionsMenu ?? activeRowActionsMenu.value

    if (
        nextPosition === activeQuickCreatePosition.value &&
        nextMenu === activeRowActionsMenu.value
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
        },
        {
            preserveScroll: true,
            onFinish: () => {
                isSwitchingControls.value = false
            },
        },
    )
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
    latestEventAnnouncement.value = `Frontend action event ${entry.event} recorded for ${entry.action}.`
}

function dismissEvent(id: number): void {
    recordedEvents.value = recordedEvents.value.filter((entry) => entry.id !== id)
}

function clearEvents(): void {
    recordedEvents.value = []
    latestEventAnnouncement.value = 'Frontend action events cleared.'
}

function getSwitcherButtonClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors disabled:cursor-wait disabled:opacity-60'

    return active
        ? `${base} bg-indigo-600 text-white shadow-2xs`
        : `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Row Actions &amp; Quick Create — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Row Actions &amp; Quick Create
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                All 5 core action primitives (<code class="font-mono text-xs">Function</code>, <code class="font-mono text-xs">Edit</code>, <code class="font-mono text-xs">Modal</code>, <code class="font-mono text-xs">Route</code>, <code class="font-mono text-xs">Frontend</code>), conditional forms, <code class="font-mono text-xs">ActionResult::undoable()</code>, and inline Quick Create.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.actions" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div class="flex flex-wrap items-center gap-3">
                <div class="flex items-center gap-1.5">
                    <span class="text-xs font-medium text-slate-600">Quick-Create:</span>
                    <div
                        role="group"
                        aria-label="Quick create position"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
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

                <div class="flex items-center gap-1.5">
                    <span class="text-xs font-medium text-slate-600">Row Actions Chrome:</span>
                    <div
                        role="group"
                        aria-label="Row actions presentation"
                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5"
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
                            Inline Buttons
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
                            More Dropdown
                        </button>
                    </div>
                </div>
            </div>

            <aside
                data-testid="actions-ux-callout"
                class="text-xs text-slate-600"
            >
                <span class="font-medium text-slate-800">Tip:</span>
                Toggle <strong>More Dropdown</strong> for an accessible ellipsis menu; see <strong>Bulk Cohorts &amp; Workflows</strong> for queued bulk sweeps.
            </aside>
        </div>

        <DataTable
            :key="tableInstanceKey"
            :initial="props.actionsTable"
            :transport="props.transport"
            @action="onFrontendAction"
        />

        <p
            data-testid="frontend-action-announcer"
            role="status"
            aria-live="polite"
            aria-atomic="true"
            class="sr-only"
        >
            {{ latestEventAnnouncement }}
        </p>

        <section
            v-if="recordedEvents.length > 0"
            data-testid="frontend-action-strip"
            aria-labelledby="frontend-action-strip-heading"
            class="rounded-xl border border-indigo-200 bg-indigo-50/70 p-4 shadow-2xs"
        >
            <details open>
                <summary
                    id="frontend-action-strip-heading"
                    class="cursor-pointer select-none rounded text-xs font-semibold text-indigo-950 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600"
                >
                    Frontend Action Events ({{ recordedEvents.length }})
                </summary>
                <div class="mt-2 space-y-2">
                    <div class="flex justify-end">
                        <button
                            type="button"
                            class="inline-flex min-h-7 items-center rounded border border-indigo-200 bg-white px-2.5 py-1 text-[11px] font-medium text-indigo-700 hover:bg-indigo-100 focus-visible:outline-2 focus-visible:outline-indigo-600"
                            @click="clearEvents"
                        >
                            Clear
                        </button>
                    </div>
                    <ul class="space-y-1.5">
                        <li
                            v-for="item in recordedEvents"
                            :key="item.id"
                            class="flex flex-wrap items-center justify-between gap-2 rounded border border-indigo-100 bg-white px-3 py-1.5 text-xs"
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-mono font-semibold text-indigo-800">{{ item.event }}</span>
                                <span class="text-slate-600">({{ item.action }})</span>
                                <code class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-700">{{ item.dataJson }}</code>
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="font-mono text-[11px] text-slate-500">{{ item.timestamp }}</span>
                                <button
                                    type="button"
                                    :aria-label="`Dismiss ${item.event} event`"
                                    data-testid="dismiss-frontend-action-event"
                                    class="inline-flex min-h-6 items-center rounded px-2 py-0.5 text-[11px] font-medium text-slate-600 hover:bg-slate-100 hover:text-slate-900 focus-visible:outline-2 focus-visible:outline-indigo-600"
                                    @click="dismissEvent(item.id)"
                                >
                                    Dismiss
                                </button>
                            </div>
                        </li>
                    </ul>
                </div>
            </details>
        </section>
    </section>
</template>
