<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, onScopeDispose, shallowRef, useTemplateRef } from 'vue'
import {
    DataTable,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import { BLUEPRINT_TABS, type BlueprintSnippet, type BlueprintTab } from '@/data/extendingBlueprints'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { ExtendingShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ExtendingCells = TabulaCellRecord<ExtendingShowcaseTableCells>

const props = defineProps<{
    extendingTable: TableInitialPayload<ExtendingCells>
    transport?: TableTransport<TableRow<ExtendingCells>> | undefined
}>()

const tablistRef = useTemplateRef<HTMLElement>('tablistEl')
const activeTabKey = shallowRef<BlueprintTab['key']>('base-table')
const copiedSnippetId = shallowRef<string | null>(null)
const copyAnnouncement = shallowRef('')

let copyTimer: ReturnType<typeof setTimeout> | undefined

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

const canMutate = computed(
    () =>
        props.extendingTable.schema.row_actions.some((action) => action.key === 'escalate_order') ||
        props.extendingTable.schema.bulk_actions.some(
            (action) => action.key === 'bulk_reassign_team',
        ),
)

const activeBlueprint = computed<BlueprintTab>(
    () => BLUEPRINT_TABS.find((tab) => tab.key === activeTabKey.value) ?? BLUEPRINT_TABS[0]!,
)

function selectBlueprint(key: BlueprintTab['key']): void {
    activeTabKey.value = key
}

function focusTabByIndex(index: number): void {
    const targetTab = BLUEPRINT_TABS[index]
    if (!targetTab) {
        return
    }
    activeTabKey.value = targetTab.key
    const button = tablistRef.value?.querySelector<HTMLButtonElement>(
        `button[data-blueprint-tab="${targetTab.key}"]`,
    )
    button?.focus()
}

function onTabKeydown(event: KeyboardEvent, index: number): void {
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        event.preventDefault()
        focusTabByIndex((index + 1) % BLUEPRINT_TABS.length)
        return
    }

    if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        event.preventDefault()
        focusTabByIndex((index - 1 + BLUEPRINT_TABS.length) % BLUEPRINT_TABS.length)
        return
    }

    if (event.key === 'Home') {
        event.preventDefault()
        focusTabByIndex(0)
        return
    }

    if (event.key === 'End') {
        event.preventDefault()
        focusTabByIndex(BLUEPRINT_TABS.length - 1)
    }
}

async function copySnippet(snippet: BlueprintSnippet): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }

    try {
        await navigator.clipboard.writeText(snippet.code)
        copiedSnippetId.value = snippet.id
        copyAnnouncement.value = `Copied ${snippet.path} snippet`
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedSnippetId.value = null
            copyAnnouncement.value = ''
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore clipboard denial gracefully.
    }
}
</script>

<template>
    <Head title="Extending Classes — Tabula Showcase" />

    <section class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Extending Tabula Classes
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Subclass <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">AbstractTable</code>,
                <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">Column</code>,
                <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">CellComponent</code>,
                <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">SelectFilter</code>,
                <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">RowAction</code>/<code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">BulkAction</code>, and
                <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">TableViewMode</code>.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.extending" />

        <aside
            aria-label="Persona permissions and interactive guidance"
            data-testid="extending-persona-callout"
            class="flex flex-wrap items-center gap-2 rounded-lg border border-indigo-200/80 bg-indigo-50/60 px-3.5 py-2 text-xs text-slate-700"
        >
            <span
                class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-semibold ring-1 ring-inset"
                :class="
                    canMutate
                        ? 'bg-emerald-50 text-emerald-800 ring-emerald-200'
                        : 'bg-slate-100 text-slate-700 ring-slate-200'
                "
            >
                {{ canMutate ? 'Interactive Mode (Admin / Manager)' : 'Read-Only Mode (Viewer / Guest)' }}
            </span>
            <p class="min-w-0 flex-1">
                <template v-if="canMutate">
                    Click stars in <code class="font-mono text-slate-800">PriorityRatingCell</code>, step quantities in <code class="font-mono text-slate-800">QuantityStepperCell</code>, run <code class="font-mono text-slate-800">EscalateOrderAction</code>, or switch to <strong>Compact Ledger</strong> view.
                </template>
                <template v-else>
                    Switch to <strong>Admin</strong> or <strong>Manager</strong> above to unlock interactive <code class="font-mono text-slate-800">PriorityRatingCell</code>, <code class="font-mono text-slate-800">QuantityStepperCell</code>, and <code class="font-mono text-slate-800">EscalateOrderAction</code>.
                </template>
            </p>
        </aside>

        <DataTable :initial="props.extendingTable" :transport="props.transport" />

        <details class="rounded-xl border border-slate-200 bg-white shadow-xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Extension Blueprints (PHP + Vue Source Reference)
            </summary>

            <section
                aria-label="Extension Blueprints (PHP + Vue)"
                data-testid="extension-blueprints"
                class="border-t border-slate-200"
            >
                <div class="border-b border-slate-200 px-4 py-3 sm:px-5">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-900">
                                Extension Blueprints (PHP + Vue)
                            </h2>
                            <p class="mt-0.5 text-xs text-slate-600">
                                Consumer classes under <code class="font-mono text-slate-800">app/Tables/</code> and <code class="font-mono text-slate-800">resources/js/</code>.
                            </p>
                        </div>
                        <span class="sr-only" role="status" aria-live="polite">
                            {{ copyAnnouncement }}
                        </span>
                    </div>

                    <div
                        ref="tablistEl"
                        role="tablist"
                        aria-label="Extension blueprint categories"
                        class="mt-3 flex flex-wrap gap-1.5"
                    >
                        <button
                            v-for="(tab, index) in BLUEPRINT_TABS"
                            :id="`blueprint-tab-${tab.key}`"
                            :key="tab.key"
                            type="button"
                            role="tab"
                            :data-blueprint-tab="tab.key"
                            :aria-selected="activeTabKey === tab.key"
                            :aria-controls="
                                activeTabKey === tab.key ? `blueprint-panel-${tab.key}` : undefined
                            "
                            :tabindex="activeTabKey === tab.key ? 0 : -1"
                            class="inline-flex min-h-8 items-center rounded-lg border px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600"
                            :class="
                                activeTabKey === tab.key
                                    ? 'border-indigo-600 bg-indigo-600 text-white shadow-2xs'
                                    : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-slate-300 hover:bg-slate-100 hover:text-slate-950'
                            "
                            @click="selectBlueprint(tab.key)"
                            @keydown="onTabKeydown($event, index)"
                        >
                            {{ tab.label }}
                        </button>
                    </div>
                </div>

                <div
                    :id="`blueprint-panel-${activeBlueprint.key}`"
                    role="tabpanel"
                    :aria-labelledby="`blueprint-tab-${activeBlueprint.key}`"
                    tabindex="0"
                    class="space-y-4 rounded-b-xl p-4 sm:p-5 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-indigo-600"
                >
                    <p class="text-sm text-slate-600">
                        {{ activeBlueprint.summary }}
                    </p>

                    <div class="grid grid-cols-1 gap-4">
                        <article
                            v-for="snippet in activeBlueprint.snippets"
                            :key="snippet.id"
                            :data-blueprint-snippet="snippet.id"
                            class="overflow-hidden rounded-lg border border-slate-200 bg-slate-50/70"
                        >
                            <div
                                class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 bg-white px-4 py-2"
                            >
                                <div class="flex min-w-0 flex-wrap items-center gap-2">
                                    <span
                                        class="rounded bg-indigo-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-indigo-800 ring-1 ring-inset ring-indigo-200/80"
                                    >
                                        {{ snippet.language }}
                                    </span>
                                    <h3 class="text-xs font-semibold text-slate-900">
                                        {{ snippet.title }}
                                    </h3>
                                    <code
                                        class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] text-slate-700"
                                    >
                                        {{ snippet.path }}
                                    </code>
                                </div>

                                <button
                                    type="button"
                                    :data-testid="`copy-blueprint-${snippet.id}`"
                                    :aria-label="
                                        copiedSnippetId === snippet.id
                                            ? `Copied ${snippet.path}`
                                            : `Copy ${snippet.path}`
                                    "
                                    class="inline-flex min-h-7 items-center rounded border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-indigo-600"
                                    :class="
                                        copiedSnippetId === snippet.id
                                            ? 'border-emerald-300 bg-emerald-50 text-emerald-800'
                                            : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-100 hover:text-slate-950'
                                    "
                                    @click="copySnippet(snippet)"
                                >
                                    {{ copiedSnippetId === snippet.id ? 'Copied' : 'Copy' }}
                                </button>
                            </div>

                            <pre
                                class="overflow-x-auto bg-slate-950 p-4 font-mono text-xs leading-relaxed text-slate-100"
                            ><code>{{ snippet.code }}</code></pre>
                        </article>
                    </div>
                </div>
            </section>
        </details>
    </section>
</template>
