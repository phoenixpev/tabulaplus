<script setup lang="ts">
import { computed, onScopeDispose, shallowRef, watch } from 'vue'
import { resolveIcon } from '../icons'
import type { CellComponentProps } from '../types/components'
import { useTabulaCellEnv } from './cellEnv'

interface AvatarCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    subtitle_monospace?: boolean | undefined
    truncate?: boolean | undefined
    subtitle?: string | undefined
    size?: 'sm' | 'md' | 'lg' | undefined
    shape?: 'circle' | 'rounded' | undefined
    image_url?: string | null | undefined
    initials?: string | undefined
    alt?: string | undefined
}

const props = defineProps<CellComponentProps<unknown, AvatarCellProps>>()
const env = useTabulaCellEnv()

const imageError = shallowRef(false)
const copied = shallowRef(false)
let copyTimer: ReturnType<typeof setTimeout> | undefined

watch(
    () => props.componentProps.image_url,
    () => {
        imageError.value = false
    },
)

onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
    }
})

const rawText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const isEmpty = computed(() => rawText.value === '')
const shouldTruncate = computed(() => props.componentProps.truncate ?? true)
const subtitleText = computed(() => props.componentProps.subtitle ?? '')
const hasSubtitle = computed(() => subtitleText.value !== '')

const imageUrl = computed(() => props.componentProps.image_url ?? null)
const showImage = computed(() => Boolean(imageUrl.value) && !imageError.value)

const resolvedInitials = computed(() => {
    if (props.componentProps.initials && props.componentProps.initials !== '') {
        return props.componentProps.initials
    }
    const words = rawText.value.trim().split(/\s+/).filter(Boolean)
    return words
        .slice(0, 2)
        .map((word) => word.charAt(0).toUpperCase())
        .join('')
})

const altText = computed(() => props.componentProps.alt || rawText.value || props.column.label)

const sizeClass = computed(() => {
    switch (props.componentProps.size) {
        case 'sm':
            return 'h-7 w-7 text-[11px]'
        case 'lg':
            return 'h-11 w-11 text-sm'
        case 'md':
        default:
            return 'h-9 w-9 text-xs'
    }
})

const shapeClass = computed(() =>
    props.componentProps.shape === 'rounded' ? 'rounded-md' : 'rounded-full',
)

const checkIcon = computed(() => resolveIcon('check', env.icons))
const copyIcon = computed(() => resolveIcon('copy', env.icons))

async function copyText(): Promise<void> {
    if (rawText.value === '' || typeof navigator === 'undefined' || !navigator.clipboard) {
        return
    }
    try {
        await navigator.clipboard.writeText(rawText.value)
        copied.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copied.value = false
            copyTimer = undefined
        }, 1500)
    } catch {
        // Ignore clipboard denial errors gracefully.
    }
}
</script>

<template>
    <div class="flex min-w-0 items-center gap-2.5 text-start">
        <div
            class="relative inline-flex shrink-0 items-center justify-center overflow-hidden border border-tabula-border bg-tabula-surface-subtle font-semibold text-tabula-muted"
            :class="[sizeClass, shapeClass]"
        >
            <img
                v-if="showImage && imageUrl"
                :src="imageUrl"
                :alt="altText"
                loading="lazy"
                class="h-full w-full object-cover"
                @error="imageError = true"
            />
            <span v-else aria-hidden="true">{{ resolvedInitials || '?' }}</span>
        </div>

        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
            <div class="flex min-w-0 items-center gap-1.5">
                <span
                    :title="shouldTruncate && !isEmpty ? rawText : undefined"
                    class="min-w-0 font-medium"
                    :class="[
                        shouldTruncate ? 'truncate' : '',
                        componentProps.monospace ? 'font-mono text-xs' : 'text-sm',
                        isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
                    ]"
                >
                    {{ isEmpty ? (componentProps.empty_text ?? '—') : rawText }}
                </span>

                <button
                    v-if="componentProps.copyable && !isEmpty"
                    type="button"
                    data-tabula-stop-row-click
                    :aria-label="copied ? `Copied ${column.label}` : `Copy ${column.label}`"
                    class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2"
                    @click.stop="copyText"
                >
                    <component
                        :is="checkIcon"
                        v-if="copied"
                        class="h-3 w-3 text-emerald-600 dark:text-emerald-400"
                    />
                    <component :is="copyIcon" v-else class="h-3 w-3" />
                </button>
            </div>

            <span
                v-if="hasSubtitle"
                :title="shouldTruncate ? subtitleText : undefined"
                class="min-w-0 text-xs text-tabula-muted"
                :class="[
                    shouldTruncate ? 'truncate' : '',
                    componentProps.subtitle_monospace ? 'font-mono' : '',
                ]"
            >
                {{ subtitleText }}
            </span>
        </div>
    </div>
</template>
