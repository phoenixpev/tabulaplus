<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef, watch } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { parseUtcIsoDate, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { ComparisonMode } from '../types/schema'
import { resolveComparisonModeShortLabel } from '../utils/comparisonSparkline'
import { handleMenuKeydown, handleMenuTriggerKeydown } from '../utils/menuKeyboard'
import { isValidCalendarIsoDate } from '../utils/queryState'

const COMPARISON_ITEM_SELECTOR = 'button[role="menuitemradio"]:not([disabled])'

const {
    table: tableState,
    ui,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
}>()

const plugin = useTabulaContext()

const rootEl = useTemplateRef<HTMLElement>('rootEl')
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl')
const menuEl = useTemplateRef<HTMLElement>('menuEl')
const customStartEl = useTemplateRef<HTMLInputElement>('customStartEl')

const scaleIcon = computed(() => resolveIcon('scale', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const clearIcon = computed(() => resolveIcon('x', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))

const isOpen = shallowRef(false)
const isCustomExpanded = shallowRef(false)
const customStart = shallowRef(tableState.queryState.value.compare_start ?? '')
const customEnd = shallowRef(tableState.queryState.value.compare_end ?? '')
const customValidationError = shallowRef<string | null>(null)
const liveAnnouncement = shallowRef('')

const schema = computed(() => tableState.schema.value)
const comparisonConfig = computed(() => schema.value.period_comparison ?? null)
const comparisonMeta = computed(() => tableState.comparisonMeta.value)
const comparisonMode = computed(() => tableState.comparisonMode.value)
const isComparisonActive = computed(() => tableState.isComparisonActive.value)

const showInactiveHint = computed<boolean>(() => {
    const reason = comparisonMeta.value?.inactive_reason
    return (
        comparisonMode.value !== 'off' &&
        comparisonMeta.value?.active === false &&
        (reason === 'no_active_date_range' || reason === 'open_ended_date_range')
    )
})

const availableModes = computed<readonly ComparisonMode[]>(() => {
    const cfg = comparisonConfig.value
    if (!cfg) {
        return []
    }
    const modes: ComparisonMode[] = ['off']
    for (const mode of cfg.allowed_modes) {
        if (mode === 'custom' && !cfg.allow_custom_range) {
            continue
        }
        if (!modes.includes(mode)) {
            modes.push(mode)
        }
    }
    return modes
})

const showCustomInputs = computed<boolean>(
    () =>
        Boolean(comparisonConfig.value?.allow_custom_range) &&
        availableModes.value.includes('custom') &&
        (isCustomExpanded.value || comparisonMode.value === 'custom'),
)

const activePillLabel = computed<string>(() => {
    const meta = comparisonMeta.value
    const vsPrefix = translate(schema.value, plugin.t, 'comparison.versus_prefix')
    const shortMode = resolveComparisonModeShortLabel(
        comparisonMode.value,
        schema.value,
        plugin.t,
    )

    if (isComparisonActive.value && meta) {
        const compareLabel =
            meta.compare_label && meta.compare_label !== ''
                ? meta.compare_label
                : meta.compare_start && meta.compare_end
                  ? `${meta.compare_start} – ${meta.compare_end}`
                  : ''
        return compareLabel !== ''
            ? `${vsPrefix} ${compareLabel} (${shortMode})`
            : `${translate(schema.value, plugin.t, 'comparison.trigger_label')} (${shortMode})`
    }

    if (comparisonMode.value !== 'off') {
        return `${translate(schema.value, plugin.t, 'comparison.trigger_label')} (${shortMode})`
    }

    return translate(schema.value, plugin.t, 'comparison.trigger_label')
})

watch(
    () => [tableState.queryState.value.compare_start, tableState.queryState.value.compare_end] as const,
    ([nextStart, nextEnd]) => {
        if (typeof nextStart === 'string' && nextStart !== '') {
            customStart.value = nextStart
        } else if (comparisonMode.value !== 'custom') {
            customStart.value = ''
        }
        if (typeof nextEnd === 'string' && nextEnd !== '') {
            customEnd.value = nextEnd
        } else if (comparisonMode.value !== 'custom') {
            customEnd.value = ''
        }
    },
    { flush: 'sync' },
)

watch(comparisonMode, (nextMode) => {
    if (nextMode !== 'custom') {
        isCustomExpanded.value = false
        customValidationError.value = null
    }
})

watch(
    () =>
        [
            comparisonMode.value,
            isComparisonActive.value,
            comparisonMeta.value?.current_label ?? null,
            comparisonMeta.value?.compare_label ?? null,
        ] as const,
    ([nextMode, nextActive, currentLabel, compareLabel], [prevMode, prevActive]) => {
        if (nextMode === 'off' && prevMode !== 'off') {
            liveAnnouncement.value = translate(schema.value, plugin.t, 'comparison.modes.off')
            return
        }
        if (
            nextActive &&
            (!prevActive || nextMode !== prevMode) &&
            currentLabel &&
            compareLabel
        ) {
            liveAnnouncement.value = translate(
                schema.value,
                plugin.t,
                'comparison.aria_announcement',
                {
                    current: currentLabel,
                    compare: compareLabel,
                },
            )
        }
    },
)

useOutsideDismiss(isOpen, {
    listenFocusIn: true,
    isInside: (target) =>
        target instanceof Element && rootEl.value !== null && rootEl.value.contains(target),
    onDismiss: () => {
        isOpen.value = false
    },
    onActiveChange: (active) => {
        tableState.registerActiveOverlay('period-comparison', active)
    },
})

function validateCustomRange(start: string, end: string): string | null {
    const trimmedStart = start.trim()
    const trimmedEnd = end.trim()
    if (!isValidCalendarIsoDate(trimmedStart) || !isValidCalendarIsoDate(trimmedEnd)) {
        return translate(schema.value, plugin.t, 'comparison.hint_select_date_range')
    }
    if (trimmedEnd < trimmedStart) {
        return `${translate(schema.value, plugin.t, 'comparison.custom_end')} >= ${translate(schema.value, plugin.t, 'comparison.custom_start')}`
    }
    const maxDays = comparisonConfig.value?.max_window_days
    if (typeof maxDays === 'number' && maxDays > 0) {
        const diffDays =
            Math.floor(
                (parseUtcIsoDate(trimmedEnd).getTime() - parseUtcIsoDate(trimmedStart).getTime()) /
                    86400000,
            ) + 1
        if (diffDays > maxDays) {
            return `Maximum ${maxDays} days allowed.`
        }
    }
    return null
}

function openMenu(): void {
    isOpen.value = true
    customValidationError.value = null
    isCustomExpanded.value = comparisonMode.value === 'custom'
    if (comparisonMeta.value?.compare_start && customStart.value === '') {
        customStart.value = comparisonMeta.value.compare_start
    }
    if (comparisonMeta.value?.compare_end && customEnd.value === '') {
        customEnd.value = comparisonMeta.value.compare_end
    }
}

function toggleMenu(): void {
    if (isOpen.value) {
        isOpen.value = false
        return
    }
    openMenu()
}

async function onSelectMode(mode: ComparisonMode): Promise<void> {
    customValidationError.value = null
    if (mode === 'custom') {
        isCustomExpanded.value = true
        await nextTick()
        customStartEl.value?.focus()
        return
    }

    isCustomExpanded.value = false
    isOpen.value = false
    tableState.setComparisonMode(mode)
}

function onApplyCustomRange(): void {
    const error = validateCustomRange(customStart.value, customEnd.value)
    if (error !== null) {
        customValidationError.value = error
        return
    }

    customValidationError.value = null
    isOpen.value = false
    tableState.setComparisonMode('custom', {
        start: customStart.value.trim(),
        end: customEnd.value.trim(),
    })
}

function onClearComparison(): void {
    customValidationError.value = null
    isCustomExpanded.value = false
    isOpen.value = false
    tableState.clearComparison()
    triggerEl.value?.focus()
}

function onTriggerKeydown(event: KeyboardEvent): void {
    void handleMenuTriggerKeydown(event, {
        isOpen: isOpen.value,
        open: openMenu,
        close: () => {
            isOpen.value = false
        },
        waitForRender: nextTick,
        resolveMenu: () => menuEl.value,
        itemSelector: COMPARISON_ITEM_SELECTOR,
    })
}

function onMenuKeydown(event: KeyboardEvent): void {
    if (
        event.target instanceof HTMLInputElement &&
        event.key !== 'Escape'
    ) {
        return
    }
    handleMenuKeydown(event, {
        closeMenu: () => {
            isOpen.value = false
        },
        container: menuEl.value,
        itemSelector: COMPARISON_ITEM_SELECTOR,
        triggerSelector: '[data-tabula-comparison-trigger]',
        closeOnTab: !showCustomInputs.value,
        rtl: schema.value.dir === 'rtl',
        focusTriggerOnEscape: true,
    })
}
</script>

<template>
    <div
        ref="rootEl"
        data-tabula-comparison-root
        class="relative inline-flex flex-wrap items-center gap-1.5"
    >
        <div class="inline-flex items-center">
            <button
                ref="triggerEl"
                type="button"
                data-tabula-comparison-trigger
                aria-haspopup="menu"
                :aria-expanded="isOpen"
                class="inline-flex min-h-9 items-center gap-1.5 border px-3 py-1.5 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="[
                    comparisonMode !== 'off' ? 'rounded-s-md' : 'rounded-md',
                    isComparisonActive
                        ? 'border-tabula-accent/50 bg-tabula-accent/10 text-tabula-accent hover:bg-tabula-accent/15'
                        : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
                    ui?.comparisonControl,
                ]"
                @click.stop="toggleMenu"
                @keydown="onTriggerKeydown"
            >
                <component :is="scaleIcon" class="h-3.5 w-3.5 shrink-0" />
                <span>{{ activePillLabel }}</span>
                <component :is="chevronDownIcon" class="h-3.5 w-3.5 shrink-0 opacity-75" />
            </button>

            <button
                v-if="comparisonMode !== 'off'"
                type="button"
                data-tabula-comparison-clear
                :aria-label="translate(schema, plugin.t, 'comparison.clear')"
                :title="translate(schema, plugin.t, 'comparison.clear')"
                class="inline-flex min-h-9 items-center justify-center rounded-e-md border border-s-0 px-2 py-1.5 text-xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="
                    isComparisonActive
                        ? 'border-tabula-accent/50 bg-tabula-accent/10 text-tabula-accent hover:bg-tabula-accent/20'
                        : 'border-tabula-border bg-tabula-surface text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text'
                "
                @click.stop="onClearComparison"
            >
                <component :is="clearIcon" class="h-3.5 w-3.5 shrink-0" />
            </button>
        </div>

        <span
            v-if="showInactiveHint"
            data-tabula-comparison-hint
            role="status"
            class="text-xs text-amber-700 dark:text-amber-300"
        >
            {{ translate(schema, plugin.t, 'comparison.hint_select_date_range') }}
        </span>

        <div
            v-if="isOpen"
            ref="menuEl"
            data-tabula-comparison-menu
            role="menu"
            :aria-label="translate(schema, plugin.t, 'comparison.trigger_label')"
            class="absolute end-0 top-full z-40 mt-1.5 w-72 max-w-[92vw] rounded-tabula border border-tabula-border bg-tabula-surface py-1 shadow-xl"
            @keydown="onMenuKeydown"
        >
            <button
                v-for="mode in availableModes"
                :key="mode"
                type="button"
                role="menuitemradio"
                :data-tabula-comparison-mode="mode"
                :aria-checked="comparisonMode === mode"
                class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                :class="comparisonMode === mode ? 'bg-tabula-surface-subtle font-semibold' : ''"
                @click="onSelectMode(mode)"
            >
                <span>{{ translate(schema, plugin.t, `comparison.modes.${mode}`) }}</span>
                <component
                    :is="checkIcon"
                    v-if="comparisonMode === mode"
                    class="h-3.5 w-3.5 shrink-0 text-tabula-accent"
                />
            </button>

            <div
                v-if="showCustomInputs"
                class="mt-1 space-y-2 border-t border-tabula-border px-3 pt-2.5 pb-2"
            >
                <div class="grid grid-cols-2 gap-2">
                    <label class="flex flex-col gap-1 text-[11px] font-medium text-tabula-muted">
                        <span>{{ translate(schema, plugin.t, 'comparison.custom_start') }}</span>
                        <input
                            ref="customStartEl"
                            v-model="customStart"
                            type="date"
                            dir="ltr"
                            data-tabula-comparison-custom-start
                            :aria-label="translate(schema, plugin.t, 'comparison.custom_start')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @input="customValidationError = null"
                        />
                    </label>
                    <label class="flex flex-col gap-1 text-[11px] font-medium text-tabula-muted">
                        <span>{{ translate(schema, plugin.t, 'comparison.custom_end') }}</span>
                        <input
                            v-model="customEnd"
                            type="date"
                            dir="ltr"
                            data-tabula-comparison-custom-end
                            :min="customStart || undefined"
                            :aria-label="translate(schema, plugin.t, 'comparison.custom_end')"
                            class="min-h-8 rounded border border-tabula-border bg-tabula-surface px-2 py-1 text-xs text-tabula-text focus:border-tabula-accent focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @input="customValidationError = null"
                        />
                    </label>
                </div>

                <p
                    v-if="customValidationError !== null"
                    data-tabula-comparison-custom-error
                    role="alert"
                    class="text-[11px] text-rose-600 dark:text-rose-400"
                >
                    {{ customValidationError }}
                </p>

                <div class="flex justify-end">
                    <button
                        type="button"
                        data-tabula-comparison-custom-apply
                        class="inline-flex min-h-8 items-center rounded-md bg-tabula-accent px-3 py-1 text-xs font-medium text-white shadow-2xs transition-opacity hover:opacity-90 focus-visible:outline-2 focus-visible:outline-tabula-accent"
                        @click="onApplyCustomRange"
                    >
                        {{ translate(schema, plugin.t, 'comparison.apply') }}
                    </button>
                </div>
            </div>
        </div>

        <span class="sr-only" aria-live="polite" data-tabula-comparison-announcement>
            {{ liveAnnouncement }}
        </span>
    </div>
</template>
