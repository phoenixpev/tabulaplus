<script setup lang="ts">
import { computed, nextTick, onScopeDispose, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import type { SemanticTone } from '../types/schema'
import { useTabulaCellEnv } from './cellEnv'

interface SelectCellOption {
    value: string
    label: string
    tone?: SemanticTone | undefined
}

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

interface SelectedDisplayItem {
    value: string
    label: string
    toneClass: string
}

const TONE_CLASSES: Record<SemanticTone, string> = {
    neutral:
        'bg-slate-100 text-slate-800 ring-slate-300/80 dark:bg-slate-800 dark:text-slate-200 dark:ring-slate-600/70',
    info:
        'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/60 dark:text-sky-200 dark:ring-sky-700/60',
    success:
        'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/60 dark:text-emerald-200 dark:ring-emerald-700/60',
    warning:
        'bg-amber-50 text-amber-800 ring-amber-200 dark:bg-amber-950/60 dark:text-amber-200 dark:ring-amber-700/60',
    danger:
        'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/60 dark:text-rose-200 dark:ring-rose-700/60',
    muted:
        'bg-slate-100/70 text-slate-700 ring-slate-200 dark:bg-slate-800/70 dark:text-slate-300 dark:ring-slate-700',
}

const VALID_TONES = new Set<SemanticTone>([
    'neutral',
    'info',
    'success',
    'warning',
    'danger',
    'muted',
])

function isSemanticTone(value: unknown): value is SemanticTone {
    return typeof value === 'string' && VALID_TONES.has(value as SemanticTone)
}

function normalizeOptions(raw: unknown): SelectCellOption[] {
    if (raw === null || raw === undefined) {
        return []
    }

    if (Array.isArray(raw)) {
        const items: SelectCellOption[] = []
        for (const entry of raw) {
            if (typeof entry === 'string' || typeof entry === 'number') {
                const str = String(entry)
                items.push({ value: str, label: str })
                continue
            }
            if (entry !== null && typeof entry === 'object' && !Array.isArray(entry)) {
                const record = entry as Record<string, unknown>
                const rawValue = record['value']
                if (typeof rawValue !== 'string' && typeof rawValue !== 'number') {
                    continue
                }
                const value = String(rawValue)
                const rawLabel = record['label']
                const label =
                    typeof rawLabel === 'string' || typeof rawLabel === 'number'
                        ? String(rawLabel)
                        : value
                const rawTone = record['tone']
                items.push(
                    isSemanticTone(rawTone)
                        ? { value, label, tone: rawTone }
                        : { value, label },
                )
            }
        }
        return items
    }

    if (typeof raw === 'object') {
        const items: SelectCellOption[] = []
        for (const [key, val] of Object.entries(raw as Record<string, unknown>)) {
            if (typeof val === 'string' || typeof val === 'number') {
                items.push({ value: key, label: String(val) })
            }
        }
        return items
    }

    return []
}

const props = defineProps<
    CellComponentProps<string | number | readonly (string | number)[] | null, SelectCellProps>
>()
const env = useTabulaCellEnv()

const isOpen = shallowRef(false)
const isModalOpen = shallowRef(false)
const modalSearch = shallowRef('')
const rootRef = useTemplateRef<HTMLElement>('selectRootEl')
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl')
const overflowTriggerEl = useTemplateRef<HTMLButtonElement>('overflowTriggerEl')
const listboxEl = useTemplateRef<HTMLElement>('listboxEl')
const modalDialogRef = useTemplateRef<HTMLElement>('modalDialogEl')
const listboxId = useId()
const modalTitleId = useId()

useDialogFocusTrap(isModalOpen, modalDialogRef, closeModal)

const canUpdate = computed(() => props.allowedInteractions.includes('update'))
const isMultiple = computed(() => props.componentProps.multiple === true)
const cellDirtyKey = computed(() => `${props.row._key}:${props.column.key}`)
const stagedEntry = computed(() => env.dirtyCells.value.get(cellDirtyKey.value))
const isDirty = computed(() => stagedEntry.value !== undefined)
const effectiveValue = computed(() =>
    stagedEntry.value !== undefined ? stagedEntry.value.value : props.value,
)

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
        ? normalizeOptions(rawRowOptions.value)
        : normalizeOptions(props.componentProps.options),
)

const optionMap = computed(() => {
    const map = new Map<string, SelectCellOption>()
    for (const option of optionsList.value) {
        map.set(option.value, option)
    }
    return map
})

function resolveOptionLabel(value: string): string {
    const option = optionMap.value.get(value)
    if (hasRowOptions.value) {
        return option?.label ?? props.componentProps.labels?.[value] ?? value
    }
    return props.componentProps.labels?.[value] ?? option?.label ?? value
}

function resolveOptionTone(value: string): SemanticTone {
    const option = optionMap.value.get(value)
    const defaultTone = props.componentProps.default_tone ?? 'neutral'
    if (hasRowOptions.value) {
        return option?.tone ?? props.componentProps.colors?.[value] ?? defaultTone
    }
    return props.componentProps.colors?.[value] ?? option?.tone ?? defaultTone
}

const displayLabel = computed(() => {
    if (rawKey.value === '') {
        return props.componentProps.placeholder ?? '—'
    }
    return resolveOptionLabel(rawKey.value)
})

const fallbackToneClass = computed(() => {
    if (rawKey.value === '') {
        return TONE_CLASSES.muted
    }
    const tone = resolveOptionTone(rawKey.value)
    return TONE_CLASSES[tone] ?? TONE_CLASSES.neutral
})

const selectedValues = computed<readonly string[]>(() => {
    if (!isMultiple.value) {
        return []
    }
    const raw = effectiveValue.value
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
})

const selectedSet = computed(() => new Set(selectedValues.value))

const selectedItems = computed<readonly SelectedDisplayItem[]>(() =>
    selectedValues.value.map((val) => {
        const label = resolveOptionLabel(val)
        const tone = resolveOptionTone(val)
        const toneClass = TONE_CLASSES[tone] ?? TONE_CLASSES.neutral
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

const showModalSearch = computed(
    () => optionsList.value.length > 6 || selectedItems.value.length > 6,
)

const normalizedModalSearch = computed(() => modalSearch.value.trim().toLowerCase())

const filteredSelectedItems = computed<readonly SelectedDisplayItem[]>(() => {
    const query = normalizedModalSearch.value
    if (query === '') {
        return selectedItems.value
    }
    return selectedItems.value.filter(
        (item) =>
            item.label.toLowerCase().includes(query) ||
            item.value.toLowerCase().includes(query),
    )
})

const filteredModalOptions = computed<readonly SelectCellOption[]>(() => {
    const query = normalizedModalSearch.value
    if (query === '') {
        return optionsList.value
    }
    return optionsList.value.filter(
        (option) =>
            option.label.toLowerCase().includes(query) ||
            option.value.toLowerCase().includes(query),
    )
})

const chevronDownIcon = computed(() => resolveIcon('chevronDown', env.icons))
const checkIcon = computed(() => resolveIcon('check', env.icons))
const closeIcon = computed(() => resolveIcon('x', env.icons))

function isSelected(value: string): boolean {
    return selectedSet.value.has(value)
}

function closeAndFocusTrigger(): void {
    isOpen.value = false
    triggerEl.value?.focus()
}

function handleDocumentClick(event: MouseEvent): void {
    if (!isOpen.value) {
        return
    }
    const target = event.target
    if (target instanceof Node && rootRef.value?.contains(target)) {
        return
    }
    isOpen.value = false
}

function handleDocumentKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && isOpen.value) {
        event.preventDefault()
        closeAndFocusTrigger()
    }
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

function handleDocumentFocusIn(event: FocusEvent): void {
    if (!isOpen.value) {
        return
    }
    const target = event.target
    if (target instanceof Node && !rootRef.value?.contains(target)) {
        isOpen.value = false
    }
}

watch(isOpen, (open) => {
    if (typeof document === 'undefined') {
        return
    }
    if (open) {
        document.addEventListener('click', handleDocumentClick, true)
        document.addEventListener('keydown', handleDocumentKeydown)
        document.addEventListener('focusin', handleDocumentFocusIn, true)
    } else {
        document.removeEventListener('click', handleDocumentClick, true)
        document.removeEventListener('keydown', handleDocumentKeydown)
        document.removeEventListener('focusin', handleDocumentFocusIn, true)
    }
})

watch(showModalSearch, (visible) => {
    if (!visible) {
        modalSearch.value = ''
    }
})

function ensureFocusInsideOpenModal(): void {
    if (
        !isModalOpen.value ||
        !modalDialogRef.value ||
        typeof document === 'undefined' ||
        modalDialogRef.value.contains(document.activeElement)
    ) {
        return
    }
    const fallbackFocus =
        modalDialogRef.value.querySelector<HTMLElement>(
            'button:not([disabled]), input:not([disabled])',
        ) ?? modalDialogRef.value
    fallbackFocus.focus()
}

watch(selectedValues, ensureFocusInsideOpenModal, { flush: 'post' })

watch(
    () => [props.row._key, canUpdate.value, isMultiple.value] as const,
    () => {
        isOpen.value = false
        isModalOpen.value = false
        modalSearch.value = ''
    },
)

onScopeDispose(() => {
    if (typeof document !== 'undefined') {
        document.removeEventListener('click', handleDocumentClick, true)
        document.removeEventListener('keydown', handleDocumentKeydown)
        document.removeEventListener('focusin', handleDocumentFocusIn, true)
    }
})

function getEnabledOptions(): HTMLButtonElement[] {
    if (!listboxEl.value) {
        return []
    }
    return Array.from(
        listboxEl.value.querySelectorAll<HTMLButtonElement>('[role="option"]:not(:disabled)'),
    )
}

function toggleOpen(): void {
    if (!canUpdate.value || props.isBusy || !isMultiple.value) {
        return
    }
    isOpen.value = !isOpen.value
}

async function onTriggerKeydown(event: KeyboardEvent): Promise<void> {
    if (event.key === 'Escape' && isOpen.value) {
        event.preventDefault()
        event.stopPropagation()
        closeAndFocusTrigger()
        return
    }
    if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') {
        return
    }
    if (!canUpdate.value || props.isBusy) {
        return
    }
    event.preventDefault()
    event.stopPropagation()
    if (!isOpen.value) {
        isOpen.value = true
        await nextTick()
    }
    const options = getEnabledOptions()
    if (options.length === 0) {
        return
    }
    const targetIndex = event.key === 'ArrowDown' ? 0 : options.length - 1
    options[targetIndex]?.focus()
}

function onOptionKeydown(event: KeyboardEvent, index: number): void {
    if (event.key === 'Escape') {
        event.preventDefault()
        event.stopPropagation()
        closeAndFocusTrigger()
        return
    }

    const options = getEnabledOptions()
    if (options.length === 0) {
        return
    }

    const activeIndex =
        typeof document !== 'undefined'
            ? options.findIndex((el) => el === document.activeElement)
            : -1
    const resolvedIndex = activeIndex >= 0 ? activeIndex : index

    let targetIndex: number | null = null
    switch (event.key) {
        case 'ArrowDown':
            targetIndex = (resolvedIndex + 1) % options.length
            break
        case 'ArrowUp':
            targetIndex = (resolvedIndex - 1 + options.length) % options.length
            break
        case 'Home':
            targetIndex = 0
            break
        case 'End':
            targetIndex = options.length - 1
            break
        default:
            return
    }

    event.preventDefault()
    event.stopPropagation()
    options[targetIndex]?.focus()
}

async function commitUpdate(
    nextValue: string | string[] | null,
    onRevert?: () => void,
): Promise<void> {
    if (!canUpdate.value || props.isBusy) {
        return
    }
    if (env.isBatchEditMode.value && env.stageCellChange) {
        env.stageCellChange(props.row._key, props.column.key, nextValue, {
            interaction: 'update',
            payload: { value: nextValue },
        })
        return
    }
    try {
        const res = await props.invoke(
            'update',
            { value: nextValue },
            { optimisticValue: nextValue },
        )
        if (!res.ok && res.meta['cancelled'] === true) {
            onRevert?.()
        }
    } catch {
        onRevert?.()
    }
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
    modalSearch.value = ''
    isModalOpen.value = true
}

async function closeModal(): Promise<void> {
    if (!isModalOpen.value) {
        return
    }
    isModalOpen.value = false
    modalSearch.value = ''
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
    ensureFocusInsideOpenModal()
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

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>

        <Teleport to="body">
            <div
                v-if="isModalOpen"
                data-tabula-stop-row-click
                class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
                @click.self.stop="closeModal"
                @keydown.escape.prevent.stop="closeModal"
            >
                <div
                    ref="modalDialogEl"
                    role="dialog"
                    aria-modal="true"
                    :aria-labelledby="modalTitleId"
                    data-tabula-multiselect-modal
                    data-tabula-stop-row-click
                    class="flex max-h-[85vh] w-full max-w-lg flex-col rounded-tabula border border-tabula-border bg-tabula-surface p-5 text-start text-tabula-text shadow-xl"
                    @click.stop
                >
                    <div class="flex items-start justify-between gap-3 border-b border-tabula-border pb-3">
                        <div class="flex min-w-0 items-center gap-2">
                            <h3 :id="modalTitleId" class="truncate text-sm font-semibold text-tabula-text">
                                {{ modalTitle }}
                            </h3>
                            <span
                                class="inline-flex shrink-0 items-center rounded-full bg-tabula-surface-subtle px-2 py-0.5 text-xs font-medium tabular-nums text-tabula-muted ring-1 ring-inset ring-tabula-border"
                            >
                                {{ selectedItems.length }} selected
                            </span>
                        </div>
                        <button
                            type="button"
                            data-tabula-stop-row-click
                            data-tabula-multiselect-modal-close
                            aria-label="Close"
                            class="inline-flex min-h-7 min-w-7 shrink-0 items-center justify-center rounded border border-tabula-border text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click.stop="closeModal"
                        >
                            <component :is="closeIcon" class="h-4 w-4" />
                        </button>
                    </div>

                    <div v-if="showModalSearch" class="mt-3">
                        <input
                            v-model="modalSearch"
                            type="search"
                            data-tabula-multiselect-modal-search
                            data-tabula-stop-row-click
                            :aria-label="`Filter ${modalTitle}`"
                            placeholder="Filter items…"
                            class="min-h-8 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text placeholder:text-tabula-muted focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click.stop
                        />
                    </div>

                    <div class="mt-3 flex-1 space-y-4 overflow-y-auto pe-0.5">
                        <div class="space-y-1.5">
                            <p class="text-xs font-medium text-tabula-muted">
                                Selected ({{ selectedItems.length }})
                            </p>
                            <div
                                v-if="filteredSelectedItems.length > 0"
                                class="flex flex-wrap items-center gap-1.5"
                            >
                                <span
                                    v-for="item in filteredSelectedItems"
                                    :key="item.value"
                                    class="inline-flex items-center gap-1 rounded-full py-0.5 text-xs font-medium ring-1 ring-inset"
                                    :class="[item.toneClass, canUpdate ? 'ps-2.5 pe-1' : 'px-2.5']"
                                >
                                    <span>{{ item.label }}</span>
                                    <button
                                        v-if="canUpdate"
                                        type="button"
                                        data-tabula-stop-row-click
                                        :disabled="isBusy"
                                        :aria-label="`Remove ${item.label}`"
                                        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full opacity-75 transition-opacity hover:bg-black/10 hover:opacity-100 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50 dark:hover:bg-white/15"
                                        @click.stop="removeSelectedValue(item.value, false)"
                                    >
                                        ×
                                    </button>
                                </span>
                            </div>
                            <p v-else class="text-xs text-tabula-muted">
                                {{
                                    selectedItems.length === 0
                                        ? (componentProps.placeholder ?? 'No items selected.')
                                        : 'No matching selected items.'
                                }}
                            </p>
                        </div>

                        <div
                            v-if="canUpdate && optionsList.length > 0"
                            class="space-y-1.5 border-t border-tabula-border pt-3"
                        >
                            <p class="text-xs font-medium text-tabula-muted">
                                Available options
                            </p>
                            <div
                                v-if="filteredModalOptions.length > 0"
                                class="flex max-h-56 flex-col gap-0.5 overflow-y-auto"
                            >
                                <button
                                    v-for="option in filteredModalOptions"
                                    :key="option.value"
                                    type="button"
                                    data-tabula-multiselect-modal-option
                                    :data-option-value="option.value"
                                    :aria-pressed="isSelected(option.value) ? 'true' : 'false'"
                                    :disabled="isBusy"
                                    data-tabula-stop-row-click
                                    class="flex min-h-8 w-full cursor-pointer items-center gap-2 rounded px-2 py-1 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-60"
                                    :class="isSelected(option.value) ? 'bg-tabula-accent/10 font-medium' : ''"
                                    @click.stop="onToggleOption(option.value)"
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
                            <p v-else class="text-xs text-tabula-muted">
                                No matching options.
                            </p>
                        </div>
                    </div>

                    <p v-if="error !== null" role="alert" class="mt-3 text-xs text-tabula-danger">
                        {{ error }}
                    </p>
                </div>
            </div>
        </Teleport>
    </div>
</template>
