<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { formatMoney, formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    AiWhatIfCurrencyResult,
    AiWhatIfOperation,
    AiWhatIfSimulationResponse,
    AiWhatIfSpecOverride,
    AiWhatIfSpecPayload,
} from '../types/wire'

const OPERATION_LABELS: Record<AiWhatIfOperation, string> = {
    discount_percent: 'Discount (%)',
    markup_percent: 'Markup (%)',
    multiply_percent: 'Scale (%)',
    add_constant: 'Add constant',
    set_constant: 'Set constant',
    cap_max: 'Cap max',
    floor_min: 'Floor min',
}

const props = defineProps<{
    table: UseServerTableReturn<TCells>
    open: boolean
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    close: []
    'apply-scope': []
    'handoff-batch-edit': [
        payload: { prompt: string; spec: AiWhatIfSpecPayload },
    ]
    'handoff-bulk-action': [
        payload: { prompt: string; spec: AiWhatIfSpecPayload },
    ]
}>()

const plugin = useTabulaContext()
const closeIcon = computed(() => resolveIcon('x', plugin.icons))
const slidersIcon = computed(() => resolveIcon('sliders', plugin.icons))
const lockIcon = computed(() => resolveIcon('lock', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const filterIcon = computed(() => resolveIcon('filter', plugin.icons))
const undoIcon = computed(() => resolveIcon('arrowUturnLeft', plugin.icons))
const infoIcon = computed(() => resolveIcon('info', plugin.icons))

const drawerRef = useTemplateRef<HTMLElement>('drawerEl')
const localPrompt = shallowRef(props.table.ai.whatIfPrompt.value)
const tweakValue = shallowRef('')
const tweakGroupBy = shallowRef('')

useDialogFocusTrap(
    computed(() => props.open),
    drawerRef,
    () => emit('close'),
)

watch(
    () => props.open,
    (isOpen) => {
        props.table.registerActiveOverlay('ai-what-if', isOpen)
    },
    { immediate: true },
)

onScopeDispose(() => {
    props.table.registerActiveOverlay('ai-what-if', false)
})

watch(
    () => props.table.ai.whatIfPrompt.value,
    (nextPrompt) => {
        if (nextPrompt !== localPrompt.value) {
            localPrompt.value = nextPrompt
        }
    },
    { immediate: true, flush: 'sync' },
)

const result = computed(() => props.table.ai.whatIfResult.value)
const isLoading = computed(() => props.table.ai.whatIfStatus.value === 'loading')
const maxPromptLength = computed<number>(
    () => props.table.schema.value.ai?.max_prompt_length ?? 500,
)
const examplePrompts = computed<readonly string[]>(
    () => props.table.schema.value.ai?.what_if_example_prompts ?? [],
)

watch(
    result,
    (nextResult) => {
        if (nextResult !== null) {
            tweakValue.value = String(nextResult.spec.value)
            tweakGroupBy.value = nextResult.spec.group_by ?? ''
        }
    },
    { immediate: true },
)

const parsedTweakValue = computed<number | null>(() => {
    const trimmed = tweakValue.value.trim()
    if (trimmed === '') {
        return null
    }
    const parsed = Number(trimmed)
    return Number.isFinite(parsed) ? parsed : null
})

const canSubmitTweak = computed<boolean>(
    () => result.value !== null && parsedTweakValue.value !== null && !isLoading.value,
)

const showAppliedUndoBanner = computed<boolean>(
    () =>
        props.table.ai.queryStatus.value === 'applied' &&
        props.table.ai.previousStateSnapshot.value !== null,
)

const liveAnnouncement = computed<string>(() => {
    const schema = props.table.schema.value
    if (isLoading.value) {
        return translate(schema, plugin.t, 'ai.what_if_loading')
    }
    if (props.table.ai.whatIfError.value) {
        return props.table.ai.whatIfError.value
    }
    if (result.value !== null) {
        const label = result.value.scenario_label || result.value.explanation
        return `${label} (${result.value.evaluated_rows} rows evaluated)`
    }
    return ''
})

function formatMetricValue(
    decimalValue: string,
    entry: AiWhatIfCurrencyResult,
    simResult: AiWhatIfSimulationResponse,
    isDelta = false,
): string {
    const schema = props.table.schema.value
    const fmt = simResult.target_format
    const locale = fmt.locale ?? schema.locale
    const numeric = Number(decimalValue)
    const signPrefix = isDelta && Number.isFinite(numeric) && numeric > 0 ? '+' : ''

    if (simResult.target_kind === 'money' && entry.currency !== null && entry.currency !== '') {
        try {
            const formatted = formatMoney(
                decimalValue,
                entry.currency,
                {
                    locale,
                    timezone: schema.timezone,
                    inCents: false,
                },
                plugin.formatters,
            )
            return signPrefix !== '' && !formatted.startsWith('+')
                ? `${signPrefix}${formatted}`
                : formatted
        } catch {
            const fallback = formatNumber(
                decimalValue,
                {
                    locale,
                    timezone: schema.timezone,
                    decimals: entry.exponent,
                },
                plugin.formatters,
            )
            return `${signPrefix}${entry.currency} ${fallback}`
        }
    }

    const resolvedSuffix =
        fmt.suffix !== null && fmt.suffix !== ''
            ? fmt.suffix
            : fmt.unit !== null && fmt.unit !== ''
              ? ` ${fmt.unit}`
              : undefined

    const formatted = formatNumber(
        decimalValue,
        {
            locale,
            timezone: schema.timezone,
            decimals: fmt.decimals,
            ...(fmt.prefix !== null && fmt.prefix !== '' ? { prefix: fmt.prefix } : {}),
            ...(resolvedSuffix !== undefined ? { suffix: resolvedSuffix } : {}),
        },
        plugin.formatters,
    )
    return signPrefix !== '' && !formatted.startsWith('+')
        ? `${signPrefix}${formatted}`
        : formatted
}

function formatDeltaPercent(pct: number | null): string {
    if (pct === null || !Number.isFinite(pct)) {
        return '—'
    }
    const prefix = pct > 0 ? '+' : ''
    const clean = pct.toFixed(2).replace(/\.?0+$/, '')
    return `${prefix}${clean}%`
}

function deltaToneClass(deltaRaw: number): string {
    if (deltaRaw > 0) {
        return 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300'
    }
    if (deltaRaw < 0) {
        return 'bg-rose-50 text-rose-700 dark:bg-rose-950/50 dark:text-rose-300'
    }
    return 'bg-tabula-surface-subtle text-tabula-muted'
}

function onPromptInput(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLInputElement)) {
        return
    }
    const maxLen = maxPromptLength.value
    const value = maxLen > 0 && target.value.length > maxLen
        ? target.value.slice(0, maxLen)
        : target.value
    if (value !== target.value) {
        target.value = value
    }
    localPrompt.value = value
    props.table.ai.setWhatIfPrompt(value)
}

function onSubmitPrompt(): void {
    if (localPrompt.value.trim() === '' || isLoading.value) {
        return
    }
    void props.table.ai.submitWhatIfSimulation(localPrompt.value)
}

function onSelectExample(example: string): void {
    if (isLoading.value) {
        return
    }
    const maxLen = maxPromptLength.value
    const clamped = maxLen > 0 && example.length > maxLen ? example.slice(0, maxLen) : example
    localPrompt.value = clamped
    props.table.ai.setWhatIfPrompt(clamped)
    void props.table.ai.submitWhatIfSimulation(clamped)
}

function onTweakValueInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        tweakValue.value = target.value
    }
}

function onTweakGroupChange(event: Event): void {
    const target = event.target
    if (target instanceof HTMLSelectElement) {
        tweakGroupBy.value = target.value
    }
}

function onRecalculate(): void {
    const current = result.value
    const nextVal = parsedTweakValue.value
    if (!current || nextVal === null || isLoading.value) {
        return
    }
    const nextGroupBy = tweakGroupBy.value.trim() === '' ? null : tweakGroupBy.value
    const override: AiWhatIfSpecOverride = {
        target_column: current.spec.target_column,
        operation: current.spec.operation,
        value: nextVal,
        clamp_min: current.spec.clamp_min ?? null,
        clamp_max: current.spec.clamp_max ?? null,
        scope_application: current.spec.scope_application,
        scope_patch: current.spec.scope_patch,
        group_by: nextGroupBy,
        ...(nextVal === current.spec.value && current.scenario_label !== ''
            ? { scenario_label: current.scenario_label }
            : {}),
    }
    void props.table.ai.recalculateWhatIfSimulation(override)
}

function onApplyScope(): void {
    emit('apply-scope')
}

function onHandoffBatchEdit(): void {
    const current = result.value
    if (!current || !current.handoffs.batch_edit.available) {
        return
    }
    emit('handoff-batch-edit', {
        prompt: current.handoffs.batch_edit.prompt ?? current.scenario_label,
        spec: current.spec,
    })
}

function onHandoffBulkAction(): void {
    const current = result.value
    if (!current || !current.handoffs.bulk_action.available) {
        return
    }
    emit('handoff-bulk-action', {
        prompt: current.handoffs.bulk_action.prompt ?? current.scenario_label,
        spec: current.spec,
    })
}
</script>

<template>
    <div
        v-if="props.open"
        data-tabula-ai-what-if-backdrop
        class="fixed inset-0 z-50 flex justify-end bg-slate-950/50"
        @click.self="emit('close')"
        @keydown.escape.prevent.stop="emit('close')"
    >
        <div
            ref="drawerEl"
            role="dialog"
            aria-modal="true"
            aria-labelledby="tabula-ai-what-if-title"
            data-tabula-ai-what-if-drawer
            class="flex h-full w-full max-w-2xl flex-col border-s border-tabula-border bg-tabula-surface text-start text-tabula-text shadow-xl"
            :class="[props.ui?.modal, props.ui?.aiWhatIfDrawer]"
        >
            <p class="sr-only" aria-live="polite" data-tabula-ai-what-if-live>
                {{ liveAnnouncement }}
            </p>

            <div class="flex items-center justify-between gap-3 border-b border-tabula-border px-5 py-3.5">
                <div class="flex min-w-0 items-center gap-2">
                    <component :is="slidersIcon" class="h-4 w-4 shrink-0 text-tabula-accent" />
                    <h3 id="tabula-ai-what-if-title" class="truncate text-base font-semibold">
                        {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_title') }}
                    </h3>
                </div>
                <button
                    type="button"
                    data-tabula-ai-what-if-close
                    :aria-label="translate(props.table.schema.value, plugin.t, 'accessibility.close_drawer')"
                    class="inline-flex min-h-8 min-w-8 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="emit('close')"
                >
                    <component :is="closeIcon" class="h-4 w-4" />
                </button>
            </div>

            <div class="border-b border-tabula-border bg-tabula-surface-subtle/50 px-5 py-2.5">
                <span
                    data-tabula-ai-what-if-readonly-badge
                    class="inline-flex items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-[11px] font-medium text-tabula-muted"
                >
                    <component :is="lockIcon" class="h-3 w-3 shrink-0 text-tabula-accent" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.what_if_readonly_badge') }}</span>
                </span>
            </div>

            <div class="flex-1 space-y-4 overflow-y-auto p-5">
                <form class="flex flex-wrap items-center gap-2" @submit.prevent="onSubmitPrompt">
                    <div class="relative min-w-56 flex-1">
                        <input
                            type="text"
                            data-tabula-ai-what-if-prompt-input
                            :value="localPrompt"
                            :maxlength="maxPromptLength"
                            :placeholder="
                                translate(props.table.schema.value, plugin.t, 'ai.what_if_placeholder')
                            "
                            :aria-label="
                                translate(props.table.schema.value, plugin.t, 'ai.what_if_placeholder')
                            "
                            class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-3 pe-16 py-1.5 text-xs text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @input="onPromptInput"
                        />
                        <span
                            data-tabula-ai-what-if-char-count
                            class="pointer-events-none absolute inset-y-0 end-0 flex items-center pe-2.5 text-[11px] tabular-nums text-tabula-muted"
                        >
                            {{ localPrompt.length }}/{{ maxPromptLength }}
                        </span>
                    </div>

                    <button
                        v-if="isLoading"
                        type="button"
                        data-tabula-ai-what-if-cancel
                        class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="props.table.ai.cancelAiRequests()"
                    >
                        {{ translate(props.table.schema.value, plugin.t, 'ai.cancel') }}
                    </button>
                    <button
                        v-else
                        type="submit"
                        data-tabula-ai-what-if-submit
                        :disabled="localPrompt.trim() === ''"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    >
                        <component :is="slidersIcon" class="h-3.5 w-3.5" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'ai.what_if_label') }}</span>
                    </button>
                </form>

                <div
                    v-if="examplePrompts.length > 0"
                    class="flex flex-wrap items-center gap-1.5"
                >
                    <button
                        v-for="example in examplePrompts"
                        :key="example"
                        type="button"
                        data-tabula-ai-what-if-example
                        :disabled="isLoading"
                        class="inline-flex min-h-7 items-center rounded-full border border-tabula-border bg-tabula-surface px-2.5 py-0.5 text-start text-xs text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onSelectExample(example)"
                    >
                        {{ example }}
                    </button>
                </div>

                <p
                    v-if="isLoading"
                    role="status"
                    data-tabula-ai-what-if-loading
                    class="text-xs text-tabula-muted"
                >
                    {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_loading') }}
                </p>

                <div
                    v-if="props.table.ai.whatIfError.value"
                    role="alert"
                    data-tabula-ai-what-if-error
                    class="rounded-md border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-tabula-danger dark:border-rose-800/70 dark:bg-rose-950/40"
                >
                    <p class="font-medium">
                        {{ props.table.ai.whatIfError.value }}
                    </p>
                    <p
                        v-if="props.table.ai.whatIfErrorDetail.value"
                        data-tabula-ai-what-if-error-detail
                        class="mt-1 break-words font-mono text-[11px] opacity-90"
                    >
                        {{ props.table.ai.whatIfErrorDetail.value }}
                    </p>
                </div>

                <div v-if="result !== null" class="space-y-4">
                    <div
                        v-if="result.truncated"
                        role="status"
                        data-tabula-ai-what-if-truncated-warning
                        class="flex items-start gap-2 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>
                            {{
                                translate(props.table.schema.value, plugin.t, 'ai.what_if_truncated_warning', {
                                    cap: result.truncation_cap ?? result.evaluated_rows,
                                })
                            }}
                        </span>
                    </div>

                    <div
                        v-if="result.dropped_fields.length > 0 || result.ambiguities.length > 0"
                        class="space-y-1 rounded-md border border-amber-300 bg-amber-50/80 px-3 py-2 text-xs text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                    >
                        <p v-if="result.dropped_fields.length > 0" class="flex items-start gap-1.5 font-medium">
                            <component :is="alertIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                            <span>
                                {{
                                    translate(props.table.schema.value, plugin.t, 'ai.dropped_fields_notice', {
                                        fields: result.dropped_fields.join(', '),
                                    })
                                }}
                            </span>
                        </p>
                        <ul v-if="result.ambiguities.length > 0" class="list-disc space-y-0.5 ps-5">
                            <li v-for="(amb, idx) in result.ambiguities" :key="idx">
                                {{ amb }}
                            </li>
                        </ul>
                    </div>

                    <div class="rounded-tabula border border-tabula-border bg-tabula-surface-subtle/60 p-3.5">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0 flex-1 space-y-1">
                                <h4 class="text-sm font-semibold text-tabula-text">
                                    {{ result.scenario_label || result.target_column_label }}
                                </h4>
                                <p v-if="result.explanation" class="text-xs text-tabula-muted">
                                    {{ result.explanation }}
                                </p>
                            </div>
                            <div class="flex shrink-0 flex-wrap items-center gap-1.5">
                                <span
                                    class="inline-flex items-center rounded-full bg-tabula-accent/15 px-2 py-0.5 text-[11px] font-medium text-tabula-accent"
                                >
                                    {{
                                        translate(props.table.schema.value, plugin.t, 'ai.confidence', {
                                            percent: Math.round(result.confidence * 100),
                                        })
                                    }}
                                </span>
                                <span
                                    class="inline-flex items-center rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] font-medium text-tabula-muted"
                                >
                                    {{ result.spec.scope_application === 'full_table' ? 'Full table' : 'Active view' }}
                                </span>
                            </div>
                        </div>

                        <div
                            v-if="result.spec.scope_chips.length > 0"
                            class="mt-2.5 flex flex-wrap items-center gap-1.5"
                        >
                            <span
                                v-for="chip in result.spec.scope_chips"
                                :key="`${chip.type}:${chip.key}:${chip.value_label}`"
                                class="inline-flex items-center gap-1 rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] text-tabula-text"
                            >
                                <span class="text-tabula-muted">{{ chip.label }}:</span>
                                <span class="font-medium">{{ chip.value_label }}</span>
                            </span>
                        </div>
                    </div>

                    <form
                        data-tabula-ai-what-if-tweak-bar
                        class="flex flex-wrap items-end gap-2.5 rounded-tabula border border-tabula-border bg-tabula-surface p-3"
                        @submit.prevent="onRecalculate"
                    >
                        <label class="flex min-w-36 flex-1 flex-col gap-1 text-[11px] font-medium text-tabula-muted">
                            <span>
                                {{ result.target_column_label }} · {{ OPERATION_LABELS[result.spec.operation] }}
                            </span>
                            <input
                                type="number"
                                step="any"
                                data-tabula-ai-what-if-value-input
                                :value="tweakValue"
                                class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs tabular-nums text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @input="onTweakValueInput"
                            />
                        </label>

                        <label
                            v-if="result.spec.available_dimensions.length > 0"
                            class="flex min-w-36 flex-1 flex-col gap-1 text-[11px] font-medium text-tabula-muted"
                        >
                            <span>{{ translate(props.table.schema.value, plugin.t, 'group_by.label') }}</span>
                            <select
                                data-tabula-ai-what-if-group-select
                                :value="tweakGroupBy"
                                class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @change="onTweakGroupChange"
                            >
                                <option value="">
                                    {{ translate(props.table.schema.value, plugin.t, 'group_by.none') }}
                                </option>
                                <option
                                    v-for="dim in result.spec.available_dimensions"
                                    :key="dim.key"
                                    :value="dim.key"
                                >
                                    {{ dim.label }}
                                </option>
                            </select>
                        </label>

                        <button
                            type="submit"
                            data-tabula-ai-what-if-recalculate
                            :disabled="!canSubmitTweak"
                            class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface-subtle px-3 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        >
                            <component :is="refreshIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'ai.what_if_recalculate') }}</span>
                        </button>
                    </form>

                    <div
                        v-if="result.multi_currency"
                        data-tabula-ai-what-if-multi-currency-notice
                        class="flex items-start gap-2 rounded-md border border-sky-200 bg-sky-50/70 px-3 py-2 text-xs text-sky-900 dark:border-sky-800/70 dark:bg-sky-950/30 dark:text-sky-200"
                    >
                        <component :is="infoIcon" class="mt-0.5 h-3.5 w-3.5 shrink-0" />
                        <span>{{ translate(props.table.schema.value, plugin.t, 'ai.what_if_multi_currency_notice') }}</span>
                    </div>

                    <p
                        v-if="result.currencies.length === 0"
                        class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 px-3 py-4 text-center text-xs text-tabula-muted"
                    >
                        0 matching rows in this scope.
                    </p>

                    <div
                        v-for="entry in result.currencies"
                        :key="entry.currency ?? 'numeric'"
                        :data-tabula-ai-what-if-currency-card="entry.currency ?? 'numeric'"
                        class="space-y-3 rounded-tabula border border-tabula-border bg-tabula-surface p-3.5 shadow-2xs"
                    >
                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-tabula-border pb-2">
                            <span class="text-xs font-semibold text-tabula-text">
                                {{ entry.currency ?? result.target_column_label }}
                            </span>
                            <div class="flex flex-wrap items-center gap-2 text-[11px] tabular-nums text-tabula-muted">
                                <span>
                                    {{ entry.affected_rows }} / {{ entry.total_rows }} affected
                                </span>
                                <span v-if="entry.unaffected_rows > 0">
                                    · {{ entry.unaffected_rows }} unchanged
                                </span>
                                <span v-if="entry.null_target_rows > 0">
                                    · {{ entry.null_target_rows }} null
                                </span>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-2.5">
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                                    {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_overall') }}
                                </p>
                                <dl class="mt-1.5 space-y-1 text-xs">
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-tabula-muted">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_before') }}
                                        </dt>
                                        <dd class="font-mono font-medium tabular-nums text-tabula-text">
                                            {{ formatMetricValue(entry.overall.before, entry, result) }}
                                        </dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-tabula-muted">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_after') }}
                                        </dt>
                                        <dd class="font-mono font-semibold tabular-nums text-tabula-text">
                                            {{ formatMetricValue(entry.overall.after, entry, result) }}
                                        </dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2 border-t border-tabula-border/60 pt-1">
                                        <dt class="text-tabula-muted">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_delta') }}
                                        </dt>
                                        <dd class="flex items-center gap-1.5 font-mono font-semibold tabular-nums">
                                            <span>{{ formatMetricValue(entry.overall.delta, entry, result, true) }}</span>
                                            <span
                                                class="rounded px-1.5 py-0.5 text-[10px] font-semibold"
                                                :class="deltaToneClass(entry.overall.delta_raw)"
                                            >
                                                {{ formatDeltaPercent(entry.overall.delta_percent) }}
                                            </span>
                                        </dd>
                                    </div>
                                </dl>
                            </div>

                            <div class="rounded-md border border-tabula-border bg-tabula-surface-subtle/50 p-2.5">
                                <p class="text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                                    {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_affected_subset') }}
                                </p>
                                <dl class="mt-1.5 space-y-1 text-xs">
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-tabula-muted">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_before') }}
                                        </dt>
                                        <dd class="font-mono font-medium tabular-nums text-tabula-text">
                                            {{ formatMetricValue(entry.affected_subset.before, entry, result) }}
                                        </dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2">
                                        <dt class="text-tabula-muted">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_after') }}
                                        </dt>
                                        <dd class="font-mono font-semibold tabular-nums text-tabula-text">
                                            {{ formatMetricValue(entry.affected_subset.after, entry, result) }}
                                        </dd>
                                    </div>
                                    <div class="flex items-center justify-between gap-2 border-t border-tabula-border/60 pt-1">
                                        <dt class="text-tabula-muted">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_delta') }}
                                        </dt>
                                        <dd class="flex items-center gap-1.5 font-mono font-semibold tabular-nums">
                                            <span>{{ formatMetricValue(entry.affected_subset.delta, entry, result, true) }}</span>
                                            <span
                                                class="rounded px-1.5 py-0.5 text-[10px] font-semibold"
                                                :class="deltaToneClass(entry.affected_subset.delta_raw)"
                                            >
                                                {{ formatDeltaPercent(entry.affected_subset.delta_percent) }}
                                            </span>
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        </div>

                        <div v-if="entry.groups.length > 0" class="overflow-x-auto">
                            <table
                                data-tabula-ai-what-if-breakdown-table
                                class="w-full border-collapse text-xs"
                            >
                                <thead>
                                    <tr class="border-b border-tabula-border text-[11px] font-medium text-tabula-muted">
                                        <th scope="col" class="py-1.5 pe-2 text-start">
                                            {{ result.group_by?.label ?? 'Group' }}
                                        </th>
                                        <th scope="col" class="px-2 py-1.5 text-end">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_affected_subset') }}
                                        </th>
                                        <th scope="col" class="px-2 py-1.5 text-end">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_before') }}
                                        </th>
                                        <th scope="col" class="px-2 py-1.5 text-end">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_after') }}
                                        </th>
                                        <th scope="col" class="py-1.5 ps-2 text-end">
                                            {{ translate(props.table.schema.value, plugin.t, 'ai.what_if_delta') }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-tabula-border/60">
                                    <tr
                                        v-for="group in entry.groups"
                                        :key="group.key"
                                        :data-tabula-ai-what-if-group-row="group.key"
                                    >
                                        <td
                                            class="py-1.5 pe-2 text-start font-medium"
                                            :class="group.is_other ? 'italic text-tabula-muted' : 'text-tabula-text'"
                                        >
                                            {{ group.label || (group.is_other ? translate(props.table.schema.value, plugin.t, 'ai.what_if_other_group') : group.key) }}
                                        </td>
                                        <td class="px-2 py-1.5 text-end font-mono tabular-nums text-tabula-muted">
                                            {{ group.affected_rows }}/{{ group.total_rows }}
                                        </td>
                                        <td class="px-2 py-1.5 text-end font-mono tabular-nums text-tabula-text">
                                            {{ formatMetricValue(group.overall.before, entry, result) }}
                                        </td>
                                        <td class="px-2 py-1.5 text-end font-mono tabular-nums text-tabula-text">
                                            {{ formatMetricValue(group.overall.after, entry, result) }}
                                        </td>
                                        <td class="py-1.5 ps-2 text-end font-mono font-medium tabular-nums">
                                            <span>{{ formatMetricValue(group.overall.delta, entry, result, true) }}</span>
                                            <span class="ms-1 text-[10px] text-tabula-muted">
                                                ({{ formatDeltaPercent(group.overall.delta_percent) }})
                                            </span>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div
                        v-if="showAppliedUndoBanner"
                        data-tabula-ai-what-if-applied-banner
                        class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-tabula-border bg-tabula-surface-subtle px-3 py-2 text-xs"
                    >
                        <span class="font-medium text-tabula-text">
                            {{ translate(props.table.schema.value, plugin.t, 'ai.applied_notice') }}
                        </span>
                        <button
                            type="button"
                            data-tabula-ai-what-if-undo
                            class="inline-flex min-h-8 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="props.table.ai.undoLastAiQuery()"
                        >
                            <component :is="undoIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                            <span>{{ translate(props.table.schema.value, plugin.t, 'ai.undo') }}</span>
                        </button>
                    </div>
                </div>
            </div>

            <div
                v-if="
                    result !== null &&
                    (result.handoffs.filter_view.available ||
                        result.handoffs.batch_edit.available === true ||
                        result.handoffs.bulk_action.available === true)
                "
                class="flex flex-wrap items-center justify-end gap-2 border-t border-tabula-border bg-tabula-surface-subtle/50 px-5 py-3"
            >
                <button
                    v-if="result.handoffs.filter_view.available"
                    type="button"
                    data-tabula-ai-what-if-apply-scope
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onApplyScope"
                >
                    <component :is="filterIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.what_if_filter_affected') }}</span>
                </button>

                <button
                    v-if="result.handoffs.batch_edit.available === true"
                    type="button"
                    data-tabula-ai-what-if-handoff-batch-edit
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onHandoffBatchEdit"
                >
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.what_if_handoff_batch_edit') }}</span>
                </button>

                <button
                    v-if="result.handoffs.bulk_action.available === true"
                    type="button"
                    data-tabula-ai-what-if-handoff-bulk-action
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3 py-1.5 text-xs font-medium text-white hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onHandoffBulkAction"
                >
                    <span>{{ translate(props.table.schema.value, plugin.t, 'ai.what_if_handoff_bulk_action') }}</span>
                </button>
            </div>
        </div>
    </div>
</template>
