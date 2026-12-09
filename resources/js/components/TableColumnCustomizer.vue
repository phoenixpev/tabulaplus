<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, shallowRef } from 'vue'
import { useFormulaColumns } from '../composables/useFormulaColumns'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type {
    ColumnSchema,
    FormulaColumnMetaSchema,
    PinPosition,
    TableDensity,
    WrapMode,
} from '../types/schema'
import { resolveOrderedSchemaColumns } from '../utils/viewColumns'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'open-formula-builder': [formula: FormulaColumnMetaSchema | null]
}>()

const plugin = useTabulaContext()

const columnsIcon = computed(() => resolveIcon('columns', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))
const refreshIcon = computed(() => resolveIcon('refresh', plugin.icons))
const pencilIcon = computed(() => resolveIcon('pencil', plugin.icons))
const trashIcon = computed(() => resolveIcon('trash', plugin.icons))
const plusIcon = computed(() => resolveIcon('plus', plugin.icons))

const {
    formulas,
    canManage: canManageFormulas,
    canCreateMore: canCreateMoreFormulas,
    isSaving: isSavingFormula,
    validationError: formulaActionError,
    deleteFormula,
} = useFormulaColumns(tableState)

const isOpen = shallowRef(false)

const densityOptions: readonly TableDensity[] = ['compact', 'comfortable', 'spacious']
const wrapOptions: readonly { value: WrapMode; label: string }[] = [
    { value: 'truncate', label: 'Truncate' },
    { value: 'wrap', label: 'Wrap' },
]

const showCustomizer = computed(() => {
    const caps = tableState.schema.value.capabilities
    return (
        caps.column_visibility ||
        caps.column_ordering ||
        caps.column_pinning ||
        caps.formula_columns_manage === true ||
        tableState.schema.value.column_sets.length > 0
    )
})

const isServerBacked = computed(() => {
    const driver = tableState.schema.value.preference_driver
    return driver === 'session' || driver === 'database'
})

const orderedColumns = computed<readonly ColumnSchema[]>(() =>
    resolveOrderedSchemaColumns(tableState.schema.value.columns, tableState.columnOrder.value),
)

const formulaDefByKey = computed<ReadonlyMap<string, FormulaColumnMetaSchema>>(() => {
    const defs = formulas.value?.definitions ?? []
    return new Map(defs.map((def) => [def.key, def]))
})

interface CustomizerColumnRow {
    col: ColumnSchema
    origin: 'custom_field' | 'formula' | null
    formulaDef: FormulaColumnMetaSchema | undefined
}

const orderedColumnEntries = computed<readonly CustomizerColumnRow[]>(() =>
    orderedColumns.value.map((col) => {
        const rawOrigin = col.meta?.['origin']
        const origin =
            rawOrigin === 'custom_field' || rawOrigin === 'formula' ? rawOrigin : null
        const formulaDef = canManageFormulas.value
            ? formulaDefByKey.value.get(col.key)
            : undefined
        return { col, origin, formulaDef }
    }),
)

const addFormulaTooltip = computed(() => {
    if (canCreateMoreFormulas.value) {
        return 'Add formula column'
    }
    const maxCols = formulas.value?.max_columns ?? 0
    return `Maximum of ${maxCols} formula columns reached`
})

function persistIfNeeded(): void {
    if (isServerBacked.value) {
        void tableState.savePreferences()
    }
}

function isColumnVisible(col: ColumnSchema): boolean {
    const entry = tableState.columnVisibility.value[col.key]
    return entry !== undefined ? entry : !col.hidden_by_default
}

function toggleColumnVisibility(col: ColumnSchema): void {
    if (!col.toggleable) {
        return
    }
    tableState.setColumnVisible(col.key, !isColumnVisible(col))
    persistIfNeeded()
}

function swapPinnedPair(side: 'start' | 'end', aKey: string, bKey: string): void {
    const list = [...tableState.columnPinning.value[side]]
    const idxA = list.indexOf(aKey)
    const idxB = list.indexOf(bKey)
    if (idxA < 0 || idxB < 0) {
        return
    }
    list[idxA] = bKey
    list[idxB] = aKey
    tableState.columnPinning.value = {
        ...tableState.columnPinning.value,
        [side]: list,
    }
}

function moveColumn(key: string, delta: -1 | 1): void {
    const current = orderedColumns.value.map((col) => col.key)
    const idx = current.indexOf(key)
    const targetIdx = idx + delta
    if (idx < 0 || targetIdx < 0 || targetIdx >= current.length) {
        return
    }
    const next = [...current]
    const moving = next[idx]
    const displaced = next[targetIdx]
    if (moving === undefined || displaced === undefined) {
        return
    }
    next[idx] = displaced
    next[targetIdx] = moving
    tableState.reorderColumns(next)
    const movingPin = getPinPosition(moving)
    const displacedPin = getPinPosition(displaced)
    if (movingPin === 'left' && displacedPin === 'left') {
        swapPinnedPair('start', moving, displaced)
    } else if (movingPin === 'right' && displacedPin === 'right') {
        swapPinnedPair('end', moving, displaced)
    }
    persistIfNeeded()
}

function getPinPosition(key: string): PinPosition | false {
    if (tableState.columnPinning.value.start.includes(key)) {
        return 'left'
    }
    if (tableState.columnPinning.value.end.includes(key)) {
        return 'right'
    }
    return false
}

function getPinBadgeLabel(key: string, side: PinPosition): string {
    const list =
        side === 'left'
            ? tableState.columnPinning.value.start
            : tableState.columnPinning.value.end
    const prefix = side === 'left' ? 'L' : 'R'
    const idx = list.indexOf(key)
    return idx >= 0 && list.length > 1 ? `${prefix}${idx + 1}` : prefix
}

function togglePin(key: string, side: PinPosition): void {
    const current = getPinPosition(key)
    tableState.pinColumn(key, current === side ? false : side)
    persistIfNeeded()
}

function onSelectColumnSet(setKey: string): void {
    tableState.applyColumnSet(setKey)
    persistIfNeeded()
}

function onSelectDensity(mode: TableDensity): void {
    tableState.setDensity(mode)
    persistIfNeeded()
}

function onSelectWrapMode(mode: WrapMode): void {
    tableState.setWrapMode(mode)
}

async function onReset(): Promise<void> {
    await tableState.resetPreferences()
}

function onAddFormula(): void {
    if (!canCreateMoreFormulas.value) {
        return
    }
    isOpen.value = false
    emit('open-formula-builder', null)
}

function onEditFormula(def: FormulaColumnMetaSchema): void {
    if (!def.can_edit) {
        return
    }
    isOpen.value = false
    emit('open-formula-builder', def)
}

async function onDeleteFormula(def: FormulaColumnMetaSchema): Promise<void> {
    if (!def.can_delete || isSavingFormula.value) {
        return
    }
    await deleteFormula(def.id)
}

useOutsideDismiss(isOpen, {
    isInside: (target) =>
        target instanceof Element && target.closest('[data-tabula-column-customizer-root]') !== null,
    onDismiss: () => {
        isOpen.value = false
    },
})
</script>

<template>
    <div
        v-if="showCustomizer"
        data-tabula-column-customizer-root
        class="relative inline-block"
    >
        <button
            type="button"
            data-tabula-column-customizer-trigger
            aria-haspopup="true"
            :aria-expanded="isOpen"
            class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
            @click.stop="isOpen = !isOpen"
        >
            <component :is="columnsIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" />
            <span>{{ translate(tableState.schema.value, plugin.t, 'columns.label') }}</span>
        </button>

        <div
            v-if="isOpen"
            data-tabula-column-customizer
            role="dialog"
            :aria-label="translate(tableState.schema.value, plugin.t, 'columns.label')"
            class="absolute end-0 z-40 mt-1.5 w-80 max-w-[92vw] rounded-tabula border border-tabula-border bg-tabula-surface p-3 text-start text-tabula-text shadow-xl"
            :class="ui?.modal"
        >
            <div v-if="tableState.schema.value.column_sets.length > 0" class="mb-3 border-b border-tabula-border pb-3">
                <p class="mb-1.5 text-[11px] font-semibold uppercase tracking-wide text-tabula-muted">
                    Column sets
                </p>
                <div class="flex flex-wrap gap-1.5">
                    <button
                        v-for="set in tableState.schema.value.column_sets"
                        :key="set.key"
                        type="button"
                        :data-tabula-column-set="set.key"
                        class="inline-flex min-h-7 items-center rounded border border-tabula-border bg-tabula-surface-subtle px-2 py-0.5 text-xs font-medium text-tabula-text hover:border-tabula-accent hover:text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onSelectColumnSet(set.key)"
                    >
                        {{ set.label }}
                    </button>
                </div>
            </div>

            <div class="max-h-60 space-y-1 overflow-y-auto pe-1">
                <div
                    v-for="({ col, origin, formulaDef }, index) in orderedColumnEntries"
                    :key="col.key"
                    :data-tabula-customizer-col="col.key"
                    class="flex items-center justify-between gap-2 rounded px-1.5 py-1 hover:bg-tabula-surface-subtle"
                >
                    <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 text-xs">
                        <input
                            type="checkbox"
                            :checked="isColumnVisible(col)"
                            :disabled="!col.toggleable"
                            :data-tabula-col-toggle="col.key"
                            class="h-4 w-4 rounded border-tabula-border text-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-50"
                            @change="toggleColumnVisibility(col)"
                        />
                        <span class="truncate">{{ col.label }}</span>
                        <span
                            v-if="origin === 'custom_field'"
                            data-tabula-col-origin="custom_field"
                            class="shrink-0 rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted ring-1 ring-inset ring-tabula-border"
                        >
                            Custom
                        </span>
                        <span
                            v-else-if="origin === 'formula'"
                            data-tabula-col-origin="formula"
                            class="shrink-0 rounded bg-tabula-accent/10 px-1.5 py-0.5 font-mono text-[10px] font-semibold text-tabula-accent"
                        >
                            fx
                        </span>
                    </label>

                    <div class="flex shrink-0 items-center gap-1">
                        <template v-if="formulaDef">
                            <button
                                v-if="formulaDef.can_edit"
                                type="button"
                                :data-tabula-formula-edit="col.key"
                                :aria-label="`Edit formula ${col.label}`"
                                :title="`Edit ${col.label}`"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onEditFormula(formulaDef)"
                            >
                                <component :is="pencilIcon" class="h-3.5 w-3.5" />
                            </button>
                            <button
                                v-if="formulaDef.can_delete"
                                type="button"
                                :disabled="isSavingFormula"
                                :data-tabula-formula-delete="col.key"
                                :aria-label="`Delete formula ${col.label}`"
                                :title="`Delete ${col.label}`"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-danger disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="onDeleteFormula(formulaDef)"
                            >
                                <component :is="trashIcon" class="h-3.5 w-3.5" />
                            </button>
                        </template>

                        <template v-if="tableState.schema.value.capabilities.column_ordering">
                            <button
                                type="button"
                                :disabled="index === 0"
                                :data-tabula-col-up="col.key"
                                :aria-label="`Move ${col.label} up`"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-35 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="moveColumn(col.key, -1)"
                            >
                                <component :is="arrowUpIcon" class="h-3.5 w-3.5" />
                            </button>
                            <button
                                type="button"
                                :disabled="index === orderedColumns.length - 1"
                                :data-tabula-col-down="col.key"
                                :aria-label="`Move ${col.label} down`"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text disabled:cursor-not-allowed disabled:opacity-35 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                @click="moveColumn(col.key, 1)"
                            >
                                <component :is="arrowDownIcon" class="h-3.5 w-3.5" />
                            </button>
                        </template>

                        <template v-if="tableState.schema.value.capabilities.column_pinning && col.pinnable">
                            <button
                                type="button"
                                :data-tabula-col-pin-left="col.key"
                                :aria-pressed="getPinPosition(col.key) === 'left'"
                                :aria-label="`${translate(tableState.schema.value, plugin.t, 'columns.pin_left')}: ${col.label}`"
                                :title="translate(tableState.schema.value, plugin.t, 'columns.pin_left')"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border px-1.5 text-[10px] font-semibold focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="
                                    getPinPosition(col.key) === 'left'
                                        ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                        : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                                "
                                @click="togglePin(col.key, 'left')"
                            >
                                {{ getPinBadgeLabel(col.key, 'left') }}
                            </button>
                            <button
                                type="button"
                                :data-tabula-col-pin-right="col.key"
                                :aria-pressed="getPinPosition(col.key) === 'right'"
                                :aria-label="`${translate(tableState.schema.value, plugin.t, 'columns.pin_right')}: ${col.label}`"
                                :title="translate(tableState.schema.value, plugin.t, 'columns.pin_right')"
                                class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border px-1.5 text-[10px] font-semibold focus-visible:outline-2 focus-visible:outline-tabula-accent"
                                :class="
                                    getPinPosition(col.key) === 'right'
                                        ? 'border-tabula-accent bg-tabula-accent/10 text-tabula-accent'
                                        : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:text-tabula-text'
                                "
                                @click="togglePin(col.key, 'right')"
                            >
                                {{ getPinBadgeLabel(col.key, 'right') }}
                            </button>
                        </template>
                    </div>
                </div>
            </div>

            <div class="mt-3 space-y-2 border-t border-tabula-border pt-3">
                <div
                    v-if="tableState.schema.value.capabilities.density_toggle"
                    class="flex items-center justify-between gap-2"
                >
                    <span class="text-[11px] font-medium text-tabula-muted">
                        {{ translate(tableState.schema.value, plugin.t, 'columns.density') }}
                    </span>
                    <div class="inline-flex rounded border border-tabula-border bg-tabula-surface-subtle p-0.5">
                        <button
                            v-for="mode in densityOptions"
                            :key="mode"
                            type="button"
                            :data-tabula-density-option="mode"
                            :aria-pressed="tableState.density.value === mode"
                            class="min-h-7 rounded px-2 text-[11px] font-medium capitalize"
                            :class="
                                tableState.density.value === mode
                                    ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                                    : 'text-tabula-muted hover:text-tabula-text'
                            "
                            @click="onSelectDensity(mode)"
                        >
                            {{ translate(tableState.schema.value, plugin.t, `columns.densities.${mode}`) }}
                        </button>
                    </div>
                </div>

                <div class="flex items-center justify-between gap-2">
                    <span class="text-[11px] font-medium text-tabula-muted">Text wrap</span>
                    <div class="inline-flex rounded border border-tabula-border bg-tabula-surface-subtle p-0.5">
                        <button
                            v-for="option in wrapOptions"
                            :key="option.value"
                            type="button"
                            :data-tabula-wrap-option="option.value"
                            :aria-pressed="tableState.wrapMode.value === option.value"
                            class="min-h-7 rounded px-2 text-[11px] font-medium"
                            :class="
                                tableState.wrapMode.value === option.value
                                    ? 'bg-tabula-surface text-tabula-text shadow-2xs'
                                    : 'text-tabula-muted hover:text-tabula-text'
                            "
                            @click="onSelectWrapMode(option.value)"
                        >
                            {{ option.label }}
                        </button>
                    </div>
                </div>

                <p
                    v-if="formulaActionError !== null"
                    role="alert"
                    class="text-xs text-tabula-danger"
                >
                    {{ formulaActionError }}
                </p>

                <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                    <button
                        v-if="canManageFormulas"
                        type="button"
                        data-tabula-add-formula-btn
                        :disabled="!canCreateMoreFormulas"
                        :title="addFormulaTooltip"
                        class="inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:border-tabula-accent hover:text-tabula-accent disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onAddFormula"
                    >
                        <component :is="plusIcon" class="h-3.5 w-3.5 text-tabula-accent" />
                        <span>Add formula column</span>
                    </button>

                    <button
                        type="button"
                        data-tabula-columns-reset
                        class="ms-auto inline-flex min-h-8 items-center gap-1 rounded border border-tabula-border bg-tabula-surface px-2.5 py-1 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onReset"
                    >
                        <component :is="refreshIcon" class="h-3.5 w-3.5 text-tabula-muted" />
                        <span>{{ translate(tableState.schema.value, plugin.t, 'columns.reset') }}</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</template>
