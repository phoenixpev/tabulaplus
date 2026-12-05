<script setup lang="ts">
import { computed, shallowRef } from 'vue'
import type { DataTableUiClasses } from '../types/components'
import type { TableDebugTelemetry } from '../types/wire'

const {
    debug,
    transportMode,
    ui,
} = defineProps<{
    debug: TableDebugTelemetry | null
    transportMode: string
    ui?: DataTableUiClasses | undefined
}>()

const showSql = shallowRef(false)
const sqlStatements = computed(() => debug?.sql ?? [])
</script>

<template>
    <div
        v-if="debug !== null"
        data-tabula-debug
        class="border-t border-tabula-border bg-tabula-surface-subtle px-4 py-2 text-xs text-tabula-muted"
        :class="ui?.debug"
    >
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-3 font-mono">
                <span>transport: {{ transportMode }}</span>
                <span v-if="debug.query_count !== undefined">
                    queries: {{ debug.query_count }}
                </span>
                <span v-if="debug.duration_ms !== undefined">
                    duration: {{ debug.duration_ms }}ms
                </span>
            </div>

            <button
                v-if="sqlStatements.length > 0"
                type="button"
                class="min-h-7 rounded border border-tabula-border bg-tabula-surface px-2 py-0.5 text-xs font-medium text-tabula-text hover:bg-tabula-surface-subtle"
                @click="showSql = !showSql"
            >
                {{ showSql ? 'Hide SQL' : `Show SQL (${sqlStatements.length})` }}
            </button>
        </div>

        <ul
            v-if="showSql && sqlStatements.length > 0"
            class="mt-2 space-y-1 border-t border-tabula-border pt-2 font-mono text-[11px]"
        >
            <li v-for="(query, index) in sqlStatements" :key="index" class="break-all">
                {{ query }}
            </li>
        </ul>
    </div>
</template>
