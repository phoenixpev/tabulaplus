<script setup lang="ts">
import { computed, useId } from 'vue'
import { useTabulaContext } from '../plugin'
import type { ColumnSchema, TableSchema } from '../types/schema'
import type { ComparisonSentiment, ComparisonSparklinePayload } from '../types/wire'
import {
    buildSparklineSrSummary,
    computeSparklineGeometry,
} from '../utils/comparisonSparkline'

const {
    sparkline,
    sentiment = 'neutral',
    column,
    schema,
    width = 64,
    height = 18,
} = defineProps<{
    sparkline: ComparisonSparklinePayload
    sentiment?: ComparisonSentiment | undefined
    column?: ColumnSchema | undefined
    schema: TableSchema
    width?: number | undefined
    height?: number | undefined
}>()

const plugin = useTabulaContext()
const labelId = useId()

const geometry = computed(() =>
    computeSparklineGeometry(sparkline, {
        width,
        height,
    }),
)

const srSummary = computed(() =>
    buildSparklineSrSummary(sparkline, column, schema, {
        translator: plugin.t,
        formatters: plugin.formatters,
    }),
)

const strokeClass = computed<string>(() => {
    if (sentiment === 'positive') {
        return 'stroke-emerald-600 dark:stroke-emerald-400'
    }
    if (sentiment === 'negative') {
        return 'stroke-rose-600 dark:stroke-rose-400'
    }
    return 'stroke-tabula-muted'
})

const dotClass = computed<string>(() => {
    if (sentiment === 'positive') {
        return 'fill-emerald-600 dark:fill-emerald-400'
    }
    if (sentiment === 'negative') {
        return 'fill-rose-600 dark:fill-rose-400'
    }
    return 'fill-tabula-muted'
})
</script>

<template>
    <span
        v-if="geometry.hasData"
        data-tabula-comparison-sparkline
        class="inline-flex shrink-0 items-center align-middle"
    >
        <svg
            dir="ltr"
            role="img"
            :aria-labelledby="labelId"
            :viewBox="`0 0 ${geometry.width} ${geometry.height}`"
            :width="geometry.width"
            :height="geometry.height"
            class="shrink-0 overflow-visible"
            :class="strokeClass"
        >
            <polyline
                v-for="(points, idx) in geometry.segments"
                :key="idx"
                :points="points"
                fill="none"
                stroke-width="1.5"
                stroke-linecap="round"
                stroke-linejoin="round"
            />
            <circle
                v-for="pt in geometry.singlePoints"
                :key="`pt-${pt.index}`"
                :cx="pt.x"
                :cy="pt.y"
                r="1.75"
                stroke="none"
                :class="dotClass"
            />
            <circle
                v-if="geometry.endPoint && geometry.segments.length > 0"
                :cx="geometry.endPoint.x"
                :cy="geometry.endPoint.y"
                r="1.75"
                stroke="none"
                :class="dotClass"
            />
        </svg>
        <span :id="labelId" class="sr-only">{{ srSummary }}</span>
    </span>
</template>
