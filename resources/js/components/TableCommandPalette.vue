<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, onScopeDispose, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { flattenActions } from '../utils/actionFields'
import { escapeSelectorAttr } from '../utils/dom'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'

interface CommandItem {
    id: string
    category: string
    label: string
    keywords: string
    badges?: readonly string[] | undefined
    execute: () => void | Promise<void>
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'open-export': []
    'open-import': []
    'open-formatting': []
    'open-find': []
    'open-find-replace': []
    'open-ai-query': [prompt?: string]
    'open-ai-action': []
    'open-ai-summary': []
    'open-ai-batch-edits': []
    'open-ai-formatting': []
    'open-ai-formula': []
    'open-ai-saved-view': []
    'open-ai-quick-create': []
    'open-ai-investigate': []
    'open-ai-what-if': []
    'open-ai-triage': []
    'open-ai-diagnose': []
    'open-ai-prompt': [templateId: string]
}>()

const plugin = useTabulaContext()
const commandIcon = computed(() => resolveIcon('command', plugin.icons))
const searchIcon = computed(() => resolveIcon('search', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const panelRef = useTemplateRef<HTMLElement>('panelEl')
const listboxRef = useTemplateRef<HTMLElement>('listboxEl')
const listboxId = useId()
const optionIdPrefix = useId()
const searchQuery = shallowRef('')
const activeIndex = shallowRef(0)

useDialogFocusTrap(
    computed(() => props.open),
    panelRef,
    () => emit('close'),
)

watch(
    () => props.open,
    (isOpen) => {
        props.table.registerActiveOverlay('command-palette', isOpen)
        if (isOpen) {
            searchQuery.value = ''
            activeIndex.value = 0
            if (props.table.ai?.canPromptLibrary.value) {
                void props.table.ai.loadPromptLibrary()
            }
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('command-palette', false)
})

const canOpenAiBar = computed<boolean>(() => {
    const ai = props.table.ai
    if (!ai) {
        return false
    }
    return Boolean(
        ai.canQuery.value ||
            ai.canRowDrillDown.value ||
            ai.canExportPrefill.value ||
            ai.canSchedulePrefill.value ||
            ai.canAlertPrefill.value,
    )
})

const allCommands = computed<CommandItem[]>(() => {
    const schema = props.table.schema.value
    const list: CommandItem[] = []

    for (const view of props.table.views.value) {
        list.push({
            id: `view:${view.id}`,
            category: 'View',
            label: view.name,
            keywords: `view saved ${view.group ?? ''} ${view.name}`,
            execute: () => props.table.applyView(view.id),
        })
    }

    for (const mode of schema.view_modes) {
        list.push({
            id: `mode:${mode.key}`,
            category: 'Layout',
            label: `Switch to ${mode.label}`,
            keywords: `view mode layout ${mode.key} ${mode.label}`,
            execute: () => props.table.setViewMode(mode.key),
        })
    }

    for (const colSet of schema.column_sets) {
        list.push({
            id: `column-set:${colSet.key}`,
            category: 'Columns',
            label: colSet.label,
            keywords: `column set ${colSet.key} ${colSet.label}`,
            execute: () => props.table.applyColumnSet(colSet.key),
        })
    }

    for (const preset of schema.filter_presets ?? []) {
        const isActive = props.table.activeFilterPresets.value.includes(preset.key)
        list.push({
            id: `preset:${preset.key}`,
            category: 'Filter Preset',
            label: `${isActive ? 'Disable' : 'Apply'} preset: ${preset.label}`,
            keywords: `filter preset ${preset.key} ${preset.label}`,
            execute: () => props.table.toggleFilterPreset(preset.key),
        })
    }

    for (const tab of schema.tabs) {
        list.push({
            id: `tab:${tab.key}`,
            category: 'Tab',
            label: `Tab: ${tab.label}`,
            keywords: `tab ${tab.key} ${tab.label}`,
            execute: () => props.table.setTab(tab.key),
        })
    }

    for (const groupOpt of schema.group_by_options) {
        list.push({
            id: `group:${groupOpt.key}`,
            category: 'Group By',
            label: `Group by ${groupOpt.label}`,
            keywords: `group by ${groupOpt.key} ${groupOpt.label}`,
            execute: () => props.table.setGroupBy(groupOpt.key),
        })
    }

    if (props.table.groupBy.value !== null) {
        list.push({
            id: 'group:none',
            category: 'Group By',
            label: translate(schema, plugin.t, 'group_by.none'),
            keywords: 'clear ungroup group by none',
            execute: () => props.table.setGroupBy(null),
        })
    }

    for (const action of flattenActions(schema.header_actions)) {
        list.push({
            id: `header-action:${action.key}`,
            category: 'Action',
            label: action.label,
            keywords: `header action ${action.key} ${action.label}`,
            execute: async () => {
                await props.table.triggerAction(action, 'table')
            },
        })
    }

    if (props.table.selectedCount.value > 0) {
        for (const action of flattenActions(schema.bulk_actions)) {
            if (!props.table.canRunBulkAction(action)) {
                continue
            }
            list.push({
                id: `bulk-action:${action.key}`,
                category: 'Bulk Action',
                label: action.label,
                keywords: `bulk selected action ${action.key} ${action.label}`,
                execute: async () => {
                    await props.table.triggerAction(action, 'bulk')
                },
            })
        }
    }

    if (schema.capabilities.exports && schema.exports !== null) {
        list.push({
            id: 'utility:export',
            category: 'Export',
            label: translate(schema, plugin.t, 'exports.label'),
            keywords: 'export csv xlsx download',
            execute: () => emit('open-export'),
        })
    }

    if (schema.capabilities.imports && schema.imports) {
        list.push({
            id: 'utility:import',
            category: 'Import',
            label: translate(schema, plugin.t, 'imports.label'),
            keywords: 'import csv xlsx upload',
            execute: () => emit('open-import'),
        })
    }

    if (schema.capabilities.conditional_formatting) {
        list.push({
            id: 'utility:formatting',
            category: 'Appearance',
            label: translate(schema, plugin.t, 'formatting.command_label'),
            keywords: 'conditional formatting highlight color rules style',
            execute: () => emit('open-formatting'),
        })
    }

    if (schema.capabilities.batch_cell_editing) {
        list.push({
            id: 'utility:batch-edit',
            category: 'Edit',
            label: props.table.isBatchEditMode.value ? 'Exit batch edit mode' : 'Enter batch edit mode',
            keywords: 'batch edit spreadsheet cells',
            execute: () => props.table.toggleBatchEditMode(),
        })
    }

    if (schema.capabilities.find_replace === true) {
        list.push({
            id: 'utility:find',
            category: 'Search',
            label: 'Find in table',
            keywords: 'find search ctrl+f loaded rows',
            execute: () => emit('open-find'),
        })
    }

    if (
        schema.capabilities.find_replace === true &&
        schema.capabilities.find_replace_edit === true
    ) {
        list.push({
            id: 'utility:find-replace',
            category: 'Edit',
            label: 'Find and replace',
            keywords: 'find replace search edit ctrl+h spreadsheet',
            execute: () => emit('open-find-replace'),
        })
    }

    if (
        schema.capabilities.data_hygiene === true ||
        schema.capabilities.duplicate_detection === true
    ) {
        list.push({
            id: 'hygiene:open',
            category: 'Data Hygiene',
            label: 'Open Data Hygiene & Duplicates',
            keywords: 'hygiene duplicates data quality issues clusters',
            execute: async () => {
                await props.table.hygiene.openDrawer()
            },
        })

        if (schema.hygiene?.can_scan !== false) {
            list.push({
                id: 'hygiene:scan',
                category: 'Data Hygiene',
                label: 'Scan for duplicates & hygiene issues',
                keywords: 'hygiene scan duplicates detect check data quality',
                execute: async () => {
                    await props.table.hygiene.openDrawer()
                    await props.table.hygiene.triggerScan()
                },
            })
        }
    }

    if (schema.charts_enabled) {
        list.push({
            id: 'utility:charts',
            category: 'Analytics',
            label: props.table.isChartsExpanded.value
                ? translate(schema, plugin.t, 'charts.hide')
                : translate(schema, plugin.t, 'charts.show'),
            keywords: 'charts analytics toggle',
            execute: async () => {
                await props.table.toggleCharts()
            },
        })
    }

    if (schema.capabilities.printable && typeof window !== 'undefined' && typeof window.print === 'function') {
        list.push({
            id: 'utility:print',
            category: 'Utility',
            label: 'Print table',
            keywords: 'print report',
            execute: () => window.print(),
        })
    }

    if (props.table.hasActiveFilters.value) {
        list.push({
            id: 'utility:clear-filters',
            category: 'Filters',
            label: translate(schema, plugin.t, 'empty.clear_filters'),
            keywords: 'reset clear filters search',
            execute: () => props.table.clearAllFilters(),
        })
    }

    if (canOpenAiBar.value) {
        list.push({
            id: 'ai:query',
            category: 'AI',
            label: props.table.ai?.canQuery.value
                ? 'Ask AI to filter this table'
                : 'Ask AI assistant',
            keywords: 'ai ask natural language filter sort query export schedule alert',
            execute: () => emit('open-ai-query'),
        })
    }

    if (props.table.ai?.canPinRows.value) {
        list.push({
            id: 'ai:pin-rows',
            category: 'AI',
            label: translate(schema, plugin.t, 'ai.pin_rows_command_label'),
            keywords: 'ai pin unpin rows top bottom sticky',
            execute: () => emit('open-ai-query'),
        })
    }

    if (props.table.ai?.canRowDrillDown?.value) {
        list.push({
            id: 'ai:row-drill-down',
            category: 'AI',
            label: translate(schema, plugin.t, 'ai.drill_down_command_label'),
            keywords: 'ai row detail subtable drill down focus linked table inspect open',
            execute: () => emit('open-ai-query'),
        })
    }

    if (props.table.ai?.canCompareRows.value) {
        list.push({
            id: 'ai:compare-rows',
            category: 'AI',
            label: translate(schema, plugin.t, 'ai.compare_rows_command_label'),
            keywords: 'ai compare rows diff side by side',
            execute: () => emit('open-ai-query'),
        })
    }

    if (props.table.ai?.canProposeAction.value) {
        list.push({
            id: 'ai:action',
            category: 'AI',
            label: translate(schema, plugin.t, 'ai.actions.propose_mode'),
            keywords: 'ai action propose bulk row confirm',
            execute: () => emit('open-ai-action'),
        })
    }
    if (props.table.ai?.canSummarize.value) {
        list.push({
            id: 'ai:summarize',
            category: 'AI',
            label: 'Summarize current view with AI',
            keywords: 'ai summarize summary aggregates insights anomalies',
            execute: () => emit('open-ai-summary'),
        })
    }

    if (props.table.ai?.canBatchEdit.value) {
        list.push({
            id: 'ai:batch_edits',
            category: 'AI',
            label: 'Stage batch cell edits with AI',
            keywords: 'ai batch edit stage bulk update cells',
            execute: () => emit('open-ai-batch-edits'),
        })
    }

    if (props.table.ai?.canFormatRules.value) {
        list.push({
            id: 'ai:conditional-formatting',
            category: 'AI',
            label: 'Generate conditional formatting rules with AI',
            keywords: 'ai conditional formatting highlight color style rules',
            execute: () => emit('open-ai-formatting'),
        })
    }

    if (props.table.ai?.canAuthorFormula.value) {
        list.push({
            id: 'ai:formula',
            category: 'AI',
            label: translate(schema, plugin.t, 'ai.mode_formula'),
            keywords: 'ai formula column calculate expression derived',
            execute: () => emit('open-ai-formula'),
        })
    }

    if (props.table.ai?.canSavedViews.value) {
        list.push({
            id: 'ai:saved_view',
            category: 'AI',
            label: 'Create or update a saved view with AI',
            keywords: 'ai saved view create update layout columns',
            execute: () => emit('open-ai-saved-view'),
        })
    }

    if (props.table.ai?.canQuickCreatePrefill.value) {
        list.push({
            id: 'ai:quick-create',
            category: 'AI',
            label: 'Draft new row with AI',
            keywords: 'ai quick create draft prefill extract snippet new row',
            execute: () => emit('open-ai-quick-create'),
        })
    }

    if (props.table.ai?.canInvestigateOutliers.value) {
        list.push({
            id: 'ai:investigate',
            category: 'AI',
            label: translate(schema, plugin.t, 'ai.investigate_outliers_label'),
            keywords: 'ai investigate outliers anomalies data quality diagnostics',
            execute: () => emit('open-ai-investigate'),
        })
    }

    if (props.table.ai?.canWhatIfSimulation.value) {
        list.push({
            id: 'ai:what-if',
            category: 'AI',
            label: 'Run AI What-If simulation',
            keywords: 'ai what if simulate impact forecast discount markup scenario',
            execute: () => emit('open-ai-what-if'),
        })
    }

    if (props.table.ai?.canTriageApprovals.value) {
        list.push({
            id: 'ai:approval-triage',
            category: 'AI',
            label: translate(schema, plugin.t, 'ai.triage_command_label'),
            keywords: 'ai approval triage queue pending sla overdue maker checker',
            execute: () => emit('open-ai-triage'),
        })
    }

    if (props.table.ai?.canDiagnose.value) {
        list.push({
            id: 'ai:diagnose',
            category: 'AI',
            label: translate(schema, plugin.t, 'ai.diagnose_command_label'),
            keywords: 'ai diagnose missing disabled blocked why record action',
            execute: () => emit('open-ai-diagnose'),
        })
    }

    if (props.table.ai?.canPromptLibrary.value) {
        for (const tpl of props.table.ai.promptTemplates.value) {
            const badges: string[] = []
            if (tpl.parameters.length > 0) {
                badges.push(
                    translate(schema, plugin.t, 'ai.prompts_inputs_count', {
                        count: tpl.parameters.length,
                    }),
                )
            }
            if (tpl.scope === 'team') {
                badges.push(translate(schema, plugin.t, 'ai.prompts_scope_team'))
            }
            list.push({
                id: `ai-prompt:${tpl.id}`,
                category: tpl.category ? `AI Prompt · ${tpl.category}` : 'AI Prompt',
                label: tpl.title,
                keywords: `ai prompt shortcut ${tpl.scope} ${tpl.target} ${tpl.category ?? ''} ${tpl.title} ${tpl.description ?? ''} ${tpl.template} ${tpl.parameters.map((p) => p.key).join(' ')}`,
                badges,
                execute: () => emit('open-ai-prompt', tpl.id),
            })
        }
    }

    return list
})

const filteredCommands = computed<CommandItem[]>(() => {
    const q = searchQuery.value.trim().toLowerCase()
    if (q === '') {
        return allCommands.value
    }
    return allCommands.value.filter(
        (cmd) =>
            cmd.label.toLowerCase().includes(q) ||
            cmd.category.toLowerCase().includes(q) ||
            cmd.keywords.toLowerCase().includes(q),
    )
})

const canAiAskFallback = computed<boolean>(
    () =>
        Boolean(props.table.ai?.canOpenAssistant?.value ?? props.table.ai?.canQuery.value) &&
        searchQuery.value.trim() !== '' &&
        filteredCommands.value.length === 0,
)

const aiFallbackOptionId = computed(() => `${optionIdPrefix}-ai-fallback`)

function getOptionId(index: number): string {
    return `${optionIdPrefix}-opt-${index}`
}

const activeOptionId = computed<string | undefined>(() => {
    if (canAiAskFallback.value) {
        return aiFallbackOptionId.value
    }
    if (filteredCommands.value[activeIndex.value]) {
        return getOptionId(activeIndex.value)
    }
    return undefined
})

watch(filteredCommands, (next) => {
    if (next.length === 0) {
        activeIndex.value = 0
    } else if (activeIndex.value >= next.length) {
        activeIndex.value = 0
    }
})

watch(
    [activeIndex, activeOptionId, () => props.open],
    async ([, optionId, isOpen]) => {
        if (!isOpen || !optionId) {
            return
        }
        await nextTick()
        const listboxEl = listboxRef.value
        if (!listboxEl) {
            return
        }
        const activeEl = listboxEl.querySelector<HTMLElement>(`#${escapeSelectorAttr(optionId)}`)
        if (activeEl && typeof activeEl.scrollIntoView === 'function') {
            activeEl.scrollIntoView({ block: 'nearest' })
        }
    },
    { flush: 'post' },
)

async function runCommand(item: CommandItem): Promise<void> {
    emit('close')
    await item.execute()
}

function runAiFallback(): void {
    const promptText = searchQuery.value.trim()
    if (promptText === '') {
        return
    }
    emit('close')
    emit('open-ai-query', promptText)
}

function onInputKeydown(event: KeyboardEvent): void {
    const count = filteredCommands.value.length
    if (event.key === 'ArrowDown') {
        if (count === 0) {
            return
        }
        event.preventDefault()
        activeIndex.value = (activeIndex.value + 1) % count
        return
    }
    if (event.key === 'ArrowUp') {
        if (count === 0) {
            return
        }
        event.preventDefault()
        activeIndex.value = (activeIndex.value - 1 + count) % count
        return
    }
    if (event.key === 'Enter') {
        if (canAiAskFallback.value) {
            event.preventDefault()
            runAiFallback()
            return
        }
        const selected = filteredCommands.value[activeIndex.value]
        if (selected) {
            event.preventDefault()
            void runCommand(selected)
        }
    }
}

function onSearchInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        searchQuery.value = target.value
        activeIndex.value = 0
    }
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-command-palette
        class="fixed inset-0 z-50 flex items-start justify-center bg-slate-950/50 p-4 pt-16 sm:pt-24"
        @click.self="emit('close')"
        @keydown.escape.prevent.stop="emit('close')"
    >
        <div
            ref="panelEl"
            role="dialog"
            aria-modal="true"
            aria-label="Command palette"
            class="w-full max-w-lg overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-tabula-text shadow-2xl"
            :class="props.ui?.commandPalette"
        >
            <div class="flex items-center gap-2 border-b border-tabula-border px-3.5 py-2.5 focus-within:ring-2 focus-within:ring-inset focus-within:ring-tabula-accent">
                <component :is="searchIcon" class="h-4 w-4 shrink-0 text-tabula-muted" />
                <input
                    data-tabula-command-palette-input
                    type="search"
                    role="combobox"
                    aria-autocomplete="list"
                    aria-expanded="true"
                    :aria-controls="listboxId"
                    :aria-activedescendant="activeOptionId"
                    :value="searchQuery"
                    :placeholder="
                        translate(props.table.schema.value, plugin.t, 'command_palette.placeholder')
                    "
                    :aria-label="
                        translate(props.table.schema.value, plugin.t, 'command_palette.placeholder')
                    "
                    class="w-full bg-transparent text-sm text-tabula-text placeholder:text-tabula-muted focus:outline-transparent"
                    @input="onSearchInput"
                    @keydown="onInputKeydown"
                />
                <button
                    type="button"
                    data-tabula-command-palette-close
                    :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('close')"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div
                :id="listboxId"
                ref="listboxEl"
                role="listbox"
                aria-label="Commands"
                class="max-h-72 overflow-y-auto overscroll-contain p-1.5"
            >
                <button
                    v-if="canAiAskFallback"
                    :id="aiFallbackOptionId"
                    type="button"
                    role="option"
                    aria-selected="true"
                    data-tabula-command-item="ai:ask-fallback"
                    class="flex w-full items-center justify-between gap-3 rounded-md bg-tabula-accent/15 px-3 py-2 text-start text-xs text-tabula-accent transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent"
                    @click="runAiFallback"
                >
                    <span class="flex min-w-0 items-center gap-2 font-medium">
                        <component :is="sparklesIcon" class="h-3.5 w-3.5 shrink-0" />
                        <span class="truncate">Ask AI: "{{ searchQuery.trim() }}"</span>
                    </span>
                    <span class="shrink-0 rounded bg-tabula-surface px-1.5 py-0.5 text-[10px] font-medium text-tabula-accent">
                        AI
                    </span>
                </button>

                <p
                    v-else-if="filteredCommands.length === 0"
                    class="px-3 py-6 text-center text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'command_palette.no_results') }}
                </p>

                <button
                    v-for="(item, index) in filteredCommands"
                    :id="getOptionId(index)"
                    :key="item.id"
                    type="button"
                    role="option"
                    :aria-selected="index === activeIndex"
                    :data-tabula-command-item="item.id"
                    class="flex w-full items-center justify-between gap-3 rounded-md px-3 py-2 text-start text-xs transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent"
                    :class="
                        index === activeIndex
                            ? 'bg-tabula-accent/15 text-tabula-accent'
                            : 'text-tabula-text hover:bg-tabula-surface-subtle'
                    "
                    @mouseenter="activeIndex = index"
                    @click="runCommand(item)"
                >
                    <span class="flex min-w-0 items-center gap-2 font-medium">
                        <component :is="commandIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
                        <span class="truncate">{{ item.label }}</span>
                    </span>
                    <span class="flex shrink-0 items-center gap-1">
                        <span
                            v-for="badge in item.badges ?? []"
                            :key="badge"
                            class="rounded bg-tabula-surface px-1.5 py-0.5 text-[10px] font-medium text-tabula-accent"
                        >
                            {{ badge }}
                        </span>
                        <span class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted">
                            {{ item.category }}
                        </span>
                    </span>
                </button>
            </div>
        </div>
    </div>
</template>
