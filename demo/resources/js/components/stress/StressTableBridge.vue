<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { onScopeDispose, watch } from 'vue'
import type { UseServerTableReturn } from '@tabula'

const props = defineProps<{
    table: UseServerTableReturn<TCells>
}>()

const emit = defineEmits<{
    ready: [table: UseServerTableReturn<TCells>]
    dispose: []
}>()

watch(
    () => props.table,
    (nextTable) => {
        emit('ready', nextTable)
    },
    { immediate: true },
)

onScopeDispose(() => {
    emit('dispose')
})
</script>

<template />
