<script setup lang="ts">
import { computed, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { useDialogFocusTrap } from '../composables/useDialogFocusTrap'
import { resolveIcon } from '../icons'
import type { SelectCellOption, SelectedDisplayItem } from '../utils/cellOptions'
import { useTabulaCellEnv } from './cellEnv'

const {
    open,
    modalTitle,
    placeholder = null,
    canUpdate,
    isBusy,
    error = null,
    optionsList,
    selectedItems,
    selectedSet,
} = defineProps<{
    open: boolean
    modalTitle: string
    placeholder?: string | null | undefined
    canUpdate: boolean
    isBusy: boolean
    error?: string | null | undefined
    optionsList: readonly SelectCellOption[]
    selectedItems: readonly SelectedDisplayItem[]
    selectedSet: ReadonlySet<string>
}>()

const emit = defineEmits<{
    close: []
    'remove-selected': [value: string]
    'toggle-option': [value: string]
}>()

const env = useTabulaCellEnv()
const modalDialogRef = useTemplateRef<HTMLElement>('modalDialogEl')
const modalSearch = shallowRef('')
const modalTitleId = useId()

useDialogFocusTrap(
    computed(() => open),
    modalDialogRef,
    () => emit('close'),
)

const checkIcon = computed(() => resolveIcon('check', env.icons))
const closeIcon = computed(() => resolveIcon('x', env.icons))

const showModalSearch = computed(
    () => optionsList.length > 6 || selectedItems.length > 6,
)

const normalizedModalSearch = computed(() => modalSearch.value.trim().toLowerCase())

const filteredSelectedItems = computed<readonly SelectedDisplayItem[]>(() => {
    const query = normalizedModalSearch.value
    if (query === '') {
        return selectedItems
    }
    return selectedItems.filter(
        (item) =>
            item.label.toLowerCase().includes(query) ||
            item.value.toLowerCase().includes(query),
    )
})

const filteredModalOptions = computed<readonly SelectCellOption[]>(() => {
    const query = normalizedModalSearch.value
    if (query === '') {
        return optionsList
    }
    return optionsList.filter(
        (option) =>
            option.label.toLowerCase().includes(query) ||
            option.value.toLowerCase().includes(query),
    )
})

function ensureFocusInside(): void {
    if (
        !open ||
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

watch(
    () => open,
    (isOpen) => {
        if (isOpen) {
            modalSearch.value = ''
        }
    },
)

watch(showModalSearch, (visible) => {
    if (!visible) {
        modalSearch.value = ''
    }
})

watch(() => selectedItems, ensureFocusInside, { flush: 'post' })

defineExpose({
    ensureFocusInside,
})
</script>

<template>
    <Teleport to="body">
        <div
            v-if="open"
            data-tabula-stop-row-click
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
            @click.self.stop="emit('close')"
            @keydown.escape.prevent.stop="emit('close')"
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
                        @click.stop="emit('close')"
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
                                    @click.stop="emit('remove-selected', item.value)"
                                >
                                    ×
                                </button>
                            </span>
                        </div>
                        <p v-else class="text-xs text-tabula-muted">
                            {{
                                selectedItems.length === 0
                                    ? (placeholder ?? 'No items selected.')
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
                                :aria-pressed="selectedSet.has(option.value) ? 'true' : 'false'"
                                :disabled="isBusy"
                                data-tabula-stop-row-click
                                class="flex min-h-8 w-full cursor-pointer items-center gap-2 rounded px-2 py-1 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-60"
                                :class="selectedSet.has(option.value) ? 'bg-tabula-accent/10 font-medium' : ''"
                                @click.stop="emit('toggle-option', option.value)"
                            >
                                <span
                                    aria-hidden="true"
                                    class="inline-flex h-3.5 w-3.5 shrink-0 items-center justify-center rounded border transition-colors"
                                    :class="
                                        selectedSet.has(option.value)
                                            ? 'border-tabula-accent bg-tabula-accent text-white'
                                            : 'border-tabula-border bg-tabula-surface'
                                    "
                                >
                                    <component
                                        :is="checkIcon"
                                        v-if="selectedSet.has(option.value)"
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
</template>
