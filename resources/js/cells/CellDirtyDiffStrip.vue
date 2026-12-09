<script setup lang="ts">
import { computed } from 'vue'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import { useTabulaCellEnv } from './cellEnv'

const props = defineProps<{
    rowKey: string
    columnKey: string
    columnLabel: string
    beforeDisplay: string
    afterDisplay: string
}>()

const env = useTabulaCellEnv()
const plugin = useTabulaContext()

const revertIcon = computed(() => resolveIcon('arrowUturnLeft', env.icons))
const revertLabel = computed(() =>
    translate(env.schema?.value, plugin.t, 'ai.batch_edit_revert_cell', {
        column: props.columnLabel,
    }),
)
const changedSrText = computed(() =>
    translate(env.schema?.value, plugin.t, 'ai.batch_edit_changed_sr', {
        before: props.beforeDisplay,
        after: props.afterDisplay,
    }),
)

function onRevert(): void {
    env.revertCellChange?.(props.rowKey, props.columnKey)
}
</script>

<template>
    <div
        data-tabula-cell-diff
        class="mt-0.5 flex flex-wrap items-center gap-1 text-[11px] leading-tight"
    >
        <span class="sr-only">{{ changedSrText }}</span>
        <span aria-hidden="true" class="line-through text-tabula-muted">{{ beforeDisplay }}</span>
        <span aria-hidden="true" class="inline-block text-tabula-muted rtl:rotate-180">→</span>
        <span aria-hidden="true" class="font-medium text-amber-900 dark:text-amber-200">{{
            afterDisplay
        }}</span>
        <button
            type="button"
            data-tabula-cell-revert
            data-tabula-stop-row-click
            :aria-label="revertLabel"
            :title="revertLabel"
            class="ms-0.5 inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded border border-amber-300/80 bg-tabula-surface px-1 text-tabula-muted transition-colors hover:border-tabula-accent hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent dark:border-amber-700/70"
            @click.stop="onRevert"
        >
            <component :is="revertIcon" class="h-3 w-3" />
        </button>
    </div>
</template>
