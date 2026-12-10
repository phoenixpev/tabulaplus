<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    getCurrentScope,
    nextTick,
    onBeforeUnmount,
    onMounted,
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
    buildClarificationChoiceKey,
    buildProposalChipKey,
    countExtractedQuickCreateFields,
    findExcludedModeChip,
    getIncludedCompareRows,
    hasActiveProposalQueryChanges,
    hasNonEmptyQueryPatch,
    isProposalChipDisabledByExcludedMode,
    isProposalChipEffectivelyExcluded,
    isViewModeDatePaginated,
} from '../composables/useTableAi'
import { computeRovingIndex } from '../utils/menuKeyboard'
import {
    normalizeBcp47Locale,
    primaryLanguageSubtag,
    resolveAiTextDirection,
    type ResolvedAiTextDirection,
} from '../utils/locale'
import TableAiImpactSummary from './TableAiImpactSummary.vue'
import TableAiPromptLibraryPopover from '@tabula/components/TableAiPromptLibraryPopover.vue'
import TableAiPromptParamForm from '@tabula/components/TableAiPromptParamForm.vue'
import type {
    AiAssistantMode,
    AiConversationTurnEntry,
    DataTableUiClasses,
    UseServerTableReturn,
} from '../types/components'
import type { AiVoiceInsertMode, UseAiVoiceInputReturn } from '../types/speech'
import type {
    AiClarificationOption,
    AiClarificationPrompt,
    AiFormulaProposalResponse,
    AiPromptTemplateSchema,
    AiProposedChip,
    AiRoutedCapabilityToken,
    AiRoutedProposalResponse,
} from '../types/wire'

const TableAiRowPinPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiRowPinPreview.vue'),
)
const TableAiComparePreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiComparePreview.vue'),
)
const TableAiOutlierCards = defineAsyncComponent(
    () => import('@tabula/components/TableAiOutlierCards.vue'),
)
const TableAiRowDrillDownPreview = defineAsyncComponent(
    () => import('@tabula/components/TableAiRowDrillDownPreview.vue'),
)
const TableAiDiagnosticsPanel = defineAsyncComponent(
    () => import('@tabula/components/TableAiDiagnosticsPanel.vue'),
)
const TableAiChartPreview = defineAsyncComponent(() => import('./TableAiChartPreview.vue'))

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    mode?: AiAssistantMode | undefined
    initialMode?: AiAssistantMode | undefined
    hideDiagnosticsPanel?: boolean | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'update:mode': [mode: AiAssistantMode]
    'open-formula-proposal': [proposal: AiFormulaProposalResponse]
    'open-ai-saved-view': [initialPrompt?: string]
    'focus-quick-create': []
    'open-prefill': [kind: 'export' | 'schedule' | 'alert']
    'open-ai-triage': [prompt: string | null]
    'open-ai-summary': []
    'open-ai-what-if': []
}>()

const plugin = useTabulaContext()
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const inboxIcon = computed(() => resolveIcon('inbox', plugin.icons))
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
const exportPrefillIcon = computed(() => resolveIcon('arrowDownTray', plugin.icons))
const schedulePrefillIcon = computed(() => resolveIcon('clock', plugin.icons))
const alertPrefillIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const layoutGridIcon = computed(() => resolveIcon('layoutGrid', plugin.icons))
const calendarIcon = computed(() => resolveIcon('calendar', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const barChartIcon = computed(() => resolveIcon('barChart', plugin.icons))
const microphoneIcon = computed(() => resolveIcon('microphone', plugin.icons))
const stopIcon = computed(() => resolveIcon('stop', plugin.icons))
const clockIcon = computed(() => resolveIcon('clock', plugin.icons))
const queryBudgetExceeded = computed(() => props.table.ai.queryBudgetExceeded.value)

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
    'columns_widths',
    'density',
    'wrap',
    'column_wrap',
])

const threadListId = useId()
const promptInputRef = useTemplateRef<HTMLInputElement>('promptInputEl')
const modeTablistRef = useTemplateRef<HTMLElement>('modeTablistEl')
const promptsTriggerRef = useTemplateRef<HTMLButtonElement>('promptsTriggerEl')
const clarificationGroupRef = useTemplateRef<HTMLDivElement>('clarificationGroupEl')
const applyBtnRef = useTemplateRef<HTMLButtonElement>('applyBtnEl')
const applyPrefillBtnRef = useTemplateRef<HTMLButtonElement>('applyPrefillBtnEl')
const queryTabId = useId()
const formattingTabId = useId()
const actionTabId = useId()
const batchTabId = useId()
const formulaTabId = useId()
const quickCreateTabId = useId()
const diagnoseTabId = useId()
const tabPanelId = useId()

const localPrompt = shallowRef(props.table.ai.prompt.value)
const localBatchPrompt = shallowRef(props.table.ai.batchEditPrompt.value)
const localFormulaPrompt = shallowRef('')
const localSnippet = shallowRef(props.table.ai.quickCreateSnippet.value)
const undoAnnouncement = shallowRef('')
const transitionAnnouncement = shallowRef('')
const hasUndoneLastQuery = shallowRef(false)
const isThreadExpanded = shallowRef(false)
const threadNotice = shallowRef<string | null>(null)
const useCurrentSelection = shallowRef(props.table.selectedCount.value > 0)
const limitToSelection = shallowRef(true)
const localMode = shallowRef<AiAssistantMode>(
    props.mode ?? props.initialMode ?? props.table.ai.assistantMode.value,
)

const voicePrivacyDescriptionId = useId()
const componentScope = getCurrentScope()
const browserVoiceSupported = shallowRef<boolean>(false)
const voiceController = shallowRef<UseAiVoiceInputReturn | null>(null)
const hadExistingPromptAtVoiceStart = shallowRef<boolean>(false)
const lastAnnouncementSource = shallowRef<'query' | 'voice'>('query')
let voiceModulePromise: Promise<typeof import('../composables/useAiVoiceInput')> | null = null
let isUnmounted = false

function detectBrowserVoiceSupport(): boolean {
    if (typeof window === 'undefined') {
        return false
    }
    const w = window as {
        isSecureContext?: boolean | undefined
        SpeechRecognition?: unknown
        webkitSpeechRecognition?: unknown
    }
    if (w.isSecureContext === false) {
        return false
    }
    return typeof (w.SpeechRecognition ?? w.webkitSpeechRecognition) === 'function'
}

onMounted(() => {
    browserVoiceSupported.value = detectBrowserVoiceSupport()
})

const isPromptPopoverOpen = shallowRef(false)
const draftPromptForEditor = shallowRef('')
const draftEditorNonce = shallowRef(0)

const canPromptLibrary = computed<boolean>(() => props.table.ai.canPromptLibrary.value)
const canSavePrompts = computed<boolean>(() => props.table.ai.canSavePrompts.value)

const pinnedPrompts = computed<readonly AiPromptTemplateSchema[]>(() =>
    canPromptLibrary.value
        ? props.table.ai.promptTemplates.value.filter((tpl) => tpl.is_pinned)
        : [],
)

const activeTemplate = computed<AiPromptTemplateSchema | null>(() => {
    const activeId = props.table.ai.activePromptTemplateId.value
    if (!activeId || !canPromptLibrary.value) {
        return null
    }
    return props.table.ai.promptTemplates.value.find((tpl) => tpl.id === activeId) ?? null
})

const canOpenQueryAssistant = computed<boolean>(() => props.table.ai.canOpenAssistant.value)
const canAskOrDrillDown = canOpenQueryAssistant
const canQueryOrPrefill = computed<boolean>(() =>
    Boolean(
        props.table.ai.canQuery.value ||
            props.table.ai.canRowDrillDown.value ||
            props.table.ai.canExportPrefill.value ||
            props.table.ai.canSchedulePrefill.value ||
            props.table.ai.canAlertPrefill.value,
    ),
)
const canPinOrCompare = computed<boolean>(() =>
    Boolean(props.table.ai.canPinRows.value || props.table.ai.canCompareRows.value),
)
const canRouteIntents = computed<boolean>(() => props.table.ai.canRouteIntents.value)
const canSubmitQueryEndpoint = computed<boolean>(
    () => canQueryOrPrefill.value || canPinOrCompare.value || canRouteIntents.value,
)
const canInvestigateOutliers = computed<boolean>(
    () => props.table.ai.canInvestigateOutliers.value,
)
const canFormatRules = computed<boolean>(() => props.table.ai.canFormatRules.value)
const canProposeAction = computed<boolean>(() => props.table.ai.canProposeAction.value)
const canBatchEdit = computed<boolean>(() => props.table.ai.canBatchEdit.value)
const canAuthorFormula = computed<boolean>(() => props.table.ai.canAuthorFormula.value)
const canQuickCreate = computed<boolean>(() => props.table.ai.canQuickCreatePrefill.value)
const canDiagnose = computed<boolean>(() => props.table.ai.canDiagnose.value)

const availableModes = computed<readonly AiAssistantMode[]>(() => {
    const modes: AiAssistantMode[] = []
    if (canOpenQueryAssistant.value) {
        modes.push('query')
    }
    if (canFormatRules.value) {
        modes.push('formatting')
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
    if (canQuickCreate.value) {
        modes.push('quick-create')
    }
    if (canDiagnose.value) {
        modes.push('diagnose')
    }
    return modes
})

const useFormulaGroupSwitch = computed<boolean>(
    () =>
        canAuthorFormula.value &&
        !canFormatRules.value &&
        !canProposeAction.value &&
        !canBatchEdit.value &&
        !canQuickCreate.value &&
        !canDiagnose.value,
)
const hasTablistSwitch = computed<boolean>(
    () => !useFormulaGroupSwitch.value && (availableModes.value.length > 1 || canQuickCreate.value),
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

const isFormattingMode = computed<boolean>(
    () => resolvedMode.value === 'formatting' && canFormatRules.value,
)
const isActionMode = computed<boolean>(
    () => resolvedMode.value === 'action' && canProposeAction.value,
)
const isBatchMode = computed<boolean>(
    () => resolvedMode.value === 'batch_edits' && canBatchEdit.value,
)
const isFormulaMode = computed<boolean>(
    () => resolvedMode.value === 'formula' && canAuthorFormula.value,
)
const isQuickCreateMode = computed<boolean>(
    () => resolvedMode.value === 'quick-create' && canQuickCreate.value,
)
const isDiagnoseMode = computed<boolean>(
    () => resolvedMode.value === 'diagnose' && canDiagnose.value,
)
const isQueryMode = computed<boolean>(
    () =>
        !isFormattingMode.value &&
        !isActionMode.value &&
        !isBatchMode.value &&
        !isFormulaMode.value &&
        !isQuickCreateMode.value &&
        !isDiagnoseMode.value,
)

const tabIds = computed<Record<AiAssistantMode, string>>(() => ({
    query: queryTabId,
    formatting: formattingTabId,
    action: actionTabId,
    batch_edits: batchTabId,
    formula: formulaTabId,
    'quick-create': quickCreateTabId,
    diagnose: diagnoseTabId,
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

const hasPromptInputControl = computed<boolean>(
    () =>
        isFormattingMode.value ||
        isActionMode.value ||
        isBatchMode.value ||
        isFormulaMode.value ||
        isQuickCreateMode.value ||
        canSubmitQueryEndpoint.value ||
        canInvestigateOutliers.value ||
        canDiagnose.value,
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
    () => props.table.ai.quickCreateSnippet.value,
    (nextSnippet) => {
        if (nextSnippet !== localSnippet.value) {
            localSnippet.value = nextSnippet
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    () => props.table.ai.turnCount.value,
    (count) => {
        if (count === 0) {
            isThreadExpanded.value = false
        }
    },
)

watch(
    [() => props.table.ai.queryStatus.value, () => props.table.ai.proposal.value],
    () => {
        threadNotice.value = null
    },
    { flush: 'sync' },
)

watch(
    [() => props.open, () => props.initialMode],
    ([isOpen, nextInitial]) => {
        if (!isOpen) {
            hasUndoneLastQuery.value = false
            transitionAnnouncement.value = ''
            threadNotice.value = null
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
            if (canPromptLibrary.value) {
                void props.table.ai.loadPromptLibrary()
            }
            await nextTick()
            if (activeTemplate.value === null) {
                if (hasPromptInputControl.value) {
                    promptInputRef.value?.focus()
                } else {
                    promptsTriggerRef.value?.focus()
                }
            }
        } else {
            isPromptPopoverOpen.value = false
            draftPromptForEditor.value = ''
        }
    },
    { immediate: true },
)

watch(
    () => props.table.ai.queryStatus.value,
    (nextStatus, prevStatus) => {
        if (prevStatus === 'applied' && nextStatus === 'idle') {
            hasUndoneLastQuery.value = true
            transitionAnnouncement.value = ''
        } else if (nextStatus !== 'idle') {
            hasUndoneLastQuery.value = false
            undoAnnouncement.value = ''
            transitionAnnouncement.value = ''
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
const maxQuickCreateLength = computed<number>(
    () => props.table.schema.value.ai?.max_quick_create_snippet_length ?? 2000,
)
const activeMaxLength = computed<number>(() =>
    isQuickCreateMode.value ? maxQuickCreateLength.value : maxPromptLength.value,
)

const triageExamplePrompts = computed<readonly string[]>(() =>
    props.table.ai.canTriageApprovals.value
        ? (props.table.schema.value.ai?.approval_triage_example_prompts ?? [])
        : [],
)

const hasActiveThread = computed<boolean>(
    () => props.table.ai.canMultiTurn.value && props.table.ai.turnCount.value > 0,
)

const turnCountLabel = computed<string>(() => {
    const count = props.table.ai.turnCount.value
    const s = props.table.schema.value
    if (count === 1) {
        return translate(s, plugin.t, 'ai.thread_turn_single')
    }
    return translate(s, plugin.t, 'ai.thread_turns_count', { count })
})

const examplePrompts = computed<readonly string[]>(() => {
    const ai = props.table.schema.value.ai
    if (isFormattingMode.value) {
        return ai?.formatting_example_prompts ?? []
    }
    if (isBatchMode.value) {
        return ai?.batch_edit_example_prompts ?? []
    }
    if (isFormulaMode.value) {
        return ai?.formula_example_prompts ?? []
    }
    if (isQuickCreateMode.value) {
        return ai?.quick_create_example_snippets ?? []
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
    if (isQuickCreateMode.value) {
        return localSnippet.value
    }
    return localPrompt.value
})

const isQueryLoading = computed<boolean>(
    () =>
        props.table.ai.queryStatus.value === 'loading' ||
        props.table.ai.intentRouteStatus.value === 'loading',
)
const isCompoundLoading = computed<boolean>(
    () => props.table.ai.compoundStatus.value === 'loading',
)
const isQuickCreateLoading = computed<boolean>(
    () => props.table.ai.quickCreateStatus.value === 'loading',
)
const isOutlierLoading = computed<boolean>(() => props.table.ai.outlierStatus.value === 'loading')
const isDiagnosticLoading = computed<boolean>(
    () => props.table.ai.diagnosticStatus.value === 'loading',
)

const isNonDiagnosticLoading = computed<boolean>(() => {
    if (isFormattingMode.value) {
        return props.table.ai.formattingStatus.value === 'loading'
    }
    if (isBatchMode.value) {
        return props.table.ai.batchEditStatus.value === 'loading'
    }
    if (isActionMode.value) {
        return props.table.ai.actionProposalStatus.value === 'proposing'
    }
    if (isFormulaMode.value) {
        return props.table.ai.formulaStatus.value === 'loading'
    }
    if (isQuickCreateMode.value) {
        return isQuickCreateLoading.value
    }
    return isQueryLoading.value || isCompoundLoading.value
})

const isLoading = computed<boolean>(() => {
    if (isDiagnoseMode.value) {
        return isDiagnosticLoading.value || isQueryLoading.value
    }
    if (isQueryMode.value) {
        return isQueryLoading.value || isCompoundLoading.value || isDiagnosticLoading.value
    }
    return isNonDiagnosticLoading.value
})

const isAnyLoading = computed<boolean>(
    () => isLoading.value || (isQueryMode.value && isOutlierLoading.value),
)

const activeError = computed<string | null>(() => {
    if (isFormattingMode.value) {
        return props.table.ai.formattingError.value
    }
    if (isBatchMode.value) {
        return props.table.ai.batchEditError.value
    }
    if (isActionMode.value) {
        return props.table.ai.actionProposalError.value
    }
    if (isFormulaMode.value) {
        return null
    }
    if (isQuickCreateMode.value) {
        return props.table.ai.quickCreateError.value
    }
    return props.table.ai.queryError.value
})

const activeErrorDetail = computed<string | null>(() => {
    if (isFormattingMode.value) {
        return props.table.ai.formattingErrorDetail.value
    }
    if (isBatchMode.value) {
        return props.table.ai.batchEditErrorDetail.value
    }
    if (isActionMode.value || isFormulaMode.value) {
        return null
    }
    if (isQuickCreateMode.value) {
        return props.table.ai.quickCreateErrorDetail.value
    }
    return props.table.ai.queryErrorDetail.value
})

const activeBudgetExceeded = computed(() =>
    isQueryMode.value || isDiagnoseMode.value ? queryBudgetExceeded.value : null,
)

const selectedKeysForDiagnostics = computed<string[]>(() =>
    props.table.selectAllMatching.value
        ? props.table.selectedRowsOnPage.value.map((row) => row._key)
        : props.table.selectedKeys.value,
)

const canSubmitDiagnose = computed<boolean>(
    () =>
        canDiagnose.value &&
        !isLoading.value &&
        (localPrompt.value.trim() !== '' || selectedKeysForDiagnostics.value.length > 0),
)

const activeProposal = computed(() => props.table.ai.proposal.value)
const pendingClarifications = computed(() => props.table.ai.pendingClarifications.value)
const chosenClarificationIds = computed(() => props.table.ai.chosenClarificationOptionIds.value)
const activeBatchResult = computed(() => props.table.ai.batchEditResult.value)

function isClarificationOptionChosen(
    clarPrompt: AiClarificationPrompt,
    option: AiClarificationOption,
): boolean {
    return chosenClarificationIds.value.has(
        buildClarificationChoiceKey(clarPrompt.question, option.id),
    )
}

let shouldRestoreFocusAfterClarification = false

watch(
    [
        () => props.table.ai.queryStatus.value,
        () => activeProposal.value?.proposal_id,
        () => pendingClarifications.value.length,
    ],
    async ([status, proposalId, count], [prevStatus, prevProposalId, prevCount]) => {
        if ((prevCount ?? 0) > 0 && count === 0) {
            shouldRestoreFocusAfterClarification = true
        }

        if (status === 'proposal' && count > 0) {
            const appearedOrUpdated =
                (prevCount ?? 0) === 0 ||
                proposalId !== prevProposalId ||
                prevStatus !== 'proposal'
            if (appearedOrUpdated) {
                shouldRestoreFocusAfterClarification = false
                await nextTick()
                clarificationGroupRef.value
                    ?.querySelector<HTMLButtonElement>('button:not(:disabled)')
                    ?.focus()
            }
            return
        }

        if (status === 'proposal' && count === 0 && shouldRestoreFocusAfterClarification) {
            shouldRestoreFocusAfterClarification = false
            await nextTick()
            const primaryApply =
                activePrefill.value !== null ? applyPrefillBtnRef.value : applyBtnRef.value
            if (primaryApply && !primaryApply.disabled) {
                primaryApply.focus()
            } else {
                promptInputRef.value?.focus()
            }
            return
        }

        if (status === 'error' && shouldRestoreFocusAfterClarification) {
            shouldRestoreFocusAfterClarification = false
            await nextTick()
            promptInputRef.value?.focus()
            return
        }

        if (status === 'idle' || status === 'applied') {
            shouldRestoreFocusAfterClarification = false
        }
    },
)
const activeQuickCreateProposal = computed(() => props.table.ai.quickCreateProposal.value)
const quickCreateMissingFields = computed(() => props.table.ai.quickCreateMissingFields.value)
const quickCreateExtractedCount = computed<number>(() =>
    countExtractedQuickCreateFields(activeQuickCreateProposal.value),
)
const activePrefill = computed(() => activeProposal.value?.prefill ?? null)

const prefillName = computed<string | null>(() => {
    const prefill = activePrefill.value
    if (!prefill) {
        return null
    }
    const rawName = prefill.schedule?.name ?? prefill.alert?.name ?? null
    if (typeof rawName !== 'string') {
        return null
    }
    const trimmed = rawName.trim()
    return trimmed !== '' ? trimmed : null
})

const prefillKindIcon = computed(() => {
    const kind = activePrefill.value?.kind
    if (kind === 'export') {
        return exportPrefillIcon.value
    }
    if (kind === 'schedule') {
        return schedulePrefillIcon.value
    }
    return alertPrefillIcon.value
})

function resolvePrefillKindLabel(kind: 'export' | 'schedule' | 'alert'): string {
    const s = props.table.schema.value
    if (kind === 'export') {
        return translate(s, plugin.t, 'ai.prefill_kind_export')
    }
    if (kind === 'schedule') {
        return translate(s, plugin.t, 'ai.prefill_kind_schedule')
    }
    return translate(s, plugin.t, 'ai.prefill_kind_alert')
}

const prefillKindLabel = computed<string>(() => {
    const kind = activePrefill.value?.kind
    return kind ? resolvePrefillKindLabel(kind) : ''
})

const excludedModeChip = computed<AiProposedChip | null>(() => {
    const current = activeProposal.value
    if (!current) {
        return null
    }
    return findExcludedModeChip(current.applied_chips, props.table.ai.excludedChipKeys.value)
})

const currentModeIsDatePaginated = computed<boolean>(() =>
    isViewModeDatePaginated(props.table.schema.value, props.table.queryState.value.mode),
)

const DROPPED_FIELDS_SENTINEL = '\uE000TABULA_DROPPED_FIELDS\uE001'

const proposalTextMeta = computed<ResolvedAiTextDirection>(() =>
    resolveAiTextDirection(
        activeProposal.value?.response_dir,
        activeProposal.value?.response_locale,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    ),
)

const appliedTextMeta = computed<ResolvedAiTextDirection>(() =>
    resolveAiTextDirection(
        props.table.ai.lastAppliedDir.value,
        props.table.ai.lastAppliedLocale.value,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    ),
)

const liveAnnouncementMeta = computed<ResolvedAiTextDirection>(() => {
    if (
        isQueryMode.value &&
        threadNotice.value === null &&
        props.table.ai.queryStatus.value === 'proposal' &&
        activeProposal.value !== null
    ) {
        return proposalTextMeta.value
    }
    return {
        lang: normalizeBcp47Locale(props.table.schema.value.locale) ?? 'en',
        dir: props.table.schema.value.dir,
    }
})

const normalizedResponseLocale = computed<string | null>(() =>
    normalizeBcp47Locale(activeProposal.value?.response_locale),
)

const responseLocalePrimary = computed<string | null>(() =>
    primaryLanguageSubtag(normalizedResponseLocale.value),
)

const showResponseLocaleBadge = computed<boolean>(() => {
    if (!props.table.ai.canMultiLanguage.value || responseLocalePrimary.value === null) {
        return false
    }
    const schemaPrimary = primaryLanguageSubtag(props.table.schema.value.locale) ?? 'en'
    return responseLocalePrimary.value !== schemaPrimary
})

const droppedFieldsSegments = computed<string[]>(() => {
    const templateWithSentinel = translate(
        props.table.schema.value,
        plugin.t,
        'ai.dropped_fields_notice',
        { fields: DROPPED_FIELDS_SENTINEL },
    )
    if (templateWithSentinel.includes(DROPPED_FIELDS_SENTINEL)) {
        return templateWithSentinel.split(DROPPED_FIELDS_SENTINEL)
    }
    if (templateWithSentinel.includes(':fields')) {
        return templateWithSentinel.split(':fields')
    }
    return [templateWithSentinel]
})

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

const activeIntentRoute = computed(() => props.table.ai.intentRoute.value)
const routeChipText = computed<string>(() => {
    const route = activeIntentRoute.value
    if (!route) {
        return ''
    }
    const s = props.table.schema.value
    const primary = translate(s, plugin.t, `ai.capability.${route.primary}`)
    const base = translate(s, plugin.t, 'ai.route.routed_to', { capability: primary })
    const altCount = route.alternatives.length
    if (altCount === 0) {
        return base
    }
    const altKey = altCount === 1 ? 'ai.route.alternatives_single' : 'ai.route.alternatives_plural'
    const resolvedAlt = translate(s, plugin.t, altKey, { count: altCount })
    const altText =
        resolvedAlt === altKey
            ? translate(s, plugin.t, 'ai.route.alternatives', { count: altCount })
            : resolvedAlt
    return `${base}. ${altText}`
})
const intentRoutePartialFailures = computed(() => props.table.ai.intentRoutePartialFailures.value)
function formatCapabilityList(labels: readonly string[], rawLocale: string | undefined): string {
    const locale = normalizeBcp47Locale(rawLocale) ?? 'en'
    if (typeof Intl !== 'undefined' && typeof Intl.ListFormat === 'function') {
        try {
            return new Intl.ListFormat(locale, { style: 'short', type: 'conjunction' }).format(
                labels,
            )
        } catch {
            // Fall through to comma-separated fallback for unsupported locales.
        }
    }
    return labels.join(', ')
}
const partialFailureNoticeText = computed<string>(() => {
    const failures = intentRoutePartialFailures.value
    if (failures.length === 0) {
        return ''
    }
    const s = props.table.schema.value
    const labels = failures.map((entry) => {
        const key = `ai.capability.${entry.capability}`
        const translated = translate(s, plugin.t, key)
        return translated === key ? entry.capability : translated
    })
    return `${translate(s, plugin.t, 'ai.route.partial_failure')}: ${formatCapabilityList(labels, s.locale)}`
})

const regionAriaLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isFormattingMode.value) {
        return translate(s, plugin.t, 'ai.formatting.prompt_label')
    }
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_label')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.title')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.formula_label')
    }
    if (isQuickCreateMode.value) {
        return translate(s, plugin.t, 'ai.quick_create_mode_label')
    }
    if (isDiagnoseMode.value) {
        return translate(s, plugin.t, 'ai.diagnose_open')
    }
    if (!canSubmitQueryEndpoint.value && canInvestigateOutliers.value) {
        return translate(s, plugin.t, 'ai.investigate_outliers_label')
    }
    if (!canAskOrDrillDown.value && !canSubmitQueryEndpoint.value && canPromptLibrary.value) {
        return translate(s, plugin.t, 'ai.prompts_title')
    }
    return translate(s, plugin.t, 'ai.ask_label')
})

const inputPlaceholder = computed<string>(() => {
    const s = props.table.schema.value
    if (isFormattingMode.value) {
        return translate(s, plugin.t, 'ai.formatting.prompt_placeholder')
    }
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_placeholder')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.prompt_placeholder')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.formula_placeholder')
    }
    if (isQuickCreateMode.value) {
        return translate(s, plugin.t, 'ai.quick_create_placeholder')
    }
    if (isDiagnoseMode.value) {
        return translate(s, plugin.t, 'ai.diagnose_placeholder')
    }
    if (!canSubmitQueryEndpoint.value && canInvestigateOutliers.value) {
        return translate(s, plugin.t, 'ai.summary_focus_placeholder')
    }
    if (props.table.ai.canQuery.value) {
        if (hasActiveThread.value) {
            return translate(s, plugin.t, 'ai.refine_placeholder')
        }
        if (props.table.ai.canChartComposer.value) {
            return translate(s, plugin.t, 'ai.ask_placeholder_charts')
        }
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
    if (isFormattingMode.value) {
        return translate(s, plugin.t, 'ai.formatting.prompt_label')
    }
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_label')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.propose_mode')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.formula_label')
    }
    if (isQuickCreateMode.value) {
        return translate(s, plugin.t, 'ai.quick_create_mode_label')
    }
    if (isDiagnoseMode.value) {
        return translate(s, plugin.t, 'ai.diagnose_open')
    }
    if (!canSubmitQueryEndpoint.value && canInvestigateOutliers.value) {
        return translate(s, plugin.t, 'ai.investigate_outliers_label')
    }
    return translate(s, plugin.t, 'ai.ask_label')
})

const submitLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isFormattingMode.value) {
        return translate(s, plugin.t, 'ai.formatting.submit')
    }
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_submit')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.propose_submit')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.formula_generate')
    }
    if (isQuickCreateMode.value) {
        return translate(s, plugin.t, 'ai.quick_create_submit')
    }
    return translate(s, plugin.t, 'ai.submit')
})

const loadingLabel = computed<string>(() => {
    const s = props.table.schema.value
    if (isFormattingMode.value) {
        return translate(s, plugin.t, 'ai.formatting.loading')
    }
    if (isBatchMode.value) {
        return translate(s, plugin.t, 'ai.batch_edit_loading')
    }
    if (isActionMode.value) {
        return translate(s, plugin.t, 'ai.actions.proposing')
    }
    if (isFormulaMode.value) {
        return translate(s, plugin.t, 'ai.loading_formula')
    }
    if (isQuickCreateMode.value) {
        return translate(s, plugin.t, 'ai.quick_create_loading')
    }
    if (isDiagnoseMode.value || (isDiagnosticLoading.value && !isQueryLoading.value)) {
        return translate(s, plugin.t, 'ai.loading_diagnostics')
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
        case 'columns_widths':
        case 'view_option':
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
        case 'mode':
            return layoutGridIcon.value
        case 'date_window':
            return calendarIcon.value
        case 'chart':
            return barChartIcon.value
        default:
            return null
    }
}

function isChipDisabledByExcludedMode(chip: AiProposedChip): boolean {
    return isProposalChipDisabledByExcludedMode(
        chip,
        excludedModeChip.value,
        currentModeIsDatePaginated.value,
    )
}

function isChipEffectivelyExcluded(chip: AiProposedChip): boolean {
    return isProposalChipEffectivelyExcluded(
        chip,
        props.table.ai.excludedChipKeys.value,
        excludedModeChip.value,
        currentModeIsDatePaginated.value,
    )
}

const chipRenderEntries = computed(() => {
    const current = activeProposal.value
    if (!current) {
        return []
    }
    return current.applied_chips.map((chip) => {
        const chipKey = buildProposalChipKey(chip)
        const isCoupledDisabled = isChipDisabledByExcludedMode(chip)
        const isExcluded = isChipEffectivelyExcluded(chip)
        const isUi = isUiChip(chip)
        const icon = resolveChipIcon(chip.type)
        const classes = isExcluded
            ? 'border-tabula-border bg-tabula-surface-subtle text-tabula-muted line-through opacity-65'
            : isUi
              ? 'border-tabula-accent/70 bg-tabula-surface-subtle text-tabula-text'
              : 'border-tabula-accent bg-tabula-accent/10 text-tabula-text'
        return { chip, chipKey, isExcluded, isCoupledDisabled, isUi, icon, classes }
    })
})

const effectiveChartSpec = computed(
    () =>
        props.table.ai.chartPreviewOverride.value?.chart_proposal ??
        activeProposal.value?.chart_proposal ??
        null,
)

const effectiveChartPreview = computed(
    () =>
        props.table.ai.chartPreviewOverride.value?.chart_preview ??
        activeProposal.value?.chart_preview ??
        null,
)

const showVoiceButton = computed<boolean>(
    () => props.table.ai.canVoiceInput.value && browserVoiceSupported.value,
)

const isVoiceListening = computed<boolean>(
    () => voiceController.value?.isListening.value ?? false,
)
const voiceInterimTranscript = computed<string>(
    () => voiceController.value?.interimTranscript.value ?? '',
)
const voiceInsertMode = computed<AiVoiceInsertMode>(
    () => voiceController.value?.insertMode.value ?? 'append',
)
const voiceElapsedSeconds = computed<number>(
    () => voiceController.value?.elapsedSeconds.value ?? 0,
)
const voiceMaxDurationSeconds = computed<number>(
    () =>
        voiceController.value?.maxDurationSeconds.value ??
        Math.max(
            5,
            Math.min(60, Math.round(props.table.schema.value.ai?.voice_max_duration_seconds ?? 30)),
        ),
)
const voiceError = computed<string | null>(
    () => voiceController.value?.error.value ?? null,
)
const voiceNotice = computed<string | null>(
    () => voiceController.value?.notice.value ?? null,
)
const voiceAnnouncement = computed<string>(
    () => voiceController.value?.announcement.value ?? '',
)

async function ensureVoiceController(): Promise<UseAiVoiceInputReturn | null> {
    if (isUnmounted || !showVoiceButton.value || !props.open) {
        return null
    }
    if (voiceController.value !== null) {
        return voiceController.value
    }
    voiceModulePromise ??= import('../composables/useAiVoiceInput')
    const mod = await voiceModulePromise
    if (isUnmounted || voiceController.value !== null || !showVoiceButton.value || !props.open) {
        return voiceController.value
    }

    const createController = (): UseAiVoiceInputReturn =>
        mod.useAiVoiceInput({
            locale: () => props.table.schema.value.locale,
            maxPromptLength: () => maxPromptLength.value,
            maxDurationSeconds: () =>
                props.table.schema.value.ai?.voice_max_duration_seconds ?? 30,
            getCurrentPrompt: () => localPrompt.value,
            onTranscriptChange: (nextPrompt) => {
                localPrompt.value = nextPrompt
                props.table.ai.setPrompt(nextPrompt)
            },
            onComplete: (finalPrompt, spokenText) => {
                if (
                    props.table.schema.value.ai?.voice_auto_submit_to_preview === true &&
                    spokenText.trim() !== '' &&
                    finalPrompt.trim() !== '' &&
                    !isLoading.value
                ) {
                    // STRICT INVARIANT: ONLY submits to POST /ai/query preview; NEVER calls applyAiProposal().
                    void props.table.ai.submitAiQuery(finalPrompt)
                } else {
                    promptInputRef.value?.focus()
                }
            },
            translateKey: (key, params) =>
                translate(props.table.schema.value, plugin.t, key, params),
        })

    const controller =
        componentScope && componentScope.active
            ? (componentScope.run(createController) ?? createController())
            : createController()

    voiceController.value = controller
    return controller
}

watch(
    [() => props.open, showVoiceButton],
    ([isOpen, enabled]) => {
        if (!isOpen || !enabled) {
            voiceController.value?.abort()
            return
        }
        if (voiceController.value === null) {
            void ensureVoiceController()
        }
    },
    { immediate: true },
)

watch(
    isVoiceListening,
    (listening) => {
        if (!listening) {
            hadExistingPromptAtVoiceStart.value = false
        }
    },
    { flush: 'sync' },
)

onBeforeUnmount(() => {
    isUnmounted = true
    voiceController.value?.abort()
})

const allChipsExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current) {
        return false
    }
    return current.applied_chips.every((chip) => isChipEffectivelyExcluded(chip))
})

const isChartChipExcluded = computed<boolean>(() => {
    const current = activeProposal.value
    const spec = effectiveChartSpec.value
    if (!current || !spec) {
        return false
    }
    const excluded = props.table.ai.excludedChipKeys.value
    const chartChip = current.applied_chips.find((chip) => chip.type === 'chart')
    const key = chartChip ? buildProposalChipKey(chartChip) : `chart:${spec.key}`
    return excluded.has(key)
})

const isChartBlocked = computed<boolean>(
    () => effectiveChartPreview.value?.currency_status === 'blocked',
)

const hasActiveChart = computed<boolean>(
    () =>
        effectiveChartSpec.value !== null &&
        effectiveChartPreview.value !== null &&
        !isChartChipExcluded.value &&
        !isChartBlocked.value,
)

const hasMatchedDrillDown = computed<boolean>(() =>
    Boolean(
        activeProposal.value?.row_drill_down?.matched &&
            activeProposal.value.row_drill_down.target !== null,
    ),
)

const hasUnchippedQueryPatch = computed<boolean>(() => {
    const current = activeProposal.value
    if (!current || !current.applied_chips.every((chip) => chip.type === 'chart')) {
        return false
    }
    return hasNonEmptyQueryPatch(current.patch)
})

const hasActiveQueryChanges = computed<boolean>(() => {
    const allowQueryPatch = props.table.ai.canQuery.value || hasMatchedDrillDown.value
    if (!allowQueryPatch) {
        return false
    }
    const current = activeProposal.value
    if (!current) {
        return false
    }
    if (
        hasActiveProposalQueryChanges(
            current,
            props.table.ai.excludedChipKeys.value,
            props.table.schema.value,
            props.table.queryState.value.mode,
        )
    ) {
        return true
    }
    if (hasUnchippedQueryPatch.value) {
        return true
    }
    if (
        props.table.ai.canQuery.value &&
        Object.keys(props.table.ai.stagedChartFilters.value).length > 0
    ) {
        return true
    }
    const hasRawPatch = Object.values(current.patch).some((v) => v !== undefined)
    const hasRawUiPatch = Boolean(
        current.ui_patch && Object.keys(current.ui_patch).length > 0,
    )
    return (
        props.table.ai.canQuery.value &&
        props.table.schema.value.ai?.merge_mode === 'replace' &&
        current.applied_chips.length === 0 &&
        !hasRawPatch &&
        !hasRawUiPatch &&
        current.row_pinning == null &&
        current.compare_rows == null &&
        current.prefill == null &&
        current.row_drill_down == null &&
        current.chart_proposal == null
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

const queryImpactPreview = computed(() => props.table.ai.queryImpactPreview.value)
const batchEditImpactPreview = computed(() => props.table.ai.batchEditImpactPreview.value)

const isApplyDisabled = computed<boolean>(
    () =>
        !hasActiveQueryChanges.value &&
        !hasActiveUiChanges.value &&
        !hasApplicablePinRows.value &&
        !hasReadyCompare.value &&
        !hasActiveChart.value &&
        !hasMatchedDrillDown.value,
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
    const current = activeProposal.value
    if (hasMatchedDrillDown.value && current?.row_drill_down) {
        const action = current.row_drill_down.rule.action
        const withQuery =
            hasActiveQueryChanges.value ||
            hasActiveUiChanges.value ||
            hasApplicablePinRows.value ||
            hasActiveChart.value
        if (action === 'open_detail') {
            return translate(
                s,
                plugin.t,
                withQuery ? 'ai.drill_down_cta_apply_and_open' : 'ai.drill_down_cta_open',
            )
        }
        if (action === 'focus_link_bus') {
            return translate(
                s,
                plugin.t,
                withQuery ? 'ai.drill_down_cta_apply_and_focus' : 'ai.drill_down_cta_focus',
            )
        }
        return translate(
            s,
            plugin.t,
            withQuery ? 'ai.drill_down_cta_apply_and_both' : 'ai.drill_down_cta_both',
        )
    }
    return translate(s, plugin.t, 'ai.apply')
})

const applyPrefillCtaLabel = computed<string>(() => {
    const current = activeProposal.value
    const kind = current?.prefill?.kind
    if (!current || !kind) {
        return ''
    }
    const hasQueryChips = current.applied_chips.length > 0 && !allChipsExcluded.value
    const s = props.table.schema.value
    if (kind === 'export') {
        return translate(
            s,
            plugin.t,
            hasQueryChips ? 'ai.apply_and_review_export' : 'ai.review_export',
        )
    }
    if (kind === 'schedule') {
        return translate(
            s,
            plugin.t,
            hasQueryChips ? 'ai.apply_and_review_schedule' : 'ai.review_schedule',
        )
    }
    return translate(
        s,
        plugin.t,
        hasQueryChips ? 'ai.apply_and_review_alert' : 'ai.review_alert',
    )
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

const appliedDrillDownNotice = computed<string | null>(() => {
    const summary = props.table.ai.lastAppliedDrillDownSummary.value
    if (!summary) {
        return null
    }
    const s = props.table.schema.value
    let base: string
    if (summary.action === 'open_detail') {
        base = translate(s, plugin.t, 'ai.drill_down_applied_opened', {
            label: summary.primaryLabel,
        })
    } else if (summary.action === 'focus_link_bus') {
        base = translate(s, plugin.t, 'ai.drill_down_applied_focused', {
            label: summary.primaryLabel,
        })
    } else {
        base = translate(s, plugin.t, 'ai.drill_down_applied_both', {
            label: summary.primaryLabel,
        })
    }

    const detailSuffix = summary.subTableLabel ?? summary.detailTabLabel
    const withDetail = detailSuffix ? `${base} — ${detailSuffix}` : base
    if (
        (summary.action === 'focus_link_bus' || summary.action === 'both') &&
        summary.linkedTargets.length > 0
    ) {
        return `${withDetail} (${summary.linkedTargets.join(', ')})`
    }
    return withDetail
})

const undoButtonLabel = computed<string>(() => {
    const s = props.table.schema.value
    return props.table.ai.lastAppliedDrillDownSummary.value !== null
        ? translate(s, plugin.t, 'ai.drill_down_undo_close')
        : translate(s, plugin.t, 'ai.undo')
})

const justUndidDrillDown = shallowRef(false)
watch(
    () => [props.table.ai.queryStatus.value, props.table.ai.lastAppliedDrillDownSummary.value] as const,
    ([status], [prevStatus, prevSummary]) => {
        if (status === 'idle' && prevStatus === 'applied' && prevSummary !== null) {
            justUndidDrillDown.value = true
        } else if (status !== 'idle') {
            justUndidDrillDown.value = false
        }
    },
)

const queryAnnouncement = computed<string>(() => {
    const s = props.table.schema.value
    if (isFormattingMode.value) {
        const fmtStatus = props.table.ai.formattingStatus.value
        if (fmtStatus === 'loading') {
            return translate(s, plugin.t, 'ai.formatting.loading')
        }
        if (fmtStatus === 'preview' && props.table.ai.formattingProposal.value !== null) {
            return props.table.ai.formattingProposal.value.explanation
        }
        if (fmtStatus === 'error' && props.table.ai.formattingError.value) {
            return props.table.ai.formattingError.value
        }
        return ''
    }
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
    if (isQuickCreateMode.value) {
        const qStatus = props.table.ai.quickCreateStatus.value
        if (qStatus === 'loading') {
            return translate(s, plugin.t, 'ai.quick_create_loading')
        }
        if (activeQuickCreateProposal.value !== null) {
            if (quickCreateMissingFields.value.length > 0) {
                return translate(s, plugin.t, 'ai.quick_create_missing_summary', {
                    count: quickCreateMissingFields.value.length,
                })
            }
            return translate(s, plugin.t, 'ai.quick_create_ready_summary', {
                count: quickCreateExtractedCount.value,
            })
        }
        if (qStatus === 'error' && props.table.ai.quickCreateError.value) {
            return props.table.ai.quickCreateError.value
        }
        return ''
    }

    const baseAnnouncement = (() => {
        if (threadNotice.value !== null) {
            return threadNotice.value
        }
        const status = props.table.ai.queryStatus.value
        const outlierStatus = props.table.ai.outlierStatus.value
        if (status === 'loading' || props.table.ai.intentRouteStatus.value === 'loading') {
            return translate(s, plugin.t, 'ai.loading_query')
        }
        if (outlierStatus === 'loading') {
            return translate(s, plugin.t, 'ai.investigate_outliers_loading')
        }
        if (status === 'proposal' && activeProposal.value !== null) {
            let proposalNotice: string
            if (activePrefill.value !== null) {
                proposalNotice = `${activeProposal.value.explanation} ${prefillKindLabel.value}. ${translate(s, plugin.t, 'ai.prefill_review_notice')}`
            } else {
                const matchedTarget =
                    activeProposal.value.row_drill_down?.matched
                        ? activeProposal.value.row_drill_down.target
                        : null
                if (matchedTarget !== null) {
                    proposalNotice = `Matched ${matchedTarget.primary_label}. ${activeProposal.value.explanation}`
                } else if (compareProposal.value?.status === 'ready') {
                    proposalNotice = `${activeProposal.value.explanation} Found ${selectedCompareCount.value} rows to compare. Review and open comparison.`
                } else {
                    proposalNotice = activeProposal.value.explanation
                }
            }
            if (pendingClarifications.value.length > 0) {
                const clarNotice = translate(s, plugin.t, 'ai.clarification_ready')
                return proposalNotice ? `${proposalNotice} ${clarNotice}` : clarNotice
            }
            return proposalNotice
        }
        if (transitionAnnouncement.value !== '') {
            return transitionAnnouncement.value
        }
        if (status === 'applied') {
            if (
                props.table.ai.activeOutlierCardId.value !== null &&
                props.table.ai.lastAppliedExplanation.value
            ) {
                return translate(s, plugin.t, 'ai.investigate_outliers_inspecting_notice', {
                    title: props.table.ai.lastAppliedExplanation.value,
                })
            }
            if (appliedDrillDownNotice.value !== null) {
                return props.table.ai.lastAppliedDrillDownSummary.value?.openedViaFallbackDrawer
                    ? `${appliedDrillDownNotice.value}. ${translate(s, plugin.t, 'ai.drill_down_off_page_drawer_note')}`
                    : appliedDrillDownNotice.value
            }
            return appliedNoticeText.value
        }
        if (status === 'idle' && undoAnnouncement.value !== '') {
            return undoAnnouncement.value
        }
        if (status === 'idle' && justUndidDrillDown.value) {
            return translate(s, plugin.t, 'ai.drill_down_undone')
        }
        if (status === 'idle' && hasUndoneLastQuery.value) {
            return translate(s, plugin.t, 'ai.undone_notice')
        }
        if (
            (status === 'error' || props.table.ai.intentRouteStatus.value === 'error') &&
            props.table.ai.queryError.value
        ) {
            return props.table.ai.queryError.value
        }
        if (outlierStatus === 'error' && props.table.ai.outlierError.value) {
            return props.table.ai.outlierError.value
        }
        if (outlierStatus === 'ready' && props.table.ai.outlierInvestigation.value !== null) {
            return props.table.ai.outlierInvestigation.value.summary
        }
        return ''
    })()

    if (
        (isQueryMode.value || isDiagnoseMode.value) &&
        props.table.ai.intentRouteStatus.value === 'ready' &&
        props.table.ai.queryStatus.value !== 'loading' &&
        props.table.ai.outlierStatus.value !== 'loading'
    ) {
        const routeParts = [routeChipText.value, partialFailureNoticeText.value].filter(
            (part) => part !== '',
        )
        if (routeParts.length > 0) {
            return baseAnnouncement !== ''
                ? `${routeParts.join('. ')}. ${baseAnnouncement}`
                : routeParts.join('. ')
        }
    }
    return baseAnnouncement
})

function getModeTabLabel(mode: AiAssistantMode): string {
    const s = props.table.schema.value
    if (mode === 'formatting') {
        return translate(s, plugin.t, 'ai.mode_formatting')
    }
    if (mode === 'action') {
        return translate(s, plugin.t, 'ai.actions.propose_mode')
    }
    if (mode === 'batch_edits') {
        return translate(s, plugin.t, 'ai.mode_batch_edits')
    }
    if (mode === 'formula') {
        return translate(s, plugin.t, 'ai.mode_formula')
    }
    if (mode === 'quick-create') {
        return translate(s, plugin.t, 'ai.quick_create_mode_label')
    }
    if (mode === 'diagnose') {
        return translate(s, plugin.t, 'ai.diagnose_open')
    }
    if (!canSubmitQueryEndpoint.value && canInvestigateOutliers.value) {
        return translate(s, plugin.t, 'ai.investigate_outliers_label')
    }
    return translate(s, plugin.t, canQuickCreate.value ? 'ai.query_mode_label' : 'ai.mode_query')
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

function resolveTurnExplanationMeta(turn: AiConversationTurnEntry): ResolvedAiTextDirection {
    return resolveAiTextDirection(
        turn.response_dir,
        turn.response_locale,
        props.table.schema.value.dir,
        props.table.schema.value.locale,
    )
}

watch(
    queryAnnouncement,
    (next) => {
        if (next !== '') {
            lastAnnouncementSource.value = 'query'
        }
    },
    { immediate: true, flush: 'sync' },
)

watch(
    voiceAnnouncement,
    (next) => {
        if (next !== '') {
            lastAnnouncementSource.value = 'voice'
        }
    },
    { flush: 'sync' },
)

const liveAnnouncement = computed<string>(() => {
    if (lastAnnouncementSource.value === 'voice') {
        return voiceAnnouncement.value || queryAnnouncement.value
    }
    return queryAnnouncement.value || voiceAnnouncement.value
})

function formatDuration(totalSeconds: number): string {
    const safe = Math.max(0, Math.floor(totalSeconds))
    const mins = Math.floor(safe / 60)
    const secs = safe % 60
    return `${mins}:${String(secs).padStart(2, '0')}`
}

function onToggleChip(chip: AiProposedChip): void {
    if (isChipDisabledByExcludedMode(chip)) {
        return
    }
    props.table.ai.toggleProposalChip(buildProposalChipKey(chip))
}

function onClarificationKeydown(event: KeyboardEvent): void {
    const target = event.currentTarget
    if (!(target instanceof HTMLButtonElement)) {
        return
    }
    const row = target.parentElement
    if (!row) {
        return
    }
    const buttons = Array.from(row.querySelectorAll<HTMLButtonElement>('button:not(:disabled)'))
    const currentIndex = buttons.indexOf(target)
    if (currentIndex < 0) {
        return
    }
    const nextIndex = computeRovingIndex(event.key, currentIndex, buttons.length, {
        orientation: 'horizontal',
        rtl: proposalTextMeta.value.dir === 'rtl',
    })
    if (nextIndex === null) {
        return
    }
    event.preventDefault()
    buttons[nextIndex]?.focus()
}

function startVoiceWithController(ctrl: UseAiVoiceInputReturn): void {
    ctrl.setInsertMode('append')
    hadExistingPromptAtVoiceStart.value = localPrompt.value.trim() !== ''
    if (!ctrl.start()) {
        hadExistingPromptAtVoiceStart.value = false
    }
}

function onToggleVoice(): void {
    if (isLoading.value || !showVoiceButton.value) {
        return
    }
    const existing = voiceController.value
    if (existing !== null) {
        if (existing.isListening.value) {
            existing.stop()
        } else if (existing.status.value === 'stopping') {
            existing.abort()
        } else {
            startVoiceWithController(existing)
        }
        return
    }
    void ensureVoiceController().then((ctrl) => {
        if (ctrl && props.open && !isLoading.value && showVoiceButton.value) {
            startVoiceWithController(ctrl)
        }
    })
}

function onStopVoice(): void {
    voiceController.value?.stop()
}

function onToggleVoiceInsertMode(): void {
    const ctrl = voiceController.value
    if (!ctrl) {
        return
    }
    ctrl.setInsertMode(ctrl.insertMode.value === 'append' ? 'replace' : 'append')
}

function onDismissVoiceError(): void {
    voiceController.value?.clearError()
}

function isVoiceSessionActive(): boolean {
    const status = voiceController.value?.status.value
    return status === 'starting' || status === 'listening' || status === 'stopping'
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = activeMaxLength.value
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
    } else if (isQuickCreateMode.value) {
        localSnippet.value = value
        props.table.ai.setQuickCreateSnippet(value)
    } else {
        if (isVoiceSessionActive()) {
            voiceController.value?.abort()
        }
        localPrompt.value = value
        props.table.ai.setPrompt(value)
        if (isFormattingMode.value) {
            props.table.ai.setFormattingPrompt(value)
        }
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

function hasRouted(
    res: AiRoutedProposalResponse<TCells>,
    capability: AiRoutedCapabilityToken,
): boolean {
    return (
        res.proposals[capability] !== undefined ||
        ((res.dispatch === 'client' || Object.keys(res.proposals ?? {}).length === 0) &&
            res.route.primary === capability)
    )
}

async function submitQueryPrompt(promptToSubmit: string): Promise<void> {
    if (props.table.ai.canCompoundProposals.value) {
        void props.table.ai.submitAiCompound(promptToSubmit)
        return
    }
    if (canRouteIntents.value) {
        const res = await props.table.ai.submitAiRoutedPrompt(promptToSubmit)
        if (res !== null) {
            if (hasRouted(res, 'formula') && props.table.ai.formulaProposal.value !== null) {
                emit('open-formula-proposal', props.table.ai.formulaProposal.value)
            }
            if (hasRouted(res, 'saved_view') && props.table.ai.savedViewProposal.value !== null) {
                emit('open-ai-saved-view')
            }
            if (hasRouted(res, 'quick_create') && props.table.ai.quickCreateProposal.value !== null) {
                emit('focus-quick-create')
            }
            if (hasRouted(res, 'summarize') && props.table.ai.summary.value !== null) {
                emit('open-ai-summary')
            }
            if (hasRouted(res, 'approval_triage') && props.table.ai.triage.value !== null) {
                emit('open-ai-triage', null)
            }
            if (hasRouted(res, 'what_if') && props.table.ai.whatIfResult.value !== null) {
                emit('open-ai-what-if')
            }
        }
        return
    }
    void props.table.ai.submitAiQuery(promptToSubmit)
}

function onQuery(): void {
    const promptToSubmit = localPrompt.value
    if (
        !canSubmitQueryEndpoint.value ||
        isQueryLoading.value ||
        isCompoundLoading.value ||
        promptToSubmit.trim() === ''
    ) {
        return
    }
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
        localPrompt.value = promptToSubmit
        props.table.ai.setPrompt(promptToSubmit)
    }
    transitionAnnouncement.value = ''
    threadNotice.value = null
    void submitQueryPrompt(promptToSubmit)
}

function onDiagnose(): void {
    if (!canSubmitDiagnose.value) {
        return
    }
    const promptToSubmit = localPrompt.value
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
        localPrompt.value = promptToSubmit
        props.table.ai.setPrompt(promptToSubmit)
    }
    transitionAnnouncement.value = ''
    threadNotice.value = null
    void props.table.ai.diagnosePrompt(promptToSubmit, selectedKeysForDiagnostics.value)
}

async function onSubmit(): Promise<void> {
    if (isBatchMode.value) {
        if (localBatchPrompt.value.trim() === '' || isLoading.value || isBatchSelectionBlocked.value) {
            return
        }
        submitBatchPrompt(localBatchPrompt.value)
        return
    }
    if (isActionMode.value) {
        if (localPrompt.value.trim() === '' || isLoading.value) {
            return
        }
        void props.table.ai.proposeAiAction(localPrompt.value, {
            includeSelection:
                useCurrentSelection.value && props.table.selectedCount.value > 0,
        })
        return
    }
    if (isFormattingMode.value) {
        if (localPrompt.value.trim() === '' || isLoading.value) {
            return
        }
        void props.table.ai.submitAiFormatting(localPrompt.value)
        return
    }
    if (isFormulaMode.value) {
        if (localFormulaPrompt.value.trim() === '' || isLoading.value) {
            return
        }
        void submitFormulaPrompt(localFormulaPrompt.value)
        return
    }
    if (isQuickCreateMode.value) {
        if (localSnippet.value.trim() === '' || isQuickCreateLoading.value) {
            return
        }
        const result = await props.table.ai.submitAiQuickCreate(localSnippet.value)
        if (result !== null) {
            emit('focus-quick-create')
        }
        return
    }
    if (isDiagnoseMode.value) {
        onDiagnose()
        return
    }
    if (canSubmitQueryEndpoint.value) {
        onQuery()
        return
    }
    if (canInvestigateOutliers.value && !isOutlierLoading.value) {
        transitionAnnouncement.value = ''
        threadNotice.value = null
        const trimmed = localPrompt.value.trim()
        void props.table.ai.requestOutlierInvestigation(trimmed === '' ? null : trimmed)
    }
}

function onInvestigateOutliers(): void {
    if (!canInvestigateOutliers.value || isOutlierLoading.value) {
        return
    }
    transitionAnnouncement.value = ''
    threadNotice.value = null
    const trimmed = localPrompt.value.trim()
    void props.table.ai.requestOutlierInvestigation(trimmed === '' ? null : trimmed)
}

async function onSelectExample(example: string): Promise<void> {
    const maxLen = activeMaxLength.value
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
    if (isQuickCreateMode.value) {
        localSnippet.value = clamped
        props.table.ai.setQuickCreateSnippet(clamped)
        const result = await props.table.ai.submitAiQuickCreate(clamped)
        if (result !== null) {
            emit('focus-quick-create')
        }
        return
    }
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
    }
    transitionAnnouncement.value = ''
    localPrompt.value = clamped
    threadNotice.value = null
    props.table.ai.setPrompt(clamped)
    if (isFormattingMode.value) {
        props.table.ai.setFormattingPrompt(clamped)
        void props.table.ai.submitAiFormatting(clamped)
        return
    }
    if (isActionMode.value) {
        void props.table.ai.proposeAiAction(clamped, {
            includeSelection:
                useCurrentSelection.value && props.table.selectedCount.value > 0,
        })
        return
    }
    if (canSubmitQueryEndpoint.value) {
        void submitQueryPrompt(clamped)
        return
    }
    if (canInvestigateOutliers.value && !isOutlierLoading.value) {
        void props.table.ai.requestOutlierInvestigation(clamped)
    }
}

function onApplyAndOpenPrefill(): void {
    const proposalId = activeProposal.value?.proposal_id
    const staged = props.table.ai.applyAiProposalAndStagePrefill()
    if (!staged) {
        return
    }
    props.table.ai.sendAiFeedback(proposalId, 'applied')
    const kindLabel = resolvePrefillKindLabel(staged.kind)
    const notice = translate(props.table.schema.value, plugin.t, 'ai.prefill_review_notice')
    transitionAnnouncement.value = `${kindLabel}: ${notice}`
    emit('open-prefill', staged.kind)
}

function onApplyFiltersOnly(): void {
    const proposalId = activeProposal.value?.proposal_id
    transitionAnnouncement.value = ''
    void props.table.ai.applyAiProposal()
    if (proposalId && props.table.ai.proposal.value === null) {
        props.table.ai.sendAiFeedback(proposalId, 'applied')
    }
}

function onToggleIncludeSelection(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        useCurrentSelection.value = target.checked
    }
}

function onSelectTriageExample(example: string): void {
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    emit('open-ai-triage', clamped.trim() || null)
}

function onOpenTriage(): void {
    emit('open-ai-triage', localPrompt.value.trim() || null)
}

function onRefine(): void {
    promptInputRef.value?.focus()
}

function onDismissProposal(): void {
    const proposalId = activeProposal.value?.proposal_id
    transitionAnnouncement.value = ''
    threadNotice.value = null
    props.table.ai.discardAiProposal()
    props.table.ai.sendAiFeedback(proposalId, 'discarded')
}

function onUndo(): void {
    const proposalId = props.table.ai.lastAppliedProposalId.value
    const hadPinUndo = props.table.ai.lastAppliedPinSummary.value !== null
    const hadPureUiUndo =
        !hadPinUndo &&
        props.table.ai.previousUiSnapshot.value !== null &&
        props.table.ai.previousStateSnapshot.value === null
    transitionAnnouncement.value = ''
    threadNotice.value = null
    props.table.ai.undoLastAiQuery()
    props.table.ai.sendAiFeedback(proposalId, 'undone')
    undoAnnouncement.value = hadPinUndo
        ? translate(props.table.schema.value, plugin.t, 'ai.pin_rows_undone')
        : hadPureUiUndo
          ? translate(props.table.schema.value, plugin.t, 'ai.undo')
          : ''
}

function onStepBackTurn(turnIndex: number): void {
    transitionAnnouncement.value = ''
    props.table.ai.stepBackToTurn(turnIndex)
    threadNotice.value = translate(
        props.table.schema.value,
        plugin.t,
        'ai.turn_undone_notice',
    )
}

function onResetConversation(): void {
    isThreadExpanded.value = false
    transitionAnnouncement.value = ''
    props.table.ai.resetConversation()
    threadNotice.value = translate(
        props.table.schema.value,
        plugin.t,
        'ai.conversation_reset_notice',
    )
    promptInputRef.value?.focus()
}

function onOpenSavedView(): void {
    const trimmed = localPrompt.value.trim()
    emit('open-ai-saved-view', trimmed !== '' ? trimmed : undefined)
}

function togglePromptPopover(): void {
    draftPromptForEditor.value = ''
    isPromptPopoverOpen.value = !isPromptPopoverOpen.value
}

function onOpenSavePrompt(): void {
    const trimmed = localPrompt.value.trim()
    if (!canSavePrompts.value || trimmed === '') {
        return
    }
    draftPromptForEditor.value = trimmed
    draftEditorNonce.value += 1
    isPromptPopoverOpen.value = true
}

async function executePromptTemplate(
    template: AiPromptTemplateSchema,
    params: Record<string, string | number | null>,
): Promise<void> {
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
    }
    const runPromise = props.table.ai.runPromptTemplate(template, params)
    if (template.target === 'summarize' && props.table.ai.canSummarize.value) {
        emit('open-ai-summary')
    }
    await runPromise
}

async function onSelectPromptTemplate(template: AiPromptTemplateSchema): Promise<void> {
    const wasPopoverOpen = isPromptPopoverOpen.value
    isPromptPopoverOpen.value = false
    if (template.parameters.length > 0) {
        if (isVoiceSessionActive()) {
            voiceController.value?.abort()
        }
        props.table.ai.selectPromptTemplate(template.id)
        return
    }
    props.table.ai.selectPromptTemplate(null)
    if (wasPopoverOpen && template.target === 'summarize' && props.table.ai.canSummarize.value) {
        promptsTriggerRef.value?.focus()
    }
    await executePromptTemplate(template, {})
}

async function onRunActiveTemplate(
    params: Record<string, string | number | null>,
): Promise<void> {
    const tpl = activeTemplate.value
    if (!tpl) {
        return
    }
    await executePromptTemplate(tpl, params)
}

async function onInsertTemplateText(renderedPrompt: string): Promise<void> {
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
    }
    const maxLen = maxPromptLength.value
    const clamped =
        maxLen > 0 && renderedPrompt.length > maxLen
            ? renderedPrompt.slice(0, maxLen)
            : renderedPrompt
    localPrompt.value = clamped
    props.table.ai.setPrompt(clamped)
    props.table.ai.selectPromptTemplate(null)
    await nextTick()
    promptInputRef.value?.focus()
}

async function onCancelParamForm(): Promise<void> {
    props.table.ai.selectPromptTemplate(null)
    await nextTick()
    if (hasPromptInputControl.value) {
        promptInputRef.value?.focus()
    } else {
        promptsTriggerRef.value?.focus()
    }
}

function onClose(): void {
    transitionAnnouncement.value = ''
    threadNotice.value = null
    justUndidDrillDown.value = false
    voiceController.value?.abort()
    isPromptPopoverOpen.value = false
    draftPromptForEditor.value = ''
    props.table.ai.selectPromptTemplate(null)
    const wasQueryLoading =
        (isQueryMode.value || isDiagnoseMode.value) &&
        (props.table.ai.queryStatus.value === 'loading' ||
            props.table.ai.intentRouteStatus.value === 'loading')
    const wasCompoundLoading = props.table.ai.compoundStatus.value === 'loading'
    if (isAnyLoading.value) {
        props.table.ai.cancelAiRequests()
    }
    if (
        (isQueryMode.value || isDiagnoseMode.value) &&
        (wasQueryLoading || props.table.ai.queryStatus.value === 'proposal')
    ) {
        const proposalId = activeProposal.value?.proposal_id
        props.table.ai.discardAiProposal()
        props.table.ai.sendAiFeedback(proposalId, 'discarded')
    }
    if (
        wasCompoundLoading ||
        props.table.ai.compoundProposal.value !== null ||
        props.table.ai.compoundStatus.value === 'error'
    ) {
        props.table.ai.discardAiCompoundProposal()
    }
    emit('close')
}

async function onEscape(): Promise<void> {
    if (isVoiceSessionActive()) {
        voiceController.value?.abort()
        promptInputRef.value?.focus()
        return
    }
    if (isPromptPopoverOpen.value) {
        isPromptPopoverOpen.value = false
        await nextTick()
        promptsTriggerRef.value?.focus()
        return
    }
    if (activeTemplate.value !== null) {
        await onCancelParamForm()
        return
    }
    onClose()
}
</script>

<template>
    <div
        v-if="props.open && (availableModes.length > 0 || canPromptLibrary)"
        role="region"
        :aria-label="regionAriaLabel"
        :aria-busy="isLoading ? 'true' : undefined"
        data-tabula-ai-assistant-bar
        data-tabula-no-print
        class="border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-3 text-start text-tabula-text sm:px-5"
        :class="props.ui?.aiBar"
        @keydown.escape.prevent.stop="onEscape"
    >
        <p
            class="sr-only"
            aria-live="polite"
            aria-atomic="true"
            :lang="liveAnnouncementMeta.lang"
            :dir="liveAnnouncementMeta.dir"
        >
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
                class="inline-flex max-w-full flex-wrap rounded-md border border-tabula-border bg-tabula-surface p-0.5"
            >
                <button
                    v-for="(modeOption, index) in availableModes"
                    :id="tabIds[modeOption]"
                    :key="modeOption"
                    type="button"
                    role="tab"
                    :data-tabula-ai-mode="modeOption"
                    :data-tabula-ai-mode-option="modeOption"
                    :data-tabula-ai-mode-query="modeOption === 'query' ? '' : undefined"
                    :data-tabula-ai-mode-quick-create="modeOption === 'quick-create' ? '' : undefined"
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
            <button
                v-if="canPromptLibrary"
                ref="promptsTriggerEl"
                type="button"
                data-tabula-ai-prompts-trigger
                aria-haspopup="dialog"
                :aria-expanded="isPromptPopoverOpen"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click.stop="togglePromptPopover"
            >
                <component :is="listIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.prompts_label') }}</span>
            </button>

            <div v-if="hasPromptInputControl" class="relative min-w-60 flex-1">
                <span
                    class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-accent"
                >
                    <component :is="isBatchMode ? pencilIcon : sparklesIcon" class="h-4 w-4" />
                </span>
                <input
                    ref="promptInputEl"
                    type="text"
                    dir="auto"
                    data-tabula-ai-prompt-input
                    :value="activeInputValue"
                    :maxlength="activeMaxLength"
                    :placeholder="inputPlaceholder"
                    :aria-label="inputAriaLabel"
                    class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-16 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0"
                    @input="onPromptInput"
                />
                <span
                    data-tabula-ai-char-count
                    class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                >
                    {{ activeInputValue.length }}/{{ activeMaxLength }}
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

            <template v-if="showVoiceButton && (isQueryMode || isDiagnoseMode)">
                <button
                    type="button"
                    data-tabula-ai-voice-toggle
                    :aria-pressed="isVoiceListening"
                    :aria-label="
                        isVoiceListening
                            ? translate(props.table.schema.value, plugin.t, 'ai.voice_stop')
                            : translate(props.table.schema.value, plugin.t, 'ai.voice_start')
                    "
                    :aria-describedby="voicePrivacyDescriptionId"
                    :title="translate(props.table.schema.value, plugin.t, 'ai.voice_privacy_notice')"
                    :disabled="isLoading"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center gap-1.5 rounded-md border px-2.5 py-1.5 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="[
                        isVoiceListening
                            ? 'border-rose-500/70 bg-rose-50 text-rose-700 hover:bg-rose-100 dark:border-rose-500/60 dark:bg-rose-950/50 dark:text-rose-300 dark:hover:bg-rose-950/70'
                            : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text',
                        props.ui?.aiVoiceToggle,
                    ]"
                    @click="onToggleVoice"
                >
                    <span
                        v-if="isVoiceListening"
                        class="h-2 w-2 rounded-full bg-rose-600 motion-safe:animate-pulse dark:bg-rose-400"
                        aria-hidden="true"
                    />
                    <component :is="isVoiceListening ? stopIcon : microphoneIcon" class="h-4 w-4" />
                </button>
                <span :id="voicePrivacyDescriptionId" class="sr-only">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.voice_privacy_notice') }}
                </span>
            </template>

            <template v-if="hasPromptInputControl">
                <button
                    v-if="isAnyLoading"
                    type="button"
                    data-tabula-ai-cancel
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="props.table.ai.cancelAiRequests()"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.cancel') }}
                </button>
                <template v-else>
                    <button
                        v-if="
                            isFormattingMode ||
                            isActionMode ||
                            isBatchMode ||
                            isFormulaMode ||
                            isQuickCreateMode ||
                            canSubmitQueryEndpoint
                        "
                        :type="
                            isFormattingMode ||
                            isActionMode ||
                            isBatchMode ||
                            isFormulaMode ||
                            isQuickCreateMode ||
                            isQueryMode
                                ? 'submit'
                                : 'button'
                        "
                        data-tabula-ai-submit
                        :disabled="activeInputValue.trim() === '' || isBatchSelectionBlocked"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md px-3.5 py-1.5 text-xs font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                        :class="
                            isDiagnoseMode
                                ? 'border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                                : 'bg-tabula-accent text-white hover:opacity-90'
                        "
                        @click="isDiagnoseMode ? onQuery() : undefined"
                    >
                        <component
                            :is="isBatchMode ? pencilIcon : sparklesIcon"
                            v-if="!isDiagnoseMode"
                            class="h-3.5 w-3.5"
                        />
                        <span>{{ submitLabel }}</span>
                    </button>
                    <button
                        v-if="(isQueryMode || isDiagnoseMode) && canDiagnose"
                        :type="isDiagnoseMode ? 'submit' : 'button'"
                        data-tabula-ai-diagnose-trigger
                        :disabled="!canSubmitDiagnose"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-medium focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                        :class="
                            isDiagnoseMode
                                ? 'bg-tabula-accent text-white hover:opacity-90'
                                : 'border border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle'
                        "
                        @click="!isDiagnoseMode ? onDiagnose() : undefined"
                    >
                        <component :is="sparklesIcon" v-if="isDiagnoseMode" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'ai.diagnose_trigger') }}</span>
                    </button>
                </template>
            </template>

            <button
                v-if="
                    (isQueryMode || isDiagnoseMode) &&
                    canSavePrompts &&
                    canAskOrDrillDown &&
                    localPrompt.trim() !== ''
                "
                type="button"
                data-tabula-ai-save-prompt-trigger
                class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click.stop="onOpenSavePrompt"
            >
                {{ translate(props.table.schema.value, plugin.t, 'ai.prompts_save') }}
            </button>

            <button
                v-if="isQueryMode && props.table.ai.canSavedViews.value"
                type="button"
                data-tabula-ai-query-to-view
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onOpenSavedView"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>
                    {{
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            'ai.saved_view_save_as_with_ai',
                        )
                    }}
                </span>
            </button>

            <button
                v-if="isQueryMode && canInvestigateOutliers"
                type="button"
                data-tabula-ai-investigate-outliers
                :disabled="isOutlierLoading"
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onInvestigateOutliers"
            >
                <component :is="sparklesIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>
                    {{
                        translate(
                            props.table.schema.value,
                            plugin.t,
                            'ai.investigate_outliers_label',
                        )
                    }}
                </span>
            </button>

            <button
                v-if="(isQueryMode || isDiagnoseMode) && props.table.ai.canTriageApprovals.value"
                type="button"
                data-tabula-ai-triage-trigger
                class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onOpenTriage"
            >
                <component :is="inboxIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.triage_label') }}</span>
            </button>

            <button
                type="button"
                data-tabula-ai-close
                :aria-label="translate(props.table.schema.value, plugin.t, 'actions.close')"
                class="inline-flex min-h-9 min-w-9 items-center justify-center rounded-md text-tabula-muted hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="!hasPromptInputControl ? 'ms-auto' : ''"
                @click="onClose"
            >
                <component :is="closeIcon" class="h-4 w-4" />
            </button>
        </form>

        <p
            v-if="(isQueryMode || isDiagnoseMode) && routeChipText !== ''"
            role="status"
            aria-live="polite"
            aria-atomic="true"
            data-tabula-ai-route-chip
            class="mt-2 text-xs text-tabula-muted"
        >
            {{ routeChipText }}
        </p>

        <p
            v-if="(isQueryMode || isDiagnoseMode) && partialFailureNoticeText !== ''"
            role="status"
            aria-atomic="true"
            data-tabula-ai-route-partial-failures
            class="mt-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            {{ partialFailureNoticeText }}
        </p>

        <TableAiPromptLibraryPopover
            v-if="canPromptLibrary"
            :table="props.table"
            :open="isPromptPopoverOpen"
            :initial-draft-prompt="draftPromptForEditor"
            :draft-nonce="draftEditorNonce"
            :ui="props.ui"
            @close="isPromptPopoverOpen = false"
            @select-template="onSelectPromptTemplate"
            @clear-draft="draftPromptForEditor = ''"
        />

        <TableAiPromptParamForm
            v-if="activeTemplate !== null && activeTemplate.parameters.length > 0"
            :template="activeTemplate"
            :schema="props.table.schema.value"
            :max-prompt-length="maxPromptLength"
            :is-loading="
                activeTemplate.target === 'summarize'
                    ? props.table.ai.summaryStatus.value === 'loading'
                    : isLoading
            "
            :can-insert-text="canAskOrDrillDown"
            :ui="props.ui"
            @run="onRunActiveTemplate"
            @insert-text="onInsertTemplateText"
            @cancel="onCancelParamForm"
        />

        <div
            v-if="showVoiceButton && isVoiceListening"
            data-tabula-ai-voice-status
            class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-md border border-rose-200/80 bg-rose-50/70 px-3 py-2 text-xs text-tabula-text dark:border-rose-900/60 dark:bg-rose-950/30"
            :class="props.ui?.aiVoiceStatus"
        >
            <div class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
                <span
                    class="h-2 w-2 shrink-0 rounded-full bg-rose-600 motion-safe:animate-pulse dark:bg-rose-400"
                    aria-hidden="true"
                />
                <span class="font-medium text-rose-700 dark:text-rose-300">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.voice_listening') }}
                </span>
                <span class="tabular-nums text-tabula-muted">
                    {{ formatDuration(voiceElapsedSeconds) }} / {{ formatDuration(voiceMaxDurationSeconds) }}
                </span>
                <span
                    v-if="voiceInterimTranscript"
                    data-tabula-ai-voice-interim
                    aria-hidden="true"
                    class="min-w-0 truncate italic text-tabula-muted"
                >
                    {{ voiceInterimTranscript }}
                </span>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="hadExistingPromptAtVoiceStart"
                    type="button"
                    data-tabula-ai-voice-mode
                    :aria-pressed="voiceInsertMode === 'replace'"
                    class="inline-flex min-h-7 items-center rounded-md border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onToggleVoiceInsertMode"
                >
                    {{
                        voiceInsertMode === 'replace'
                            ? translate(props.table.schema.value, plugin.t, 'ai.voice_mode_replace')
                            : translate(props.table.schema.value, plugin.t, 'ai.voice_mode_append')
                    }}
                </button>
                <button
                    type="button"
                    data-tabula-ai-voice-stop
                    class="inline-flex min-h-7 items-center gap-1 rounded-md border border-rose-300 bg-tabula-surface px-2.5 py-0.5 text-[11px] font-medium text-rose-700 hover:bg-rose-50 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-rose-800 dark:text-rose-300 dark:hover:bg-rose-950/50"
                    @click="onStopVoice"
                >
                    <component :is="stopIcon" class="h-3 w-3" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.voice_stop') }}</span>
                </button>
            </div>

            <p data-tabula-ai-voice-privacy class="w-full text-[11px] text-tabula-muted">
                {{ translate(props.table.schema.value, plugin.t, 'ai.voice_privacy_notice') }}
            </p>
        </div>

        <div
            v-if="showVoiceButton && voiceError"
            role="alert"
            data-tabula-ai-voice-error
            class="mt-2 flex items-start justify-between gap-2 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
        >
            <p class="min-w-0 flex-1 font-medium">
                {{ voiceError }}
            </p>
            <button
                type="button"
                data-tabula-ai-voice-error-dismiss
                :aria-label="translate(props.table.schema.value, plugin.t, 'ai.dismiss')"
                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded text-tabula-danger/80 hover:text-tabula-danger focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="onDismissVoiceError"
            >
                <component :is="closeIcon" class="h-3.5 w-3.5" />
            </button>
        </div>
        <p
            v-else-if="showVoiceButton && voiceNotice"
            data-tabula-ai-voice-notice
            class="mt-2 text-xs text-tabula-muted"
        >
            {{ voiceNotice }}
        </p>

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
            v-if="isQueryMode && hasActiveThread"
            data-tabula-ai-thread
            class="mt-2"
            :class="props.ui?.aiThread"
        >
            <div class="flex flex-wrap items-center gap-2 text-xs">
                <button
                    type="button"
                    data-tabula-ai-thread-toggle
                    :aria-expanded="isThreadExpanded"
                    :aria-controls="threadListId"
                    class="inline-flex min-h-7 items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs font-medium text-tabula-text transition-colors hover:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="isThreadExpanded = !isThreadExpanded"
                >
                    <component
                        :is="chevronDownIcon"
                        class="h-3.5 w-3.5 text-tabula-muted transition-transform"
                        :class="isThreadExpanded ? 'rotate-180' : ''"
                    />
                    <span class="tabular-nums">{{ turnCountLabel }}</span>
                </button>
                <span aria-hidden="true" class="text-tabula-muted">&middot;</span>
                <button
                    type="button"
                    data-tabula-ai-reset-conversation
                    class="inline-flex min-h-7 items-center gap-1 rounded-md px-2 py-0.5 text-xs font-medium text-tabula-muted transition-colors hover:bg-tabula-surface hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onResetConversation"
                >
                    <component :is="refreshIcon" class="h-3.5 w-3.5" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.reset_conversation') }}</span>
                </button>
            </div>

            <ol
                v-if="isThreadExpanded"
                :id="threadListId"
                data-tabula-ai-thread-list
                class="mt-2 space-y-1.5 rounded-tabula border border-tabula-border bg-tabula-surface p-2"
            >
                <li
                    v-for="(turn, index) in props.table.ai.conversationHistory.value"
                    :key="turn.id"
                    :data-tabula-ai-thread-turn="index"
                    class="flex items-start justify-between gap-2 rounded-md border border-tabula-border/70 bg-tabula-surface-subtle/50 px-2.5 py-1.5 text-xs"
                >
                    <div class="min-w-0 flex-1 space-y-0.5 text-start">
                        <div class="flex items-baseline gap-1.5">
                            <span
                                class="shrink-0 font-mono text-[11px] font-medium tabular-nums text-tabula-accent"
                            >
                                #{{ index + 1 }}
                            </span>
                            <bdi dir="auto" class="break-words font-medium text-tabula-text">
                                {{ turn.prompt }}
                            </bdi>
                        </div>
                        <p
                            :lang="resolveTurnExplanationMeta(turn).lang"
                            :dir="resolveTurnExplanationMeta(turn).dir"
                            class="break-words text-start text-[11px] text-tabula-muted"
                        >
                            {{ turn.applied_explanation }}
                        </p>
                    </div>
                    <button
                        type="button"
                        :data-tabula-ai-turn-undo="index"
                        :aria-label="
                            translate(props.table.schema.value, plugin.t, 'ai.step_back_turn', {
                                turn: index + 1,
                            })
                        "
                        class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onStepBackTurn(index)"
                    >
                        <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    </button>
                </li>
            </ol>

            <p
                v-if="
                    isThreadExpanded &&
                    props.table.ai.turnCount.value >= props.table.ai.maxTurns.value
                "
                data-tabula-ai-thread-limit-notice
                class="mt-1.5 text-[11px] text-tabula-muted"
            >
                {{
                    translate(props.table.schema.value, plugin.t, 'ai.thread_limit_notice', {
                        max: props.table.ai.maxTurns.value,
                    })
                }}
            </p>
        </div>

        <div
            v-if="
                !isActionMode &&
                activeTemplate === null &&
                activeInputValue.trim() === '' &&
                ((isFormattingMode || isBatchMode || isFormulaMode || isQuickCreateMode)
                    ? examplePrompts.length > 0
                    : props.table.ai.queryStatus.value !== 'proposal' &&
                      !hasActiveThread &&
                      (pinnedPrompts.length > 0 ||
                          (!isDiagnoseMode &&
                              canAskOrDrillDown &&
                              (examplePrompts.length > 0 || triageExamplePrompts.length > 0))))
            "
            class="mt-2 flex flex-wrap items-center gap-1.5"
        >
            <template v-if="!isFormattingMode && !isBatchMode && !isFormulaMode && !isQuickCreateMode">
                <button
                    v-for="pinned in pinnedPrompts"
                    :key="pinned.id"
                    type="button"
                    :data-tabula-ai-pinned-prompt="pinned.id"
                    class="inline-flex min-h-7 items-center rounded-full border border-tabula-accent/40 bg-tabula-accent/10 px-2.5 py-0.5 text-xs font-medium text-tabula-accent transition-colors hover:border-tabula-accent hover:bg-tabula-accent/15 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onSelectPromptTemplate(pinned)"
                >
                    {{ pinned.title }}
                </button>
                <button
                    v-for="example in !isDiagnoseMode && canAskOrDrillDown ? triageExamplePrompts : []"
                    :key="`triage:${example}`"
                    type="button"
                    data-tabula-ai-triage-example-prompt
                    class="inline-flex min-h-7 items-center gap-1 rounded-full border border-tabula-accent/40 bg-tabula-accent/5 px-2.5 py-0.5 text-xs text-tabula-accent transition-colors hover:border-tabula-accent hover:bg-tabula-accent/10 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onSelectTriageExample(example)"
                >
                    <component :is="inboxIcon" class="h-3 w-3 shrink-0" />
                    <span>{{ example }}</span>
                </button>
            </template>
            <button
                v-for="example in isFormattingMode || isBatchMode || isFormulaMode || isQuickCreateMode || (!isDiagnoseMode && canAskOrDrillDown) ? examplePrompts : []"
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
            v-if="isNonDiagnosticLoading || (isDiagnosticLoading && props.hideDiagnosticsPanel)"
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
            :data-tabula-ai-budget-exceeded="
                activeBudgetExceeded ? (activeBudgetExceeded.scope ?? 'unknown') : undefined
            "
            class="mt-2 rounded-md border px-3 py-2 text-xs"
            :class="
                activeBudgetExceeded
                    ? 'border-amber-300 bg-amber-50/90 text-amber-950 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200'
                    : 'border-rose-200 bg-rose-50 text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40'
            "
        >
            <div v-if="activeBudgetExceeded" class="flex items-start gap-2">
                <component :is="clockIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                <div class="min-w-0 flex-1">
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
            </div>
            <template v-else>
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
            </template>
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
                    <TableAiImpactSummary
                        v-if="batchEditImpactPreview !== null"
                        :preview="batchEditImpactPreview"
                        :schema="props.table.schema.value"
                        compact
                    />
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

        <div
            v-else-if="isQuickCreateMode && activeQuickCreateProposal !== null"
            data-tabula-ai-quick-create-summary
            class="mt-2.5 flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 text-xs"
        >
            <div class="min-w-0 flex-1 space-y-0.5">
                <p class="font-medium text-tabula-text">
                    {{
                        quickCreateMissingFields.length > 0
                            ? translate(props.table.schema.value, plugin.t, 'ai.quick_create_missing_summary', {
                                  count: quickCreateMissingFields.length,
                              })
                            : translate(props.table.schema.value, plugin.t, 'ai.quick_create_ready_summary', {
                                  count: quickCreateExtractedCount,
                              })
                    }}
                </p>
                <p class="text-[11px] text-tabula-muted">
                    {{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_review_notice') }}
                </p>
            </div>
            <button
                type="button"
                data-tabula-ai-quick-create-review-cta
                class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="emit('focus-quick-create')"
            >
                <span>{{ translate(props.table.schema.value, plugin.t, 'ai.quick_create_review_cta') }}</span>
            </button>
        </div>

        <template v-else-if="isQueryMode || isDiagnoseMode">
            <div
                v-if="isQueryMode && props.table.ai.queryStatus.value === 'proposal' && activeProposal !== null"
                data-tabula-ai-proposal
                class="mt-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-2xs"
                :class="props.ui?.aiProposal"
            >
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <p
                        data-tabula-ai-explanation
                        :lang="proposalTextMeta.lang"
                        :dir="proposalTextMeta.dir"
                        class="text-start text-xs font-medium text-tabula-text"
                    >
                        {{ activeProposal.explanation }}
                    </p>
                    <div class="flex shrink-0 items-center gap-1.5">
                        <span
                            v-if="showResponseLocaleBadge && normalizedResponseLocale !== null && responseLocalePrimary !== null"
                            data-tabula-ai-response-locale
                            :aria-label="
                                translate(props.table.schema.value, plugin.t, 'ai.response_locale_badge', {
                                    locale: normalizedResponseLocale,
                                })
                            "
                            class="inline-flex shrink-0 items-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-tabula-muted"
                        >
                            {{ responseLocalePrimary.toUpperCase() }}
                        </span>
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
                        :data-tabula-ai-chip-kind="entry.isUi ? 'ui' : entry.chip.type === 'chart' ? 'chart' : 'query'"
                        :data-tabula-ai-chip-type="entry.chip.type"
                        :data-tabula-ai-chip-coupled-disabled="
                            entry.isCoupledDisabled ? 'true' : undefined
                        "
                        :aria-pressed="!entry.isExcluded"
                        :aria-disabled="entry.isCoupledDisabled ? 'true' : undefined"
                        class="inline-flex min-h-7 items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="[entry.classes, entry.isCoupledDisabled ? 'cursor-not-allowed' : '']"
                        @click="onToggleChip(entry.chip)"
                    >
                        <component
                            :is="entry.icon"
                            v-if="entry.icon !== null"
                            aria-hidden="true"
                            class="h-3.5 w-3.5 shrink-0"
                            :class="{
                                'text-tabula-accent':
                                    !entry.isExcluded && (entry.isUi || entry.chip.type === 'chart'),
                            }"
                        />
                        <span class="font-medium text-tabula-muted">{{ entry.chip.label }}:</span>
                        <span><bdi dir="auto">{{ entry.chip.value_label }}</bdi></span>
                    </button>
                </div>

                <TableAiImpactSummary
                    v-if="queryImpactPreview !== null"
                    :preview="queryImpactPreview"
                    :schema="props.table.schema.value"
                    class="mt-2.5"
                />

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

                <TableAiRowDrillDownPreview
                    v-if="activeProposal.row_drill_down != null"
                    :schema="props.table.schema.value"
                    :proposal="activeProposal.row_drill_down"
                    :linked-target-tables="props.table.ai.linkedTargetTables.value"
                    :ui="props.ui"
                    class="mt-2.5"
                />

                <TableAiChartPreview
                    v-if="
                        effectiveChartSpec !== null &&
                        effectiveChartPreview !== null &&
                        !isChartChipExcluded
                    "
                    :table="props.table"
                    :spec="effectiveChartSpec"
                    :preview="effectiveChartPreview"
                />

                <div
                    v-if="activePrefill !== null"
                    data-tabula-ai-prefill-preview
                    :data-tabula-ai-prefill-kind="activePrefill.kind"
                    class="mt-2.5 rounded-md border border-tabula-border bg-tabula-surface-subtle/70 p-2.5 text-start"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            class="inline-flex items-center gap-1.5 rounded-full bg-tabula-accent/15 px-2.5 py-0.5 text-[11px] font-medium text-tabula-accent"
                        >
                            <component :is="prefillKindIcon" class="h-3.5 w-3.5 shrink-0" />
                            <span>{{ prefillKindLabel }}</span>
                        </span>
                        <span
                            v-if="prefillName"
                            data-tabula-ai-prefill-name
                            class="min-w-0 truncate text-xs font-medium text-tabula-text"
                        >
                            {{ prefillName }}
                        </span>
                    </div>

                    <div
                        v-if="activePrefill.chips.length > 0"
                        class="mt-2 flex flex-wrap items-center gap-1.5"
                    >
                        <span
                            v-for="chip in activePrefill.chips"
                            :key="chip.key"
                            :data-tabula-ai-prefill-chip="chip.key"
                            class="inline-flex min-h-6 items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-xs text-tabula-text"
                        >
                            <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
                            <span>{{ chip.value_label }}</span>
                        </span>
                    </div>

                    <p class="mt-2 text-[11px] text-tabula-muted">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.prefill_review_notice') }}
                    </p>
                </div>

                <div
                    v-if="activeProposal.dropped_fields.length > 0 || activeProposal.ambiguities.length > 0"
                    data-tabula-ai-dropped-warning
                    class="mt-2.5 space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    <p
                        v-if="activeProposal.dropped_fields.length > 0"
                        :lang="props.table.schema.value.locale"
                        :dir="props.table.schema.value.dir"
                        class="flex items-start gap-1.5 text-start font-medium"
                    >
                        <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>
                            <template v-for="(segment, segIdx) in droppedFieldsSegments" :key="segIdx">
                                {{ segment }}<template
                                    v-if="
                                        segIdx < droppedFieldsSegments.length - 1 ||
                                        (droppedFieldsSegments.length === 1 && activeProposal.dropped_fields.length > 0)
                                    "
                                ><template v-if="droppedFieldsSegments.length === 1">{{ ' ' }}</template><template v-for="(field, fieldIdx) in activeProposal.dropped_fields" :key="`${segIdx}-${fieldIdx}`"><template v-if="fieldIdx > 0">, </template><bdi dir="ltr">{{ field }}</bdi></template></template>
                            </template>
                        </span>
                    </p>
                    <ul
                        v-if="activeProposal.ambiguities.length > 0"
                        data-tabula-ai-ambiguities
                        :lang="proposalTextMeta.lang"
                        :dir="proposalTextMeta.dir"
                        class="list-disc space-y-0.5 ps-5 text-start"
                    >
                        <li v-for="(amb, idx) in activeProposal.ambiguities" :key="idx">
                            {{ amb }}
                        </li>
                    </ul>
                </div>

                <div
                    v-if="pendingClarifications.length > 0 && activeProposal !== null"
                    ref="clarificationGroupEl"
                    data-tabula-ai-clarifications
                    :dir="proposalTextMeta.dir"
                    :lang="proposalTextMeta.lang"
                    role="group"
                    :aria-label="
                        translate(props.table.schema.value, plugin.t, 'ai.clarification_group_label')
                    "
                    class="mt-2.5 space-y-2 rounded-tabula border border-tabula-accent/60 bg-tabula-surface-subtle p-3 text-start"
                >
                    <div
                        v-for="clarPrompt in pendingClarifications"
                        :key="clarPrompt.id"
                        :data-tabula-ai-clarification-prompt="clarPrompt.id"
                        role="group"
                        :aria-label="clarPrompt.question"
                    >
                        <p class="text-sm font-medium text-tabula-text">
                            {{ clarPrompt.question }}
                        </p>
                        <div class="mt-1 flex flex-wrap gap-1.5">
                            <button
                                v-for="option in clarPrompt.options"
                                :key="option.id"
                                type="button"
                                :data-tabula-ai-clarification-option="option.id"
                                :disabled="isLoading || isClarificationOptionChosen(clarPrompt, option)"
                                :aria-pressed="isClarificationOptionChosen(clarPrompt, option)"
                                class="inline-flex min-h-7 max-w-full items-center gap-1 rounded-full border border-tabula-accent px-2.5 py-1 text-xs text-tabula-text whitespace-normal text-start break-words transition-colors hover:bg-tabula-accent/10 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed"
                                :class="
                                    isClarificationOptionChosen(clarPrompt, option)
                                        ? 'bg-tabula-accent/15 font-medium opacity-85'
                                        : 'bg-tabula-surface disabled:opacity-60'
                                "
                                @click="void props.table.ai.resolveClarification(option, clarPrompt.question)"
                                @keydown="onClarificationKeydown"
                            >
                                <component
                                    :is="checkIcon"
                                    v-if="isClarificationOptionChosen(clarPrompt, option)"
                                    aria-hidden="true"
                                    class="h-3.5 w-3.5 shrink-0 text-tabula-accent"
                                />
                                <span class="whitespace-normal text-start break-words">{{ option.label }}</span>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="mt-3 flex flex-wrap items-center gap-2">
                    <template v-if="activePrefill !== null">
                        <button
                            ref="applyPrefillBtnEl"
                            type="button"
                            :data-tabula-ai-apply-prefill="activePrefill.kind"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onApplyAndOpenPrefill"
                        >
                            <component :is="prefillKindIcon" class="h-3.5 w-3.5" />
                            <span>{{ applyPrefillCtaLabel }}</span>
                        </button>
                        <button
                            v-if="activeProposal.applied_chips.length > 0"
                            type="button"
                            data-tabula-ai-apply-filters-only
                            :disabled="allChipsExcluded"
                            class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onApplyFiltersOnly"
                        >
                            <component :is="checkIcon" class="h-3.5 w-3.5" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'ai.apply_filters_only') }}</span>
                        </button>
                    </template>
                    <button
                        v-else
                        ref="applyBtnEl"
                        type="button"
                        data-tabula-ai-apply
                        :disabled="isApplyDisabled"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onApplyFiltersOnly"
                    >
                        <component
                            :is="
                                hasReadyCompare &&
                                !hasActiveQueryChanges &&
                                !hasActiveUiChanges &&
                                !hasApplicablePinRows &&
                                !hasActiveChart &&
                                !hasMatchedDrillDown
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
                    <span
                        v-if="
                            props.table.ai.activeOutlierCardId.value !== null &&
                            props.table.ai.lastAppliedExplanation.value
                        "
                        class="font-medium text-tabula-text"
                    >
                        {{
                            translate(
                                props.table.schema.value,
                                plugin.t,
                                'ai.investigate_outliers_inspecting_notice',
                                { title: props.table.ai.lastAppliedExplanation.value },
                            )
                        }}
                    </span>
                    <template v-else-if="appliedDrillDownNotice !== null">
                        <span class="font-medium text-tabula-text">
                            {{ appliedDrillDownNotice }}
                        </span>
                        <span
                            v-if="props.table.ai.lastAppliedDrillDownSummary.value?.openedViaFallbackDrawer"
                            data-tabula-ai-off-page-note
                            class="ms-2 inline-flex items-center rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-[11px] text-tabula-muted"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'ai.drill_down_off_page_drawer_note') }}
                        </span>
                    </template>
                    <template v-else>
                        <span class="font-medium text-tabula-text">
                            {{ appliedNoticeText }}
                        </span>
                        <bdi
                            v-if="props.table.ai.lastAppliedExplanation.value"
                            data-tabula-ai-applied-explanation
                            :lang="appliedTextMeta.lang"
                            :dir="appliedTextMeta.dir"
                            class="ms-2 text-tabula-muted"
                        >
                            {{ props.table.ai.lastAppliedExplanation.value }}
                        </bdi>
                    </template>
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
                        v-if="props.table.ai.canUndoLastAiQuery.value"
                        type="button"
                        data-tabula-ai-undo
                        class="inline-flex min-h-9 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onUndo"
                    >
                        <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{ undoButtonLabel }}</span>
                    </button>
                </div>
            </div>
        </template>
        </div>

        <TableAiOutlierCards
            v-if="isQueryMode && canInvestigateOutliers && props.table.ai.outlierStatus.value !== 'idle'"
            :table="props.table"
            :ui="props.ui"
            @inspect="props.table.ai.applyOutlierCard($event)"
        />

        <TableAiDiagnosticsPanel
            v-if="!props.hideDiagnosticsPanel && canDiagnose && props.table.ai.diagnosticStatus.value !== 'idle'"
            :table="props.table"
            :ui="props.ui"
        />
    </div>
</template>
