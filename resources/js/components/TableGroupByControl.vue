<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef, type ComputedRef } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { GroupByOptionSchema } from '../types/schema'
import { moveArrayItem } from '../utils/pivot'
import { escapeSelectorAttr } from '../utils/dom'

interface GroupByTableExtensions {
    groupByLevels?: ComputedRef<readonly string[]> | undefined
    addGroupByLevel?: ((key: string) => void) | undefined
    removeGroupByLevel?: ((key: string) => void) | undefined
    reorderGroupByLevels?: ((levels: string[]) => void) | undefined
}

function getGroupByExtensions(table: unknown): GroupByTableExtensions | null {
    if (table === null || typeof table !== 'object') {
        return null
    }
    return table as GroupByTableExtensions
}

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    'update:group-by': [levels: readonly string[]]
}>()

const plugin = useTabulaContext()

const plusIcon = computed(() => resolveIcon('plus', plugin.icons))
const removeIcon = computed(() => resolveIcon('x', plugin.icons))
const arrowUpIcon = computed(() => resolveIcon('arrowUp', plugin.icons))
const arrowDownIcon = computed(() => resolveIcon('arrowDown', plugin.icons))

const rootEl = useTemplateRef<HTMLElement>('rootEl')
const levelSelectEl = useTemplateRef<HTMLSelectElement>('levelSelectEl')
const isAddingLevel = shallowRef(false)
const liveAnnouncement = shallowRef('')

const schema = computed(() => tableState.schema.value)
const options = computed<readonly GroupByOptionSchema[]>(() => schema.value.group_by_options)
const optionLabelMap = computed<Map<string, string>>(() => {
    const map = new Map<string, string>()
    for (const opt of options.value) {
        map.set(opt.key, opt.label)
    }
    return map
})

const maxLevels = computed<number>(() => {
    if (typeof schema.value.max_group_levels === 'number' && schema.value.max_group_levels >= 1) {
        return Math.floor(schema.value.max_group_levels)
    }
    return schema.value.capabilities.multi_level_grouping ? 3 : 1
})

const groupExtensions = computed(() => getGroupByExtensions(tableState))

const activeLevels = computed<readonly string[]>(() => {
    if (groupExtensions.value?.groupByLevels !== undefined) {
        return groupExtensions.value.groupByLevels.value
    }
    const raw = tableState.groupBy.value
    if (!raw || raw.trim() === '') {
        return []
    }
    return raw
        .split(',')
        .map((segment) => segment.trim())
        .filter((segment) => segment !== '')
})

const primaryLevel = computed<string>(() => activeLevels.value[0] ?? '')
const secondaryLevels = computed<readonly string[]>(() => activeLevels.value.slice(1))

const availableAddOptions = computed<readonly GroupByOptionSchema[]>(() =>
    options.value.filter((opt) => !activeLevels.value.includes(opt.key)),
)

const canAddMoreLevels = computed<boolean>(
    () =>
        maxLevels.value > 1 &&
        activeLevels.value.length > 0 &&
        activeLevels.value.length < maxLevels.value &&
        availableAddOptions.value.length > 0,
)

const isAtMaxLevels = computed<boolean>(
    () => maxLevels.value > 1 && activeLevels.value.length >= maxLevels.value,
)

function getOptionLabel(key: string): string {
    return optionLabelMap.value.get(key) ?? key
}

function commitLevels(nextLevels: readonly string[], announce?: string): void {
    const normalized = nextLevels.slice(0, maxLevels.value)
    if (typeof groupExtensions.value?.reorderGroupByLevels === 'function' && normalized.length > 0) {
        groupExtensions.value.reorderGroupByLevels([...normalized])
    } else {
        tableState.setGroupBy(normalized.length > 0 ? normalized.join(',') : null)
    }
    emit('update:group-by', normalized)
    if (announce) {
        liveAnnouncement.value = announce
    }
}

function onPrimaryChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const selected = target.value.trim()
    isAddingLevel.value = false
    if (selected === '') {
        commitLevels([], `${translate(schema.value, plugin.t, 'grouping.label')}: ${translate(schema.value, plugin.t, 'grouping.none')}`)
        return
    }
    const rest = activeLevels.value.slice(1).filter((key) => key !== selected)
    commitLevels([selected, ...rest], `${translate(schema.value, plugin.t, 'grouping.label')}: ${getOptionLabel(selected)}`)
}

async function openAddLevelSelect(): Promise<void> {
    isAddingLevel.value = true
    await nextTick()
    levelSelectEl.value?.focus()
}

async function cancelAddLevel(): Promise<void> {
    isAddingLevel.value = false
    await nextTick()
    rootEl.value?.querySelector<HTMLElement>('[data-tabula-group-by-add]')?.focus()
}

async function onAddLevelSelect(event: Event): Promise<void> {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const selected = target.value.trim()
    isAddingLevel.value = false
    if (selected === '' || activeLevels.value.includes(selected)) {
        return
    }
    const next = [...activeLevels.value, selected]
    if (typeof groupExtensions.value?.addGroupByLevel === 'function') {
        groupExtensions.value.addGroupByLevel(selected)
        emit('update:group-by', next)
        liveAnnouncement.value = `${translate(schema.value, plugin.t, 'grouping.add_level')}: ${getOptionLabel(selected)}`
    } else {
        commitLevels(
            next,
            `${translate(schema.value, plugin.t, 'grouping.add_level')}: ${getOptionLabel(selected)}`,
        )
    }
    await nextTick()
    const root = rootEl.value
    if (!root) {
        return
    }
    const addBtn = root.querySelector<HTMLElement>('[data-tabula-group-by-add]')
    if (addBtn) {
        addBtn.focus()
        return
    }
    const removeButtons = root.querySelectorAll<HTMLElement>('[data-tabula-group-by-remove]')
    const lastRemoveBtn = removeButtons.length > 0 ? removeButtons.item(removeButtons.length - 1) : null
    ;(lastRemoveBtn ?? root.querySelector<HTMLElement>('[data-tabula-group-by]'))?.focus()
}

async function onRemoveLevel(key: string): Promise<void> {
    const removedIdx = activeLevels.value.indexOf(key)
    isAddingLevel.value = false
    const next = activeLevels.value.filter((entry) => entry !== key)
    if (typeof groupExtensions.value?.removeGroupByLevel === 'function') {
        groupExtensions.value.removeGroupByLevel(key)
        emit('update:group-by', next)
        liveAnnouncement.value = `${translate(schema.value, plugin.t, 'grouping.remove_level')}: ${getOptionLabel(key)}`
    } else {
        commitLevels(
            next,
            `${translate(schema.value, plugin.t, 'grouping.remove_level')}: ${getOptionLabel(key)}`,
        )
    }
    await nextTick()
    const root = rootEl.value
    if (!root) {
        return
    }
    const prevKey = removedIdx > 1 ? next[removedIdx - 1] : undefined
    if (prevKey) {
        const prevRemoveBtn = root.querySelector<HTMLElement>(
            `[data-tabula-group-by-remove="${escapeSelectorAttr(prevKey)}"]`,
        )
        if (prevRemoveBtn) {
            prevRemoveBtn.focus()
            return
        }
    }
    root.querySelector<HTMLElement>('[data-tabula-group-by]')?.focus()
}

async function onMoveLevel(index: number, direction: -1 | 1): Promise<void> {
    const next = moveArrayItem(activeLevels.value, index, direction)
    const movedKey = activeLevels.value[index]
    const labelKey = direction === -1 ? 'grouping.move_up' : 'grouping.move_down'
    commitLevels(
        next,
        movedKey
            ? `${translate(schema.value, plugin.t, labelKey)}: ${getOptionLabel(movedKey)}`
            : undefined,
    )
    const newIndex = index + direction
    await nextTick()
    const root = rootEl.value
    if (!root) {
        return
    }
    if (newIndex === 0) {
        const moveDownBtn = root.querySelector<HTMLElement>('[data-tabula-group-by-move-down="0"]')
        ;(moveDownBtn ?? root.querySelector<HTMLElement>('[data-tabula-group-by]'))?.focus()
        return
    }
    const primarySelector =
        direction === -1
            ? `[data-tabula-group-by-move-up="${newIndex}"]`
            : `[data-tabula-group-by-move-down="${newIndex}"]`
    const fallbackSelector =
        direction === -1
            ? `[data-tabula-group-by-move-down="${newIndex}"]`
            : `[data-tabula-group-by-move-up="${newIndex}"]`
    const targetBtn =
        root.querySelector<HTMLElement>(primarySelector) ??
        root.querySelector<HTMLElement>(fallbackSelector) ??
        root.querySelector<HTMLElement>('[data-tabula-group-by]')
    targetBtn?.focus()
}
</script>

<template>
    <div
        v-if="options.length > 0"
        ref="rootEl"
        data-tabula-group-by-control
        class="inline-flex flex-wrap items-center gap-1.5"
        :class="ui?.groupByControl"
    >
        <label class="inline-flex items-center gap-1.5 text-xs text-tabula-muted">
            <span class="whitespace-nowrap font-medium">{{ translate(schema, plugin.t, 'grouping.label') }}</span>
            <select
                data-tabula-group-by
                :aria-label="translate(schema, plugin.t, 'grouping.label')"
                :value="primaryLevel"
                class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-xs font-medium text-tabula-text shadow-2xs focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @change="onPrimaryChange"
            >
                <option value="">
                    {{ translate(schema, plugin.t, 'grouping.none') }}
                </option>
                <option
                    v-for="opt in options"
                    :key="opt.key"
                    :value="opt.key"
                >
                    {{ opt.label }}
                </option>
            </select>
        </label>

        <button
            v-if="secondaryLevels.length > 0"
            type="button"
            data-tabula-group-by-move-down="0"
            :aria-label="`${translate(schema, plugin.t, 'grouping.move_down')}: ${getOptionLabel(primaryLevel)}`"
            class="inline-flex min-h-7 min-w-7 items-center justify-center rounded border border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
            @click="onMoveLevel(0, 1)"
        >
            <component :is="arrowDownIcon" class="h-3 w-3" aria-hidden="true" />
        </button>

        <div
            v-if="secondaryLevels.length > 0"
            class="inline-flex flex-wrap items-center gap-1"
            role="list"
            :aria-label="translate(schema, plugin.t, 'grouping.label')"
        >
            <div
                v-for="(levelKey, sIdx) in secondaryLevels"
                :key="levelKey"
                role="listitem"
                :data-tabula-group-by-level="levelKey"
                class="inline-flex items-center gap-0.5 rounded-md border border-tabula-accent/40 bg-tabula-accent/10 ps-2 pe-0.5 py-0.5 text-xs font-medium text-tabula-accent"
            >
                <span class="me-1">{{ getOptionLabel(levelKey) }}</span>
                <button
                    type="button"
                    :data-tabula-group-by-move-up="sIdx + 1"
                    :aria-label="`${translate(schema, plugin.t, 'grouping.move_up')}: ${getOptionLabel(levelKey)}`"
                    class="inline-flex min-h-6 min-w-6 items-center justify-center rounded hover:bg-tabula-accent/15 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onMoveLevel(sIdx + 1, -1)"
                >
                    <component :is="arrowUpIcon" class="h-3 w-3" aria-hidden="true" />
                </button>
                <button
                    v-if="sIdx + 1 < activeLevels.length - 1"
                    type="button"
                    :data-tabula-group-by-move-down="sIdx + 1"
                    :aria-label="`${translate(schema, plugin.t, 'grouping.move_down')}: ${getOptionLabel(levelKey)}`"
                    class="inline-flex min-h-6 min-w-6 items-center justify-center rounded hover:bg-tabula-accent/15 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onMoveLevel(sIdx + 1, 1)"
                >
                    <component :is="arrowDownIcon" class="h-3 w-3" aria-hidden="true" />
                </button>
                <button
                    type="button"
                    :data-tabula-group-by-remove="levelKey"
                    :aria-label="`${translate(schema, plugin.t, 'grouping.remove_level')}: ${getOptionLabel(levelKey)}`"
                    class="inline-flex min-h-6 min-w-6 items-center justify-center rounded hover:bg-tabula-accent/15 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onRemoveLevel(levelKey)"
                >
                    <component :is="removeIcon" class="h-3 w-3" aria-hidden="true" />
                </button>
            </div>
        </div>

        <template v-if="canAddMoreLevels">
            <select
                v-if="isAddingLevel"
                ref="levelSelectEl"
                data-tabula-group-by-level-select
                :aria-label="translate(schema, plugin.t, 'grouping.add_level')"
                class="min-h-8 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text shadow-2xs focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @change="onAddLevelSelect"
                @blur="isAddingLevel = false"
                @keydown.escape.prevent.stop="cancelAddLevel"
            >
                <option value="">
                    {{ translate(schema, plugin.t, 'grouping.add_level') }}…
                </option>
                <option
                    v-for="opt in availableAddOptions"
                    :key="opt.key"
                    :value="opt.key"
                >
                    {{ opt.label }}
                </option>
            </select>

            <button
                v-else
                type="button"
                data-tabula-group-by-add
                :aria-label="translate(schema, plugin.t, 'grouping.add_level')"
                :title="translate(schema, plugin.t, 'grouping.add_level')"
                class="inline-flex min-h-8 items-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2 py-1 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click="openAddLevelSelect"
            >
                <component :is="plusIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                <span class="hidden sm:inline">{{ translate(schema, plugin.t, 'grouping.add_level') }}</span>
            </button>
        </template>

        <span
            v-else-if="isAtMaxLevels"
            data-tabula-group-by-max-hint
            class="text-[11px] text-tabula-muted"
        >
            {{ translate(schema, plugin.t, 'grouping.max_levels', { max: maxLevels }) }}
        </span>

        <span class="sr-only" aria-live="polite" data-tabula-group-by-announcement>
            {{ liveAnnouncement }}
        </span>
    </div>
</template>
