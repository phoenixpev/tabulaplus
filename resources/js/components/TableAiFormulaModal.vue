<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import {
    computed,
    defineAsyncComponent,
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
import type { FormulaOutputFormat } from '../types/schema'
import type {
    AiFormulaExistingDraft,
    AiFormulaProposalResponse,
    FormulaSaveSetPayload,
} from '../types/wire'

const TableAiFormulaPrompt = defineAsyncComponent(
    () => import('@tabula/components/TableAiFormulaPrompt.vue'),
)

const FORMAT_OPTIONS: readonly { value: FormulaOutputFormat; label: string }[] = [
    { value: 'number', label: 'Number' },
    { value: 'money', label: 'Money' },
    { value: 'text', label: 'Text' },
    { value: 'boolean', label: 'Boolean' },
    { value: 'date', label: 'Date' },
]

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    initialProposal?: AiFormulaProposalResponse | null | undefined
    formulaId?: string | null | undefined
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    saved: []
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const sparklesIcon = computed(() => resolveIcon('sparkles', plugin.icons))

const dialogRef = useTemplateRef<HTMLElement>('dialogEl')
const titleId = useId()
const labelInputId = useId()
const expressionInputId = useId()
const formatSelectId = useId()
const decimalsInputId = useId()
const currencyInputId = useId()
const prefixInputId = useId()
const suffixInputId = useId()
const sqlSortableInputId = useId()

const currentProposal = shallowRef<AiFormulaProposalResponse | null>(null)
const draftLabel = shallowRef('')
const draftExpression = shallowRef('')
const draftFormat = shallowRef<FormulaOutputFormat>('number')
const draftDecimals = shallowRef<number | null>(2)
const draftCurrencyCode = shallowRef('USD')
const draftPrefix = shallowRef('')
const draftSuffix = shallowRef('')
const draftSqlSortable = shallowRef(false)
const isManuallyModified = shallowRef(false)
const isSaving = shallowRef(false)
const readyAnnouncement = shallowRef('')

function resetDraft(): void {
    currentProposal.value = null
    draftLabel.value = ''
    draftExpression.value = ''
    draftFormat.value = 'number'
    draftDecimals.value = 2
    draftCurrencyCode.value = 'USD'
    draftPrefix.value = ''
    draftSuffix.value = ''
    draftSqlSortable.value = false
    isManuallyModified.value = false
    readyAnnouncement.value = ''
}

function applyProposalToDraft(proposal: AiFormulaProposalResponse): void {
    currentProposal.value = proposal
    draftLabel.value = proposal.label
    draftExpression.value = proposal.expression
    draftFormat.value = proposal.format
    draftDecimals.value =
        proposal.format === 'number' || proposal.format === 'money' ? proposal.decimals : null
    draftCurrencyCode.value = proposal.currency_code ?? 'USD'
    draftPrefix.value = proposal.prefix ?? ''
    draftSuffix.value = proposal.suffix ?? ''
    draftSqlSortable.value = proposal.sql_compilable ? proposal.sql_sortable : false
    isManuallyModified.value = false
    readyAnnouncement.value = translate(
        props.table.schema.value,
        plugin.t,
        'ai.formula_ready_announcement',
    )
}

function onCancel(): void {
    if (isSaving.value) {
        return
    }
    emit('close')
}

useDialogFocusTrap(
    computed(() => props.open),
    dialogRef,
    onCancel,
)

watch(
    () => props.open,
    (isOpen) => {
        props.table.registerActiveOverlay('ai-formula-modal', isOpen)
    },
    { immediate: true },
)

watch(
    [() => props.open, () => props.initialProposal],
    ([isOpen, nextProposal]) => {
        if (!isOpen) {
            return
        }
        if (nextProposal) {
            applyProposalToDraft(nextProposal)
        } else if (props.table.ai.formulaProposal.value) {
            applyProposalToDraft(props.table.ai.formulaProposal.value)
        } else {
            resetDraft()
        }
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('ai-formula-modal', false)
})

const maxExpressionLength = computed<number>(
    () => props.table.schema.value.formulas?.max_expression_length ?? 1024,
)

const isNumericOrMoney = computed<boolean>(
    () => draftFormat.value === 'number' || draftFormat.value === 'money',
)

const isMoneyFormat = computed<boolean>(() => draftFormat.value === 'money')

const canToggleSqlSort = computed<boolean>(() => {
    const schemaAllowSql = props.table.schema.value.formulas?.allow_sql_sort ?? true
    if (!schemaAllowSql) {
        return false
    }
    if (isManuallyModified.value || currentProposal.value === null) {
        return true
    }
    return currentProposal.value.sql_compilable
})

const atMaxColumns = computed<boolean>(() => {
    if (props.formulaId) {
        return false
    }
    const formulas = props.table.schema.value.formulas
    if (!formulas) {
        return false
    }
    return formulas.definitions.length >= formulas.max_columns
})

const isCurrencyValid = computed<boolean>(() => {
    if (!isMoneyFormat.value) {
        return true
    }
    return /^[A-Z]{3}$/.test(draftCurrencyCode.value.trim().toUpperCase())
})

const canSave = computed<boolean>(
    () =>
        !isSaving.value &&
        !atMaxColumns.value &&
        draftLabel.value.trim() !== '' &&
        draftExpression.value.trim() !== '' &&
        isCurrencyValid.value,
)

const existingFormulaDraft = computed<AiFormulaExistingDraft | null>(() => {
    if (draftLabel.value.trim() === '' && draftExpression.value.trim() === '') {
        return null
    }
    return {
        label: draftLabel.value.trim() || null,
        expression: draftExpression.value.trim() || null,
        format: draftFormat.value,
        decimals: isNumericOrMoney.value ? draftDecimals.value : null,
        currency_code: isMoneyFormat.value
            ? draftCurrencyCode.value.trim().toUpperCase() || null
            : null,
        prefix: draftPrefix.value.trim() || null,
        suffix: draftSuffix.value.trim() || null,
        sql_sortable: canToggleSqlSort.value ? draftSqlSortable.value : false,
    }
})

function onLabelInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        draftLabel.value = target.value.slice(0, 120)
    }
}

function onExpressionInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLTextAreaElement)) {
        return
    }
    draftExpression.value = target.value.slice(0, maxExpressionLength.value)
    isManuallyModified.value =
        currentProposal.value !== null &&
        draftExpression.value !== currentProposal.value.expression
}

function onFormatChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const nextFormat = target.value as FormulaOutputFormat
    draftFormat.value = nextFormat
    if (nextFormat !== 'number' && nextFormat !== 'money') {
        draftDecimals.value = null
    } else if (draftDecimals.value === null) {
        draftDecimals.value = 2
    }
}

function onDecimalsInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const raw = target.value.trim()
    if (raw === '') {
        draftDecimals.value = null
        return
    }
    const parsed = Number.parseInt(raw, 10)
    if (Number.isNaN(parsed)) {
        return
    }
    draftDecimals.value = Math.min(6, Math.max(0, parsed))
}

function onCurrencyInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        draftCurrencyCode.value = target.value.toUpperCase().slice(0, 3)
    }
}

function onPrefixInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        draftPrefix.value = target.value.slice(0, 16)
    }
}

function onSuffixInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        draftSuffix.value = target.value.slice(0, 16)
    }
}

function onSqlSortableChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        draftSqlSortable.value = target.checked
    }
}

function onPromptProposal(proposal: AiFormulaProposalResponse): void {
    applyProposalToDraft(proposal)
}

async function onSave(): Promise<void> {
    if (!canSave.value) {
        return
    }

    const normalizedCurrency = isMoneyFormat.value
        ? draftCurrencyCode.value.trim().toUpperCase() || 'USD'
        : null
    const normalizedPrefix = draftPrefix.value.trim()
    const normalizedSuffix = draftSuffix.value.trim()
    const normalizedDecimals = isNumericOrMoney.value ? draftDecimals.value : null
    const normalizedSortable = canToggleSqlSort.value ? draftSqlSortable.value : false

    const payload: FormulaSaveSetPayload = props.formulaId
        ? {
              operation: 'update_formula_column',
              formula_id: props.formulaId,
              label: draftLabel.value.trim(),
              expression: draftExpression.value.trim(),
              format: draftFormat.value,
              ...(normalizedDecimals !== null ? { decimals: normalizedDecimals } : {}),
              currency: normalizedCurrency,
              ...(normalizedCurrency !== null ? { currency_code: normalizedCurrency } : {}),
              prefix: normalizedPrefix !== '' ? normalizedPrefix : null,
              suffix: normalizedSuffix !== '' ? normalizedSuffix : null,
              sql_sortable: normalizedSortable,
          }
        : {
              operation: 'save_formula_column',
              label: draftLabel.value.trim(),
              expression: draftExpression.value.trim(),
              format: draftFormat.value,
              ...(normalizedDecimals !== null ? { decimals: normalizedDecimals } : {}),
              currency: normalizedCurrency,
              ...(normalizedCurrency !== null ? { currency_code: normalizedCurrency } : {}),
              prefix: normalizedPrefix !== '' ? normalizedPrefix : null,
              suffix: normalizedSuffix !== '' ? normalizedSuffix : null,
              sql_sortable: normalizedSortable,
          }

    isSaving.value = true
    try {
        const ok = await props.table.ai.saveFormulaProposal(payload)
        if (ok) {
            emit('saved')
            emit('close')
        }
    } finally {
        isSaving.value = false
    }
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-formula-modal
        class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
        @click.self="onCancel"
        @keydown.escape.prevent.stop="onCancel"
    >
        <div
            ref="dialogEl"
            role="dialog"
            aria-modal="true"
            :aria-labelledby="titleId"
            class="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-tabula border border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[props.ui?.modal, props.ui?.aiFormulaModal]"
        >
            <p class="sr-only" aria-live="polite">
                {{ readyAnnouncement }}
            </p>

            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex min-w-0 items-center gap-2">
                    <component :is="sparklesIcon" class="h-4 w-4 shrink-0 text-tabula-accent" />
                    <h3 :id="titleId" class="truncate text-base font-semibold">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.formula_modal_title') }}
                    </h3>
                </div>
                <button
                    type="button"
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_modal')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onCancel"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div class="flex-1 space-y-4 overflow-y-auto p-5">
                <TableAiFormulaPrompt
                    v-if="props.table.ai.canAuthorFormula.value"
                    :table="props.table"
                    :proposal="currentProposal"
                    :existing-formula="existingFormulaDraft"
                    :draft-label="draftLabel"
                    :manually-modified="isManuallyModified"
                    :ui="props.ui"
                    @proposal="onPromptProposal"
                />

                <div
                    v-if="!props.table.ai.canAuthorFormula.value && props.table.ai.formulaError.value"
                    role="alert"
                    data-tabula-ai-formula-error
                    class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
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

                <form class="space-y-4" @submit.prevent="onSave">
                    <div class="space-y-1.5">
                        <label
                            :for="labelInputId"
                            class="block text-xs font-medium text-tabula-muted"
                        >
                            Column Label
                        </label>
                        <input
                            :id="labelInputId"
                            type="text"
                            data-tabula-formula-label
                            :value="draftLabel"
                            maxlength="120"
                            required
                            class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @input="onLabelInput"
                        />
                    </div>

                    <div class="space-y-1.5">
                        <label
                            :for="expressionInputId"
                            class="block text-xs font-medium text-tabula-muted"
                        >
                            Formula Expression
                        </label>
                        <textarea
                            :id="expressionInputId"
                            data-tabula-formula-editor
                            :value="draftExpression"
                            :maxlength="maxExpressionLength"
                            rows="3"
                            required
                            class="w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-2 font-mono text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @input="onExpressionInput"
                        />
                    </div>

                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="space-y-1.5">
                            <label
                                :for="formatSelectId"
                                class="block text-xs font-medium text-tabula-muted"
                            >
                                Format
                            </label>
                            <select
                                :id="formatSelectId"
                                data-tabula-formula-format
                                :value="draftFormat"
                                class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="onFormatChange"
                            >
                                <option
                                    v-for="opt in FORMAT_OPTIONS"
                                    :key="opt.value"
                                    :value="opt.value"
                                >
                                    {{ opt.label }}
                                </option>
                            </select>
                        </div>

                        <div v-if="isNumericOrMoney" class="space-y-1.5">
                            <label
                                :for="decimalsInputId"
                                class="block text-xs font-medium text-tabula-muted"
                            >
                                Decimals
                            </label>
                            <input
                                :id="decimalsInputId"
                                type="number"
                                data-tabula-formula-decimals
                                :value="draftDecimals ?? ''"
                                min="0"
                                max="6"
                                class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @input="onDecimalsInput"
                            />
                        </div>

                        <div v-if="isMoneyFormat" class="space-y-1.5">
                            <label
                                :for="currencyInputId"
                                class="block text-xs font-medium text-tabula-muted"
                            >
                                Currency (ISO-4217)
                            </label>
                            <input
                                :id="currencyInputId"
                                type="text"
                                data-tabula-formula-currency
                                :value="draftCurrencyCode"
                                maxlength="3"
                                pattern="[A-Za-z]{3}"
                                class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs uppercase text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @input="onCurrencyInput"
                            />
                        </div>

                        <div class="space-y-1.5">
                            <label
                                :for="prefixInputId"
                                class="block text-xs font-medium text-tabula-muted"
                            >
                                Prefix
                            </label>
                            <input
                                :id="prefixInputId"
                                type="text"
                                data-tabula-formula-prefix
                                :value="draftPrefix"
                                maxlength="16"
                                class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @input="onPrefixInput"
                            />
                        </div>

                        <div class="space-y-1.5">
                            <label
                                :for="suffixInputId"
                                class="block text-xs font-medium text-tabula-muted"
                            >
                                Suffix
                            </label>
                            <input
                                :id="suffixInputId"
                                type="text"
                                data-tabula-formula-suffix
                                :value="draftSuffix"
                                maxlength="16"
                                class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @input="onSuffixInput"
                            />
                        </div>
                    </div>

                    <div class="flex items-start gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle/40 px-3 py-2">
                        <input
                            :id="sqlSortableInputId"
                            type="checkbox"
                            data-tabula-formula-sql-sortable
                            :checked="canToggleSqlSort && draftSqlSortable"
                            :disabled="!canToggleSqlSort"
                            class="mt-0.5 h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @change="onSqlSortableChange"
                        />
                        <div class="text-xs">
                            <label
                                :for="sqlSortableInputId"
                                class="font-medium text-tabula-text"
                            >
                                Enable SQL sorting
                            </label>
                            <p v-if="!canToggleSqlSort" class="text-[11px] text-tabula-muted">
                                {{ translate(props.table.schema.value, plugin.t, 'ai.formula_sql_disabled') }}
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center justify-end gap-2 border-t border-tabula-border pt-3">
                        <button
                            type="button"
                            data-tabula-formula-cancel
                            :disabled="isSaving"
                            class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3.5 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="onCancel"
                        >
                            {{ translate(props.table.schema.value, plugin.t, 'actions.cancel') }}
                        </button>
                        <button
                            type="button"
                            data-tabula-formula-save
                            :disabled="!canSave"
                            class="inline-flex min-h-9 items-center rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                            @click="onSave"
                        >
                            {{ isSaving ? translate(props.table.schema.value, plugin.t, 'actions.processing') : 'Save' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</template>
