<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, useTemplateRef } from 'vue'
import { formatNumber } from '../formatters'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { SemanticTone, TableTabSchema } from '../types/schema'
import { computeRovingIndex } from '../utils/menuKeyboard'
import { TAB_BADGE_TONE_CLASSES } from '../utils/styles'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const tablistRef = useTemplateRef<HTMLElement>('tablistEl')

const tabs = computed(() => tableState.schema.value.tabs)

const activeKey = computed<string | null>(
    () => tableState.activeTab.value ?? tabs.value[0]?.key ?? null,
)

function getTabCount(tab: TableTabSchema): string | null {
    const raw = tableState.dynamic.value.tab_counts[tab.key]
    if (raw === undefined || raw === null) {
        return null
    }
    return formatNumber(raw, { locale: tableState.schema.value.locale || 'en' }, plugin.formatters)
}

function getBadgeClass(tone: SemanticTone): string {
    return TAB_BADGE_TONE_CLASSES[tone] ?? TAB_BADGE_TONE_CLASSES.neutral
}

function onTabKeydown(event: KeyboardEvent, currentIndex: number): void {
    const nextIndex = computeRovingIndex(event.key, currentIndex, tabs.value.length, {
        orientation: 'horizontal',
        rtl: tableState.schema.value.dir === 'rtl',
    })
    if (nextIndex === null) {
        return
    }
    event.preventDefault()
    const buttons = tablistRef.value?.querySelectorAll<HTMLButtonElement>('[role="tab"]')
    buttons?.[nextIndex]?.focus()
}
</script>

<template>
    <div
        v-if="tabs.length > 0"
        ref="tablistEl"
        data-tabula-tabs-bar
        role="tablist"
        aria-label="Quick filter tabs"
        class="flex flex-wrap items-center gap-1 border-b border-tabula-border bg-tabula-surface px-4 pt-2 sm:px-5"
        :class="ui?.toolbar"
    >
        <button
            v-for="(tab, index) in tabs"
            :key="tab.key"
            type="button"
            role="tab"
            :aria-selected="activeKey === tab.key"
            :tabindex="activeKey === tab.key ? 0 : -1"
            :data-tabula-tab="tab.key"
            class="inline-flex min-h-9 items-center gap-2 border-b-2 px-3 py-1.5 text-xs font-medium transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
            :class="
                activeKey === tab.key
                    ? 'border-tabula-accent text-tabula-accent'
                    : 'border-transparent text-tabula-muted hover:text-tabula-text'
            "
            @click="tableState.setTab(tab.key)"
            @keydown="onTabKeydown($event, index)"
        >
            <span>{{ tab.label }}</span>
            <span
                v-if="getTabCount(tab) !== null"
                data-tabula-tab-count
                class="inline-flex min-w-5 items-center justify-center rounded-full px-1.5 py-0.5 text-[11px] font-semibold tabular-nums"
                :class="getBadgeClass(tab.badge_tone)"
            >
                {{ getTabCount(tab) }}
            </span>
        </button>
    </div>
</template>
