<script setup lang="ts">
import { computed } from 'vue'
import { formatNumber, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses } from '../types/components'
import type { TableSchema } from '../types/schema'
import type { PaginationMeta } from '../types/wire'

const {
    meta,
    perPage,
    schema,
    ui,
    isLoadingMore = false,
} = defineProps<{
    meta: PaginationMeta
    perPage: number
    schema: TableSchema
    ui?: DataTableUiClasses | undefined
    isLoadingMore?: boolean | undefined
}>()

const emit = defineEmits<{
    firstPage: []
    previousPage: []
    nextPage: []
    loadMore: []
    lastPage: []
    'update:perPage': [size: number]
}>()

const plugin = useTabulaContext()

const firstIcon = computed(() => resolveIcon('chevronsLeft', plugin.icons))
const prevIcon = computed(() => resolveIcon('chevronLeft', plugin.icons))
const nextIcon = computed(() => resolveIcon('chevronRight', plugin.icons))
const lastIcon = computed(() => resolveIcon('chevronsRight', plugin.icons))

const summaryText = computed(() => {
    const locale = schema.locale || 'en'

    if (meta.mode === 'offset') {
        if (meta.total === 0 || meta.from === null || meta.to === null) {
            return translate(schema, plugin.t, 'pagination.no_results')
        }

        const fromFormatted = formatNumber(meta.from, { locale }, plugin.formatters)
        const toFormatted = formatNumber(meta.to, { locale }, plugin.formatters)
        const totalFormatted = formatNumber(meta.total, { locale }, plugin.formatters)

        if (meta.total_capped) {
            return translate(schema, plugin.t, 'pagination.showing_capped', {
                from: fromFormatted,
                to: toFormatted,
                total: totalFormatted,
            })
        }

        if (meta.total_is_estimate) {
            return translate(schema, plugin.t, 'pagination.showing_estimated', {
                from: fromFormatted,
                to: toFormatted,
                total: totalFormatted,
            })
        }

        return translate(schema, plugin.t, 'pagination.showing', {
            from: fromFormatted,
            to: toFormatted,
            total: totalFormatted,
        })
    }

    if (meta.mode === 'simple') {
        if (meta.from === null || meta.to === null) {
            return translate(schema, plugin.t, 'pagination.no_results')
        }

        return translate(schema, plugin.t, 'pagination.showing_simple', {
            from: formatNumber(meta.from, { locale }, plugin.formatters),
            to: formatNumber(meta.to, { locale }, plugin.formatters),
        })
    }

    if (meta.total !== null) {
        const totalFormatted = formatNumber(meta.total, { locale }, plugin.formatters)
        return meta.total_capped ? `${totalFormatted}+` : `${totalFormatted} results`
    }

    return ''
})

const pageLabel = computed(() => {
    const locale = schema.locale || 'en'
    if (meta.mode === 'offset') {
        return translate(schema, plugin.t, 'pagination.page_of', {
            page: formatNumber(meta.current_page, { locale }, plugin.formatters),
            last_page: formatNumber(meta.last_page, { locale }, plugin.formatters),
        })
    }
    if (meta.mode === 'simple') {
        return translate(schema, plugin.t, 'pagination.page', {
            page: formatNumber(meta.current_page, { locale }, plugin.formatters),
        })
    }
    return ''
})

function onPerPageChange(event: Event): void {
    const target = event.target
    if (!(target instanceof HTMLSelectElement)) {
        return
    }
    const parsed = Number(target.value)
    if (Number.isFinite(parsed) && parsed > 0) {
        emit('update:perPage', parsed)
    }
}
</script>

<template>
    <div
        data-tabula-pagination
        class="flex flex-col gap-3 border-t border-tabula-border bg-tabula-surface-subtle/70 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:px-5"
        :class="ui?.pagination"
    >
        <p class="text-sm text-tabula-muted">
            {{ summaryText }}
        </p>

        <div class="flex flex-wrap items-center justify-between gap-4 sm:justify-end">
            <div v-if="schema.per_page_options.length > 0" class="flex items-center gap-2">
                <label
                    :for="`tabula-per-page-${schema.name}`"
                    class="text-xs font-medium text-tabula-muted"
                >
                    {{ translate(schema, plugin.t, 'pagination.rows_per_page') }}
                </label>
                <select
                    :id="`tabula-per-page-${schema.name}`"
                    :value="perPage"
                    class="min-h-9 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-sm text-tabula-text shadow-2xs transition-colors hover:border-slate-400"
                    @change="onPerPageChange"
                >
                    <option
                        v-for="optionSize in schema.per_page_options"
                        :key="optionSize"
                        :value="optionSize"
                    >
                        {{ optionSize }}
                    </option>
                </select>
            </div>

            <nav
                :aria-label="translate(schema, plugin.t, 'accessibility.pagination_nav')"
                class="flex items-center gap-1.5"
            >
                <button
                    v-if="meta.mode === 'offset'"
                    type="button"
                    :aria-label="translate(schema, plugin.t, 'pagination.first')"
                    :disabled="!meta.has_previous"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                    @click="emit('firstPage')"
                >
                    <component :is="firstIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                    <span class="hidden sm:inline">
                        {{ translate(schema, plugin.t, 'pagination.first') }}
                    </span>
                </button>

                <button
                    v-if="meta.mode !== 'load_more'"
                    type="button"
                    :aria-label="translate(schema, plugin.t, 'pagination.previous')"
                    :disabled="!meta.has_previous"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                    @click="emit('previousPage')"
                >
                    <component :is="prevIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                    <span>{{ translate(schema, plugin.t, 'pagination.previous') }}</span>
                </button>

                <span
                    v-if="pageLabel !== ''"
                    class="px-2 text-xs font-medium tabular-nums text-tabula-text"
                >
                    {{ pageLabel }}
                </span>

                <button
                    type="button"
                    :aria-label="translate(schema, plugin.t, 'pagination.next')"
                    :disabled="!meta.has_more || (meta.mode === 'load_more' && isLoadingMore)"
                    :data-tabula-load-more="meta.mode === 'load_more' ? 'true' : undefined"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                    @click="meta.mode === 'load_more' ? emit('loadMore') : emit('nextPage')"
                >
                    <span>
                        {{
                            meta.mode === 'load_more'
                                ? isLoadingMore
                                    ? translate(schema, plugin.t, 'pagination.loading_more')
                                    : translate(schema, plugin.t, 'pagination.load_more')
                                : translate(schema, plugin.t, 'pagination.next')
                        }}
                    </span>
                    <component :is="nextIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                </button>

                <button
                    v-if="meta.mode === 'offset'"
                    type="button"
                    :aria-label="translate(schema, plugin.t, 'pagination.last')"
                    :disabled="!meta.has_more"
                    class="inline-flex min-h-9 min-w-9 items-center justify-center gap-1 rounded-md border border-tabula-border bg-tabula-surface px-2.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle disabled:cursor-not-allowed disabled:opacity-45"
                    @click="emit('lastPage')"
                >
                    <span class="hidden sm:inline">
                        {{ translate(schema, plugin.t, 'pagination.last') }}
                    </span>
                    <component :is="lastIcon" class="h-3.5 w-3.5 rtl:rotate-180" />
                </button>
            </nav>
        </div>
    </div>
</template>
