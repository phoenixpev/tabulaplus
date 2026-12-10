<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    onScopeDispose,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    ConditionalFormattingConfigSchema,
    CuratedPaletteToken,
    FormattingEmphasis,
    FormattingFieldSchema,
    FormattingFontWeight,
    FormattingIndicatorIcon,
    FormattingOperator,
    FormattingTextDecoration,
    SemanticTone,
} from '../types/schema'
import type {
    ConditionalFormattingConditionGroup,
    ConditionalFormattingConditionLeaf,
    ConditionalFormattingIndicator,
    ConditionalFormattingRule,
    ConditionalFormattingStyle,
    SavedViewSchema,
} from '../types/wire'
import {
    UNARY_FORMATTING_OPERATORS,
    countFormattingPredicates,
    countRuleMatches,
    createDefaultFormattingConditionLeaf,
    createEmptyFormattingRule,
    defaultFormattingValueForOperator,
    formattingOperatorLabelKey,
    isFormattingConditionGroup,
    isFormattingConditionLeaf,
    type FormattingEvalContext,
} from '../utils/conditionalFormatting'
import {
    BADGE_TONE_CLASSES,
    FORMATTING_PALETTE_BADGE_CLASSES,
    resolveFormattingBadgeClasses,
    resolveFormattingDotClasses,
    resolveFormattingSurfaceClasses,
} from '../utils/styles'

const TableAiFormattingPrompt = defineAsyncComponent(
    () => import('@tabula/components/TableAiFormattingPrompt.vue'),
)

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    initialTargetColumn?: string | null | undefined
    initialShowAiPrompt?: boolean | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const plugin = useTabulaContext()

const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const copyIcon = computed(() => resolveIcon('copy', plugin.icons))
const gripIcon = computed(() => resolveIcon('grip', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const chevronRightIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const drawerRef = useTemplateRef<HTMLElement>('drawerEl')
const aiToggleRef = useTemplateRef<HTMLButtonElement>('aiToggleEl')
const aiFormattingPromptId = useId()
let hadDraftOnOpen = false

const draftRules = shallowRef<ConditionalFormattingRule[]>([])
const expandedRuleId = shallowRef<string | null>(null)
const draggedRuleId = shallowRef<string | null>(null)
const dragOverRuleId = shallowRef<string | null>(null)
const localValidationError = shallowRef<string | null>(null)
const reorderAnnouncement = shallowRef('')
const showAiFormattingPrompt = shallowRef(false)

const SEMANTIC_TONES: readonly SemanticTone[] = [
    'success',
    'info',
    'warning',
    'danger',
    'neutral',
    'muted',
]

const CURATED_PALETTES: readonly CuratedPaletteToken[] = [
    'emerald',
    'sky',
    'amber',
    'rose',
    'indigo',
    'violet',
    'teal',
    'slate',
]

const EMPHASIS_OPTIONS: readonly { value: FormattingEmphasis; key: string }[] = [
    { value: 'subtle', key: 'formatting.emphasis_subtle' },
    { value: 'tinted', key: 'formatting.emphasis_tinted' },
    { value: 'border_start', key: 'formatting.emphasis_border_start' },
]

const WEIGHT_OPTIONS: readonly { value: FormattingFontWeight; key: string }[] = [
    { value: 'normal', key: 'formatting.weight_normal' },
    { value: 'medium', key: 'formatting.weight_medium' },
    { value: 'semibold', key: 'formatting.weight_semibold' },
    { value: 'bold', key: 'formatting.weight_bold' },
]

const DECORATION_OPTIONS: readonly { value: FormattingTextDecoration; key: string }[] = [
    { value: 'none', key: 'formatting.decoration_none' },
    { value: 'line_through', key: 'formatting.decoration_line_through' },
    { value: 'underline', key: 'formatting.decoration_underline' },
]

const INDICATOR_ICONS: readonly FormattingIndicatorIcon[] = [
    'alertCircle',
    'check',
    'info',
    'clock',
    'sparkles',
    'lock',
    'pin',
    'arrowUp',
    'arrowDown',
]

const DEPTH_INDENT_CLASSES: readonly string[] = [
    '',
    'ms-3 border-s-2 border-tabula-border/80 ps-2.5',
    'ms-6 border-s-2 border-tabula-border/60 ps-2.5',
    'ms-9 border-s-2 border-tabula-border/50 ps-2.5',
]

const schema = computed(() => props.table.schema.value)
const cfConfig = computed<ConditionalFormattingConfigSchema | null>(
    () => schema.value.conditional_formatting ?? null,
)
const activeView = computed<SavedViewSchema | null>(() => {
    const viewId = props.table.activeViewId.value
    if (viewId === null) {
        return null
    }
    return props.table.views.value.find((entry) => entry.id === viewId) ?? null
})
const isReadOnly = computed<boolean>(() => !props.table.canEditFormattingRules.value)
const canFormatRules = computed<boolean>(() => props.table.ai?.canFormatRules.value ?? false)

const readOnlyMessage = computed<string>(() => {
    if (cfConfig.value?.can_manage !== true) {
        return translate(schema.value, plugin.t, 'formatting.readonly_unauthorized')
    }
    if (activeView.value?.is_preset) {
        return translate(schema.value, plugin.t, 'formatting.readonly_preset')
    }
    return translate(schema.value, plugin.t, 'formatting.readonly_locked')
})

const canDuplicateToEdit = computed<boolean>(
    () =>
        isReadOnly.value &&
        activeView.value !== null &&
        schema.value.capabilities.saved_views &&
        cfConfig.value?.can_manage === true,
)

const fieldsByKey = computed<Map<string, FormattingFieldSchema>>(() => {
    const map = new Map<string, FormattingFieldSchema>()
    for (const field of cfConfig.value?.fields ?? []) {
        map.set(field.key, field)
    }
    return map
})

const maxRules = computed<number>(() => cfConfig.value?.max_rules ?? 20)
const maxConditionDepth = computed<number>(() => cfConfig.value?.max_condition_depth ?? 2)
const maxPredicatesPerRule = computed<number>(() => cfConfig.value?.max_predicates_per_rule ?? 10)
const maxInValues = computed<number>(() => cfConfig.value?.max_in_values ?? 50)
const canAddRule = computed<boolean>(
    () =>
        !isReadOnly.value &&
        (cfConfig.value?.fields.length ?? 0) > 0 &&
        draftRules.value.length < maxRules.value,
)

const evalContext = computed<FormattingEvalContext>(() => ({
    nowIso: props.table.queryState.value.now,
    timezone: schema.value.timezone || props.table.queryState.value.timezone || 'UTC',
    fieldsByKey: fieldsByKey.value,
    precedence: cfConfig.value?.precedence ?? 'php_wins',
    mergeStrategy: cfConfig.value?.merge_strategy ?? 'first_match',
}))

const displayedError = computed<string | null>(
    () => localValidationError.value ?? props.table.formattingError.value,
)

useDialogFocusTrap(
    computed(() => props.open),
    drawerRef,
    () => onCancel(),
)

function cloneRuleList(rules: readonly ConditionalFormattingRule[]): ConditionalFormattingRule[] {
    return JSON.parse(JSON.stringify(rules)) as ConditionalFormattingRule[]
}

function normalizePriorities(rules: readonly ConditionalFormattingRule[]): ConditionalFormattingRule[] {
    return rules.map((rule, index) => ({
        ...rule,
        priority: index,
        target_column: rule.scope === 'row' ? null : rule.target_column,
    }))
}

function syncDraftToTable(nextRules: ConditionalFormattingRule[]): void {
    const normalized = normalizePriorities(nextRules)
    draftRules.value = normalized
    localValidationError.value = null
    if (!isReadOnly.value) {
        props.table.setDraftFormattingRules(normalized)
    }
}

function restoreOrClearDraftRules(): void {
    if (
        props.table.ai?.formattingStatus.value === 'preview' &&
        props.table.ai.formattingProposal.value?.transient !== true
    ) {
        props.table.setDraftFormattingRules(props.table.ai.formattingPreviewRules.value)
        return
    }
    props.table.setDraftFormattingRules(null)
}

function initializeSession(): void {
    void props.table.preloadFormattingEvaluator()
    localValidationError.value = null
    hadDraftOnOpen = props.table.draftFormattingRules.value !== null
    const base = normalizePriorities(
        cloneRuleList(
            props.table.draftFormattingRules.value ?? props.table.formattingRules.value,
        ),
    )

    const targetCol = props.initialTargetColumn ?? null
    if (
        !isReadOnly.value &&
        targetCol !== null &&
        targetCol !== '' &&
        cfConfig.value !== null &&
        cfConfig.value.allow_cell_scope !== false &&
        fieldsByKey.value.has(targetCol) &&
        base.length < maxRules.value
    ) {
        const newRule = createEmptyFormattingRule({
            config: cfConfig.value,
            targetColumn: targetCol,
            priority: base.length,
        })
        const next = normalizePriorities([...base, newRule])
        draftRules.value = next
        expandedRuleId.value = newRule.id
        props.table.setDraftFormattingRules(next)
        return
    }

    draftRules.value = base
    expandedRuleId.value = base[0]?.id ?? null
    if (!isReadOnly.value) {
        props.table.setDraftFormattingRules(base)
    }
}

watch(
    () => [props.open, props.initialTargetColumn] as const,
    ([isOpen]) => {
        props.table.registerActiveOverlay('formatting-modal', isOpen)
        if (isOpen) {
            showAiFormattingPrompt.value = Boolean(props.initialShowAiPrompt && canFormatRules.value)
            initializeSession()
        } else {
            showAiFormattingPrompt.value = false
            restoreOrClearDraftRules()
        }
    },
    { immediate: true },
)

watch(
    () => props.table.ai?.formattingProposal.value?.proposal_id ?? null,
    (proposalId, previousId) => {
        if (!props.open || !proposalId || proposalId === previousId) {
            return
        }
        const proposal = props.table.ai?.formattingProposal.value
        const mergeMode = proposal?.merge_mode ?? 'merge'
        const base = mergeMode === 'replace' ? [] : draftRules.value
        const existingIds = new Set(base.map((rule) => rule.id))
        const excludedIds = props.table.ai?.excludedFormattingRuleIds.value ?? new Set<string>()
        const proposed = cloneRuleList(
            (proposal?.proposed_rules ?? []).filter(
                (rule) => !excludedIds.has(rule.id) && !existingIds.has(rule.id),
            ),
        )
        syncDraftToTable(normalizePriorities([...base, ...proposed]))
        if (expandedRuleId.value === null && proposed[0]) {
            expandedRuleId.value = proposed[0].id
        }
    },
    { flush: 'post' },
)

function onCloseAiFormattingPrompt(): void {
    showAiFormattingPrompt.value = false
    void nextTick(() => aiToggleRef.value?.focus())
}

onScopeDispose(() => {
    props.table.registerActiveOverlay('formatting-modal', false)
    restoreOrClearDraftRules()
})

function onCancel(): void {
    localValidationError.value = null
    const activeFormattingProposal = props.table.ai?.formattingProposal.value
    if (
        activeFormattingProposal !== null &&
        activeFormattingProposal !== undefined &&
        activeFormattingProposal.transient !== true
    ) {
        props.table.ai.discardAiFormattingProposal()
    } else {
        restoreOrClearDraftRules()
    }
    emit('close')
}

async function onDuplicateToEdit(): Promise<void> {
    const currentView = activeView.value
    if (!currentView || !canDuplicateToEdit.value) {
        return
    }
    const duplicated = await props.table.duplicateView(currentView.id)
    if (duplicated !== null) {
        const next = normalizePriorities(
            cloneRuleList(duplicated.state.formatting_rules ?? props.table.formattingRules.value),
        )
        draftRules.value = next
        expandedRuleId.value = next[0]?.id ?? null
        localValidationError.value = null
        props.table.setDraftFormattingRules(next)
    }
}

function hasVisualEffect(style: ConditionalFormattingStyle): boolean {
    if (style.tone || style.palette || style.font_weight) {
        return true
    }
    if (style.text_decoration && style.text_decoration !== 'none') {
        return true
    }
    if (style.indicator) {
        return true
    }
    return false
}

async function onSave(): Promise<void> {
    if (isReadOnly.value || props.table.isSavingFormatting.value) {
        return
    }
    const normalized = normalizePriorities(draftRules.value)
    for (const rule of normalized) {
        if (rule.name.trim() === '') {
            localValidationError.value = `${translate(schema.value, plugin.t, 'formatting.rule_name')}: required`
            expandedRuleId.value = rule.id
            return
        }
        if (rule.scope === 'cell' && (!rule.target_column || !fieldsByKey.value.has(rule.target_column))) {
            localValidationError.value = `${translate(schema.value, plugin.t, 'formatting.target_column')}: required`
            expandedRuleId.value = rule.id
            return
        }
        if (countFormattingPredicates(rule.condition) === 0) {
            localValidationError.value = `${rule.name}: at least one condition is required.`
            expandedRuleId.value = rule.id
            return
        }
        if (!hasVisualEffect(rule.style)) {
            localValidationError.value = translate(
                schema.value,
                plugin.t,
                'formatting.style_required_error',
            )
            expandedRuleId.value = rule.id
            return
        }
        if (rule.style.indicator?.type === 'badge' && !(rule.style.indicator.label ?? '').trim()) {
            localValidationError.value = `${translate(schema.value, plugin.t, 'formatting.indicator_badge_label')}: required`
            expandedRuleId.value = rule.id
            return
        }
    }

    localValidationError.value = null
    try {
        const ok = await props.table.saveFormattingRules(normalized)
        if (ok) {
            if (props.table.ai?.formattingStatus.value === 'preview') {
                props.table.ai.resetFormattingState()
            } else if (hadDraftOnOpen && props.table.ephemeralFormattingRules.value.length > 0) {
                props.table.clearEphemeralFormattingRules()
            }
            emit('close')
        }
    } catch {
        // Error message is already stored in props.table.formattingError for inline display.
    }
}

function addRule(): void {
    if (!canAddRule.value) {
        return
    }
    const nextRule = createEmptyFormattingRule({
        config: cfConfig.value,
        priority: draftRules.value.length,
    })
    expandedRuleId.value = nextRule.id
    syncDraftToTable([...draftRules.value, nextRule])
}

function duplicateRule(rule: ConditionalFormattingRule): void {
    if (!canAddRule.value) {
        return
    }
    const cloned = createEmptyFormattingRule({
        config: cfConfig.value,
        priority: draftRules.value.length,
    })
    const copy: ConditionalFormattingRule = {
        ...JSON.parse(JSON.stringify(rule)) as ConditionalFormattingRule,
        id: cloned.id,
        name: `${rule.name} (Copy)`.slice(0, 80),
    }
    const idx = draftRules.value.findIndex((r) => r.id === rule.id)
    const next = [...draftRules.value]
    next.splice(idx >= 0 ? idx + 1 : next.length, 0, copy)
    expandedRuleId.value = copy.id
    syncDraftToTable(next)
}

function deleteRule(ruleId: string): void {
    if (isReadOnly.value) {
        return
    }
    const next = draftRules.value.filter((r) => r.id !== ruleId)
    if (expandedRuleId.value === ruleId) {
        expandedRuleId.value = next[0]?.id ?? null
    }
    syncDraftToTable(next)
}

function toggleRuleEnabled(ruleId: string): void {
    if (isReadOnly.value) {
        return
    }
    syncDraftToTable(
        draftRules.value.map((r) => (r.id === ruleId ? { ...r, enabled: !r.enabled } : r)),
    )
}

function moveRuleByIndex(fromIdx: number, toIdx: number): void {
    if (
        isReadOnly.value ||
        fromIdx < 0 ||
        toIdx < 0 ||
        fromIdx >= draftRules.value.length ||
        toIdx >= draftRules.value.length ||
        fromIdx === toIdx
    ) {
        return
    }
    const next = [...draftRules.value]
    const [moved] = next.splice(fromIdx, 1)
    if (!moved) {
        return
    }
    next.splice(toIdx, 0, moved)
    syncDraftToTable(next)
    reorderAnnouncement.value = translate(
        schema.value,
        plugin.t,
        'accessibility.moved_to_position',
        { position: toIdx + 1 },
    )
}

function moveRuleDirection(ruleId: string, direction: 'up' | 'down'): void {
    const idx = draftRules.value.findIndex((r) => r.id === ruleId)
    if (idx < 0) {
        return
    }
    moveRuleByIndex(idx, direction === 'up' ? idx - 1 : idx + 1)
}

function onDragStartRule(ruleId: string, event: DragEvent): void {
    if (isReadOnly.value) {
        event.preventDefault()
        return
    }
    const target = event.target
    if (
        target instanceof Element &&
        target.closest('input, select, textarea, button') !== null
    ) {
        event.preventDefault()
        return
    }
    draggedRuleId.value = ruleId
    dragOverRuleId.value = null
    if (event.dataTransfer) {
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData('text/x-tabula-formatting-rule', ruleId)
        event.dataTransfer.setData('text/plain', ruleId)
    }
}

function onDragOverRule(targetRuleId: string, event: DragEvent): void {
    if (isReadOnly.value) {
        return
    }
    const sourceId =
        draggedRuleId.value ??
        event.dataTransfer?.getData('text/x-tabula-formatting-rule') ??
        event.dataTransfer?.getData('text/plain') ??
        ''
    if (!sourceId || sourceId === targetRuleId) {
        return
    }
    event.preventDefault()
    if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move'
    }
    dragOverRuleId.value = targetRuleId
}

function onDropOnRule(targetRuleId: string, event: DragEvent): void {
    if (isReadOnly.value) {
        return
    }
    event.preventDefault()
    const sourceId =
        draggedRuleId.value ??
        event.dataTransfer?.getData('text/x-tabula-formatting-rule') ??
        event.dataTransfer?.getData('text/plain') ??
        ''
    draggedRuleId.value = null
    dragOverRuleId.value = null
    if (!sourceId || sourceId === targetRuleId) {
        return
    }
    const fromIdx = draftRules.value.findIndex((r) => r.id === sourceId)
    const toIdx = draftRules.value.findIndex((r) => r.id === targetRuleId)
    moveRuleByIndex(fromIdx, toIdx)
}

function onDragEndRule(): void {
    draggedRuleId.value = null
    dragOverRuleId.value = null
}

function updateRule(
    ruleId: string,
    updater: (rule: ConditionalFormattingRule) => ConditionalFormattingRule,
): void {
    if (isReadOnly.value) {
        return
    }
    syncDraftToTable(draftRules.value.map((r) => (r.id === ruleId ? updater(r) : r)))
}

function getRuleMatchCount(rule: ConditionalFormattingRule): number {
    return countRuleMatches(props.table.rows.value, rule, evalContext.value)
}

function formatRuleScopeLabel(rule: ConditionalFormattingRule): string {
    if (rule.scope === 'row') {
        return translate(schema.value, plugin.t, 'formatting.scope_row')
    }
    const colLabel =
        (rule.target_column ? fieldsByKey.value.get(rule.target_column)?.label : undefined) ??
        rule.target_column ??
        ''
    return `${translate(schema.value, plugin.t, 'formatting.scope_cell')}: ${colLabel}`
}

// Flattened condition tree model so recursive groups render without an extra SFC file
type FlattenedConditionNode =
    | {
          key: string
          kind: 'group-header'
          path: readonly number[]
          depth: number
          group: ConditionalFormattingConditionGroup
      }
    | {
          key: string
          kind: 'leaf'
          path: readonly number[]
          depth: number
          leaf: ConditionalFormattingConditionLeaf
      }

function flattenConditionTree(
    group: ConditionalFormattingConditionGroup,
    path: readonly number[] = [],
    depth = 0,
): FlattenedConditionNode[] {
    const list: FlattenedConditionNode[] = [
        {
            key: `grp:${path.join('.') || 'root'}`,
            kind: 'group-header',
            path,
            depth,
            group,
        },
    ]
    group.rules.forEach((entry, index) => {
        const nextPath = [...path, index]
        if (isFormattingConditionGroup(entry)) {
            list.push(...flattenConditionTree(entry, nextPath, depth + 1))
        } else if (isFormattingConditionLeaf(entry)) {
            list.push({
                key: `leaf:${nextPath.join('.')}`,
                kind: 'leaf',
                path: nextPath,
                depth,
                leaf: entry,
            })
        }
    })
    return list
}

function updateGroupAtPath(
    group: ConditionalFormattingConditionGroup,
    path: readonly number[],
    updater: (target: ConditionalFormattingConditionGroup) => ConditionalFormattingConditionGroup,
): ConditionalFormattingConditionGroup {
    if (path.length === 0) {
        return updater(group)
    }
    const [head, ...tail] = path
    return {
        ...group,
        rules: group.rules.map((entry, idx) => {
            if (idx !== head || !isFormattingConditionGroup(entry)) {
                return entry
            }
            return updateGroupAtPath(entry, tail, updater)
        }),
    }
}

function updateLeafAtPath(
    group: ConditionalFormattingConditionGroup,
    path: readonly number[],
    updater: (target: ConditionalFormattingConditionLeaf) => ConditionalFormattingConditionLeaf,
): ConditionalFormattingConditionGroup {
    if (path.length === 1) {
        const targetIdx = path[0]!
        return {
            ...group,
            rules: group.rules.map((entry, idx) =>
                idx === targetIdx && isFormattingConditionLeaf(entry) ? updater(entry) : entry,
            ),
        }
    }
    const [head, ...tail] = path
    return {
        ...group,
        rules: group.rules.map((entry, idx) =>
            idx === head && isFormattingConditionGroup(entry)
                ? updateLeafAtPath(entry, tail, updater)
                : entry,
        ),
    }
}

function removeNodeAtPath(
    group: ConditionalFormattingConditionGroup,
    path: readonly number[],
): ConditionalFormattingConditionGroup {
    if (path.length === 0) {
        return group
    }
    if (path.length === 1) {
        const removeIdx = path[0]!
        return {
            ...group,
            rules: group.rules.filter((_, idx) => idx !== removeIdx),
        }
    }
    const [head, ...tail] = path
    const nextRules: Array<ConditionalFormattingConditionLeaf | ConditionalFormattingConditionGroup> = []
    group.rules.forEach((entry, idx) => {
        if (idx !== head) {
            nextRules.push(entry)
            return
        }
        if (isFormattingConditionGroup(entry)) {
            const updatedChild = removeNodeAtPath(entry, tail)
            if (updatedChild.rules.length > 0) {
                nextRules.push(updatedChild)
            }
        }
    })
    return {
        ...group,
        rules: nextRules,
    }
}

function addConditionLeaf(rule: ConditionalFormattingRule, groupPath: readonly number[]): void {
    const firstField = cfConfig.value?.fields[0]
    if (!firstField || countFormattingPredicates(rule.condition) >= maxPredicatesPerRule.value) {
        return
    }
    const leaf = createDefaultFormattingConditionLeaf(firstField)
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateGroupAtPath(r.condition, groupPath, (g) => ({
            ...g,
            rules: [...g.rules, leaf],
        })),
    }))
}

function addConditionGroup(
    rule: ConditionalFormattingRule,
    groupPath: readonly number[],
    depth: number,
): void {
    const firstField = cfConfig.value?.fields[0]
    if (
        !firstField ||
        depth >= maxConditionDepth.value ||
        countFormattingPredicates(rule.condition) >= maxPredicatesPerRule.value
    ) {
        return
    }
    const childGroup: ConditionalFormattingConditionGroup = {
        combinator: 'and',
        rules: [createDefaultFormattingConditionLeaf(firstField)],
    }
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateGroupAtPath(r.condition, groupPath, (g) => ({
            ...g,
            rules: [...g.rules, childGroup],
        })),
    }))
}

function setGroupCombinator(
    rule: ConditionalFormattingRule,
    groupPath: readonly number[],
    combinator: 'and' | 'or',
): void {
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateGroupAtPath(r.condition, groupPath, (g) => ({
            ...g,
            combinator,
        })),
    }))
}

function deleteConditionNode(rule: ConditionalFormattingRule, path: readonly number[]): void {
    updateRule(rule.id, (r) => ({
        ...r,
        condition: removeNodeAtPath(r.condition, path),
    }))
}

function resolveField(key: string): FormattingFieldSchema | undefined {
    return fieldsByKey.value.get(key) ?? cfConfig.value?.fields[0]
}

function compatibleCompareFields(field: FormattingFieldSchema | undefined): FormattingFieldSchema[] {
    if (!field || !cfConfig.value) {
        return []
    }
    return cfConfig.value.fields.filter((candidate) => {
        if (field.type === 'number') {
            return candidate.type === 'number'
        }
        if (field.type === 'date') {
            return candidate.type === 'date'
        }
        if (field.type === 'boolean') {
            return candidate.type === 'boolean'
        }
        return candidate.type === 'text' || candidate.type === 'enum'
    })
}

function canToggleCompareMode(field: FormattingFieldSchema | undefined): boolean {
    return Boolean(
        cfConfig.value?.allow_column_comparison &&
            field &&
            field.column_compare_operators.length > 0 &&
            compatibleCompareFields(field).length > 0,
    )
}

function getLeafOperators(leaf: ConditionalFormattingConditionLeaf): FormattingOperator[] {
    const field = resolveField(leaf.field)
    if (!field) {
        return ['equals']
    }
    if (leaf.value_type === 'column') {
        return field.column_compare_operators.length > 0
            ? field.column_compare_operators
            : ['equals']
    }
    return field.operators.length > 0 ? field.operators : ['equals']
}

function updateLeafField(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    nextFieldKey: string,
): void {
    const nextField = resolveField(nextFieldKey)
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateLeafAtPath(r.condition, path, (leaf) => {
            const isCompare =
                leaf.value_type === 'column' && canToggleCompareMode(nextField)
            const ops = isCompare
                ? (nextField?.column_compare_operators ?? ['equals'])
                : (nextField?.operators ?? ['equals'])
            const nextOp = ops[0] ?? 'equals'
            if (isCompare) {
                const compatibles = compatibleCompareFields(nextField)
                const fallbackCompare =
                    compatibles.find((c) => c.key !== nextFieldKey)?.key ??
                    compatibles[0]?.key ??
                    null
                return {
                    field: nextFieldKey,
                    operator: nextOp,
                    value_type: 'column',
                    compare_column: fallbackCompare,
                }
            }
            return {
                field: nextFieldKey,
                operator: nextOp,
                value_type: 'literal',
                value: defaultFormattingValueForOperator(nextField, nextOp),
            }
        }),
    }))
}

function updateLeafOperator(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    nextOp: FormattingOperator,
): void {
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateLeafAtPath(r.condition, path, (leaf) => {
            if (leaf.value_type === 'column') {
                return {
                    ...leaf,
                    operator: nextOp,
                }
            }
            const field = resolveField(leaf.field)
            const keepScalar =
                !UNARY_FORMATTING_OPERATORS.has(nextOp) &&
                !UNARY_FORMATTING_OPERATORS.has(leaf.operator) &&
                nextOp !== 'between' &&
                leaf.operator !== 'between' &&
                nextOp !== 'in' &&
                nextOp !== 'not_in' &&
                leaf.operator !== 'in' &&
                leaf.operator !== 'not_in' &&
                nextOp !== 'within_days' &&
                nextOp !== 'in_last_days' &&
                nextOp !== 'in_next_days' &&
                leaf.operator !== 'within_days' &&
                leaf.operator !== 'in_last_days' &&
                leaf.operator !== 'in_next_days'

            return {
                field: leaf.field,
                operator: nextOp,
                value_type: 'literal',
                value: keepScalar
                    ? leaf.value
                    : defaultFormattingValueForOperator(field, nextOp),
            }
        }),
    }))
}

function setLeafValueSource(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    source: 'literal' | 'column',
): void {
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateLeafAtPath(r.condition, path, (leaf) => {
            const field = resolveField(leaf.field)
            if (source === 'column') {
                const ops = field?.column_compare_operators ?? []
                const nextOp = ops.includes(leaf.operator) ? leaf.operator : (ops[0] ?? 'equals')
                const compatibles = compatibleCompareFields(field)
                const compareCol =
                    compatibles.find((c) => c.key !== leaf.field)?.key ??
                    compatibles[0]?.key ??
                    null
                return {
                    field: leaf.field,
                    operator: nextOp,
                    value_type: 'column',
                    compare_column: compareCol,
                }
            }
            const ops = field?.operators ?? ['equals']
            const nextOp = ops.includes(leaf.operator) ? leaf.operator : (ops[0] ?? 'equals')
            return {
                field: leaf.field,
                operator: nextOp,
                value_type: 'literal',
                value: defaultFormattingValueForOperator(field, nextOp),
            }
        }),
    }))
}

function updateLeafCompareColumn(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    compareCol: string,
): void {
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateLeafAtPath(r.condition, path, (leaf) => ({
            ...leaf,
            value_type: 'column',
            compare_column: compareCol,
        })),
    }))
}

function updateLeafValue(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    value: ConditionalFormattingConditionLeaf['value'],
): void {
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateLeafAtPath(r.condition, path, (leaf) => ({
            ...leaf,
            value,
        })),
    }))
}

function getBetweenPair(val: ConditionalFormattingConditionLeaf['value']): [string, string] {
    if (Array.isArray(val)) {
        return [
            val[0] !== undefined && val[0] !== null ? String(val[0]) : '',
            val[1] !== undefined && val[1] !== null ? String(val[1]) : '',
        ]
    }
    return ['', '']
}

function updateBetweenSide(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    side: 0 | 1,
    raw: string,
    isNumberField: boolean,
): void {
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateLeafAtPath(r.condition, path, (leaf) => {
            const pair = getBetweenPair(leaf.value)
            pair[side] = raw
            if (isNumberField) {
                const a = pair[0] !== '' && Number.isFinite(Number(pair[0])) ? Number(pair[0]) : ''
                const b = pair[1] !== '' && Number.isFinite(Number(pair[1])) ? Number(pair[1]) : ''
                return { ...leaf, value: [a, b] }
            }
            return { ...leaf, value: [pair[0], pair[1]] }
        }),
    }))
}

function getMultiValues(val: ConditionalFormattingConditionLeaf['value']): string[] {
    if (Array.isArray(val)) {
        return val.map((item) => String(item))
    }
    return []
}

function toggleMultiValue(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    optionVal: string,
): void {
    updateRule(rule.id, (r) => ({
        ...r,
        condition: updateLeafAtPath(r.condition, path, (leaf) => {
            const current = getMultiValues(leaf.value)
            const next = current.includes(optionVal)
                ? current.filter((v) => v !== optionVal)
                : current.length < maxInValues.value
                  ? [...current, optionVal]
                  : current
            return { ...leaf, value: next }
        }),
    }))
}

function onCommaMultiInput(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    raw: string,
): void {
    const parts = raw
        .split(',')
        .map((s) => s.trim())
        .filter((s) => s !== '')
        .slice(0, maxInValues.value)
    updateLeafValue(rule, path, parts)
}

function getScalarString(val: ConditionalFormattingConditionLeaf['value']): string {
    if (val === null || val === undefined || Array.isArray(val)) {
        return ''
    }
    return String(val)
}

function onNumberScalarInput(
    rule: ConditionalFormattingRule,
    path: readonly number[],
    raw: string,
): void {
    if (raw === '') {
        updateLeafValue(rule, path, '')
        return
    }
    const parsed = Number(raw)
    updateLeafValue(rule, path, Number.isFinite(parsed) ? parsed : raw)
}

function updateRuleStyle(
    rule: ConditionalFormattingRule,
    patch: Partial<ConditionalFormattingStyle>,
): void {
    updateRule(rule.id, (r) => ({
        ...r,
        style: {
            ...r.style,
            ...patch,
        },
    }))
}

function setRuleIndicatorType(
    rule: ConditionalFormattingRule,
    type: 'none' | 'dot' | 'icon' | 'badge',
): void {
    if (type === 'none') {
        updateRuleStyle(rule, { indicator: null })
        return
    }
    if (type === 'dot') {
        updateRuleStyle(rule, { indicator: { type: 'dot', icon: null, label: null } })
        return
    }
    if (type === 'icon') {
        updateRuleStyle(rule, {
            indicator: {
                type: 'icon',
                icon: rule.style.indicator?.icon ?? 'alertCircle',
                label: null,
            },
        })
        return
    }
    updateRuleStyle(rule, {
        indicator: {
            type: 'badge',
            icon: null,
            label: rule.style.indicator?.label ?? 'Flag',
        },
    })
}

function updateIndicator(
    rule: ConditionalFormattingRule,
    patch: Partial<ConditionalFormattingIndicator>,
): void {
    if (!rule.style.indicator) {
        return
    }
    updateRuleStyle(rule, {
        indicator: {
            ...rule.style.indicator,
            ...patch,
        },
    })
}

function getRulePreviewSurfaceClass(rule: ConditionalFormattingRule): string {
    const surface = resolveFormattingSurfaceClasses(rule.style, rule.scope)
    return surface || 'bg-tabula-surface-subtle text-tabula-text'
}

function getDepthIndentClass(depth: number): string {
    return DEPTH_INDENT_CLASSES[Math.min(depth, DEPTH_INDENT_CLASSES.length - 1)] ?? ''
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-formatting-modal
        :data-tabula-formatting-readonly="isReadOnly ? 'true' : undefined"
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/25"
        @click.self="onCancel"
        @keydown.escape.prevent.stop="onCancel"
    >
        <div
            ref="drawerEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-formatting-modal-title"
            class="flex h-full w-full max-w-xl flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-2xl"
            :class="props.ui?.modal"
        >
            <div class="flex items-start justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="min-w-0">
                    <h3 id="tabula-formatting-modal-title" class="flex items-center gap-2 text-base font-semibold">
                        <component :is="sparklesIcon" class="h-4 w-4 shrink-0 text-tabula-accent" />
                        <span>{{ translate(schema, plugin.t, 'formatting.title') }}</span>
                    </h3>
                    <p class="mt-0.5 text-xs text-tabula-muted">
                        {{ translate(schema, plugin.t, 'formatting.subtitle') }}
                    </p>
                </div>

                <div class="flex shrink-0 items-center gap-1.5">
                    <button
                        v-if="canFormatRules"
                        ref="aiToggleEl"
                        type="button"
                        data-tabula-formatting-ai-toggle
                        :aria-expanded="showAiFormattingPrompt"
                        :aria-controls="aiFormattingPromptId"
                        class="inline-flex min-h-8 items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        :class="
                            showAiFormattingPrompt
                                ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                : 'border-tabula-border bg-tabula-surface text-tabula-text'
                        "
                        @click="showAiFormattingPrompt = !showAiFormattingPrompt"
                    >
                        <component :is="sparklesIcon" aria-hidden="true" class="h-3.5 w-3.5 text-tabula-accent" />
                        <span>{{ translate(schema, plugin.t, 'ai.formatting.open_builder_prompt') }}</span>
                    </button>

                    <button
                        type="button"
                        data-tabula-formatting-close
                        :aria-label="translate(schema, plugin.t, 'accessibility.close_modal')"
                        class="inline-flex min-h-8 min-w-8 shrink-0 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onCancel"
                    >
                        <component :is="closeIcon" class="h-4 w-4" />
                    </button>
                </div>
            </div>

            <TableAiFormattingPrompt
                v-if="showAiFormattingPrompt && canFormatRules"
                :id="aiFormattingPromptId"
                :table="table"
                :open="open"
                :show-proposal="false"
                :ui="ui"
                @close="onCloseAiFormattingPrompt"
            />

            <div
                v-if="isReadOnly"
                class="flex flex-wrap items-center justify-between gap-2 border-b border-tabula-border bg-amber-50/70 px-5 py-2.5 text-xs text-amber-950 dark:bg-amber-950/40 dark:text-amber-100"
            >
                <div class="flex min-w-0 flex-1 items-start gap-2">
                    <component :is="lockIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                    <span>{{ readOnlyMessage }}</span>
                </div>
                <button
                    v-if="canDuplicateToEdit"
                    type="button"
                    data-tabula-formatting-duplicate-view
                    class="inline-flex min-h-8 shrink-0 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text shadow-2xs hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onDuplicateToEdit"
                >
                    <component :is="copyIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                    <span>{{ translate(schema, plugin.t, 'formatting.duplicate_to_edit') }}</span>
                </button>
            </div>

            <p class="sr-only" aria-live="polite">
                {{ reorderAnnouncement }}
            </p>

            <div class="flex-1 space-y-3 overflow-y-auto p-5">
                <div
                    v-if="displayedError"
                    role="alert"
                    data-tabula-formatting-error
                    class="rounded-md border border-rose-300 bg-rose-50 px-3 py-2 text-xs text-rose-900 dark:border-rose-700 dark:bg-rose-950/50 dark:text-rose-200"
                >
                    {{ displayedError }}
                </div>

                <div
                    v-if="draftRules.length === 0"
                    class="rounded-tabula border border-dashed border-tabula-border bg-tabula-surface-subtle/40 px-5 py-8 text-center"
                >
                    <p class="text-sm font-medium text-tabula-text">
                        {{ translate(schema, plugin.t, 'formatting.empty_heading') }}
                    </p>
                    <p class="mt-1 text-xs text-tabula-muted">
                        {{ translate(schema, plugin.t, 'formatting.empty_description') }}
                    </p>
                    <button
                        v-if="!isReadOnly"
                        type="button"
                        data-tabula-formatting-add-rule
                        :disabled="!canAddRule"
                        class="mt-4 inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-45"
                        @click="addRule"
                    >
                        <component :is="plusIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(schema, plugin.t, 'formatting.add_rule') }}</span>
                    </button>
                </div>

                <div v-else role="list" class="space-y-3">
                    <div
                        v-for="(rule, ruleIndex) in draftRules"
                        :key="rule.id"
                        role="listitem"
                        :data-tabula-formatting-rule="rule.id"
                        class="rounded-tabula border bg-tabula-surface transition-colors"
                        :class="[
                            dragOverRuleId === rule.id
                                ? 'border-tabula-accent ring-1 ring-tabula-accent/50'
                                : 'border-tabula-border',
                        ]"
                        @dragstart="onDragStartRule(rule.id, $event)"
                        @dragover="onDragOverRule(rule.id, $event)"
                        @drop="onDropOnRule(rule.id, $event)"
                        @dragend="onDragEndRule"
                    >
                        <div class="flex flex-wrap items-center gap-2 p-3">
                            <span
                                v-if="!isReadOnly"
                                :data-tabula-formatting-drag-handle="rule.id"
                                draggable="true"
                                :title="translate(schema, plugin.t, 'formatting.drag_reorder')"
                                :aria-label="translate(schema, plugin.t, 'formatting.drag_reorder')"
                                class="inline-flex min-h-7 min-w-6 shrink-0 cursor-grab items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text active:cursor-grabbing"
                            >
                                <component :is="gripIcon" class="h-3.5 w-3.5" />
                            </span>

                            <div v-if="!isReadOnly" class="inline-flex shrink-0 items-center gap-0.5">
                                <button
                                    type="button"
                                    :data-tabula-formatting-move-up="rule.id"
                                    :disabled="ruleIndex === 0"
                                    :aria-label="translate(schema, plugin.t, 'formatting.move_up')"
                                    class="inline-flex min-h-7 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40"
                                    @click="moveRuleDirection(rule.id, 'up')"
                                >
                                    <component :is="arrowUpIcon" class="h-3 w-3" />
                                </button>
                                <button
                                    type="button"
                                    :data-tabula-formatting-move-down="rule.id"
                                    :disabled="ruleIndex === draftRules.length - 1"
                                    :aria-label="translate(schema, plugin.t, 'formatting.move_down')"
                                    class="inline-flex min-h-7 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40"
                                    @click="moveRuleDirection(rule.id, 'down')"
                                >
                                    <component :is="arrowDownIcon" class="h-3 w-3" />
                                </button>
                            </div>

                            <button
                                type="button"
                                role="switch"
                                :aria-checked="rule.enabled"
                                :data-tabula-formatting-toggle="rule.id"
                                :disabled="isReadOnly"
                                :aria-label="`${translate(schema, plugin.t, 'formatting.toggle_rule')}: ${rule.name}`"
                                class="relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                                :class="rule.enabled ? 'bg-tabula-accent' : 'bg-slate-300 dark:bg-slate-700'"
                                @click="toggleRuleEnabled(rule.id)"
                            >
                                <span
                                    class="inline-block h-3.5 w-3.5 transform rounded-full bg-white shadow transition-transform"
                                    :class="rule.enabled ? 'translate-x-4 rtl:-translate-x-4' : 'translate-x-1 rtl:-translate-x-1'"
                                />
                            </button>

                            <button
                                type="button"
                                class="flex min-w-0 flex-1 items-center gap-2 text-start focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="expandedRuleId = expandedRuleId === rule.id ? null : rule.id"
                            >
                                <span
                                    class="inline-flex shrink-0 items-center gap-1 rounded px-2 py-0.5 text-[11px]"
                                    :class="getRulePreviewSurfaceClass(rule)"
                                >
                                    <span
                                        v-if="rule.style.indicator?.type === 'dot'"
                                        class="h-2 w-2 rounded-full"
                                        :class="resolveFormattingDotClasses(rule.style)"
                                    />
                                    <component
                                        :is="resolveIcon(rule.style.indicator.icon ?? 'alertCircle', plugin.icons)"
                                        v-else-if="rule.style.indicator?.type === 'icon'"
                                        class="h-3 w-3 shrink-0"
                                    />
                                    <span>Aa</span>
                                </span>
                                <span class="truncate text-xs font-semibold text-tabula-text">
                                    {{ rule.name }}
                                </span>
                            </button>

                            <span class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[11px] font-medium text-tabula-muted">
                                {{ formatRuleScopeLabel(rule) }}
                            </span>

                            <span
                                :data-tabula-formatting-match-count="getRuleMatchCount(rule)"
                                class="rounded-full border border-tabula-border bg-tabula-surface-subtle/60 px-2 py-0.5 text-[11px] font-medium text-tabula-text"
                            >
                                {{
                                    translate(schema, plugin.t, 'formatting.matches_count', {
                                        matched: getRuleMatchCount(rule),
                                        total: props.table.rows.value.length,
                                    })
                                }}
                            </span>

                            <div class="flex shrink-0 items-center gap-1">
                                <button
                                    v-if="!isReadOnly"
                                    type="button"
                                    :disabled="!canAddRule"
                                    :aria-label="translate(schema, plugin.t, 'formatting.duplicate_rule')"
                                    :title="translate(schema, plugin.t, 'formatting.duplicate_rule')"
                                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-40"
                                    @click="duplicateRule(rule)"
                                >
                                    <component :is="copyIcon" class="h-3.5 w-3.5" />
                                </button>
                                <button
                                    v-if="!isReadOnly"
                                    type="button"
                                    :aria-label="translate(schema, plugin.t, 'formatting.delete_rule')"
                                    :title="translate(schema, plugin.t, 'formatting.delete_rule')"
                                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-danger"
                                    @click="deleteRule(rule.id)"
                                >
                                    <component :is="trashIcon" class="h-3.5 w-3.5" />
                                </button>
                                <button
                                    type="button"
                                    :aria-expanded="expandedRuleId === rule.id"
                                    aria-label="Toggle rule details"
                                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text"
                                    @click="expandedRuleId = expandedRuleId === rule.id ? null : rule.id"
                                >
                                    <component
                                        :is="expandedRuleId === rule.id ? chevronDownIcon : chevronRightIcon"
                                        class="h-3.5 w-3.5 rtl:rotate-180"
                                    />
                                </button>
                            </div>
                        </div>

                        <div
                            v-if="expandedRuleId === rule.id"
                            class="space-y-4 border-t border-tabula-border bg-tabula-surface-subtle/20 p-3.5 text-xs"
                        >
                            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <label class="flex flex-col gap-1 sm:col-span-2">
                                    <span class="font-medium text-tabula-muted">
                                        {{ translate(schema, plugin.t, 'formatting.rule_name') }}
                                    </span>
                                    <input
                                        type="text"
                                        maxlength="80"
                                        :disabled="isReadOnly"
                                        :value="rule.name"
                                        :placeholder="translate(schema, plugin.t, 'formatting.rule_name_placeholder')"
                                        class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text disabled:opacity-60"
                                        @input="
                                            updateRule(rule.id, (r) => ({
                                                ...r,
                                                name: ($event.target as HTMLInputElement).value.slice(0, 80),
                                            }))
                                        "
                                    />
                                </label>

                                <div class="flex flex-col gap-1">
                                    <span class="font-medium text-tabula-muted">
                                        {{ translate(schema, plugin.t, 'formatting.scope') }}
                                    </span>
                                    <div
                                        role="group"
                                        :aria-label="translate(schema, plugin.t, 'formatting.scope')"
                                        class="inline-flex rounded-md border border-tabula-border bg-tabula-surface p-0.5"
                                    >
                                        <button
                                            v-if="cfConfig?.allow_cell_scope !== false"
                                            type="button"
                                            :disabled="isReadOnly"
                                            :aria-pressed="rule.scope === 'cell'"
                                            class="flex-1 rounded px-2.5 py-1 text-xs font-medium disabled:cursor-not-allowed"
                                            :class="
                                                rule.scope === 'cell'
                                                    ? 'bg-tabula-accent text-white'
                                                    : 'text-tabula-muted hover:text-tabula-text'
                                            "
                                            @click="
                                                updateRule(rule.id, (r) => ({
                                                    ...r,
                                                    scope: 'cell',
                                                    target_column:
                                                        r.target_column ?? cfConfig?.fields[0]?.key ?? null,
                                                }))
                                            "
                                        >
                                            {{ translate(schema, plugin.t, 'formatting.scope_cell') }}
                                        </button>
                                        <button
                                            v-if="cfConfig?.allow_row_scope !== false"
                                            type="button"
                                            :disabled="isReadOnly"
                                            :aria-pressed="rule.scope === 'row'"
                                            class="flex-1 rounded px-2.5 py-1 text-xs font-medium disabled:cursor-not-allowed"
                                            :class="
                                                rule.scope === 'row'
                                                    ? 'bg-tabula-accent text-white'
                                                    : 'text-tabula-muted hover:text-tabula-text'
                                            "
                                            @click="
                                                updateRule(rule.id, (r) => ({
                                                    ...r,
                                                    scope: 'row',
                                                    target_column: null,
                                                }))
                                            "
                                        >
                                            {{ translate(schema, plugin.t, 'formatting.scope_row') }}
                                        </button>
                                    </div>
                                </div>

                                <label v-if="rule.scope === 'cell'" class="flex flex-col gap-1">
                                    <span class="font-medium text-tabula-muted">
                                        {{ translate(schema, plugin.t, 'formatting.target_column') }}
                                    </span>
                                    <select
                                        :disabled="isReadOnly"
                                        :value="rule.target_column ?? ''"
                                        class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                        @change="
                                            updateRule(rule.id, (r) => ({
                                                ...r,
                                                target_column: ($event.target as HTMLSelectElement).value,
                                            }))
                                        "
                                    >
                                        <option
                                            v-for="field in cfConfig?.fields ?? []"
                                            :key="field.key"
                                            :value="field.key"
                                        >
                                            {{ field.label }}
                                        </option>
                                    </select>
                                </label>
                            </div>

                            <!-- Recursive condition builder -->
                            <div class="space-y-2">
                                <div class="flex items-center justify-between">
                                    <span class="font-medium text-tabula-muted">
                                        {{ translate(schema, plugin.t, 'formatting.conditions') }}
                                    </span>
                                    <span class="text-[11px] text-tabula-muted">
                                        {{ countFormattingPredicates(rule.condition) }} / {{ maxPredicatesPerRule }}
                                    </span>
                                </div>

                                <div class="space-y-2 rounded-md border border-tabula-border bg-tabula-surface p-2.5">
                                    <template
                                        v-for="node in flattenConditionTree(rule.condition)"
                                        :key="node.key"
                                    >
                                        <div
                                            v-if="node.kind === 'group-header'"
                                            :class="getDepthIndentClass(node.depth)"
                                            class="flex flex-wrap items-center justify-between gap-2"
                                        >
                                            <div class="inline-flex items-center gap-1 rounded border border-tabula-border bg-tabula-surface-subtle p-0.5">
                                                <button
                                                    type="button"
                                                    :disabled="isReadOnly"
                                                    :aria-pressed="node.group.combinator === 'and'"
                                                    class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase"
                                                    :class="
                                                        node.group.combinator === 'and'
                                                            ? 'bg-tabula-accent text-white'
                                                            : 'text-tabula-muted hover:text-tabula-text'
                                                    "
                                                    @click="setGroupCombinator(rule, node.path, 'and')"
                                                >
                                                    {{ translate(schema, plugin.t, 'query_builder.and') }}
                                                </button>
                                                <button
                                                    type="button"
                                                    :disabled="isReadOnly"
                                                    :aria-pressed="node.group.combinator === 'or'"
                                                    class="rounded px-2 py-0.5 text-[11px] font-semibold uppercase"
                                                    :class="
                                                        node.group.combinator === 'or'
                                                            ? 'bg-tabula-accent text-white'
                                                            : 'text-tabula-muted hover:text-tabula-text'
                                                    "
                                                    @click="setGroupCombinator(rule, node.path, 'or')"
                                                >
                                                    {{ translate(schema, plugin.t, 'query_builder.or') }}
                                                </button>
                                            </div>

                                            <div v-if="!isReadOnly" class="flex flex-wrap items-center gap-1">
                                                <button
                                                    type="button"
                                                    :disabled="
                                                        countFormattingPredicates(rule.condition) >=
                                                        maxPredicatesPerRule
                                                    "
                                                    class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                                                    @click="addConditionLeaf(rule, node.path)"
                                                >
                                                    <component :is="plusIcon" class="h-3 w-3" />
                                                    <span>{{ translate(schema, plugin.t, 'query_builder.add_rule') }}</span>
                                                </button>
                                                <button
                                                    v-if="node.depth < maxConditionDepth"
                                                    type="button"
                                                    :disabled="
                                                        countFormattingPredicates(rule.condition) >=
                                                        maxPredicatesPerRule
                                                    "
                                                    class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                                                    @click="addConditionGroup(rule, node.path, node.depth)"
                                                >
                                                    <component :is="plusIcon" class="h-3 w-3" />
                                                    <span>{{ translate(schema, plugin.t, 'query_builder.add_group') }}</span>
                                                </button>
                                                <button
                                                    v-if="node.path.length > 0"
                                                    type="button"
                                                    :aria-label="translate(schema, plugin.t, 'query_builder.remove')"
                                                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:text-tabula-danger"
                                                    @click="deleteConditionNode(rule, node.path)"
                                                >
                                                    <component :is="trashIcon" class="h-3 w-3" />
                                                </button>
                                            </div>
                                        </div>

                                        <div
                                            v-else-if="node.kind === 'leaf'"
                                            :class="getDepthIndentClass(node.depth)"
                                            class="flex flex-wrap items-center gap-1.5"
                                        >
                                            <div class="flex flex-1 flex-wrap items-center gap-1.5 rounded border border-tabula-border bg-tabula-surface-subtle/30 p-1.5">
                                                <select
                                                    :disabled="isReadOnly"
                                                    :aria-label="translate(schema, plugin.t, 'query_builder.field')"
                                                    :value="node.leaf.field"
                                                    class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                    @change="
                                                        updateLeafField(
                                                            rule,
                                                            node.path,
                                                            ($event.target as HTMLSelectElement).value,
                                                        )
                                                    "
                                                >
                                                    <option
                                                        v-for="field in cfConfig?.fields ?? []"
                                                        :key="field.key"
                                                        :value="field.key"
                                                    >
                                                        {{ field.label }}
                                                    </option>
                                                </select>

                                                <div
                                                    v-if="canToggleCompareMode(resolveField(node.leaf.field))"
                                                    role="group"
                                                    aria-label="Comparison target"
                                                    class="inline-flex rounded border border-tabula-border bg-tabula-surface p-0.5"
                                                >
                                                    <button
                                                        type="button"
                                                        :disabled="isReadOnly"
                                                        :aria-pressed="node.leaf.value_type !== 'column'"
                                                        class="rounded px-1.5 py-0.5 text-[11px] font-medium"
                                                        :class="
                                                            node.leaf.value_type !== 'column'
                                                                ? 'bg-tabula-accent text-white'
                                                                : 'text-tabula-muted'
                                                        "
                                                        @click="setLeafValueSource(rule, node.path, 'literal')"
                                                    >
                                                        {{ translate(schema, plugin.t, 'formatting.value_literal') }}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        :disabled="isReadOnly"
                                                        :aria-pressed="node.leaf.value_type === 'column'"
                                                        class="rounded px-1.5 py-0.5 text-[11px] font-medium"
                                                        :class="
                                                            node.leaf.value_type === 'column'
                                                                ? 'bg-tabula-accent text-white'
                                                                : 'text-tabula-muted'
                                                        "
                                                        @click="setLeafValueSource(rule, node.path, 'column')"
                                                    >
                                                        {{ translate(schema, plugin.t, 'formatting.value_column') }}
                                                    </button>
                                                </div>

                                                <select
                                                    :disabled="isReadOnly"
                                                    :aria-label="translate(schema, plugin.t, 'query_builder.operator')"
                                                    :value="node.leaf.operator"
                                                    class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                    @change="
                                                        updateLeafOperator(
                                                            rule,
                                                            node.path,
                                                            ($event.target as HTMLSelectElement).value as FormattingOperator,
                                                        )
                                                    "
                                                >
                                                    <option
                                                        v-for="op in getLeafOperators(node.leaf)"
                                                        :key="op"
                                                        :value="op"
                                                    >
                                                        {{ translate(schema, plugin.t, formattingOperatorLabelKey(op)) }}
                                                    </option>
                                                </select>

                                                <template v-if="node.leaf.value_type === 'column'">
                                                    <select
                                                        :disabled="isReadOnly"
                                                        :aria-label="translate(schema, plugin.t, 'formatting.compare_column')"
                                                        :value="node.leaf.compare_column ?? ''"
                                                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                        @change="
                                                            updateLeafCompareColumn(
                                                                rule,
                                                                node.path,
                                                                ($event.target as HTMLSelectElement).value,
                                                            )
                                                        "
                                                    >
                                                        <option
                                                            v-for="col in compatibleCompareFields(resolveField(node.leaf.field))"
                                                            :key="col.key"
                                                            :value="col.key"
                                                        >
                                                            {{ col.label }}
                                                        </option>
                                                    </select>
                                                </template>

                                                <template v-else-if="!UNARY_FORMATTING_OPERATORS.has(node.leaf.operator)">
                                                    <div
                                                        v-if="node.leaf.operator === 'between'"
                                                        class="flex items-center gap-1"
                                                    >
                                                        <input
                                                            :disabled="isReadOnly"
                                                            :type="resolveField(node.leaf.field)?.type === 'date' ? 'date' : 'number'"
                                                            step="any"
                                                            :aria-label="`${resolveField(node.leaf.field)?.label ?? node.leaf.field} start`"
                                                            :value="getBetweenPair(node.leaf.value)[0]"
                                                            class="min-h-8 w-24 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                            @input="
                                                                updateBetweenSide(
                                                                    rule,
                                                                    node.path,
                                                                    0,
                                                                    ($event.target as HTMLInputElement).value,
                                                                    resolveField(node.leaf.field)?.type === 'number',
                                                                )
                                                            "
                                                        />
                                                        <span class="text-tabula-muted">–</span>
                                                        <input
                                                            :disabled="isReadOnly"
                                                            :type="resolveField(node.leaf.field)?.type === 'date' ? 'date' : 'number'"
                                                            step="any"
                                                            :aria-label="`${resolveField(node.leaf.field)?.label ?? node.leaf.field} end`"
                                                            :value="getBetweenPair(node.leaf.value)[1]"
                                                            class="min-h-8 w-24 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                            @input="
                                                                updateBetweenSide(
                                                                    rule,
                                                                    node.path,
                                                                    1,
                                                                    ($event.target as HTMLInputElement).value,
                                                                    resolveField(node.leaf.field)?.type === 'number',
                                                                )
                                                            "
                                                        />
                                                    </div>

                                                    <div
                                                        v-else-if="node.leaf.operator === 'in' || node.leaf.operator === 'not_in'"
                                                        class="flex flex-wrap items-center gap-1"
                                                    >
                                                        <template v-if="resolveField(node.leaf.field)?.options?.length">
                                                            <button
                                                                v-for="opt in resolveField(node.leaf.field)?.options ?? []"
                                                                :key="opt.value"
                                                                type="button"
                                                                :disabled="isReadOnly"
                                                                :aria-pressed="getMultiValues(node.leaf.value).includes(opt.value)"
                                                                class="inline-flex min-h-7 items-center rounded border px-2 py-0.5 text-[11px] font-medium disabled:opacity-60"
                                                                :class="
                                                                    getMultiValues(node.leaf.value).includes(opt.value)
                                                                        ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                                                        : 'border-tabula-border bg-tabula-surface text-tabula-text'
                                                                "
                                                                @click="toggleMultiValue(rule, node.path, opt.value)"
                                                            >
                                                                {{ opt.label }}
                                                            </button>
                                                        </template>
                                                        <input
                                                            v-else
                                                            :disabled="isReadOnly"
                                                            type="text"
                                                            :aria-label="translate(schema, plugin.t, 'query_builder.value')"
                                                            :value="getMultiValues(node.leaf.value).join(', ')"
                                                            placeholder="a, b, c"
                                                            class="min-h-8 w-32 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                            @input="
                                                                onCommaMultiInput(
                                                                    rule,
                                                                    node.path,
                                                                    ($event.target as HTMLInputElement).value,
                                                                )
                                                            "
                                                        />
                                                    </div>

                                                    <select
                                                        v-else-if="
                                                            resolveField(node.leaf.field)?.type === 'enum' &&
                                                            resolveField(node.leaf.field)?.options?.length
                                                        "
                                                        :disabled="isReadOnly"
                                                        :aria-label="translate(schema, plugin.t, 'query_builder.value')"
                                                        :value="getScalarString(node.leaf.value)"
                                                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                        @change="
                                                            updateLeafValue(
                                                                rule,
                                                                node.path,
                                                                ($event.target as HTMLSelectElement).value,
                                                            )
                                                        "
                                                    >
                                                        <option
                                                            v-for="opt in resolveField(node.leaf.field)?.options ?? []"
                                                            :key="opt.value"
                                                            :value="opt.value"
                                                        >
                                                            {{ opt.label }}
                                                        </option>
                                                    </select>

                                                    <input
                                                        v-else-if="
                                                            resolveField(node.leaf.field)?.type === 'number' ||
                                                            node.leaf.operator === 'within_days' ||
                                                            node.leaf.operator === 'in_last_days' ||
                                                            node.leaf.operator === 'in_next_days'
                                                        "
                                                        :disabled="isReadOnly"
                                                        type="number"
                                                        step="any"
                                                        :aria-label="translate(schema, plugin.t, 'query_builder.value')"
                                                        :value="getScalarString(node.leaf.value)"
                                                        class="min-h-8 w-24 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                        @input="
                                                            onNumberScalarInput(
                                                                rule,
                                                                node.path,
                                                                ($event.target as HTMLInputElement).value,
                                                            )
                                                        "
                                                    />

                                                    <input
                                                        v-else-if="resolveField(node.leaf.field)?.type === 'date'"
                                                        :disabled="isReadOnly"
                                                        type="date"
                                                        :aria-label="translate(schema, plugin.t, 'query_builder.value')"
                                                        :value="getScalarString(node.leaf.value)"
                                                        class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                        @input="
                                                            updateLeafValue(
                                                                rule,
                                                                node.path,
                                                                ($event.target as HTMLInputElement).value,
                                                            )
                                                        "
                                                    />

                                                    <input
                                                        v-else
                                                        :disabled="isReadOnly"
                                                        type="text"
                                                        maxlength="255"
                                                        :aria-label="translate(schema, plugin.t, 'query_builder.value')"
                                                        :value="getScalarString(node.leaf.value)"
                                                        class="min-h-8 w-32 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                                        @input="
                                                            updateLeafValue(
                                                                rule,
                                                                node.path,
                                                                ($event.target as HTMLInputElement).value.slice(0, 255),
                                                            )
                                                        "
                                                    />
                                                </template>

                                                <button
                                                    v-if="!isReadOnly"
                                                    type="button"
                                                    :aria-label="translate(schema, plugin.t, 'query_builder.remove')"
                                                    class="ms-auto inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:text-tabula-danger"
                                                    @click="deleteConditionNode(rule, node.path)"
                                                >
                                                    <component :is="trashIcon" class="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </div>

                            <!-- Style configuration (strictly allowlisted tokens, zero raw CSS) -->
                            <div class="space-y-3">
                                <div>
                                    <span class="block font-medium text-tabula-muted">
                                        {{ translate(schema, plugin.t, 'formatting.tone') }}
                                    </span>
                                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                                        <button
                                            type="button"
                                            :disabled="isReadOnly"
                                            :aria-pressed="!rule.style.tone && !rule.style.palette"
                                            class="inline-flex min-h-7 items-center rounded border px-2 py-0.5 text-[11px] font-medium disabled:opacity-60"
                                            :class="
                                                !rule.style.tone && !rule.style.palette
                                                    ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                                    : 'border-tabula-border bg-tabula-surface text-tabula-muted'
                                            "
                                            @click="updateRuleStyle(rule, { tone: null, palette: null })"
                                        >
                                            {{ translate(schema, plugin.t, 'formatting.color_none') }}
                                        </button>
                                        <button
                                            v-for="tone in SEMANTIC_TONES"
                                            :key="tone"
                                            type="button"
                                            :disabled="isReadOnly"
                                            :data-tabula-formatting-tone="tone"
                                            :aria-pressed="rule.style.tone === tone && !rule.style.palette"
                                            class="inline-flex min-h-7 items-center gap-1 rounded border px-2 py-0.5 text-[11px] font-medium capitalize ring-1 ring-inset disabled:opacity-60"
                                            :class="[
                                                BADGE_TONE_CLASSES[tone],
                                                rule.style.tone === tone && !rule.style.palette
                                                    ? 'border-tabula-accent ring-2 ring-tabula-accent'
                                                    : 'border-transparent',
                                            ]"
                                            @click="updateRuleStyle(rule, { tone, palette: null })"
                                        >
                                            <span>{{ tone }}</span>
                                        </button>
                                    </div>
                                </div>

                                <div v-if="cfConfig?.allow_curated_palette !== false">
                                    <span class="block font-medium text-tabula-muted">
                                        {{ translate(schema, plugin.t, 'formatting.palette') }}
                                    </span>
                                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                                        <button
                                            v-for="palette in CURATED_PALETTES"
                                            :key="palette"
                                            type="button"
                                            :disabled="isReadOnly"
                                            :data-tabula-formatting-palette="palette"
                                            :aria-pressed="rule.style.palette === palette"
                                            class="inline-flex min-h-7 items-center gap-1 rounded border px-2 py-0.5 text-[11px] font-medium capitalize ring-1 ring-inset disabled:opacity-60"
                                            :class="[
                                                FORMATTING_PALETTE_BADGE_CLASSES[palette],
                                                rule.style.palette === palette
                                                    ? 'border-tabula-accent ring-2 ring-tabula-accent'
                                                    : 'border-transparent',
                                            ]"
                                            @click="updateRuleStyle(rule, { palette, tone: null })"
                                        >
                                            <span>{{ palette }}</span>
                                        </button>
                                    </div>
                                </div>

                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                    <label class="flex flex-col gap-1">
                                        <span class="font-medium text-tabula-muted">
                                            {{ translate(schema, plugin.t, 'formatting.emphasis') }}
                                        </span>
                                        <select
                                            :disabled="isReadOnly"
                                            :value="rule.style.emphasis ?? 'tinted'"
                                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                            @change="
                                                updateRuleStyle(rule, {
                                                    emphasis: ($event.target as HTMLSelectElement).value as FormattingEmphasis,
                                                })
                                            "
                                        >
                                            <option
                                                v-for="opt in EMPHASIS_OPTIONS"
                                                :key="opt.value"
                                                :value="opt.value"
                                            >
                                                {{ translate(schema, plugin.t, opt.key) }}
                                            </option>
                                        </select>
                                    </label>

                                    <label class="flex flex-col gap-1">
                                        <span class="font-medium text-tabula-muted">
                                            {{ translate(schema, plugin.t, 'formatting.font_weight') }}
                                        </span>
                                        <select
                                            :disabled="isReadOnly"
                                            :value="rule.style.font_weight ?? ''"
                                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                            @change="
                                                updateRuleStyle(rule, {
                                                    font_weight:
                                                        ($event.target as HTMLSelectElement).value === ''
                                                            ? null
                                                            : (($event.target as HTMLSelectElement).value as FormattingFontWeight),
                                                })
                                            "
                                        >
                                            <option value="">Default</option>
                                            <option
                                                v-for="opt in WEIGHT_OPTIONS"
                                                :key="opt.value"
                                                :value="opt.value"
                                            >
                                                {{ translate(schema, plugin.t, opt.key) }}
                                            </option>
                                        </select>
                                    </label>

                                    <label class="flex flex-col gap-1">
                                        <span class="font-medium text-tabula-muted">
                                            {{ translate(schema, plugin.t, 'formatting.text_decoration') }}
                                        </span>
                                        <select
                                            :disabled="isReadOnly"
                                            :value="rule.style.text_decoration ?? 'none'"
                                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                            @change="
                                                updateRuleStyle(rule, {
                                                    text_decoration: ($event.target as HTMLSelectElement).value as FormattingTextDecoration,
                                                })
                                            "
                                        >
                                            <option
                                                v-for="opt in DECORATION_OPTIONS"
                                                :key="opt.value"
                                                :value="opt.value"
                                            >
                                                {{ translate(schema, plugin.t, opt.key) }}
                                            </option>
                                        </select>
                                    </label>
                                </div>

                                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <label class="flex flex-col gap-1">
                                        <span class="font-medium text-tabula-muted">
                                            {{ translate(schema, plugin.t, 'formatting.indicator') }}
                                        </span>
                                        <select
                                            :disabled="isReadOnly"
                                            :value="rule.style.indicator?.type ?? 'none'"
                                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                            @change="
                                                setRuleIndicatorType(
                                                    rule,
                                                    ($event.target as HTMLSelectElement).value as 'none' | 'dot' | 'icon' | 'badge',
                                                )
                                            "
                                        >
                                            <option value="none">
                                                {{ translate(schema, plugin.t, 'formatting.indicator_none') }}
                                            </option>
                                            <option value="dot">
                                                {{ translate(schema, plugin.t, 'formatting.indicator_dot') }}
                                            </option>
                                            <option value="icon">
                                                {{ translate(schema, plugin.t, 'formatting.indicator_icon') }}
                                            </option>
                                            <option value="badge">
                                                {{ translate(schema, plugin.t, 'formatting.indicator_badge') }}
                                            </option>
                                        </select>
                                    </label>

                                    <label
                                        v-if="rule.style.indicator?.type === 'icon'"
                                        class="flex flex-col gap-1"
                                    >
                                        <span class="font-medium text-tabula-muted">
                                            {{ translate(schema, plugin.t, 'formatting.indicator_icon_label') }}
                                        </span>
                                        <select
                                            :disabled="isReadOnly"
                                            :value="rule.style.indicator.icon ?? 'alertCircle'"
                                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text disabled:opacity-60"
                                            @change="
                                                updateIndicator(rule, {
                                                    icon: ($event.target as HTMLSelectElement).value as FormattingIndicatorIcon,
                                                })
                                            "
                                        >
                                            <option
                                                v-for="iconName in INDICATOR_ICONS"
                                                :key="iconName"
                                                :value="iconName"
                                            >
                                                {{ iconName }}
                                            </option>
                                        </select>
                                    </label>

                                    <label
                                        v-else-if="rule.style.indicator?.type === 'badge'"
                                        class="flex flex-col gap-1"
                                    >
                                        <span class="font-medium text-tabula-muted">
                                            {{ translate(schema, plugin.t, 'formatting.indicator_badge_label') }}
                                        </span>
                                        <input
                                            type="text"
                                            maxlength="32"
                                            :disabled="isReadOnly"
                                            :value="rule.style.indicator.label ?? ''"
                                            :placeholder="translate(schema, plugin.t, 'formatting.indicator_badge_placeholder')"
                                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text disabled:opacity-60"
                                            @input="
                                                updateIndicator(rule, {
                                                    label: ($event.target as HTMLInputElement).value.slice(0, 32),
                                                })
                                            "
                                        />
                                    </label>
                                </div>

                                <div
                                    v-if="rule.style.indicator"
                                    class="flex items-center gap-2 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1.5"
                                >
                                    <span class="text-[11px] text-tabula-muted">Preview:</span>
                                    <span
                                        v-if="rule.style.indicator.type === 'dot'"
                                        class="h-2.5 w-2.5 rounded-full"
                                        :class="resolveFormattingDotClasses(rule.style)"
                                    />
                                    <component
                                        :is="resolveIcon(rule.style.indicator.icon ?? 'alertCircle', plugin.icons)"
                                        v-else-if="rule.style.indicator.type === 'icon'"
                                        class="h-3.5 w-3.5"
                                    />
                                    <span
                                        v-else-if="rule.style.indicator.type === 'badge'"
                                        class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset"
                                        :class="resolveFormattingBadgeClasses(rule.style)"
                                    >
                                        {{ rule.style.indicator.label || 'Flag' }}
                                    </span>
                                </div>

                                <label class="flex flex-col gap-1">
                                    <span class="font-medium text-tabula-muted">
                                        {{ translate(schema, plugin.t, 'formatting.tooltip') }}
                                    </span>
                                    <input
                                        type="text"
                                        maxlength="160"
                                        :disabled="isReadOnly"
                                        :value="rule.style.tooltip ?? ''"
                                        :placeholder="translate(schema, plugin.t, 'formatting.tooltip_placeholder')"
                                        class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text disabled:opacity-60"
                                        @input="
                                            updateRuleStyle(rule, {
                                                tooltip:
                                                    ($event.target as HTMLInputElement).value.trim() === ''
                                                        ? null
                                                        : ($event.target as HTMLInputElement).value.slice(0, 160),
                                            })
                                        "
                                    />
                                </label>
                            </div>
                        </div>
                    </div>
                </div>

                <div v-if="!isReadOnly && draftRules.length > 0">
                    <button
                        type="button"
                        data-tabula-formatting-add-rule
                        :disabled="!canAddRule"
                        class="inline-flex min-h-9 w-full items-center justify-center gap-1.5 rounded-md border border-dashed border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                        @click="addRule"
                    >
                        <component :is="plusIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(schema, plugin.t, 'formatting.add_rule') }}</span>
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 border-t border-tabula-border bg-tabula-surface-subtle/30 px-5 py-3">
                <span
                    data-tabula-formatting-capacity
                    class="text-xs font-medium text-tabula-muted"
                >
                    {{
                        translate(schema, plugin.t, 'formatting.capacity', {
                            count: draftRules.length,
                            max: maxRules,
                        })
                    }}
                </span>

                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        data-tabula-formatting-cancel
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onCancel"
                    >
                        {{ translate(schema, plugin.t, 'formatting.cancel') }}
                    </button>

                    <button
                        v-if="!isReadOnly"
                        type="button"
                        data-tabula-formatting-save
                        :disabled="props.table.isSavingFormatting.value"
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-4 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onSave"
                    >
                        {{
                            props.table.isSavingFormatting.value
                                ? translate(schema, plugin.t, 'formatting.saving')
                                : translate(schema, plugin.t, 'formatting.save')
                        }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
