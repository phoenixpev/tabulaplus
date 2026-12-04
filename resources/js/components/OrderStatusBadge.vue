<script setup lang="ts">
import { computed } from 'vue'
import type { OrderStatus } from '@/types/orders'
import { formatOrderStatus } from '@/utils/formatters'

const { status } = defineProps<{
    status: OrderStatus
}>()

const STATUS_BADGE_STYLE: Record<OrderStatus, { container: string; dot: string }> = {
    pending: {
        container: 'bg-amber-50 text-amber-900 ring-amber-200/80',
        dot: 'bg-amber-600',
    },
    processing: {
        container: 'bg-sky-50 text-sky-900 ring-sky-200/80',
        dot: 'bg-sky-600',
    },
    completed: {
        container: 'bg-emerald-50 text-emerald-900 ring-emerald-200/80',
        dot: 'bg-emerald-600',
    },
    cancelled: {
        container: 'bg-rose-50 text-rose-900 ring-rose-200/80',
        dot: 'bg-rose-600',
    },
}

const badgeStyle = computed(() => STATUS_BADGE_STYLE[status])
const label = computed(() => formatOrderStatus(status))
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset"
        :class="badgeStyle.container"
    >
        <span
            class="size-1.5 rounded-full"
            :class="badgeStyle.dot"
            aria-hidden="true"
        />
        <span>{{ label }}</span>
    </span>
</template>
