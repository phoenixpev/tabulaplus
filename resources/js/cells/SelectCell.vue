<script setup lang="ts">
import { computed, nextTick, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { useCellBatchState } from '../composables/useCellBatchState'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'
import {
    normalizeSelectOptions,
    resolveOptionLabel,
    resolveOptionTone,
    type SelectCellOption,
    type SelectedDisplayItem,
} from '../utils/cellOptions'
import { handleMenuKeydown, handleMenuTriggerKeydown } from '../utils/menuKeyboard'
import { BADGE_TONE_CLASSES } from '../utils/styles'
import CellDirtyDiffStrip from './CellDirtyDiffStrip.vue'
import SelectCellOverflowModal from './SelectCellOverflowModal.vue'
import { useTabulaCellEnv } from './cellEnv'

interface SelectCellProps {
    colors?: Record<string, SemanticTone> | undefined
    labels?: Record<string, string> | undefined
    default_tone?: SemanticTone | undefined
    nullable?: boolean | undefined
    multiple?: boolean | undefined
    placeholder?: string | null | undefined
    options?: readonly SelectCellOption[] | undefined
    max_visible_tags?: number | null | undefined
    modal_title?: string | null | undefined
}

const props = defineProps<
    CellComponentProps<string | number | readonly (string | number)[] | null, SelectCellProps>
>()
const env = useTabulaCellEnv()

const isOpen = shallowRef(false)
const isModalOpen = shallowRef(false)
const rootRef = useTemplateRef<HTMLElement>('selectRootEl')
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl')
const overflowTriggerEl = useTemplateRef<HTMLButtonElement>('overflowTriggerEl')
const listboxEl = useTemplateRef<HTMLElement>('listboxEl')
const overflowModalRef = useTemplateRef<InstanceType<typeof SelectCellOverflowModal>>('overflowModalEl')
const listboxId = useId()

const isMultiple = computed(() => props.componentProps.multiple === true)
const {
    canInteract: canUpdate,
    stagedEntry,
    isDirty,
    isAiStaged,
    effectiveValue,
    commitOrStage,
} = useCellBatchState(props, env, 'update')

const rawKey = computed(() => {
    if (
        isMultiple.value ||
        effectiveValue.value === null ||
        effectiveValue.value === undefined ||
        Array.isArray(effectiveValue.value)
    ) {
        return ''
    }
    return String(effectiveValue.value)
})

const rawRowOptions = computed<unknown>(
    () =>
        props.rowProps?.['options'] ??
        props.row._component_props?.[props.column.key]?.['options'],
)

const hasRowOptions = computed(() => rawRowOptions.value !== undefined)

const optionsList = computed<readonly SelectCellOption[]>(() =>
    hasRowOptions.value
        ? normalizeSelectOptions(rawRowOptions.value)
        : normalizeSelectOptions(props.componentProps.options),
)

const optionMap = computed(() => {
    const map = new Map<string, SelectCellOption>()
    for (const option of optionsList.value) {
        map.set(option.value, option)
    }
    return map
})

function resolveLabel(value: string): string {
    return resolveOptionLabel(value, optionMap.value, hasRowOptions.value, props.componentProps.labels)
}

function resolveTone(value: string): SemanticTone {
    return resolveOptionTone(
        value,
        optionMap.value,
        hasRowOptions.value,
        props.componentProps.colors,
        props.componentProps.default_tone ?? 'neutral',
    )
}

const displayLabel = computed(() => {
    if (rawKey.value === '') {
        return props.componentProps.placeholder ?? '—'
    }
    return resolveLabel(rawKey.value)
})

const fallbackToneClass = computed(() => {
    if (rawKey.value === '') {
        return BADGE_TONE_CLASSES.muted
    }
    const tone = resolveTone(rawKey.value)
    return BADGE_TONE_CLASSES[tone] ?? BADGE_TONE_CLASSES.neutral
})

function normalizeMultiValues(raw: unknown): string[] {
    if (raw === null || raw === undefined) {
        return []
    }
    const items: readonly unknown[] = Array.isArray(raw) ? raw : [raw]
    const seen = new Set<string>()
    const normalized: string[] = []
    for (const item of items) {
        if (item === null || item === undefined) {
            continue
        }
        const value = String(item)
        if (value === '' || seen.has(value)) {
            continue
        }
        seen.add(value)
        normalized.push(value)
    }
    return normalized
}

const selectedValues = computed<readonly string[]>(() => {
    if (!isMultiple.value) {
        return []
    }
    return normalizeMultiValues(effectiveValue.value)
})

function formatSelectDisplay(val: unknown): string {
    if (isMultiple.value) {
        const list = normalizeMultiValues(val)
        return list.length === 0
            ? (props.componentProps.placeholder ?? '—')
            : list.map((item) => resolveLabel(item)).join(', ')
    }
    if (val === null || val === undefined || val === '' || Array.isArray(val)) {
        return props.componentProps.placeholder ?? '—'
    }
    return resolveLabel(String(val))
}

const beforeDisplay = computed(
    () => stagedEntry.value?.currentDisplay ?? formatSelectDisplay(stagedEntry.value?.originalValue),
)
const afterDisplay = computed(
    () => stagedEntry.value?.proposedDisplay ?? formatSelectDisplay(effectiveValue.value),
)
const showDiffStrip = computed(
    () =>
        isDirty.value &&
        stagedEntry.value !== undefined &&
        stagedEntry.value.originalValue !== undefined,
)

const selectedSet = computed(() => new Set(selectedValues.value))

const selectedItems = computed<readonly SelectedDisplayItem[]>(() =>
    selectedValues.value.map((val) => {
        const label = resolveLabel(val)
        const tone = resolveTone(val)
        const toneClass = BADGE_TONE_CLASSES[tone] ?? BADGE_TONE_CLASSES.neutral
        return { value: val, label, toneClass }
    }),
)

const maxVisibleTags = computed<number | null>(() => {
    if (!isMultiple.value) {
        return null
    }
    const raw = props.componentProps.max_visible_tags
    if (raw === null) {
        return null
    }
    if (typeof raw === 'number' && Number.isFinite(raw)) {
        return Math.max(1, Math.floor(raw))
    }
    return 3
})

const visibleSelectedItems = computed<readonly SelectedDisplayItem[]>(() => {
    if (maxVisibleTags.value === null) {
        return selectedItems.value
    }
    return selectedItems.value.slice(0, maxVisibleTags.value)
})

const overflowCount = computed<number>(() => {
    if (maxVisibleTags.value === null) {
        return 0
    }
    return Math.max(0, selectedItems.value.length - maxVisibleTags.value)
})

const modalTitle = computed(() => props.componentProps.modal_title?.trim() || props.column.label)

const chevronDownIcon = computed(() => resolveIcon('chevronDown', env.icons))
const checkIcon = computed(() => resolveIcon('check', env.icons))

function isSelected(value: string): boolean {
    return selectedSet.value.has(value)
}

function closeAndFocusTrigger(): void {
    isOpen.value = false
    triggerEl.value?.focus()
}

function handleRootFocusOut(event: FocusEvent): void {
    if (!isOpen.value) {
        return
    }
    const nextTarget = event.relatedTarget
    if (nextTarget instanceof Node && !rootRef.value?.contains(nextTarget)) {
        isOpen.value = false
    }
}

useOutsideDismiss(isOpen, {
    capture: true,
    listenFocusIn: true,
    isInside: (target) => target instanceof Node && (rootRef.value?.contains(target) ?? false),
    onDismiss: (reason, event) => {
        if (reason === 'escape') {
            event.preventDefault()
            closeAndFocusTrigger()
            return
        }
        isOpen.value = false
    },
})

watch(
    () => [props.row._key, canUpdate.value, isMultiple.value] as const,
    () => {
        isOpen.value = false
        isModalOpen.value = false
    },
)

function toggleOpen(): void {
    if (!canUpdate.value || props.isBusy || !isMultiple.value) {
        return
    }
    isOpen.value = !isOpen.value
}

async function onTriggerKeydown(event: KeyboardEvent): Promise<void> {
    if (
        (event.key === 'ArrowDown' || event.key === 'ArrowUp') &&
        (!canUpdate.value || props.isBusy)
    ) {
        return
    }
    await handleMenuTriggerKeydown(event, {
        isOpen: isOpen.value,
        open: () => {
            isOpen.value = true
        },
        close: closeAndFocusTrigger,
        waitForRender: nextTick,
        resolveMenu: () => listboxEl.value,
        itemSelector: '[role="option"]:not(:disabled)',
        stopPropagationOnNav: true,
    })
}

function onOptionKeydown(event: KeyboardEvent, index: number): void {
    handleMenuKeydown(event, {
        closeMenu: closeAndFocusTrigger,
        container: listboxEl.value,
        itemSelector: '[role="option"]:not(:disabled)',
        fallbackIndex: index,
        stopPropagationOnNav: true,
        closeOnTab: false,
        focusTriggerOnEscape: false,
    })
}

async function commitUpdate(
    nextValue: string | string[] | null,
    onRevert?: () => void,
): Promise<void> {
    await commitOrStage(nextValue, {
        onCancelled: onRevert,
        onError: () => {
            onRevert?.()
        },
    })
}

async function onToggleOption(optionValue: string): Promise<void> {
    if (!canUpdate.value || props.isBusy) {
        return
    }
    const nextValues = selectedSet.value.has(optionValue)
        ? selectedValues.value.filter((item) => item !== optionValue)
        : [...selectedValues.value, optionValue]

    await commitUpdate(nextValues)
}

function openModal(): void {
    isOpen.value = false
    isModalOpen.value = true
}

async function closeModal(): Promise<void> {
    if (!isModalOpen.value) {
        return
    }
    isModalOpen.value = false
    await nextTick()
    if (overflowTriggerEl.value?.isConnected) {
        overflowTriggerEl.value.focus()
    } else if (triggerEl.value?.isConnected) {
        triggerEl.value.focus()
    }
}

async function removeSelectedValue(value: string, restoreInlineTriggerFocus = true): Promise<void> {
    if (!canUpdate.value || props.isBusy) {
        return
    }
    await commitUpdate(selectedValues.value.filter((item) => item !== value))
    await nextTick()
    if (restoreInlineTriggerFocus) {
        triggerEl.value?.focus()
        return
    }
    overflowModalRef.value?.ensureFocusInside()
}

async function onChange(event: Event): Promise<void> {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const nextValue = target.value === '' && props.componentProps.nullable ? null : target.value
    await commitUpdate(nextValue, () => {
        target.value = rawKey.value
    })
}
</script>

<template>
    <div
        class="flex flex-col gap-1"
        :data-tabula-cell-dirty="isDirty ? 'true' : undefined"
        :data-tabula-cell-ai-staged="isAiStaged ? 'true' : undefined"
        :class="isDirty ? 'rounded ring-2 ring-amber-400/70 bg-amber-50/40 dark:bg-amber-950/20' : ''"
    >
        <template v-if="isMultiple">
            <div
                v-if="canUpdate"
                ref="selectRootEl"
                data-tabula-stop-row-click
                class="relative"
                @focusout="handleRootFocusOut"
            >
                <div
                    data-tabula-stop-row-click
                    class="flex min-h-8 flex-wrap items-center gap-1 rounded-md border bg-tabula-surface px-1.5 py-1 text-xs transition-colors"
                    :class="[
                        error !== null ? 'border-tabula-danger' : 'border-tabula-border hover:border-slate-400',
                        isBusy ? 'opacity-60' : '',
                    ]"
                >
                    <span
                        v-for="item in visibleSelectedItems"
                        :key="item.value"
                        class="inline-flex items-center gap-1 rounded-full py-0.5 ps-2 pe-1 text-xs font-medium ring-1 ring-inset"
                        :class="item.toneClass"
                    >
                        <span>{{ item.label }}</span>
                        <button
                            type="button"
                            data-tabula-stop-row-click
                            :disabled="isBusy"
                            :aria-label="`Remove ${item.label}`"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full opacity-75 transition-opacity hover:bg-black/10 hover:opacity-100 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50 dark:hover:bg-white/15"
                            @click.stop="removeSelectedValue(item.value)"
                        >
                            ×
                        </button>
                    </span>

                    <button
                        v-if="overflowCount > 0"
                        ref="overflowTriggerEl"
                        type="button"
                        data-tabula-multiselect-overflow-trigger
                        data-tabula-stop-row-click
                        :aria-label="`View all ${selectedItems.length} selected items`"
                        aria-haspopup="dialog"
                        :aria-expanded="isModalOpen ? 'true' : 'false'"
                        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-xs font-medium text-tabula-text transition-colors hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click.stop="openModal"
                    >
                        +{{ overflowCount }} more
                    </button>

                    <button
                        ref="triggerEl"
                        type="button"
                        data-tabula-stop-row-click
                        data-tabula-editable-trigger
                        :disabled="isBusy"
                        :aria-label="`${column.label} (${selectedItems.length} selected)`"
                        :aria-expanded="isOpen ? 'true' : 'false'"
                        aria-haspopup="listbox"
                        :aria-controls="isOpen && optionsList.length > 0 ? listboxId : undefined"
                        :aria-invalid="error !== null ? 'true' : undefined"
                        class="inline-flex min-h-6 min-w-6 flex-1 items-center justify-between gap-1 rounded px-1 py-0.5 text-start text-xs font-medium text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0 disabled:cursor-not-allowed"
                        @click.stop="toggleOpen"
                        @keydown="onTriggerKeydown"
                    >
                        <span v-if="selectedItems.length === 0" class="text-tabula-muted">
                            {{ componentProps.placeholder ?? 'Select…' }}
                        </span>
                        <component
                            :is="chevronDownIcon"
                            class="ms-auto h-3.5 w-3.5 shrink-0 text-tabula-muted transition-transform"
                            :class="isOpen ? 'rotate-180' : ''"
                        />
                    </button>
                </div>

                <div
                    v-if="isOpen"
                    data-tabula-stop-row-click
                    class="absolute start-0 top-full z-40 mt-1 max-h-56 w-full min-w-44 overflow-y-auto rounded-md border border-tabula-border bg-tabula-surface p-1 text-xs shadow-lg"
                    @click.stop
                    @keydown.escape.stop.prevent="closeAndFocusTrigger"
                >
                    <div
                        v-if="optionsList.length > 0"
                        :id="listboxId"
                        ref="listboxEl"
                        role="listbox"
                        aria-multiselectable="true"
                        :aria-label="column.label"
                        data-tabula-stop-row-click
                        class="flex flex-col"
                    >
                        <button
                            v-for="(option, index) in optionsList"
                            :key="option.value"
                            type="button"
                            role="option"
                            :aria-selected="isSelected(option.value) ? 'true' : 'false'"
                            :disabled="isBusy"
                            data-tabula-stop-row-click
                            class="flex min-h-7 w-full cursor-pointer items-center gap-2 rounded px-2 py-1 text-start text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-60"
                            :class="isSelected(option.value) ? 'bg-tabula-accent/10 font-medium' : ''"
                            @click.stop="onToggleOption(option.value)"
                            @keydown="onOptionKeydown($event, index)"
                        >
                            <span
                                aria-hidden="true"
                                class="inline-flex h-3.5 w-3.5 shrink-0 items-center justify-center rounded border transition-colors"
                                :class="
                                    isSelected(option.value)
                                        ? 'border-tabula-accent bg-tabula-accent text-white'
                                        : 'border-tabula-border bg-tabula-surface'
                                "
                            >
                                <component
                                    :is="checkIcon"
                                    v-if="isSelected(option.value)"
                                    class="h-3 w-3"
                                />
                            </span>
                            <span class="truncate">{{ option.label }}</span>
                        </button>
                    </div>
                    <p
                        v-else
                        class="px-2 py-1.5 text-tabula-muted"
                    >
                        {{ componentProps.placeholder ?? '—' }}
                    </p>
                </div>
            </div>

            <span
                v-else-if="selectedItems.length === 0"
                class="text-xs text-tabula-muted"
            >
                {{ componentProps.placeholder ?? '—' }}
            </span>
            <div v-else class="flex flex-wrap items-center gap-1">
                <span
                    v-for="item in visibleSelectedItems"
                    :key="item.value"
                    class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset"
                    :class="item.toneClass"
                >
                    {{ item.label }}
                </span>
                <button
                    v-if="overflowCount > 0"
                    ref="overflowTriggerEl"
                    type="button"
                    data-tabula-multiselect-overflow-trigger
                    data-tabula-stop-row-click
                    :aria-label="`View all ${selectedItems.length} selected items`"
                    aria-haspopup="dialog"
                    :aria-expanded="isModalOpen ? 'true' : 'false'"
                    class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-xs font-medium text-tabula-text transition-colors hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click.stop="openModal"
                >
                    +{{ overflowCount }} more
                </button>
            </div>
        </template>

        <template v-else>
            <select
                v-if="canUpdate"
                :value="rawKey"
                :disabled="isBusy"
                :aria-label="column.label"
                :aria-invalid="error !== null ? 'true' : undefined"
                data-tabula-stop-row-click
                data-tabula-editable-trigger
                class="min-h-8 rounded-md border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text transition-colors hover:border-slate-400 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-0 disabled:cursor-not-allowed disabled:opacity-60"
                :class="error !== null ? 'border-tabula-danger' : 'border-tabula-border'"
                @click.stop
                @change="onChange"
            >
                <option
                    v-if="componentProps.nullable || componentProps.placeholder || rawKey === ''"
                    value=""
                    :disabled="!componentProps.nullable"
                >
                    {{ componentProps.placeholder ?? '—' }}
                </option>
                <option
                    v-for="option in optionsList"
                    :key="option.value"
                    :value="option.value"
                >
                    {{ option.label }}
                </option>
            </select>

            <span
                v-else-if="rawKey === ''"
                class="text-xs text-tabula-muted"
            >
                {{ displayLabel }}
            </span>
            <span
                v-else
                class="inline-flex w-fit items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
                :class="fallbackToneClass"
            >
                {{ displayLabel }}
            </span>
        </template>

        <CellDirtyDiffStrip
            v-if="showDiffStrip"
            :row-key="row._key"
            :column-key="column.key"
            :column-label="column.label"
            :before-display="beforeDisplay"
            :after-display="afterDisplay"
        />

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>

        <SelectCellOverflowModal
            ref="overflowModalEl"
            :open="isModalOpen"
            :modal-title="modalTitle"
            :placeholder="componentProps.placeholder"
            :can-update="canUpdate"
            :is-busy="isBusy"
            :error="error"
            :options-list="optionsList"
            :selected-items="selectedItems"
            :selected-set="selectedSet"
            @close="closeModal"
            @remove-selected="removeSelectedValue($event, false)"
            @toggle-option="onToggleOption"
        />
    </div>
</template>
