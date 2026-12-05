<script setup lang="ts">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { ActiveFilterChip } from '../types/state'

const {
    chips,
    schema,
    ui,
} = defineProps<{
    chips: readonly ActiveFilterChip[]
    schema: TableSchema
    ui?: DataTableUiClasses | undefined
}>()

const emit = defineEmits<{
    clearAll: []
}>()

const plugin = useTabulaContext()
const clearIcon = computed(() => resolveIcon('x', plugin.icons))
const clearAllLabel = computed(() => translate(schema, plugin.t, 'filters.clear_all'))
</script>

<template>
    <div
        v-if="chips.length > 0"
        data-tabula-filter-chips
        class="flex flex-wrap items-center gap-2 border-b border-tabula-border bg-tabula-surface-subtle/60 px-4 py-2.5"
        :class="ui?.filterChips"
    >
        <span
            v-for="chip in chips"
            :key="chip.key"
            class="inline-flex items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface ps-3 pe-1.5 py-0.5 text-xs text-tabula-text shadow-2xs"
        >
            <span class="font-medium text-tabula-muted">{{ chip.label }}:</span>
            <span>{{ chip.valueLabel }}</span>
            <button
                type="button"
                :aria-label="`Remove ${chip.label}: ${chip.valueLabel}`"
                class="inline-flex min-h-6 min-w-6 items-center justify-center rounded-full text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text"
                @click="chip.clear()"
            >
                <component :is="clearIcon" class="h-3 w-3" />
            </button>
        </span>

        <button
            type="button"
            class="ms-auto inline-flex min-h-9 items-center rounded-md px-2.5 text-xs font-medium text-tabula-muted transition-colors hover:bg-tabula-surface hover:text-tabula-text"
            @click="emit('clearAll')"
        >
            {{ clearAllLabel }}
        </button>
    </div>
</template>
