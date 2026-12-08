<script setup lang="ts">
import { Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import type { CellComponentProps } from '../types/components'
import { sanitizeSafeUrl } from '../utils/url'
import CellCopyButton from './CellCopyButton.vue'

interface LinkCellProps {
    monospace?: boolean | undefined
    copyable?: boolean | undefined
    empty_text?: string | null | undefined
    inertia?: boolean | undefined
    external?: boolean | undefined
    url?: string | undefined
}

const props = defineProps<CellComponentProps<unknown, LinkCellProps>>()

const rawText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const isEmpty = computed(() => rawText.value === '')
const targetUrl = computed(() =>
    sanitizeSafeUrl(props.componentProps.url, { allowMailtoTel: true }),
)
const hasUrl = computed(() => targetUrl.value !== '')
const isExternal = computed(() => props.componentProps.external === true)
const useInertia = computed(() => !isExternal.value && (props.componentProps.inertia ?? true))

const linkClass = computed(() => [
    'inline-flex min-h-6 items-center font-medium text-tabula-accent underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 rounded-xs',
    props.componentProps.monospace ? 'font-mono text-xs' : '',
])
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5"
        :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
    >
        <span v-if="isEmpty">{{ componentProps.empty_text ?? '—' }}</span>

        <a
            v-else-if="hasUrl && isExternal"
            :href="targetUrl"
            target="_blank"
            rel="noopener noreferrer"
            data-tabula-stop-row-click
            :class="linkClass"
            @click.stop
        >
            {{ rawText }}
        </a>

        <Link
            v-else-if="hasUrl && useInertia"
            :href="targetUrl"
            data-tabula-stop-row-click
            :class="linkClass"
            @click.stop
        >
            {{ rawText }}
        </Link>

        <a
            v-else-if="hasUrl"
            :href="targetUrl"
            data-tabula-stop-row-click
            :class="linkClass"
            @click.stop
        >
            {{ rawText }}
        </a>

        <span v-else :class="componentProps.monospace ? 'font-mono text-xs' : ''">
            {{ rawText }}
        </span>

        <CellCopyButton
            v-if="componentProps.copyable && !isEmpty"
            :text="rawText"
            :column-label="column.label"
        />
    </span>
</template>
