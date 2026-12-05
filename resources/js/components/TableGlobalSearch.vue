<script setup lang="ts">
import { computed } from 'vue'
import { useFederatedTableSearch } from '../composables/useFederatedTableSearch'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'

const props = defineProps<{
    tables: readonly string[]
    debounceMs?: number | undefined
    placeholder?: string | undefined
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()
const searchIcon = computed(() => resolveIcon('search', plugin.icons))
const clearIcon = computed(() => resolveIcon('x', plugin.icons))

const federated = useFederatedTableSearch(
    () => props.tables,
    props.debounceMs !== undefined ? { debounceMs: props.debounceMs } : {},
)

const isAnyFetching = computed(() =>
    federated.tableCounts.value.some((entry) => entry.isFetching),
)

function onInput(event: Event): void {
    const target = event.target
    if (target instanceof HTMLInputElement) {
        federated.setQuery(target.value)
    }
}
</script>

<template>
    <div
        data-tabula-global-search-root
        class="flex flex-col gap-2 rounded-tabula border border-tabula-border bg-tabula-surface p-3 shadow-2xs"
        :class="props.ui?.globalSearch"
    >
        <div class="relative">
            <span class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-tabula-muted">
                <component :is="searchIcon" class="h-4 w-4" />
            </span>
            <input
                type="search"
                data-tabula-global-search
                :value="federated.query.value"
                :placeholder="props.placeholder ?? 'Search across tables…'"
                :aria-label="props.placeholder ?? 'Search across tables'"
                class="min-h-9 w-full rounded-md border border-tabula-border bg-tabula-surface ps-9 pe-9 py-1.5 text-sm text-tabula-text placeholder:text-tabula-muted focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @input="onInput"
            />
            <button
                v-if="federated.query.value !== ''"
                type="button"
                data-tabula-global-search-clear
                aria-label="Clear search"
                class="absolute inset-y-0 end-0 flex min-w-9 items-center justify-center text-tabula-muted hover:text-tabula-text"
                @click="federated.clear()"
            >
                <component :is="clearIcon" class="h-3.5 w-3.5" />
            </button>
        </div>

        <div class="flex flex-wrap items-center gap-2 text-xs">
            <span
                v-for="entry in federated.tableCounts.value"
                :key="entry.tableName"
                :data-tabula-global-search-count="entry.tableName"
                class="inline-flex items-center gap-1.5 rounded-full border border-tabula-border bg-tabula-surface-subtle px-2.5 py-0.5 text-tabula-muted"
            >
                <span class="font-medium capitalize text-tabula-text">{{ entry.tableName }}</span>
                <span class="rounded-full bg-tabula-surface px-1.5 py-0.25 font-mono text-[11px] tabular-nums text-tabula-accent">
                    {{ entry.count ?? 0 }}
                </span>
            </span>

            <span
                v-if="isAnyFetching"
                role="status"
                class="text-[11px] text-tabula-muted"
            >
                Searching…
            </span>
        </div>
    </div>
</template>
