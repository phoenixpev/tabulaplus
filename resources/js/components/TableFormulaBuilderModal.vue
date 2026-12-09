<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { useFormulaColumns } from '../composables/useFormulaColumns'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    DataTableUiClasses,
    FormulaInputPayload,
    UseServerTableReturn,
} from '../types/components'
import type {
    FormulaColumnMetaSchema,
    FormulaOutputFormat,
} from '../types/schema'

interface AutocompleteRange {
    start: number
    end: number
    query: string
    bracketed: boolean
}

interface AutocompleteSuggestion {
    kind: 'column' | 'function'
    key: string
    label: string
    badge: string
    description?: string | undefined
    sqlCompilable: boolean
}

const VALIDATION_DEBOUNCE_MS = 300
const OUTPUT_FORMATS: readonly { value: FormulaOutputFormat; label: string }[] = [
    { value: 'number', label: 'Number' },
    { value: 'money', label: 'Money / Currency' },
    { value: 'text', label: 'Text' },
    { value: 'boolean', label: 'Boolean (Yes / No)' },
    { value: 'date', label: 'Date' },
]

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    formula?: FormulaColumnMetaSchema | null | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const infoIcon = computed(() => resolveIcon('info', plugin.icons))

const dialogRef = useTemplateRef<HTMLElement>('formulaDialogEl')
const labelInputRef = useTemplateRef<HTMLInputElement>('labelInputEl')
const editorRef = useTemplateRef<HTMLTextAreaElement>('editorEl')

const {
    formulas,
    isValidating,
    isSaving,
    validationError,
    diagnostic,
    previewResult,
    clearValidation,
    validateExpression,
    saveFormula,
    updateFormula,
} = useFormulaColumns(props.table)

const label = shallowRef('')
const expression = shallowRef('')
const format = shallowRef<FormulaOutputFormat>('number')
const decimalsInput = shallowRef<string | number>('')
const currency = shallowRef('')
const suffix = shallowRef('')
const sqlSortable = shallowRef(false)
const labelError = shallowRef<string | null>(null)

const isAutocompleteOpen = shallowRef(false)
const autocompleteRange = shallowRef<AutocompleteRange>({
    start: 0,
    end: 0,
    query: '',
    bracketed: false,
})
const activeSuggestionIndex = shallowRef(0)
let lastSelection: { start: number; end: number } = { start: 0, end: 0 }
let validationTimer: ReturnType<typeof setTimeout> | undefined

const isEditing = computed(() => props.formula !== undefined && props.formula !== null)
const tableNameSlug = computed(() => props.table.schema.value.name)
const labelInputId = computed(() => `tabula-formula-label-${tableNameSlug.value}`)
const formatSelectId = computed(() => `tabula-formula-format-${tableNameSlug.value}`)
const decimalsInputId = computed(() => `tabula-formula-decimals-${tableNameSlug.value}`)
const currencyInputId = computed(() => `tabula-formula-currency-${tableNameSlug.value}`)
const suffixInputId = computed(() => `tabula-formula-suffix-${tableNameSlug.value}`)
const editorInputId = computed(() => `tabula-formula-editor-${tableNameSlug.value}`)
const sqlSortInputId = computed(() => `tabula-formula-sql-sort-${tableNameSlug.value}`)
const autocompleteListId = computed(() => `tabula-formula-autocomplete-${tableNameSlug.value}`)

const maxExpressionLength = computed(() => formulas.value?.max_expression_length ?? 1024)
const allowSqlSort = computed(() => formulas.value?.allow_sql_sort === true)
const showDecimalsField = computed(() => format.value === 'number' || format.value === 'money')
const showCurrencyField = computed(() => format.value === 'money')
const showSuffixField = computed(() => format.value === 'number' || format.value === 'text')

const isSqlSortDisabled = computed(
    () => previewResult.value !== null && previewResult.value.sql_compilable === false,
)

const sqlSortHint = computed(() => {
    if (isSqlSortDisabled.value) {
        return (
            previewResult.value?.sql_non_compilable_reason ??
            'This formula cannot be compiled to SQL for server-side sorting.'
        )
    }
    return 'Enables server-side sorting and SQL totals when supported.'
})

const referenceableColumns = computed(() => formulas.value?.referenceable_columns ?? [])
const functionDocs = computed(() => formulas.value?.functions ?? [])

const filteredSuggestions = computed<readonly AutocompleteSuggestion[]>(() => {
    const q = autocompleteRange.value.query.trim().toLowerCase()
    const columnMatches: AutocompleteSuggestion[] = []
    for (const col of referenceableColumns.value) {
        if (
            q === '' ||
            col.key.toLowerCase().includes(q) ||
            col.label.toLowerCase().includes(q)
        ) {
            columnMatches.push({
                kind: 'column',
                key: col.key,
                label: col.label,
                badge: col.value_type,
                sqlCompilable: col.sql_compilable,
            })
        }
    }

    const functionMatches: AutocompleteSuggestion[] = []
    for (const fn of functionDocs.value) {
        if (q === '' || fn.name.toLowerCase().includes(q)) {
            functionMatches.push({
                kind: 'function',
                key: fn.name,
                label: fn.signature,
                badge: 'fn',
                description: fn.description,
                sqlCompilable: fn.sql_compilable,
            })
        }
    }

    return [...columnMatches, ...functionMatches]
})

const activeSuggestionId = computed<string | undefined>(() => {
    if (!isAutocompleteOpen.value || filteredSuggestions.value.length === 0) {
        return undefined
    }
    return `tabula-formula-suggestion-${tableNameSlug.value}-${activeSuggestionIndex.value}`
})

const diagnosticSnippet = computed<{
    before: string
    highlight: string
    after: string
    start: number
    end: number
} | null>(() => {
    const diag = diagnostic.value
    if (!diag) {
        return null
    }
    const expr = expression.value
    const start = Math.max(0, Math.min(expr.length, diag.offset))
    const len = Math.max(1, diag.length)
    const end = Math.max(start, Math.min(expr.length, start + len))
    return {
        before: expr.slice(0, start),
        highlight: expr.slice(start, end),
        after: expr.slice(end),
        start,
        end,
    }
})

const isSaveDisabled = computed(
    () =>
        isValidating.value ||
        isSaving.value ||
        validationError.value !== null ||
        expression.value.trim() === '',
)

function clearPendingValidationTimer(): void {
    if (validationTimer !== undefined) {
        clearTimeout(validationTimer)
        validationTimer = undefined
    }
}

function closeAutocomplete(): void {
    isAutocompleteOpen.value = false
    activeSuggestionIndex.value = 0
}

function hydrateFormFromProps(): void {
    clearPendingValidationTimer()
    clearValidation()
    closeAutocomplete()
    labelError.value = null

    const current = props.formula
    if (current) {
        label.value = current.label
        expression.value = current.expression
        format.value = current.format
        decimalsInput.value = current.decimals !== undefined ? String(current.decimals) : ''
        currency.value = current.currency ?? ''
        suffix.value = current.suffix ?? ''
        sqlSortable.value = current.sql_sortable
    } else {
        label.value = ''
        expression.value = ''
        format.value = 'number'
        decimalsInput.value = ''
        currency.value = ''
        suffix.value = ''
        sqlSortable.value = false
    }
    lastSelection = {
        start: expression.value.length,
        end: expression.value.length,
    }
}

useDialogFocusTrap(
    computed(() => props.open),
    dialogRef,
    () => onClose(),
)

watch(
    () => [props.open, props.formula] as const,
    ([isOpen]) => {
        props.table.registerActiveOverlay('formula-builder-modal', isOpen)
        if (isOpen) {
            hydrateFormFromProps()
        } else {
            clearPendingValidationTimer()
            clearValidation()
            closeAutocomplete()
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    clearPendingValidationTimer()
    props.table.registerActiveOverlay('formula-builder-modal', false)
})

function buildInputPayload(forLivePreview: boolean): FormulaInputPayload {
    const trimmedDecimals = String(decimalsInput.value ?? '').trim()
    const parsedDecimals = trimmedDecimals !== '' ? Number(trimmedDecimals) : Number.NaN
    const decimals =
        showDecimalsField.value && Number.isFinite(parsedDecimals) ? parsedDecimals : undefined

    const trimmedCurrency = currency.value.trim().toUpperCase()
    const normalizedCurrency = showCurrencyField.value
        ? trimmedCurrency !== ''
            ? trimmedCurrency
            : null
        : null

    const trimmedSuffix = suffix.value.trim()
    const normalizedSuffix = showSuffixField.value
        ? trimmedSuffix !== ''
            ? trimmedSuffix
            : null
        : null

    const trimmedLabel = label.value.trim()
    const resolvedLabel =
        forLivePreview && trimmedLabel === '' ? 'Formula preview' : trimmedLabel

    return {
        label: resolvedLabel,
        expression: expression.value,
        format: format.value,
        ...(decimals !== undefined ? { decimals } : {}),
        currency: normalizedCurrency,
        suffix: normalizedSuffix,
        sql_sortable: allowSqlSort.value && !isSqlSortDisabled.value ? sqlSortable.value : false,
    }
}

function scheduleValidation(): void {
    clearPendingValidationTimer()
    if (!props.open) {
        return
    }
    if (expression.value.trim() === '') {
        clearValidation()
        return
    }
    validationTimer = setTimeout(() => {
        validationTimer = undefined
        if (!props.open || expression.value.trim() === '') {
            return
        }
        void validateExpression(buildInputPayload(true), props.formula?.id ?? null)
    }, VALIDATION_DEBOUNCE_MS)
}

function isInsideStringLiteral(textBeforeCaret: string): boolean {
    let quoteChar: '"' | "'" | null = null
    for (let i = 0; i < textBeforeCaret.length; i++) {
        const ch = textBeforeCaret[i]
        if (ch === '\\') {
            i++
            continue
        }
        if (quoteChar === null && (ch === '"' || ch === "'")) {
            quoteChar = ch
        } else if (quoteChar !== null && ch === quoteChar) {
            quoteChar = null
        }
    }
    return quoteChar !== null
}

function resolveEditorCaret(el: HTMLTextAreaElement): number {
    const rawStart = el.selectionStart
    if (
        rawStart === null ||
        (rawStart === 0 &&
            el.selectionEnd === 0 &&
            typeof document !== 'undefined' &&
            document.activeElement !== el)
    ) {
        return el.value.length
    }
    return rawStart
}

function updateAutocompleteFromCaret(el: HTMLTextAreaElement, forceOpen: boolean): void {
    const caret = resolveEditorCaret(el)
    const before = el.value.slice(0, caret)

    if (!forceOpen && isInsideStringLiteral(before)) {
        closeAutocomplete()
        return
    }

    const bracketMatch = /\[([a-zA-Z0-9_]*)$/.exec(before)
    let range: AutocompleteRange | null = null

    if (bracketMatch) {
        range = {
            start: caret - bracketMatch[0].length,
            end: caret,
            query: bracketMatch[1] ?? '',
            bracketed: true,
        }
    } else {
        const identMatch = /([a-zA-Z_][a-zA-Z0-9_]*)$/.exec(before)
        if (identMatch) {
            const matched = identMatch[1] ?? ''
            range = {
                start: caret - matched.length,
                end: caret,
                query: matched,
                bracketed: false,
            }
        } else if (forceOpen) {
            range = {
                start: caret,
                end: caret,
                query: '',
                bracketed: false,
            }
        }
    }

    if (!range) {
        closeAutocomplete()
        return
    }

    autocompleteRange.value = range
    activeSuggestionIndex.value = 0
    isAutocompleteOpen.value = filteredSuggestions.value.length > 0
}

function syncLastSelection(): void {
    const el = editorRef.value
    if (!el) {
        return
    }
    lastSelection = {
        start: el.selectionStart ?? expression.value.length,
        end: el.selectionEnd ?? expression.value.length,
    }
}

function onExpressionInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLTextAreaElement)) {
        return
    }
    expression.value = target.value
    const caret = resolveEditorCaret(target)
    lastSelection = {
        start: caret,
        end: target.selectionEnd && target.selectionEnd >= caret ? target.selectionEnd : caret,
    }
    updateAutocompleteFromCaret(target, false)
    scheduleValidation()
}

function openColumnPicker(): void {
    const el = editorRef.value
    if (el) {
        el.focus()
        const start = lastSelection.start
        el.setSelectionRange(start, start)
        updateAutocompleteFromCaret(el, true)
    } else {
        autocompleteRange.value = {
            start: lastSelection.start,
            end: lastSelection.end,
            query: '',
            bracketed: false,
        }
        activeSuggestionIndex.value = 0
        isAutocompleteOpen.value = filteredSuggestions.value.length > 0
    }
}

async function applyInsertion(
    start: number,
    end: number,
    insertText: string,
    caretOffsetFromInsertStart: number,
): Promise<void> {
    const nextValue =
        expression.value.slice(0, start) + insertText + expression.value.slice(end)
    const nextCaret = start + caretOffsetFromInsertStart
    expression.value = nextValue
    lastSelection = { start: nextCaret, end: nextCaret }
    closeAutocomplete()
    scheduleValidation()

    await nextTick()
    const el = editorRef.value
    if (el) {
        el.focus()
        el.setSelectionRange(nextCaret, nextCaret)
    }
}

async function insertSuggestion(suggestion: AutocompleteSuggestion): Promise<void> {
    const range = autocompleteRange.value
    if (suggestion.kind === 'function') {
        const template = `${suggestion.key}()`
        await applyInsertion(range.start, range.end, template, suggestion.key.length + 1)
        return
    }

    const isPlainIdentifier = /^[a-zA-Z_][a-zA-Z0-9_]*$/.test(suggestion.key)
    const insertText =
        range.bracketed || !isPlainIdentifier ? `[${suggestion.key}]` : suggestion.key
    await applyInsertion(range.start, range.end, insertText, insertText.length)
}

async function insertFunctionChip(fnName: string): Promise<void> {
    const el = editorRef.value
    const start =
        el && typeof document !== 'undefined' && document.activeElement === el
            ? (el.selectionStart ?? lastSelection.start)
            : lastSelection.start
    const end =
        el && typeof document !== 'undefined' && document.activeElement === el
            ? (el.selectionEnd ?? lastSelection.end)
            : lastSelection.end
    const template = `${fnName}()`
    await applyInsertion(start, end, template, fnName.length + 1)
}

function onEditorKeydown(event: KeyboardEvent): void {
    if (event.ctrlKey && (event.code === 'Space' || event.key === ' ')) {
        event.preventDefault()
        if (editorRef.value) {
            updateAutocompleteFromCaret(editorRef.value, true)
        }
        return
    }

    if (!isAutocompleteOpen.value || filteredSuggestions.value.length === 0) {
        return
    }

    const total = filteredSuggestions.value.length
    if (event.key === 'ArrowDown') {
        event.preventDefault()
        activeSuggestionIndex.value = (activeSuggestionIndex.value + 1) % total
        return
    }

    if (event.key === 'ArrowUp') {
        event.preventDefault()
        activeSuggestionIndex.value = (activeSuggestionIndex.value - 1 + total) % total
        return
    }

    if (event.key === 'Enter' || event.key === 'Tab') {
        const chosen = filteredSuggestions.value[activeSuggestionIndex.value]
        if (chosen) {
            event.preventDefault()
            void insertSuggestion(chosen)
        }
        return
    }

    if (event.key === 'Escape') {
        event.preventDefault()
        event.stopPropagation()
        closeAutocomplete()
    }
}

function onLabelInput(): void {
    if (labelError.value !== null && label.value.trim() !== '') {
        labelError.value = null
    }
}

function onOptionChanged(): void {
    if (expression.value.trim() !== '') {
        scheduleValidation()
    }
}

async function onSubmit(): Promise<void> {
    if (label.value.trim() === '') {
        labelError.value = 'Please enter a column label.'
        labelInputRef.value?.focus()
        return
    }

    if (isSaveDisabled.value) {
        return
    }

    clearPendingValidationTimer()
    const payload = buildInputPayload(false)
    const saved =
        isEditing.value && props.formula
            ? await updateFormula(props.formula.id, payload)
            : await saveFormula(payload)

    if (saved !== null) {
        emit('close')
    }
}

function onClose(): void {
    clearPendingValidationTimer()
    closeAutocomplete()
    emit('close')
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-formula-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onClose"
        @keydown.escape.prevent.stop="onClose"
    >
        <div
            ref="formulaDialogEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-formula-modal-title"
            class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
            :class="props.ui?.modal"
        >
            <div class="flex items-start justify-between gap-3 border-b border-tabula-border pb-3">
                <div class="flex items-center gap-2">
                    <span
                        class="inline-flex h-7 w-7 items-center justify-center rounded-md bg-tabula-accent/10 text-tabula-accent"
                    >
                        <component :is="sparklesIcon" class="h-4 w-4" />
                    </span>
                    <div>
                        <h3 id="tabula-formula-modal-title" class="text-base font-semibold">
                            {{ isEditing ? 'Edit formula column' : 'Add formula column' }}
                        </h3>
                        <p class="text-xs text-tabula-muted">
                            Compute safe derived values using table columns and allowlisted functions.
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onClose"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <form novalidate class="mt-4 space-y-4" @submit.prevent="onSubmit">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div class="flex flex-col gap-1 sm:col-span-2">
                        <label :for="labelInputId" class="text-xs font-medium text-tabula-text">
                            Column label
                        </label>
                        <input
                            :id="labelInputId"
                            ref="labelInputEl"
                            v-model="label"
                            type="text"
                            maxlength="120"
                            required
                            data-tabula-formula-label
                            placeholder="e.g. Gross Margin %"
                            :aria-invalid="labelError !== null ? 'true' : undefined"
                            :aria-describedby="labelError !== null ? `${labelInputId}-error` : undefined"
                            class="min-h-9 rounded-md border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            :class="labelError !== null ? 'border-tabula-danger' : 'border-tabula-border'"
                            @input="onLabelInput"
                        />
                        <p
                            v-if="labelError !== null"
                            :id="`${labelInputId}-error`"
                            role="alert"
                            class="text-xs text-tabula-danger"
                        >
                            {{ labelError }}
                        </p>
                    </div>

                    <div class="flex flex-col gap-1">
                        <label :for="formatSelectId" class="text-xs font-medium text-tabula-text">
                            Output format
                        </label>
                        <select
                            :id="formatSelectId"
                            v-model="format"
                            data-tabula-formula-format
                            class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onOptionChanged"
                        >
                            <option v-for="opt in OUTPUT_FORMATS" :key="opt.value" :value="opt.value">
                                {{ opt.label }}
                            </option>
                        </select>
                    </div>
                </div>

                <div
                    v-if="showDecimalsField || showCurrencyField || showSuffixField"
                    class="grid grid-cols-1 gap-3 rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-3 sm:grid-cols-3"
                >
                    <div v-if="showDecimalsField" class="flex flex-col gap-1">
                        <label :for="decimalsInputId" class="text-xs font-medium text-tabula-muted">
                            Decimals (0–6)
                        </label>
                        <input
                            :id="decimalsInputId"
                            v-model="decimalsInput"
                            type="number"
                            min="0"
                            max="6"
                            step="1"
                            data-tabula-formula-decimals
                            placeholder="Auto"
                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @input="onOptionChanged"
                        />
                    </div>

                    <div v-if="showCurrencyField" class="flex flex-col gap-1">
                        <label :for="currencyInputId" class="text-xs font-medium text-tabula-muted">
                            Currency (ISO-4217)
                        </label>
                        <input
                            :id="currencyInputId"
                            v-model="currency"
                            type="text"
                            maxlength="3"
                            placeholder="USD"
                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs uppercase text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @input="onOptionChanged"
                        />
                    </div>

                    <div v-if="showSuffixField" class="flex flex-col gap-1">
                        <label :for="suffixInputId" class="text-xs font-medium text-tabula-muted">
                            Suffix
                        </label>
                        <input
                            :id="suffixInputId"
                            v-model="suffix"
                            type="text"
                            maxlength="24"
                            placeholder="e.g. % or days"
                            class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @input="onOptionChanged"
                        />
                    </div>
                </div>

                <div class="space-y-2">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <label :for="editorInputId" class="text-xs font-medium text-tabula-text">
                            Formula expression
                        </label>
                        <div class="flex items-center gap-2">
                            <span class="text-[11px] text-tabula-muted">
                                Ctrl+Space for columns &amp; functions
                            </span>
                            <button
                                type="button"
                                data-tabula-formula-insert-col-btn
                                class="inline-flex min-h-7 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-xs font-medium text-tabula-text hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="openColumnPicker"
                            >
                                <component :is="plusIcon" class="h-3 w-3 text-tabula-muted" />
                                <span>Insert column</span>
                            </button>
                        </div>
                    </div>

                    <div class="relative">
                        <textarea
                            :id="editorInputId"
                            ref="editorEl"
                            :value="expression"
                            rows="3"
                            :maxlength="maxExpressionLength"
                            spellcheck="false"
                            autocomplete="off"
                            data-tabula-formula-editor
                            placeholder="e.g. ROUND(IF(revenue > 0, ((revenue - cost) / revenue) * 100, 0), 1)"
                            role="combobox"
                            aria-autocomplete="list"
                            :aria-expanded="isAutocompleteOpen"
                            :aria-controls="isAutocompleteOpen ? autocompleteListId : undefined"
                            :aria-activedescendant="activeSuggestionId"
                            :aria-invalid="validationError !== null ? 'true' : undefined"
                            :aria-describedby="validationError !== null ? `${editorInputId}-error` : undefined"
                            class="w-full rounded-md border bg-tabula-surface px-3 py-2 font-mono text-xs leading-relaxed text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            :class="validationError !== null ? 'border-tabula-danger' : 'border-tabula-border'"
                            @input="onExpressionInput"
                            @keydown="onEditorKeydown"
                            @click="syncLastSelection"
                            @keyup="syncLastSelection"
                            @blur="syncLastSelection"
                        />

                        <div
                            v-if="isAutocompleteOpen && filteredSuggestions.length > 0"
                            :id="autocompleteListId"
                            data-tabula-formula-autocomplete
                            role="listbox"
                            aria-label="Formula column and function suggestions"
                            class="absolute start-0 top-full z-20 mt-1 max-h-52 w-full overflow-y-auto rounded-md border border-tabula-border bg-tabula-surface py-1 shadow-lg"
                        >
                            <button
                                v-for="(item, idx) in filteredSuggestions"
                                :id="`tabula-formula-suggestion-${tableNameSlug}-${idx}`"
                                :key="`${item.kind}:${item.key}`"
                                type="button"
                                role="option"
                                :aria-selected="idx === activeSuggestionIndex"
                                :data-tabula-formula-suggestion="item.key"
                                class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-start text-xs transition-colors"
                                :class="
                                    idx === activeSuggestionIndex
                                        ? 'bg-tabula-accent/10 text-tabula-text'
                                        : 'text-tabula-text hover:bg-tabula-surface-subtle'
                                "
                                @mousedown.prevent
                                @click="insertSuggestion(item)"
                            >
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center gap-2">
                                        <span class="font-mono font-semibold">{{ item.key }}</span>
                                        <span class="truncate text-tabula-muted">{{ item.label }}</span>
                                    </div>
                                    <p v-if="item.description" class="truncate text-[11px] text-tabula-muted">
                                        {{ item.description }}
                                    </p>
                                </div>
                                <span
                                    class="shrink-0 rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted ring-1 ring-inset ring-tabula-border"
                                >
                                    {{ item.badge }}
                                </span>
                            </button>
                        </div>
                    </div>

                    <div
                        v-if="functionDocs.length > 0"
                        role="group"
                        class="flex flex-wrap items-center gap-1.5"
                        aria-label="Quick insert formula functions"
                    >
                        <span class="text-[11px] font-medium text-tabula-muted">Functions:</span>
                        <button
                            v-for="fn in functionDocs"
                            :key="fn.name"
                            type="button"
                            :data-tabula-formula-fn-chip="fn.name"
                            :title="`${fn.signature} — ${fn.description}`"
                            class="inline-flex min-h-6 items-center rounded border border-tabula-border bg-tabula-surface-subtle px-1.5 py-0.5 font-mono text-[11px] font-medium text-tabula-text hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="insertFunctionChip(fn.name)"
                        >
                            {{ fn.name }}
                        </button>
                    </div>

                    <div class="min-h-6 space-y-1.5">
                        <p
                            v-if="isValidating"
                            role="status"
                            class="text-xs text-tabula-muted"
                        >
                            Validating formula…
                        </p>

                        <div
                            v-else-if="validationError !== null"
                            :id="`${editorInputId}-error`"
                            role="alert"
                            data-tabula-formula-error
                            class="space-y-1 rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-900/60 dark:bg-rose-950/40"
                        >
                            <div class="flex items-start gap-2">
                                <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                <div class="min-w-0 flex-1 space-y-1">
                                    <p class="font-medium">{{ validationError }}</p>
                                    <p v-if="diagnosticSnippet !== null" class="text-[11px] opacity-90">
                                        Range {{ diagnosticSnippet.start }}..{{ diagnosticSnippet.end }}
                                        <span v-if="diagnosticSnippet.highlight !== ''" class="ms-1.5 font-mono">
                                            {{ diagnosticSnippet.before }}<mark class="rounded bg-rose-200 px-0.5 text-rose-950 dark:bg-rose-800 dark:text-rose-50">{{ diagnosticSnippet.highlight }}</mark>{{ diagnosticSnippet.after }}
                                        </span>
                                    </p>
                                </div>
                            </div>
                        </div>

                        <div
                            v-else-if="previewResult !== null && previewResult.valid"
                            data-tabula-formula-preview
                            class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-emerald-200 bg-emerald-50/70 px-3 py-1.5 text-xs text-emerald-900 dark:border-emerald-900/60 dark:bg-emerald-950/40 dark:text-emerald-100"
                        >
                            <div class="flex items-center gap-1.5">
                                <component :is="checkIcon" class="h-3.5 w-3.5 shrink-0" />
                                <span v-if="previewResult.preview_formatted !== null">
                                    Preview: <strong class="font-mono">{{ previewResult.preview_formatted }}</strong>
                                </span>
                                <span v-else>
                                    Valid formula (no rows available for live preview)
                                </span>
                            </div>
                            <span
                                v-if="previewResult.referenced_columns.length > 0"
                                class="text-[11px] opacity-80"
                            >
                                Uses: {{ previewResult.referenced_columns.join(', ') }}
                            </span>
                        </div>
                    </div>
                </div>

                <div
                    v-if="allowSqlSort"
                    class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-3"
                >
                    <label
                        :for="sqlSortInputId"
                        class="flex items-center gap-2 text-xs font-medium"
                        :class="isSqlSortDisabled ? 'cursor-not-allowed text-tabula-muted opacity-70' : 'cursor-pointer text-tabula-text'"
                    >
                        <input
                            :id="sqlSortInputId"
                            v-model="sqlSortable"
                            type="checkbox"
                            data-tabula-formula-sql-sort
                            :disabled="isSqlSortDisabled"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed"
                            @change="onOptionChanged"
                        />
                        <span>Enable SQL sorting</span>
                    </label>
                    <p class="mt-1 flex items-start gap-1.5 text-[11px] text-tabula-muted">
                        <component :is="infoIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>{{ sqlSortHint }}</span>
                    </p>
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
                        type="submit"
                        data-tabula-formula-save
                        :disabled="isSaveDisabled"
                        class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    >
                        {{ isSaving ? 'Saving…' : isEditing ? 'Update formula' : 'Save formula' }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>
