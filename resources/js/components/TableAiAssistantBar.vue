<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
    type Component,
} from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import {
    buildProposalChipKey,
    getIncludedCompareRows,
    hasActiveProposalQueryChanges,
} from '../composables/useTableAi'
import { computeRovingIndex } from '../utils/menuKeyboard'
import type { AiAssistantMode, DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { AiFormulaProposalResponse, AiProposedChip } from '../types/wire'

const TableAiRowPinPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiRowPinPreview.vue'),
)
const TableAiComparePreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiComparePreview.vue'),
)

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    mode?: AiAssistantMode | undefined
    initialMode?: AiAssistantMode | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'update:mode': [mode: AiAssistantMode]
    'open-formula-proposal': [proposal: AiFormulaProposalResponse]
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const scaleIcon = computed(() => resolveIcon('scale', plugin.icons))
const eyeIcon = computed(() => resolveIcon('eye', plugin.icons))
const eyeOffIcon = computed(() => resolveIcon('eyeOff', plugin.icons))
const columnsIcon = computed(() => resolveIcon('columns', plugin.icons))
const gripIcon = computed(() => resolveIcon('grip', plugin.icons))
const pinIcon = computed(() => resolveIcon('pin', plugin.icons))
const slidersIcon = computed(() => resolveIcon('sliders', plugin.icons))
const listIcon = computed(() => resolveIcon('list', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))

const UI_CHIP_TYPES = new Set<AiProposedChip['type']>([
    'hide_column',
    'show_column',
    'visible_columns',
    'column_set',
    'reset_layout',
    'column_order',
    'move_columns_first',
    'move_columns_last',
    'pin_left',
    'pin_right',
    'unpin_column',
    'density',
    'wrap',
    'column_wrap',
])

const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const modeTablistRef = useTemplateRef<HTMLElement>('modeTablistEl')
const queryTabId = useId()
const actionTabId = useId()
const batchTabId = useId()
const formulaTabId = useId()
const tabPanelId = useId()

const localPrompt = shallowRef(props.table.ai.prompt.value)
const undoAnnouncement = shallowRef('')
const localBatchPrompt = shallowRef(props.table.ai.batchEditPrompt.value)
const localFormulaPrompt = shallowRef('')
const useCurrentSelection = shallowRef(props.table.selectedCount.value > 0)
const limitToSelection = shallowRef(true)
const localMode = shallowRef<AiAssistantMode>(
    props.mode ?? props.initialMode ?? props.table.ai.assistantMode.value,
)

const canOpenQueryAssistant = computed<boolean>(() => props.table.ai.canOpenAssistant.value)
const canProposeAction = computed<boolean>(() => props.table.ai.canProposeAction.value)
const canBatchEdit = computed<boolean>(() => props.table.ai.canBatchEdit.value)
const canAuthorFormula = computed<boolean>(() => props.table.ai.canAuthorFormula.value)

const availableModes = computed<readonly AiAssistantMode[]>(() => {
    const modes: AiAssistantMode[] = []
    if (canOpenQueryAssistant.value) {
        modes.push('query')
    }
    if (canProposeAction.value) {
        modes.push('action')
    }
    if (canBatchEdit.value) {
        modes.push('batch_edits')
    }
    if (canAuthorFormula.value) {
        modes.push('formula')
    }
    return modes
})

const useFormulaGroupSwitch = computed<boolean>(
    () => canAuthorFormula.value && !canProposeAction.value && !canBatchEdit.value,
)
const hasTablistSwitch = computed<boolean>(
    () => availableModes.value.length > 1 && !useFormulaGroupSwitch.value,
)

function isModeAvailable(mode: AiAssistantMode): boolean {
    return availableModes.value.includes(mode)
}

const resolvedMode = computed<AiAssistantMode>(() => {
    const candidate = props.mode ?? localMode.value
    if (isModeAvailable(candidate)) {
        return candidate
    }
    const aiMode = props.table.ai.assistantMode.value
    if (isModeAvailable(aiMode)) {
        return aiMode
    }
    return availableModes.value[0] ?? 'query'
})

const isActionMode = computed<boolean>(
    () => resolvedMode.value === 'action' && canProposeAction.value,
)
const isBatchMode = computed<boolean>(
    () => resolvedMode.value === 'batch_edits' && canBatchEdit.value,
)
const isFormulaMode = computed<boolean>(
    () => resolvedMode.value === 'formula' && canAuthorFormula.value,
)
const isQueryMode = computed<boolean>(
    () => !isActionMode.value && !isBatchMode.value && !isFormulaMode.value,
)

const tabIds = computed<Record<AiAssistantMode, string>>(() => ({
    query: queryTabId,
    action: actionTabId,
    batch_edits: batchTabId,
    formula: formulaTabId,
}))

const activeTabId = computed<string>(() => tabIds.value[resolvedMode.value])
const explicitSelectedCount = computed<number>(() => props.table.selectedKeys.value.length)
const isSelectAllMatching = computed<boolean>(() => props.table.selectAllMatching.value)
const batchEditMaxChanges = computed<number | null>(
    () => props.table.schema.value.ai?.batch_edit_max_changes ?? null,
)
const exceedsSelectionCap = computed<boolean>(
    () =>
        batchEditMaxChanges.value !== null &&
        explicitSelectedCount.value > batchEditMaxChanges.value,
)
const isBatchSelectionBlocked = computed<boolean>(
    () =>
        isBatchMode.value &&
        explicitSelectedCount.value > 0 &&
        limitToSelection.value &&
        exceedsSelectionCap.value,
)

watch(
    () => props.table.ai.prompt.value,
    (nextPrompt) => {
        if (nextPrompt !== localPrompt.value) {
            localPrompt.value = nextPrompt
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    () => props.table.ai.batchEditPrompt.value,
    (nextPrompt) => {
        if (nextPrompt !== localBatchPrompt.value) {
            localBatchPrompt.value = nextPrompt
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    [() => props.open, () => props.initialMode],
    ([isOpen, nextInitial]) => {
        if (!isOpen) {
            return
        }
        if (props.mode === undefined && nextInitial !== undefined && isModeAvailable(nextInitial)) {
            localMode.value = nextInitial
            props.table.ai.setAssistantMode(nextInitial)
        }
    },
    { immediate: true, flush: 'sync' },
)
watch(
    () => props.open,
    async (isOpen) => {
        if (isOpen) {
            if (props.table.selectedCount.value > 0) {
                useCurrentSelection.value = true
            }
            await nextTick()
            promptInputRef.value?.focus()
        }
    },
    { immediate: true },
)

watch(
    () => props.table.ai.queryStatus.value,
    (status) => {
        if (status !== 'idle') {
            undoAnnouncement.value = ''
        }
    },
    { flush: 'sync' },
)

watch(
    () => props.mode,
    (nextMode) => {
        if (nextMode !== undefined && isModeAvailable(nextMode)) {
            localMode.value = nextMode
            props.table.ai.setAssistantMode(nextMode)
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    () => props.table.ai.assistantMode.value,
    (nextAiMode) => {
        if (isModeAvailable(nextAiMode) && localMode.value !== nextAiMode) {
            localMode.value = nextAiMode
            if (props.mode !== undefined && props.mode !== nextAiMode) {
                emit('update:mode', nextAiMode)
            }
        }
    },
    { flush: 'sync' },
)

watch(
    availableModes,
    (modes) => {
        if (modes.length === 0) {
            return
        }
        const current = props.mode ?? localMode.value
        if (!modes.includes(current)) {
            const fallback = modes[0]!
            localMode.value = fallback
            props.table.ai.setAssistantMode(fallback)
            emit('update:mode', fallback)
        }
    },
    { flush: 'sync' },
)

watch(
    () => props.table.selectedCount.value,
    (nextCount, prevCount) => {
        if (nextCount > 0 && prevCount === 0) {
            useCurrentSelection.value = true
        } else if (nextCount === 0) {
            useCurrentSelection.value = false
        }
    },
)
const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)

const examplePrompts = computed<readonly string[]>(() => {
    const ai = props.table.schema.value.ai
    if (isBatchMode.value) {
        return ai?.batch_edit_example_prompts ?? []
    }
    if (isFormulaMode.value) {
        return ai?.formula_example_prompts ?? []
    }
    return ai?.example_prompts ?? []
})

const activeInputValue = computed<string>(() => {
    if (isBatchMode.value) {
        return localBatchPrompt.value
    }
    if (isFormulaMode.value) {
        return localFormulaPrompt.value
    }
    return localPrompt.value
})

const isLoading = computed<boolean>(() => {
    if (isBatchMode.value) {
        return props.table.ai.batchEditStatus.value === 'loading'
    }
    if (isActionMode.value) {
        return props.table.ai.actionProposalStatus.value === 'proposing'
    }
    if (isFormulaMode.value) {
        return props.table.ai.formulaStatus.value === 'loading'
    }
    return props.table.ai.queryStatus.value === 'loading'
})

const activeError = computed<string | null>(() => {
    if (isBatchMode.value) {
        return props.table.ai.batchEditError.value
    }
    if (isActionMode.value) {
        return props.table.ai.actionProposalError.value
    }
    if (isFormulaMode.value) {
        return null
    }
    return props.table.ai.queryError.value
})

const activeErrorDetail = computed<string | null>(() => {
    if (isBatchMode.value) {
        return props.table.ai.batchEditErrorDetail.value
    }
    if (isActionMode.value || isFormulaMode.value) {
        return null
    }
    return props.table.ai.queryErrorDetail.value
})

const activeProposal = computed(() => props.table.ai.proposal.value)
const activeBatchResult = computed(() => props.table.ai.batchEditResult.value)

const batchEmptyDetails = computed<string>(() => {
    const res = activeBatchResult.value
    if (!res) {
        return ''
    }
    const parts: string[] = []
    if (res.skipped_summary.unchanged_count > 0) {
        parts.push(`${res.skipped_summary.unchanged_count} already matched`)
    }
    if (res.skipped_summary.unauthorized_count > 0) {
        parts.push(`${res.skipped_summary.unauthorized_count} skipped due to permissions`)
    }
    if (res.skipped_summary.locked_count > 0) {
        parts.push(`${res.skipped_summary.locked_count} locked`)
    }
    if (res.skipped_summary.validation_failed_count > 0) {
        parts.push(`${res.skipped_summary.validation_failed_count} failed validation`)
    }
    return parts.join(', ')
})

const batchEmptyNoticeText = computed<string>(() => {
    const base = translate(props.table.schema.value, plugin.t, 'ai.batch_edit_empty_notice')
    if (batchEmptyDetails.value !== '') {
        return `${base} (${batchEmptyDetails.value})`
    }
    return activeBatchResult.value?.explanation || base
})

const regionAriaLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_label')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.title')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.formula_label')
    }
    return translate(s, plugin.t, 'ai.ask_label')
})

const inputPlaceholder = computed<string>(() => {
    const s = props.table.schema.value
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_placeholder')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.prompt_placeholder')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.formula_placeholder')
    }
    if (props.table.ai.canQuery.value) {
        if (props.table.ai.canColumnLayout.value) {
            return translate(s, plugin.t, 'ai.ask_placeholder_layout')
        }
        if (props.table.ai.canColumnVisibility.value) {
            return translate(s, plugin.t, 'ai.ask_placeholder_columns')
        }
        return translate(s, plugin.t, 'ai.ask_placeholder')
    }
    if (props.table.ai.canPinRows.value && !props.table.ai.canCompareRows.value) {
        return translate(s, plugin.t, 'ai.pin_rows_command_label')
    }
    if (props.table.ai.canCompareRows.value && !props.table.ai.canPinRows.value) {
        return translate(s, plugin.t, 'ai.compare_rows_command_label')
    }
    return translate(s, plugin.t, 'ai.ask_placeholder')
})

const inputAriaLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_label')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.propose_mode')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.formula_label')
    }
    return translate(s, plugin.t, 'ai.ask_label')
})

const submitLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_submit')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.propose_submit')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.formula_generate')
    }
    return translate(s, plugin.t, 'ai.submit')
})

const loadingLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_loading')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.proposing')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.loading_formula')
    }
    return translate(s, plugin.t, 'ai.loading_query')
})

function isUiChip(chip: AiProposedChip): boolean {
    return UI_CHIP_TYPES.has(chip.type)
}

function resolveChipIcon(type: AiProposedChip['type']): Component | null {
    switch (type) {
        case 'hide_column':
            return eyeOffIcon.value
        case 'show_column':
            return eyeIcon.value
        case 'visible_columns':
        case 'column_set':
            return columnsIcon.value
        case 'column_order':
        case 'move_columns_first':
        case 'move_columns_last':
            return gripIcon.value
        case 'pin_left':
        case 'pin_right':
        case 'unpin_column':
            return pinIcon.value
        case 'density':
            return slidersIcon.value
        case 'wrap':
        case 'column_wrap':
            return listIcon.value
        case 'reset_layout':
            return refreshIcon.value
        default:
            return null
    }
}

const chipRenderEntries = computed(() => {
    const current = activeProposal.value
    if (!current) {
        return []
    }
    const excluded = props.table.ai.excludedChipKeys.value
    return current.applied_chips.map((chip) => {
        const chipKey = buildProposalChipKey(chip)
        const isExcluded = excluded.has(chipKey)
        const isUi = isUiChip(chip)
        const icon = resolveChipIcon(chip.type)
        const classes = isExcluded
            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
            : isUi
              ? 'border-tabula-accent/70 bg-tabula-surface-subtle text-tabula-text'
              : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text'
        return { chip, chipKey, isExcluded, isUi, icon, classes }
    })
})

const hasActiveQueryChanges = computed<boolean>(() => {
    if (!props.table.ai.canQuery.value) {
        return false
    }
    const current = activeProposal.value
    if (!current) {
        return false
    }
    if (hasActiveProposalQueryChanges(current, props.table.ai.excludedChipKeys.value)) {
        return true
    }
    const hasRawPatch = Object.values(current.patch).some((v) => v !== undefined)
    const hasRawUiPatch = Boolean(
        current.ui_patch && Object.keys(current.ui_patch).length > 0,
    )
    return (
        props.table.schema.value.ai?.merge_mode === 'replace' &&
        current.applied_chips.length === 0 &&
        !hasRawPatch &&
        !hasRawUiPatch &&
        current.row_pinning == null &&
        current.compare_rows == null
    )
})

const hasActiveUiChanges = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current) {
        return false
    }
    if (chipRenderEntries.value.some((entry) => entry.isUi && !entry.isExcluded)) {
        return true
    }
    return (
        (props.table.ai.canColumnVisibility.value || props.table.ai.canColumnLayout.value) &&
        current.ui_patch != null &&
        Object.keys(current.ui_patch).length > 0 &&
        chipRenderEntries.value.every((entry) => !entry.isUi)
    )
})

const hasApplicablePinRows = computed<boolean>(() => {
    const pinProposal = activeProposal.value?.row_pinning
    if (!pinProposal || pinProposal.rows.length === 0) {
        return false
    }
    const excluded = props.table.ai.excludedPinRowKeys.value
    return pinProposal.rows.some((row) => !excluded.has(row.key))
})

const compareProposal = computed(() => activeProposal.value?.compare_rows ?? null)

const selectedCompareCount = computed<number>(
    () =>
        getIncludedCompareRows(
            activeProposal.value,
            props.table.ai.excludedCompareRowKeys.value,
        ).length,
)

const hasReadyCompare = computed<boolean>(() => {
    const cmp = compareProposal.value
    return cmp !== null && cmp.status === 'ready' && selectedCompareCount.value >= cmp.rule.min_rows
})

const isApplyDisabled = computed<boolean>(
    () =>
        !hasActiveQueryChanges.value &&
        !hasActiveUiChanges.value &&
        !hasApplicablePinRows.value &&
        !hasReadyCompare.value,
)

const applyButtonLabel = computed<string>(() => {
    const s = props.table.schema.value
    const cmp = compareProposal.value
    if (
        hasReadyCompare.value &&
        (hasActiveQueryChanges.value || hasActiveUiChanges.value || hasApplicablePinRows.value)
    ) {
        return translate(s, plugin.t, 'ai.compare_rows_apply_combined', {
            count: selectedCompareCount.value,
        })
    }
    if (cmp !== null && cmp.status === 'ready') {
        return translate(s, plugin.t, 'ai.compare_rows_apply', {
            count: selectedCompareCount.value,
        })
    }
    return translate(s, plugin.t, 'ai.apply')
})

const appliedNoticeText = computed<string>(() => {
    const s = props.table.schema.value
    const pinSummary = props.table.ai.lastAppliedPinSummary.value
    if (pinSummary !== null) {
        if (pinSummary.action === 'unpin') {
            return translate(s, plugin.t, 'ai.pin_rows_unpinned', {
                count: pinSummary.count,
            })
        }
        if (pinSummary.position === 'bottom') {
            return translate(s, plugin.t, 'ai.pin_rows_applied_bottom', {
                count: pinSummary.count,
            })
        }
        return translate(s, plugin.t, 'ai.pin_rows_applied_top', {
            count: pinSummary.count,
        })
    }
    return translate(s, plugin.t, 'ai.applied_notice')
})

const liveAnnouncement = computed<string>(() => {
    const s = props.table.schema.value
    if (isActionMode.value) {
        const actionStatus = props.table.ai.actionProposalStatus.value
        if (actionStatus === 'proposing') {
            return translate(s, plugin.t, 'ai.actions.proposing')
        }
        if (actionStatus === 'error' && props.table.ai.actionProposalError.value) {
            return props.table.ai.actionProposalError.value
        }
        return ''
    }
    if (isBatchMode.value) {
        const status = props.table.ai.batchEditStatus.value
        if (status === 'loading') {
            return translate(s, plugin.t, 'ai.batch_edit_loading')
        }
        if (status === 'staged' && activeBatchResult.value !== null) {
            if (activeBatchResult.value.drafts.length > 0) {
                return translate(s, plugin.t, 'ai.batch_edit_staged_notice', {
                    count: activeBatchResult.value.drafts.length,
                })
            }
            return batchEmptyNoticeText.value
        }
        if (status === 'error' && props.table.ai.batchEditError.value) {
            return props.table.ai.batchEditError.value
        }
        return ''
    }
    if (isFormulaMode.value) {
        const fStatus = props.table.ai.formulaStatus.value
        if (fStatus === 'loading') {
            return translate(s, plugin.t, 'ai.loading_formula')
        }
        if (fStatus === 'ready' && props.table.ai.formulaProposal.value !== null) {
            return translate(s, plugin.t, 'ai.formula_ready_announcement')
        }
        if (fStatus === 'error' && props.table.ai.formulaError.value) {
            return props.table.ai.formulaError.value
        }
        return ''
    }
    const status = props.table.ai.queryStatus.value
    if (status === 'loading') {
        return translate(s, plugin.t, 'ai.loading_query')
    }
    if (status === 'proposal' && activeProposal.value !== null) {
        if (compareProposal.value?.status === 'ready') {
            return `${activeProposal.value.explanation} Found ${selectedCompareCount.value} rows to compare. Review and open comparison.`
        }
        return activeProposal.value.explanation
    }
    if (status === 'applied') {
        return appliedNoticeText.value
    }
    if (status === 'error' && props.table.ai.queryError.value) {
        return props.table.ai.queryError.value
    }
    if (status === 'idle' && undoAnnouncement.value !== '') {
        return undoAnnouncement.value
    }
    return ''
})

function getModeTabLabel(mode: AiAssistantMode): string {
    const s = props.table.schema.value
    if (mode === 'action') {
        return translate(s, plugin.t, 'ai.actions.propose_mode')
    }
    if (mode === 'batch_edits') {
        return translate(s, plugin.t, 'ai.mode_batch_edits')
    }
    if (mode === 'formula') {
        return translate(s, plugin.t, 'ai.mode_formula')
    }
    return translate(s, plugin.t, 'ai.mode_query')
}

function selectMode(next: AiAssistantMode, focusPrompt = false): void {
    if (!isModeAvailable(next)) {
        return
    }
    localMode.value = next
    props.table.ai.setAssistantMode(next)
    emit('update:mode', next)
    if (focusPrompt) {
        void nextTick(() => {
            promptInputRef.value?.focus()
        })
    }
}

function onModeKeydown(event: KeyboardEvent, currentIndex: number): void {
    const modes = availableModes.value
    const nextIndex = computeRovingIndex(event.key, currentIndex, modes.length, {
        orientation: 'horizontal',
        rtl: props.table.schema.value.dir === 'rtl',
    })
    if (nextIndex === null) {
        return
    }
    const nextMode = modes[nextIndex]
    if (!nextMode) {
        return
    }
    event.preventDefault()
    selectMode(nextMode, false)
    void nextTick(() => {
        const buttons = modeTablistRef.value?.querySelectorAll<HTMLButtonElement>('[role="tab"]')
        buttons?.[nextIndex]?.focus()
    })
}

function onToggleChip(chipKey: string): void {
    props.table.ai.toggleProposalChip(chipKey)
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = maxPromptLength.value
    const value =
        maxLen > 0 && target.value.length > maxLen ? target.value.slice(0, maxLen) : target.value
    if (value !== target.value) {
        target.value = value
    }
    if (isBatchMode.value) {
        localBatchPrompt.value = value
        props.table.ai.setBatchEditPrompt(value)
    } else if (isFormulaMode.value) {
        localFormulaPrompt.value = value
    } else {
        localPrompt.value = value
        props.table.ai.setPrompt(value)
    }
}

function submitBatchPrompt(text: string): void {
    const useSelection =
        explicitSelectedCount.value > 0 ? limitToSelection.value : false
    if (useSelection && exceedsSelectionCap.value) {
        return
    }
    void props.table.ai.requestAiBatchEdits(text, { useSelection })
}

async function submitFormulaPrompt(rawPrompt: string): Promise<void> {
    const result = await props.table.ai.authorFormula(rawPrompt)
    if (result !== null) {
        emit('open-formula-proposal', result)
    }
}

function onSubmit(): void {
    if (activeInputValue.value.trim() === '' || isLoading.value || isBatchSelectionBlocked.value) {
        return
    }
    if (isBatchMode.value) {
        submitBatchPrompt(localBatchPrompt.value)
        return
    }
    if (isActionMode.value) {
        void props.table.ai.proposeAiAction(localPrompt.value, {
            includeSelection:
                useCurrentSelection.value && props.table.selectedCount.value > 0,
        })
        return
    }
    if (isFormulaMode.value) {
        void submitFormulaPrompt(localFormulaPrompt.value)
        return
    }
    void props.table.ai.submitAiQuery(localPrompt.value)
}

function onSelectExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    if (isBatchMode.value) {
        localBatchPrompt.value = clamped
        props.table.ai.setBatchEditPrompt(clamped)
        if (!isBatchSelectionBlocked.value) {
            submitBatchPrompt(clamped)
        }
        return
    }
    if (isFormulaMode.value) {
        localFormulaPrompt.value = clamped
        void submitFormulaPrompt(clamped)
        return
    }
    localPrompt.value = clamped
    props.table.ai.setPrompt(clamped)
    if (isActionMode.value) {
        void props.table.ai.proposeAiAction(clamped, {
            includeSelection:
                useCurrentSelection.value && props.table.selectedCount.value > 0,
        })
        return
    }
    void props.table.ai.submitAiQuery(clamped)
}

function onToggleIncludeSelection(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        useCurrentSelection.value = target.checked
    }
}

function onRefine(): void {
    promptInputRef.value?.focus()
}

function onDismissProposal(): void {
    props.table.ai.discardAiProposal()
}

function onUndo(): void {
    const hadPinUndo = props.table.ai.lastAppliedPinSummary.value !== null
    props.table.ai.undoLastAiQuery()
    undoAnnouncement.value = translate(
        props.table.schema.value,
        plugin.t,
        hadPinUndo ? 'ai.pin_rows_undone' : 'ai.undo',
    )
}

function onClose(): void {
    const wasQueryLoading = isQueryMode.value && props.table.ai.queryStatus.value === 'loading'
    if (isLoading.value) {
        props.table.ai.cancelAiRequests()
    }
    if (isQueryMode.value && (wasQueryLoading || props.table.ai.queryStatus.value === 'proposal')) {
        props.table.ai.discardAiProposal()
    }
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open && availableModes.length > 0"
        role="region"
        :aria-label="regionAriaLabel"
        :aria-busy="isLoading ? 'true' : undefined"
        data-tabula-ai-assistant-bar
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiBar"
        @keydown.escape.prevent.stop="onClose"
    >
        <p class="sr-only" aria-live="polite">
            {{ liveAnnouncement }}
        </p>

        <div
            v-if="useFormulaGroupSwitch"
            role="group"
            aria-label="AI mode"
            :data-tabula-ai-mode="resolvedMode"
            class="mb-2 inline-flex rounded-md border border-tabula-border bg-tabula-surface p-0.5"
        >
            <button
                v-for="modeOption in availableModes"
                :key="modeOption"
                type="button"
                :data-tabula-ai-mode-option="modeOption"
                :aria-pressed="resolvedMode === modeOption"
                class="inline-flex min-h-7 items-center rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    resolvedMode === modeOption
                        ? 'bg-tabula-accent/15 text-tabula-accent'
                        : 'text-tabula-muted hover:text-tabula-text'
                "
                @click="selectMode(modeOption, true)"
            >
                {{ getModeTabLabel(modeOption) }}
            </button>
        </div>

        <div v-else-if="hasTablistSwitch" class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <div
                ref="modeTablistEl"
                role="tablist"
                data-tabula-ai-mode-switch
                :aria-label="translate(props.table.schema.value, plugin.t, 'ai.actions.mode_group_label')"
                class="inline-flex rounded-md border border-tabula-border bg-tabula-surface p-0.5"
            >
                <button
                    v-for="(modeOption, index) in availableModes"
                    :id="tabIds[modeOption]"
                    :key="modeOption"
                    type="button"
                    role="tab"
                    :data-tabula-ai-mode="modeOption"
                    :data-tabula-ai-mode-option="modeOption"
                    :aria-selected="resolvedMode === modeOption ? 'true' : 'false'"
                    :aria-controls="tabPanelId"
                    :tabindex="resolvedMode === modeOption ? 0 : -1"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        resolvedMode === modeOption
                            ? 'bg-tabula-accent text-white shadow-2xs'
                            : 'text-tabula-muted hover:text-tabula-text'
                    "
                    @click="selectMode(modeOption, true)"
                    @keydown="onModeKeydown($event, index)"
                >
                    <component
                        :is="modeOption === 'batch_edits' ? pencilIcon : sparklesIcon"
                        class="h-3.5 w-3.5"
                    />
                    <span>{{ getModeTabLabel(modeOption) }}</span>
                </button>
            </div>
        </div>

        <div
            :id="hasTablistSwitch ? tabPanelId : undefined"
            :role="hasTablistSwitch ? 'tabpanel' : undefined"
            :aria-labelledby="hasTablistSwitch ? activeTabId : undefined"
        >
        <form class="flex flex-wrap items-center gap-2" @submit.prevent="onSubmit">
            <div class="relative min-w-60 flex-1">
                <span
                    class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-accent"
                >
                    <component :is="isBatchMode ? pencilIcon : sparklesIcon" class="h-4 w-4" />
                </span>
                <input
                    ref="promptInputEl"
                    type="text"
                    data-tabula-ai-prompt-input
                    :value="activeInputValue"
                    :maxlength="maxPromptLength"
                    :placeholder="inputPlaceholder"
                    :aria-label="inputAriaLabel"
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-16 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    @input="onPromptInput"
                />
                <span
                    data-tabula-ai-char-count
                    class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                >
                    {{ activeInputValue.length }}/{{ maxPromptLength }}
                </span>
            </div>

            <label
                v-if="isActionMode && props.table.selectedCount.value > 0"
                class="inline-flex min-h-9 cursor-pointer items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text"
            >
                <input
                    type="checkbox"
                    data-tabula-ai-include-selection
                    :checked="useCurrentSelection"
                    class="h-3.5 w-3.5 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @change="onToggleIncludeSelection"
                />
                <span>
                    {{
                        translate(props.table.schema.value, plugin.t, 'ai.actions.include_selection', {
                            count: props.table.selectedCount.value,
                        })
                    }}
                </span>
            </label>

            <button
                v-if="isLoading"
                type="button"
                data-tabula-ai-cancel
                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="props.table.ai.cancelAiRequests()"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.cancel') }}
            </button>
            <button
                v-else
                type="button"
                data-tabula-ai-submit
                :disabled="activeInputValue.trim() === '' || isBatchSelectionBlocked"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSubmit"
            >
                <component :is="isBatchMode ? pencilIcon : sparklesIcon" class="h-3.5 w-3.5" />
                <span>{{ submitLabel }}</span>
            </button>

            <button
                type="button"
                data-tabula-ai-close
                :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onClose"
            >
                <component :is="closeIcon" class="h-4 w-4" />
            </button>
        </form>

        <div
            v-if="isBatchMode"
            class="mt-2 flex flex-wrap items-center justify-between gap-2 text-xs text-tabula-muted"
        >
            <p data-tabula-ai-batch-safety-note>
                {{ translate(props.table.schema.value, plugin.t, 'ai.batch_edit_safety_note') }}
            </p>

            <label
                v-if="explicitSelectedCount > 0"
                data-tabula-ai-limit-selection
                class="inline-flex min-h-7 cursor-pointer items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-text"
            >
                <input
                    v-model="limitToSelection"
                    type="checkbox"
                    data-tabula-ai-limit-selection-checkbox
                    class="h-3.5 w-3.5 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                />
                <span>
                    {{
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            'ai.batch_edit_limit_selection',
                            { count: explicitSelectedCount },
                        )
                    }}
                </span>
            </label>

            <p
                v-else-if="isSelectAllMatching"
                data-tabula-ai-select-all-notice
                class="text-[11px] text-amber-800 dark:text-amber-300"
            >
                Select specific rows to scope by selection — "Select all matching" targets active filters instead<template v-if="batchEditMaxChanges !== null"> (up to {{ batchEditMaxChanges }} changes)</template>.
            </p>
        </div>

        <p
            v-if="isBatchMode && explicitSelectedCount > 0 && exceedsSelectionCap"
            data-tabula-ai-selection-cap-notice
            role="status"
            class="mt-1.5 rounded-md border border-amber-300 bg-amber-50/80 px-2.5 py-1.5 text-[11px] text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
        >
            <template v-if="limitToSelection">
                Selected {{ explicitSelectedCount }} rows exceeds the {{ batchEditMaxChanges }}-change AI batch limit. Deselect rows or uncheck "Limit to {{ explicitSelectedCount }} selected rows" to target by filters instead.
            </template>
            <template v-else>
                Selection limit unchecked ({{ explicitSelectedCount }} selected exceeds {{ batchEditMaxChanges }}-change cap) — edits will target active filters instead.
            </template>
        </p>

        <div
            v-if="
                !isActionMode &&
                activeInputValue.trim() === '' &&
                examplePrompts.length > 0 &&
                (isBatchMode || isFormulaMode || props.table.ai.queryStatus.value !== 'proposal')
            "
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <button
                v-for="example in examplePrompts"
                :key="example"
                type="button"
                data-tabula-ai-example-prompt
                :disabled="isBatchSelectionBlocked"
                class="inline-flex min-h-7 items-center rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onSelectExample(example)"
            >
                {{ example }}
            </button>
        </div>

        <p
            v-if="isLoading"
            role="status"
            aria-busy="true"
            data-tabula-ai-loading
            class="mt-2 text-xs text-tabula-muted"
        >
            {{ loadingLabel }}
        </p>

        <div
            v-if="isFormulaMode && props.table.ai.formulaError.value"
            role="alert"
            data-tabula-ai-formula-error
            class="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ props.table.ai.formulaError.value }}
            </p>
            <p
                v-if="props.table.ai.formulaErrorDetail.value"
                data-tabula-ai-formula-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ props.table.ai.formulaErrorDetail.value }}
            </p>
        </div>

        <div
            v-if="!isFormulaMode && activeError"
            role="alert"
            data-tabula-ai-error
            class="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="font-medium">
                {{ activeError }}
            </p>
            <p
                v-if="activeErrorDetail"
                data-tabula-ai-error-detail
                class="mt-1 break-words font-mono text-[11px] opacity-90"
            >
                {{ activeErrorDetail }}
            </p>
        </div>

        <template v-if="isBatchMode">
            <div
                v-if="
                    props.table.ai.batchEditStatus.value === 'staged' &&
                    activeBatchResult !== null
                "
                class="mt-2.5"
            >
                <div
                    v-if="activeBatchResult.drafts.length > 0"
                    data-tabula-ai-batch-staged-banner
                    class="rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs text-tabula-text"
                >
                    <p class="font-medium">
                        {{
                            translate(
                                props.table.schema.value,
                                plugin.t,
                                'ai.batch_edit_staged_notice',
                                { count: activeBatchResult.drafts.length },
                            )
                        }}
                    </p>
                    <p v-if="activeBatchResult.explanation" class="mt-0.5 text-tabula-muted">
                        {{ activeBatchResult.explanation }}
                    </p>
                    <p
                        v-if="props.table.ai.batchEditPreservedManualCount.value > 0"
                        data-tabula-ai-batch-preserved-manual
                        class="mt-1 text-[11px] text-amber-800 dark:text-amber-300"
                    >
                        Preserved {{ props.table.ai.batchEditPreservedManualCount.value }} existing manual edits.
                    </p>
                    <ul
                        v-if="activeBatchResult.ambiguities.length > 0"
                        class="mt-1 list-disc space-y-0.5 ps-5 text-[11px] text-amber-800 dark:text-amber-300"
                    >
                        <li v-for="(amb, idx) in activeBatchResult.ambiguities" :key="idx">
                            {{ amb }}
                        </li>
                    </ul>
                </div>

                <div
                    v-else
                    data-tabula-ai-batch-empty-notice
                    class="rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    <p class="font-medium">
                        {{ batchEmptyNoticeText }}
                    </p>
                </div>
            </div>
        </template>

        <template v-else-if="isQueryMode">
            <div
                v-if="props.table.ai.queryStatus.value === 'proposal' && activeProposal !== null"
                data-tabula-ai-proposal
                class="mt-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-2xs"
                :class="props.ui?.aiProposal"
            >
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <p class="text-xs font-medium text-tabula-text">
                        {{ activeProposal.explanation }}
                    </p>
                    <span
                        data-tabula-ai-confidence
                        class="inline-flex shrink-0 items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                    >
                        {{
                            translate(props.table.schema.value, plugin.t, 'ai.confidence', {
                                percent: Math.round(activeProposal.confidence * 100),
                            })
                        }}
                    </span>
                </div>

                <div
                    v-if="chipRenderEntries.length > 0"
                    class="mt-2.5 flex flex-wrap items-center gap-1.5"
                >
                    <button
                        v-for="entry in chipRenderEntries"
                        :key="entry.chipKey"
                        type="button"
                        :data-tabula-ai-proposal-chip="entry.chipKey"
                        :data-tabula-ai-chip-kind="entry.isUi ? 'ui' : 'query'"
                        :aria-pressed="!entry.isExcluded"
                        class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="entry.classes"
                        @click="onToggleChip(entry.chipKey)"
                    >
                        <component
                            :is="entry.icon"
                            v-if="entry.icon !== null"
                            class="h-3.5 w-3.5 shrink-0"
                            :class="{ 'text-tabula-accent': !entry.isExcluded }"
                        />
                        <span class="font-medium text-tabula-muted">{{ entry.chip.label }}:</span>
                        <span>{{ entry.chip.value_label }}</span>
                    </button>
                </div>

                <TableAiRowPinPreview
                    v-if="activeProposal.row_pinning != null"
                    :proposal="activeProposal.row_pinning"
                    :excluded-row-keys="props.table.ai.excludedPinRowKeys.value"
                    :schema="props.table.schema.value"
                    :ui="props.ui"
                    @toggle-row="props.table.ai.toggleProposalPinRow($event)"
                    @toggle-all="props.table.ai.setAllProposalPinRows($event)"
                />

                <TableAiComparePreview
                    v-if="activeProposal.compare_rows"
                    :table="props.table"
                    :compare="activeProposal.compare_rows"
                    :ui="props.ui"
                />

                <div
                    v-if="activeProposal.dropped_fields.length > 0 || activeProposal.ambiguities.length > 0"
                    data-tabula-ai-dropped-warning
                    class="mt-2.5 space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    <p v-if="activeProposal.dropped_fields.length > 0" class="flex items-start gap-1.5 font-medium">
                        <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.dropped_fields_notice', {
                                    fields: activeProposal.dropped_fields.join(', '),
                                })
                            }}
                        </span>
                    </p>
                    <ul v-if="activeProposal.ambiguities.length > 0" class="list-disc space-y-0.5 ps-5">
                        <li v-for="(amb, idx) in activeProposal.ambiguities" :key="idx">
                            {{ amb }}
                        </li>
                    </ul>
                </div>

                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        data-tabula-ai-apply
                        :disabled="isApplyDisabled"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="props.table.ai.applyAiProposal()"
                    >
                        <component
                            :is="
                                hasReadyCompare &&
                                !hasActiveQueryChanges &&
                                !hasActiveUiChanges &&
                                !hasApplicablePinRows
                                    ? scaleIcon
                                    : checkIcon
                            "
                            class="h-3.5 w-3.5"
                        />
                        <span>{{ applyButtonLabel }}</span>
                    </button>
                    <button
                        type="button"
                        data-tabula-ai-refine
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onRefine"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'ai.refine') }}
                    </button>
                    <button
                        type="button"
                        data-tabula-ai-dismiss
                        class="inline-flex min-h-9 items-center rounded-md px-2.5 py-1.5 text-xs font-medium text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onDismissProposal"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'ai.dismiss') }}
                    </button>
                </div>
            </div>

            <div
                v-else-if="props.table.ai.queryStatus.value === 'applied'"
                data-tabula-ai-applied-banner
                class="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
            >
                <div class="min-w-0 flex-1">
                    <span class="font-medium text-tabula-text">
                        {{ appliedNoticeText }}
                    </span>
                    <span
                        v-if="props.table.ai.lastAppliedExplanation.value"
                        class="ms-2 text-tabula-muted"
                    >
                        {{ props.table.ai.lastAppliedExplanation.value }}
                    </span>
                </div>
                <div class="flex shrink-0 flex-wrap items-center gap-2">
                    <button
                        v-if="props.table.ai.lastAppliedCompare.value !== null"
                        type="button"
                        data-tabula-ai-reopen-compare
                        class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="props.table.ai.reopenLastAiComparison()"
                    >
                        <component :is="scaleIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'ai.compare_rows_reopen') }}</span>
                    </button>
                    <button
                        v-if="
                            props.table.ai.previousStateSnapshot.value !== null ||
                            props.table.ai.previousUiSnapshot.value !== null ||
                            props.table.ai.previousRowPinningSnapshot.value !== null
                        "
                        type="button"
                        data-tabula-ai-undo
                        class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onUndo"
                    >
                        <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'ai.undo') }}</span>
                    </button>
                </div>
            </div>
        </template>
        </div>
    </div>
</template>
