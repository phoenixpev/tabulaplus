<script setup lang="ts">
import { computed, onScopeDispose, shallowRef, useTemplateRef, watch } from 'vue'
import { useClipboardCopy } from '../composables/useClipboardCopy'
import { translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { CellComponentProps } from '../types/components'
import type { BreakGlassRevealSchema, MaskedTextCellSchemaProps } from '../types/schema'
import { useTabulaCellEnv } from './cellEnv'
import CellCopyButton from './CellCopyButton.vue'

const props = defineProps<CellComponentProps<string | null, MaskedTextCellSchemaProps>>()
const env = useTabulaCellEnv()
const plugin = useTabulaContext()
const cellRootRef = useTemplateRef<HTMLElement>('cellRootEl')

/**
 * ZERO-LEAK INVARIANT: legacy revealed plaintext lives strictly inside this component-local
 * shallowRef, and break-glass revealed plaintext lives solely inside `env.breakGlass` RAM;
 * neither is ever written into TableRow.cells, QueryClient, or Web Storage.
 */
const revealedValue = shallowRef<string | null>(null)
let hideTimer: ReturnType<typeof setTimeout> | undefined
let isDisposed = false
let revealSeq = 0

const {
    copied: breakGlassCopied,
    copy: copyBreakGlassText,
    reset: resetBreakGlassCopy,
} = useClipboardCopy()

function clearRevealed(): void {
    revealSeq++
    if (hideTimer !== undefined) {
        clearTimeout(hideTimer)
        hideTimer = undefined
    }
    revealedValue.value = null
}

onScopeDispose(() => {
    isDisposed = true
    clearRevealed()
    resetBreakGlassCopy()
})

watch(
    () => props.row._key,
    () => {
        clearRevealed()
        resetBreakGlassCopy()
    },
)

watch(
    () => props.allowedInteractions.includes('reveal'),
    (allowed) => {
        if (!allowed) {
            clearRevealed()
        }
    },
)

const breakGlassConfig = computed<BreakGlassRevealSchema | null>(
    () => props.componentProps.break_glass ?? null,
)
const isBreakGlassMode = computed(() => breakGlassConfig.value !== null)

watch(isBreakGlassMode, (active) => {
    if (active) {
        clearRevealed()
    } else {
        resetBreakGlassCopy()
    }
})

const maskedText = computed(() => {
    if (props.value === null || props.value === undefined) {
        return ''
    }
    return String(props.value)
})

const isEmpty = computed(() => maskedText.value === '')

const canLegacyReveal = computed(
    () =>
        !isBreakGlassMode.value &&
        props.componentProps.revealable === true &&
        props.allowedInteractions.includes('reveal'),
)
const isLegacyRevealed = computed(() => !isBreakGlassMode.value && revealedValue.value !== null)

const canBreakGlassReveal = computed(
    () =>
        isBreakGlassMode.value &&
        props.allowedInteractions.includes('break_glass_reveal') &&
        env.breakGlass !== undefined &&
        !isEmpty.value,
)

const activeBreakGlass = computed(() =>
    isBreakGlassMode.value && env.breakGlass
        ? env.breakGlass.getReveal(props.row._key, props.column.key)
        : null,
)
const isBreakGlassRevealed = computed(() => activeBreakGlass.value !== null)

watch(activeBreakGlass, (nextActive) => {
    if (nextActive === null) {
        resetBreakGlassCopy()
    }
})

const breakGlassRemainingSeconds = computed<number>(() => {
    const active = activeBreakGlass.value
    if (!active || !env.breakGlass) {
        return 0
    }
    return Math.max(0, Math.ceil((active.expiresAtMs - env.breakGlass.nowMs.value) / 1000))
})

const canCopyBreakGlass = computed<boolean>(() => {
    const active = activeBreakGlass.value
    const cfg = breakGlassConfig.value
    return Boolean(
        active &&
            cfg &&
            active.allowCopy &&
            cfg.allow_copy &&
            active.value !== null &&
            active.value !== '',
    )
})

const displayedText = computed(() => {
    if (isEmpty.value) {
        return props.componentProps.empty_text ?? '—'
    }
    if (activeBreakGlass.value !== null) {
        return activeBreakGlass.value.value ?? (props.componentProps.empty_text ?? '—')
    }
    return revealedValue.value ?? maskedText.value
})

const eyeIcon = computed(() => resolveIcon('eye', env.icons))
const eyeOffIcon = computed(() => resolveIcon('eyeOff', env.icons))
const lockIcon = computed(() => resolveIcon('lock', env.icons))
const copyIcon = computed(() => resolveIcon('copy', env.icons))
const checkIcon = computed(() => resolveIcon('check', env.icons))

async function toggleLegacyReveal(): Promise<void> {
    if (isLegacyRevealed.value) {
        clearRevealed()
        return
    }
    if (!canLegacyReveal.value || props.isBusy || isEmpty.value) {
        return
    }

    const requestRowKey = props.row._key
    const seq = ++revealSeq

    try {
        const response = await props.invoke('reveal', {})
        if (
            isDisposed ||
            seq !== revealSeq ||
            props.row._key !== requestRowKey ||
            !canLegacyReveal.value
        ) {
            return
        }
        const secret = response.meta['revealed_value']
        if (typeof secret === 'string') {
            clearRevealed()
            revealedValue.value = secret
            const hideSeconds = Math.max(1, props.componentProps.auto_hide_seconds ?? 15)
            hideTimer = setTimeout(() => {
                clearRevealed()
            }, hideSeconds * 1000)
        }
    } catch {
        // Error surfaced via props.error by useComponentInteractions.
    }
}

function openBreakGlassPrompt(event?: Event): void {
    const cfg = breakGlassConfig.value
    if (!cfg || !canBreakGlassReveal.value || !env.breakGlass) {
        return
    }
    const triggerEl =
        event?.currentTarget instanceof HTMLElement
            ? event.currentTarget
            : (cellRootRef.value?.querySelector<HTMLElement>(
                  '[data-tabula-break-glass-trigger]',
              ) ?? null)
    env.breakGlass.openRevealPrompt({
        rowKey: props.row._key,
        columnKey: props.column.key,
        columnLabel: props.column.label,
        maskedValue: maskedText.value,
        config: cfg,
        triggerEl,
    })
}

function hideBreakGlassReveal(): void {
    resetBreakGlassCopy()
    env.breakGlass?.remask(props.row._key, props.column.key)
}

async function copyBreakGlassSecret(): Promise<void> {
    const active = activeBreakGlass.value
    if (!active || !canCopyBreakGlass.value) {
        return
    }
    const secret = active.value
    if (secret === null || secret === '') {
        return
    }
    const ok = await copyBreakGlassText(secret)
    if (ok) {
        await env.breakGlass?.auditCopy(props.row._key, props.column.key)
    }
}
</script>

<template>
    <div
        ref="cellRootEl"
        class="flex flex-col gap-1"
        :data-tabula-break-glass-cell="isBreakGlassMode ? '' : undefined"
        :data-tabula-break-glass-row="isBreakGlassMode ? row._key : undefined"
        :data-tabula-break-glass-col="isBreakGlassMode ? column.key : undefined"
    >
        <span
            class="inline-flex flex-wrap items-center gap-1.5"
            :class="[
                componentProps.monospace ? 'font-mono text-xs' : 'text-sm',
                isEmpty ? 'text-tabula-muted' : 'text-tabula-text',
            ]"
        >
            <span
                :data-tabula-break-glass-plaintext="isBreakGlassRevealed ? '' : undefined"
                :class="
                    isBreakGlassRevealed && breakGlassConfig?.remask_on_print
                        ? 'print:hidden'
                        : undefined
                "
            >
                {{ displayedText }}
            </span>

            <span
                v-if="isBreakGlassRevealed && breakGlassConfig?.remask_on_print"
                data-tabula-break-glass-print-fallback
                class="hidden print:inline"
            >
                {{ maskedText }}
            </span>

            <template v-if="isBreakGlassMode">
                <button
                    v-if="canBreakGlassReveal && !isBreakGlassRevealed"
                    type="button"
                    data-tabula-stop-row-click
                    data-tabula-break-glass-trigger
                    :disabled="isBusy"
                    :aria-label="`${translate(env.schema?.value, plugin.t, 'break_glass.trigger')} ${column.label}`"
                    class="inline-flex min-h-6 min-w-6 items-center gap-1 rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:opacity-55 print:hidden"
                    @click.stop="openBreakGlassPrompt($event)"
                >
                    <component :is="lockIcon" class="h-3.5 w-3.5" />
                </button>

                <template v-else-if="isBreakGlassRevealed">
                    <span
                        data-tabula-break-glass-countdown
                        :aria-label="
                            translate(env.schema?.value, plugin.t, 'break_glass.countdown', {
                                seconds: breakGlassRemainingSeconds,
                            })
                        "
                        class="inline-flex items-center rounded bg-amber-100 px-1.5 py-0.5 font-mono text-[11px] font-medium tabular-nums text-amber-900 dark:bg-amber-950/60 dark:text-amber-200 print:hidden"
                    >
                        {{ breakGlassRemainingSeconds }}s
                    </span>

                    <button
                        type="button"
                        data-tabula-stop-row-click
                        data-tabula-break-glass-hide
                        :aria-label="`${translate(env.schema?.value, plugin.t, 'break_glass.hide_action')} ${column.label}`"
                        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 print:hidden"
                        @click.stop="hideBreakGlassReveal"
                    >
                        <component :is="eyeOffIcon" class="h-3.5 w-3.5" />
                    </button>

                    <button
                        v-if="canCopyBreakGlass"
                        type="button"
                        data-tabula-stop-row-click
                        data-tabula-break-glass-copy
                        :aria-label="
                            breakGlassCopied
                                ? `${translate(env.schema?.value, plugin.t, 'break_glass.copied_notice')} ${column.label}`
                                : `${translate(env.schema?.value, plugin.t, 'break_glass.copy_action')} ${column.label}`
                        "
                        class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 print:hidden"
                        @click.stop="copyBreakGlassSecret"
                    >
                        <component
                            :is="checkIcon"
                            v-if="breakGlassCopied"
                            class="h-3 w-3 text-emerald-600 dark:text-emerald-400"
                        />
                        <component :is="copyIcon" v-else class="h-3 w-3" />
                    </button>
                </template>
            </template>

            <template v-else>
                <button
                    v-if="canLegacyReveal && !isEmpty"
                    type="button"
                    data-tabula-stop-row-click
                    :disabled="isBusy"
                    :aria-label="isLegacyRevealed ? `Hide ${column.label}` : `Reveal ${column.label}`"
                    :aria-pressed="isLegacyRevealed"
                    class="inline-flex min-h-6 min-w-6 items-center justify-center rounded border border-tabula-border px-1.5 py-0.5 text-xs text-tabula-muted transition-colors hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent focus-visible:outline-offset-2 disabled:opacity-55"
                    @click.stop="toggleLegacyReveal"
                >
                    <component :is="eyeOffIcon" v-if="isLegacyRevealed" class="h-3.5 w-3.5" />
                    <component :is="eyeIcon" v-else class="h-3.5 w-3.5" />
                </button>

                <CellCopyButton
                    v-if="componentProps.copyable && !isEmpty"
                    :text="revealedValue ?? maskedText"
                    :column-label="column.label"
                />
            </template>
        </span>

        <p v-if="error !== null" role="alert" class="text-xs text-tabula-danger">
            {{ error }}
        </p>
    </div>
</template>
