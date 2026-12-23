<script setup lang="ts">
import { computed, nextTick, useId, useTemplateRef, watch } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type {
    DataTableUiClasses,
    GridFindScope,
    UseGridFindReplaceReturn,
} from '../types/components'
import type { TableSchema } from '../types/schema'

const {
    findReplace,
    schema,
    loadedRowCount,
    hasSelection = false,
    canReplace = false,
    ui,
} = defineProps<{
    findReplace: UseGridFindReplaceReturn
    schema: TableSchema
    loadedRowCount: number
    hasSelection?: boolean | undefined
    canReplace?: boolean | undefined
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()

const findInputRef = useTemplateRef<HTMLInputElement>('findInputEl')
const findInputId = useId()
const replaceInputId = useId()
const replacePanelId = useId()
const regexErrorId = useId()

const searchIcon = computed(() => resolveIcon('search', plugin.icons))
const xIcon = computed(() => resolveIcon('x', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))

const isOpen = computed(() => findReplace.isOpen.value)
const isReplaceMode = computed(() => canReplace && findReplace.mode.value === 'replace')
const regexError = computed(() => findReplace.regexError.value)
const matchTotal = computed(() => findReplace.matches.value.length)
const activePosition = computed(() =>
    matchTotal.value > 0 && findReplace.activeMatchIndex.value >= 0
        ? findReplace.activeMatchIndex.value + 1
        : 0,
)
const hasActiveMatch = computed(() => findReplace.activeMatch.value !== null && regexError.value === null)
const canNavigate = computed(() => matchTotal.value > 0 && regexError.value === null)

const queryModel = computed<string>({
    get: () => findReplace.query.value,
    set: (value) => {
        findReplace.query.value = value
    },
})

const replacementModel = computed<string>({
    get: () => findReplace.replacement.value,
    set: (value) => {
        findReplace.replacement.value = value
    },
})

const scopeModel = computed<GridFindScope>({
    get: () => findReplace.scope.value,
    set: (value) => {
        findReplace.scope.value = value
    },
})

const countLabel = computed(() =>
    translate(schema, plugin.t, 'spreadsheet.find_count', {
        current: activePosition.value,
        total: matchTotal.value,
    }),
)

const scopeLoadedLabel = computed(() =>
    translate(schema, plugin.t, 'spreadsheet.find_scope_loaded', {
        count: loadedRowCount,
    }),
)

const showScopeToggle = computed(() => hasSelection || findReplace.scope.value === 'selection')

watch(
    isOpen,
    async (opened) => {
        if (!opened) {
            return
        }
        await nextTick()
        findInputRef.value?.focus()
        findInputRef.value?.select()
    },
    { immediate: true },
)

function toggleReplaceMode(): void {
    if (!canReplace) {
        return
    }
    findReplace.open(isReplaceMode.value ? 'find' : 'replace')
}

function toggleMatchCase(): void {
    findReplace.matchCase.value = !findReplace.matchCase.value
}

function toggleWholeCell(): void {
    findReplace.wholeCell.value = !findReplace.wholeCell.value
}

function toggleUseRegex(): void {
    findReplace.useRegex.value = !findReplace.useRegex.value
}

function onFindKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter') {
        event.preventDefault()
        if (event.shiftKey) {
            findReplace.prevMatch()
        } else {
            findReplace.nextMatch()
        }
    }
}

function onReplaceKeydown(event: KeyboardEvent): void {
    if (event.key === 'Enter') {
        event.preventDefault()
        if (event.shiftKey) {
            findReplace.prevMatch()
        } else {
            findReplace.replaceCurrent()
        }
    }
}

function onBarEscape(event: KeyboardEvent): void {
    event.preventDefault()
    event.stopPropagation()
    findReplace.close()
}
</script>

<template>
    <div
        v-if="isOpen"
        data-tabula-find-replace-bar
        data-tabula-no-print
        role="search"
        :aria-label="translate(schema, plugin.t, 'spreadsheet.find_placeholder')"
        class="flex flex-col gap-2 border-b border-tabula-border bg-tabula-surface-subtle px-4 py-2 text-xs text-tabula-text sm:px-5"
        :class="ui?.findReplaceBar"
        @keydown.escape="onBarEscape"
    >
        <div class="flex flex-wrap items-center gap-2">
            <button
                v-if="canReplace"
                type="button"
                data-tabula-find-replace-toggle
                :aria-expanded="isReplaceMode ? 'true' : 'false'"
                :aria-controls="replacePanelId"
                :aria-label="isReplaceMode ? 'Hide replace controls' : 'Show replace controls'"
                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-muted transition-colors hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="toggleReplaceMode"
            >
                <component
                    :is="chevronDownIcon"
                    class="h-3.5 w-3.5 transition-transform motion-reduce:transition-none"
                    :class="isReplaceMode ? 'rotate-0' : '-rotate-90 rtl:rotate-90'"
                />
            </button>

            <div class="relative flex min-w-44 flex-1 items-center sm:max-w-xs">
                <label :for="findInputId" class="sr-only">
                    {{ translate(schema, plugin.t, 'spreadsheet.find_placeholder') }}
                </label>
                <component
                    :is="searchIcon"
                    class="pointer-events-none absolute start-2.5 h-3.5 w-3.5 text-tabula-muted"
                />
                <input
                    :id="findInputId"
                    ref="findInputEl"
                    v-model="queryModel"
                    type="search"
                    autocomplete="off"
                    spellcheck="false"
                    data-tabula-find-input
                    :placeholder="translate(schema, plugin.t, 'spreadsheet.find_placeholder')"
                    :aria-invalid="regexError !== null ? 'true' : undefined"
                    :aria-describedby="regexError !== null ? regexErrorId : undefined"
                    class="min-h-7 w-full rounded-md border bg-tabula-surface py-1 ps-8 pe-2 text-xs text-tabula-text placeholder:text-tabula-muted focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="regexError !== null ? 'border-tabula-danger' : 'border-tabula-border'"
                    @keydown="onFindKeydown"
                />
            </div>

            <div role="group" aria-label="Search options" class="flex items-center gap-1">
                <button
                    type="button"
                    data-tabula-find-match-case
                    :aria-pressed="findReplace.matchCase.value ? 'true' : 'false'"
                    title="Match case"
                    aria-label="Match case"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded-md border px-1.5 font-mono text-[11px] font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        findReplace.matchCase.value
                            ? 'border-tabula-accent bg-tabula-accent/15 text-tabula-accent'
                            : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                    "
                    @click="toggleMatchCase"
                >
                    Aa
                </button>
                <button
                    type="button"
                    data-tabula-find-whole-cell
                    :aria-pressed="findReplace.wholeCell.value ? 'true' : 'false'"
                    title="Match whole cell"
                    aria-label="Match whole cell"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded-md border px-1.5 font-mono text-[11px] font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        findReplace.wholeCell.value
                            ? 'border-tabula-accent bg-tabula-accent/15 text-tabula-accent'
                            : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                    "
                    @click="toggleWholeCell"
                >
                    ab
                </button>
                <button
                    type="button"
                    data-tabula-find-regex
                    :aria-pressed="findReplace.useRegex.value ? 'true' : 'false'"
                    title="Use safe regular expression"
                    aria-label="Use regular expression"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded-md border px-1.5 font-mono text-[11px] font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="
                        findReplace.useRegex.value
                            ? 'border-tabula-accent bg-tabula-accent/15 text-tabula-accent'
                            : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                    "
                    @click="toggleUseRegex"
                >
                    .*
                </button>
            </div>

            <select
                v-if="showScopeToggle"
                v-model="scopeModel"
                data-tabula-find-scope
                aria-label="Search scope"
                class="min-h-7 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
            >
                <option value="all_visible">
                    {{ translate(schema, plugin.t, 'spreadsheet.find_scope_all') }}
                </option>
                <option value="selection">
                    {{ translate(schema, plugin.t, 'spreadsheet.find_scope_selection') }}
                </option>
            </select>

            <span
                data-tabula-find-count
                aria-live="polite"
                aria-atomic="true"
                class="min-w-14 text-center font-mono text-[11px] tabular-nums text-tabula-muted"
            >
                {{ countLabel }}
            </span>

            <div class="flex items-center gap-1">
                <button
                    type="button"
                    data-tabula-find-prev
                    :disabled="!canNavigate"
                    aria-label="Previous match"
                    title="Previous match (Shift+Enter)"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                    @click="findReplace.prevMatch()"
                >
                    <component :is="arrowUpIcon" class="h-3.5 w-3.5" />
                </button>
                <button
                    type="button"
                    data-tabula-find-next
                    :disabled="!canNavigate"
                    aria-label="Next match"
                    title="Next match (Enter)"
                    class="inline-flex min-h-7 min-w-7 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                    @click="findReplace.nextMatch()"
                >
                    <component :is="arrowDownIcon" class="h-3.5 w-3.5" />
                </button>
            </div>

            <span
                data-tabula-find-scope-label
                class="ms-auto rounded-full border border-tabula-border bg-tabula-surface px-2 py-0.5 text-[11px] text-tabula-muted"
            >
                {{ scopeLoadedLabel }}
            </span>

            <button
                type="button"
                data-tabula-find-close
                :aria-label="translate(schema, plugin.t, 'actions.close')"
                title="Close (Escape)"
                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded-md border border-tabula-border bg-tabula-surface text-tabula-muted transition-colors hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="findReplace.close()"
            >
                <component :is="xIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <p
            v-if="regexError !== null"
            :id="regexErrorId"
            data-tabula-find-regex-error
            role="alert"
            class="flex items-center gap-1.5 text-[11px] font-medium text-tabula-danger"
        >
            <component :is="alertIcon" class="h-3.5 w-3.5 shrink-0" />
            <span>{{ regexError }}</span>
        </p>

        <div v-if="isReplaceMode" :id="replacePanelId" class="flex flex-wrap items-center gap-2">
            <div class="relative flex min-w-44 flex-1 items-center sm:ms-9 sm:max-w-xs">
                <label :for="replaceInputId" class="sr-only">
                    {{ translate(schema, plugin.t, 'spreadsheet.replace_placeholder') }}
                </label>
                <input
                    :id="replaceInputId"
                    v-model="replacementModel"
                    type="text"
                    autocomplete="off"
                    spellcheck="false"
                    data-tabula-replace-input
                    :placeholder="translate(schema, plugin.t, 'spreadsheet.replace_placeholder')"
                    class="min-h-7 w-full rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs text-tabula-text placeholder:text-tabula-muted focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @keydown="onReplaceKeydown"
                />
            </div>

            <button
                type="button"
                data-tabula-replace-current
                :disabled="!hasActiveMatch"
                class="inline-flex min-h-7 items-center rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1 font-medium text-tabula-text transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45"
                @click="findReplace.replaceCurrent()"
            >
                {{ translate(schema, plugin.t, 'spreadsheet.replace_current') }}
            </button>

            <button
                type="button"
                data-tabula-replace-all
                :disabled="!canNavigate"
                class="inline-flex min-h-7 items-center rounded-md bg-tabula-accent px-2.5 py-1 font-medium text-white transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-45 dark:bg-indigo-600 dark:text-white"
                @click="findReplace.replaceAll()"
            >
                {{ translate(schema, plugin.t, 'spreadsheet.replace_all') }}
            </button>
        </div>
    </div>
</template>
