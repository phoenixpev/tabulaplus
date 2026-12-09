<script setup lang="ts">
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { ActionSchema, EmptyStateSchema, TableSchema } from '../types/schema'

const {
    schema,
    hasActiveFilters,
    emptyState,
    onClearFilters,
    onTriggerAction = undefined,
    onOpenDiagnostics = undefined,
    showIcon = false,
    showActions = false,
    innerClass = 'mx-auto max-w-md space-y-2',
} = defineProps<{
    schema: TableSchema
    hasActiveFilters: boolean
    emptyState: EmptyStateSchema
    onClearFilters: () => void
    onTriggerAction?: ((action: ActionSchema) => void) | undefined
    onOpenDiagnostics?: (() => void) | undefined
    showIcon?: boolean | undefined
    showActions?: boolean | undefined
    innerClass?: string | undefined
}>()

const slots = defineSlots<{
    empty?: (props: {
        hasActiveFilters: boolean
        emptyState: EmptyStateSchema
        clearFilters: () => void
    }) => unknown
}>()

const plugin = useTabulaContext()
</script>

<template>
    <slot
        v-if="slots.empty"
        name="empty"
        :has-active-filters="hasActiveFilters"
        :empty-state="emptyState"
        :clear-filters="onClearFilters"
    />
    <div v-else :class="innerClass">
        <div
            v-if="showIcon && emptyState.icon"
            class="mx-auto flex h-10 w-10 items-center justify-center rounded-full bg-tabula-surface-subtle text-tabula-muted"
        >
            <component
                :is="resolveIcon(emptyState.icon, plugin.icons)"
                class="h-5 w-5"
            />
        </div>
        <p class="text-sm font-semibold text-tabula-text">
            {{ hasActiveFilters ? emptyState.filtered_heading : emptyState.heading }}
        </p>
        <p class="text-xs text-tabula-muted">
            {{ hasActiveFilters ? emptyState.filtered_description : emptyState.description }}
        </p>
        <template v-if="showActions">
            <div v-if="hasActiveFilters" class="flex flex-wrap items-center justify-center gap-2 pt-2">
                <button
                    type="button"
                    class="inline-flex min-h-9 items-center rounded-md border border-tabula-border bg-tabula-surface px-3 py-1.5 text-xs font-medium text-tabula-text shadow-2xs transition-colors hover:bg-tabula-surface-subtle"
                    @click="onClearFilters()"
                >
                    {{ translate(schema, plugin.t, 'empty.clear_filters') }}
                </button>
                <button
                    v-if="schema.capabilities.ai_diagnostics && onOpenDiagnostics"
                    type="button"
                    data-tabula-ai-diagnose-empty
                    class="inline-flex min-h-9 items-center rounded-md px-2.5 py-1.5 text-xs font-medium text-tabula-accent underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    @click="onOpenDiagnostics()"
                >
                    {{ translate(schema, plugin.t, 'ai.diagnose_empty_link') }}
                </button>
            </div>
            <div
                v-else-if="emptyState.action !== null"
                class="pt-2"
            >
                <button
                    type="button"
                    :data-tabula-action="emptyState.action.key"
                    class="inline-flex min-h-9 items-center gap-1.5 rounded-md bg-tabula-accent px-3.5 py-1.5 text-xs font-medium text-white shadow-2xs transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    @click="onTriggerAction?.(emptyState.action)"
                >
                    {{ emptyState.action.label }}
                </button>
            </div>
        </template>
    </div>
</template>
