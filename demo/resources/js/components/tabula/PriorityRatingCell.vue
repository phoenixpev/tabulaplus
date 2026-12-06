<script setup lang="ts">
import { computed, useTemplateRef } from 'vue'
import type { CellComponentProps } from '@tabula'

export interface PriorityRatingComponentProps {
    max_stars?: number | undefined
}

const props = defineProps<CellComponentProps<number | null, PriorityRatingComponentProps>>()
const groupRef = useTemplateRef<HTMLElement>('groupEl')

const maxStars = computed(() => {
    const raw = props.componentProps.max_stars
    if (typeof raw !== 'number' || !Number.isFinite(raw)) {
        return 5
    }
    return Math.max(1, Math.trunc(raw))
})

const stars = computed(() =>
    Array.from({ length: maxStars.value }, (_, index) => index + 1),
)

const canRate = computed(() => props.allowedInteractions.includes('rate'))

const currentRating = computed(() => {
    if (typeof props.value !== 'number' || !Number.isFinite(props.value)) {
        return 0
    }
    const truncated = Math.trunc(props.value)
    if (truncated < 1) {
        return 0
    }
    return Math.min(maxStars.value, truncated)
})

function focusStar(targetStar: number): void {
    const button = groupRef.value?.querySelector<HTMLButtonElement>(
        `button[data-star="${targetStar}"]`,
    )
    button?.focus()
}

async function submitRating(rating: number): Promise<void> {
    if (props.isBusy || !canRate.value) {
        return
    }
    if (rating < 1 || rating > maxStars.value) {
        return
    }

    try {
        await props.invoke('rate', { rating })
    } catch {
        // Error state is surfaced via props.error by useComponentInteractions.
    }
}

function onKeydown(event: KeyboardEvent, currentStar: number): void {
    if (props.isBusy || !canRate.value) {
        return
    }

    if (event.key === 'ArrowRight' || event.key === 'ArrowUp') {
        event.preventDefault()
        focusStar(Math.min(maxStars.value, currentStar + 1))
        return
    }

    if (event.key === 'ArrowLeft' || event.key === 'ArrowDown') {
        event.preventDefault()
        focusStar(Math.max(1, currentStar - 1))
        return
    }

    if (event.key === 'Home') {
        event.preventDefault()
        focusStar(1)
        return
    }

    if (event.key === 'End') {
        event.preventDefault()
        focusStar(maxStars.value)
        return
    }

    if (/^[1-9]$/.test(event.key)) {
        const numeric = Number(event.key)
        if (numeric >= 1 && numeric <= maxStars.value) {
            event.preventDefault()
            focusStar(numeric)
            void submitRating(numeric)
        }
    }
}
</script>

<template>
    <div data-tabula-stop-row-click class="inline-flex flex-col items-start gap-1">
        <div class="inline-flex items-center gap-1.5">
            <div
                ref="groupEl"
                role="group"
                :aria-label="`Priority rating for ${props.column.label}`"
                data-tabula-stop-row-click
                class="inline-flex items-center gap-0.5 rounded-md border border-tabula-border bg-tabula-surface px-1 py-0.5 shadow-2xs"
            >
                <button
                    v-for="star in stars"
                    :key="star"
                    type="button"
                    data-tabula-stop-row-click
                    :data-star="star"
                    :aria-label="`Rate ${star} out of ${maxStars} stars`"
                    :aria-pressed="currentRating === star"
                    :disabled="props.isBusy || !canRate"
                    class="inline-flex min-h-6 min-w-6 items-center justify-center rounded transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent disabled:cursor-not-allowed disabled:opacity-60"
                    :class="
                        star <= currentRating
                            ? 'text-amber-500 hover:text-amber-600 dark:text-amber-400 dark:hover:text-amber-300'
                            : 'text-slate-300 hover:text-amber-400 dark:text-slate-600 dark:hover:text-amber-300'
                    "
                    @click.stop="submitRating(star)"
                    @keydown.stop="onKeydown($event, star)"
                >
                    <svg
                        viewBox="0 0 20 20"
                        fill="currentColor"
                        class="size-4"
                        aria-hidden="true"
                    >
                        <path
                            fill-rule="evenodd"
                            d="M10.868 2.884c-.321-.772-1.415-.772-1.736 0l-1.83 4.401-4.753.381c-.833.067-1.171 1.107-.536 1.651l3.62 3.102-1.106 4.637c-.194.813.691 1.456 1.405 1.02L10 15.591l4.069 2.485c.713.436 1.598-.207 1.404-1.02l-1.106-4.637 3.62-3.102c.635-.544.297-1.584-.536-1.65l-4.752-.382-1.831-4.401Z"
                            clip-rule="evenodd"
                        />
                    </svg>
                </button>
            </div>

            <span
                data-rating-value
                class="font-mono text-xs font-medium tabular-nums text-tabula-muted"
            >
                {{ currentRating > 0 ? `${currentRating}/${maxStars}` : '—' }}
            </span>

            <span
                v-if="!canRate"
                data-rating-readonly
                class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] font-medium text-tabula-muted ring-1 ring-inset ring-tabula-border"
            >
                Read-only
            </span>
        </div>

        <p v-if="props.error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ props.error }}
        </p>
    </div>
</template>
