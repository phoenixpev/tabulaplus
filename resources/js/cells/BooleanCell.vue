<script setup lang="ts">
import { computed } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface BooleanCellProps {
    true_label?: string | undefined
    false_label?: string | undefined
    icons?: boolean | undefined
    empty_text?: string | undefined
}

const props = defineProps<CellComponentProps<boolean | number | string | null, BooleanCellProps>>()
const env = useTabulaCellEnv()

const isNull = computed(() => props.value === null || props.value === undefined || props.value === '')
const isTruthy = computed(() => {
    if (typeof props.value === 'boolean') {
        return props.value
    }
    if (typeof props.value === 'number') {
        return props.value !== 0
    }
    if (typeof props.value === 'string') {
        const lower = props.value.toLowerCase()
        return lower === '1' || lower === 'true' || lower === 'yes'
    }
    return false
})

const labelText = computed(() => {
    if (isNull.value) {
        return props.componentProps.empty_text ?? '—'
    }
    return isTruthy.value
        ? props.componentProps.true_label ?? 'Yes'
        : props.componentProps.false_label ?? 'No'
})

const showIcons = computed(() => props.componentProps.icons ?? true)
const iconComponent = computed(() =>
    resolveIcon(isTruthy.value ? 'check' : 'x', env.icons),
)
</script>

<template>
    <span v-if="isNull" class="text-xs text-tabula-muted">{{ labelText }}</span>
    <span
        v-else
        class="inline-flex items-center gap-1.5 text-xs font-medium"
        :class="
            isTruthy
                ? 'text-emerald-700 dark:text-emerald-300'
                : 'text-tabula-muted'
        "
    >
        <component :is="iconComponent" v-if="showIcons" class="h-3.5 w-3.5" />
        <span>{{ labelText }}</span>
    </span>
</template>
