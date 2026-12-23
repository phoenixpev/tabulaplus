<script setup lang="ts" generic="TCells extends Record<string, unknown> = Record<string, unknown>">
import { computed, nextTick, shallowRef, useTemplateRef, watch, type ComputedRef } from 'vue'
import { useOutsideDismiss } from '../composables/useOutsideDismiss'
import { formatDate, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { DataTableUiClasses, UseServerTableReturn } from '../types/components'
import type { TableFxMeta } from '../types/wire'
import { handleMenuKeydown, handleMenuTriggerKeydown } from '../utils/menuKeyboard'

const CURRENCY_ITEM_SELECTOR = 'button[role="radio"]:not([disabled])'

interface FxTableExtensions {
    currency?: ComputedRef<string | null> | undefined
    fxMeta?: ComputedRef<TableFxMeta | null> | undefined
    canToggleCurrency?: ComputedRef<boolean> | undefined
    setCurrency?: ((currency: string | null) => void) | undefined
}

function getFxExtensions(table: unknown): FxTableExtensions | null {
    if (table === null || typeof table !== 'object') {
        return null
    }
    return table as FxTableExtensions
}

const {
    table: tableState,
    ui,
    currency: currencyProp,
    fxMeta: fxMetaProp,
    canToggleCurrency: canToggleCurrencyProp = undefined,
} = defineProps<{
    table: UseServerTableReturn<TCells>
    ui?: DataTableUiClasses | undefined
    currency?: string | null | undefined
    fxMeta?: TableFxMeta | null | undefined
    canToggleCurrency?: boolean | undefined
}>()

const emit = defineEmits<{
    'update:currency': [currency: string | null]
}>()

const plugin = useTabulaContext()

const rootEl = useTemplateRef<HTMLElement>('rootEl')
const triggerEl = useTemplateRef<HTMLButtonElement>('triggerEl')
const menuEl = useTemplateRef<HTMLElement>('menuEl')

const coinsIcon = computed(() => resolveIcon('coins', plugin.icons))
const chevronDownIcon = computed(() => resolveIcon('chevronDown', plugin.icons))
const checkIcon = computed(() => resolveIcon('check', plugin.icons))
const alertIcon = computed(() => resolveIcon('alertCircle', plugin.icons))
const closeIcon = computed(() => resolveIcon('x', plugin.icons))

const isOpen = shallowRef(false)
const liveAnnouncement = shallowRef('')

const fxExtensions = computed(() => getFxExtensions(tableState))
const schema = computed(() => tableState.schema.value)
const fxConfig = computed(() => schema.value.fx ?? null)

const effectiveCanToggle = computed<boolean>(() => {
    if (canToggleCurrencyProp !== undefined) {
        return canToggleCurrencyProp
    }
    if (fxExtensions.value?.canToggleCurrency !== undefined) {
        return fxExtensions.value.canToggleCurrency.value
    }
    return fxConfig.value?.allow_user_toggle === true
})

const effectiveCurrency = computed<string>(() => {
    const raw =
        currencyProp !== undefined
            ? currencyProp
            : fxExtensions.value?.currency !== undefined
              ? fxExtensions.value.currency.value
              : (tableState.queryState.value.currency ?? fxConfig.value?.default_currency ?? null)
    if (typeof raw === 'string' && raw.trim() !== '') {
        return raw.trim().toLowerCase() === 'native' ? 'native' : raw.trim().toUpperCase()
    }
    return 'native'
})

const effectiveFxMeta = computed<TableFxMeta | null>(() => {
    if (fxMetaProp !== undefined) {
        return fxMetaProp
    }
    if (fxExtensions.value?.fxMeta !== undefined) {
        return fxExtensions.value.fxMeta.value
    }
    return tableState.meta.value.fx ?? null
})

const currencyOptions = computed<Array<{ value: string; label: string }>>(() => {
    const cfg = fxConfig.value
    if (!cfg) {
        return []
    }
    const list: Array<{ value: string; label: string }> = []
    if (cfg.allow_native) {
        list.push({
            value: 'native',
            label: translate(schema.value, plugin.t, 'fx.native'),
        })
    }
    for (const code of cfg.allowed_currencies) {
        const normalized = code.trim().toUpperCase()
        if (normalized !== '' && !list.some((entry) => entry.value === normalized)) {
            list.push({ value: normalized, label: normalized })
        }
    }
    return list
})

const activeLabel = computed<string>(() => {
    if (effectiveCurrency.value === 'native') {
        return translate(schema.value, plugin.t, 'fx.native')
    }
    return effectiveCurrency.value
})

const hasStaleRates = computed<boolean>(() => effectiveFxMeta.value?.stale === true)
const unconvertibleCount = computed<number>(() => effectiveFxMeta.value?.unconvertible_count ?? 0)
const hasWarning = computed<boolean>(() => hasStaleRates.value || unconvertibleCount.value > 0)

const triggerAriaLabel = computed<string>(() => {
    const base = `${translate(schema.value, plugin.t, 'fx.label')}: ${activeLabel.value}`
    if (!hasWarning.value) {
        return base
    }
    const warnings: string[] = []
    if (hasStaleRates.value) {
        warnings.push(translate(schema.value, plugin.t, 'fx.stale_warning'))
    }
    if (unconvertibleCount.value > 0) {
        warnings.push(
            translate(schema.value, plugin.t, 'fx.unconvertible_count', {
                count: unconvertibleCount.value,
                currency: effectiveFxMeta.value?.reporting_currency ?? activeLabel.value,
            }),
        )
    }
    return `${base}. ${warnings.join('. ')}`
})

const rateModeLabel = computed<string>(() => {
    const mode = effectiveFxMeta.value?.rate_mode ?? fxConfig.value?.rate_mode
    return mode === 'transaction_date' ? 'Transaction date' : 'Spot'
})

const hasPopoverDetails = computed<boolean>(() => {
    const meta = effectiveFxMeta.value
    if (!meta) {
        return false
    }
    return (
        meta.active ||
        meta.rates_used.length > 0 ||
        meta.missing_rates.length > 0 ||
        meta.unconvertible_count > 0 ||
        meta.stale
    )
})

const showTriggerPopover = computed<boolean>(
    () => effectiveCanToggle.value || hasPopoverDetails.value,
)

function formatQuoteTimestamp(iso: string): string {
    return formatDate(
        iso,
        {
            locale: schema.value.locale,
            timezone: schema.value.timezone,
            format: 'datetime',
        },
        plugin.formatters,
    )
}

watch(effectiveCurrency, (next, prev) => {
    if (prev !== undefined && next !== prev) {
        const label =
            next === 'native' ? translate(schema.value, plugin.t, 'fx.native') : next
        liveAnnouncement.value = `${translate(schema.value, plugin.t, 'fx.label')}: ${label}`
    }
})

useOutsideDismiss(isOpen, {
    listenFocusIn: true,
    isInside: (target) =>
        target instanceof Element && rootEl.value !== null && rootEl.value.contains(target),
    onDismiss: () => {
        isOpen.value = false
    },
    onActiveChange: (active) => {
        tableState.registerActiveOverlay('currency-control', active)
    },
})

function openMenu(): void {
    if (!showTriggerPopover.value) {
        return
    }
    isOpen.value = true
}

function toggleMenu(): void {
    if (!showTriggerPopover.value) {
        return
    }
    isOpen.value = !isOpen.value
}

function onSelectCurrency(nextValue: string): void {
    if (!effectiveCanToggle.value) {
        return
    }
    isOpen.value = false
    const payload = nextValue === 'native' ? 'native' : nextValue.toUpperCase()
    if (typeof fxExtensions.value?.setCurrency === 'function') {
        fxExtensions.value.setCurrency(payload)
    }
    emit('update:currency', payload)
    triggerEl.value?.focus()
}

function onTriggerKeydown(event: KeyboardEvent): void {
    if (!showTriggerPopover.value) {
        return
    }
    void handleMenuTriggerKeydown(event, {
        isOpen: isOpen.value,
        open: openMenu,
        close: () => {
            isOpen.value = false
        },
        waitForRender: nextTick,
        resolveMenu: () => menuEl.value,
        itemSelector: CURRENCY_ITEM_SELECTOR,
    })
}

watch(isOpen, async (open) => {
    if (!open || effectiveCanToggle.value) {
        return
    }
    await nextTick()
    if (isOpen.value && !effectiveCanToggle.value) {
        menuEl.value?.focus()
    }
})

function closeDialogAndFocusTrigger(): void {
    isOpen.value = false
    triggerEl.value?.focus()
}

function onMenuKeydown(event: KeyboardEvent): void {
    handleMenuKeydown(event, {
        closeMenu: () => {
            isOpen.value = false
        },
        container: menuEl.value,
        itemSelector: CURRENCY_ITEM_SELECTOR,
        triggerSelector: '[data-tabula-currency-trigger]',
        rtl: schema.value.dir === 'rtl',
        closeOnTab: false,
        focusTriggerOnEscape: true,
    })
}
</script>

<template>
    <div
        v-if="fxConfig?.enabled"
        ref="rootEl"
        data-tabula-currency-root
        class="relative inline-flex items-center"
    >
        <button
            v-if="showTriggerPopover"
            ref="triggerEl"
            type="button"
            data-tabula-currency-trigger
            aria-haspopup="dialog"
            :aria-expanded="isOpen"
            :aria-label="triggerAriaLabel"
            class="inline-flex min-h-9 items-center gap-1.5 rounded-md border px-2.5 py-1.5 text-xs font-medium shadow-2xs transition-colors focus-visible:outline-2 focus-visible:outline-tabula-accent"
            :class="[
                effectiveCurrency !== 'native'
                    ? 'border-tabula-accent/50 bg-tabula-accent/10 text-tabula-accent hover:bg-tabula-accent/15'
                    : 'border-tabula-border bg-tabula-surface text-tabula-text hover:bg-tabula-surface-subtle',
                ui?.currencyControl,
            ]"
            @click.stop="toggleMenu"
            @keydown="onTriggerKeydown"
        >
            <component :is="coinsIcon" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
            <span class="font-mono tabular-nums">{{ activeLabel }}</span>
            <component
                :is="alertIcon"
                v-if="hasWarning"
                data-tabula-currency-warning-dot
                class="h-3.5 w-3.5 shrink-0 text-amber-700 dark:text-amber-400"
                aria-hidden="true"
            />
            <component :is="chevronDownIcon" class="h-3.5 w-3.5 shrink-0 opacity-75" aria-hidden="true" />
        </button>

        <span
            v-else
            data-tabula-currency-readonly
            class="inline-flex min-h-9 items-center gap-1.5 rounded-md border border-tabula-border bg-tabula-surface-subtle px-2.5 py-1.5 text-xs font-medium text-tabula-text"
            :class="ui?.currencyControl"
        >
            <component :is="coinsIcon" class="h-3.5 w-3.5 shrink-0 text-tabula-muted" aria-hidden="true" />
            <span class="font-mono tabular-nums">{{ activeLabel }}</span>
        </span>

        <div
            v-if="isOpen"
            ref="menuEl"
            data-tabula-currency-menu
            role="dialog"
            :tabindex="!effectiveCanToggle ? -1 : undefined"
            :aria-label="translate(schema, plugin.t, 'fx.label')"
            class="absolute end-0 top-full z-40 mt-1.5 w-72 max-w-[92vw] rounded-tabula border border-tabula-border bg-tabula-surface py-1 shadow-xl focus-visible:outline-2 focus-visible:outline-tabula-accent"
            @keydown="onMenuKeydown"
        >
            <div
                v-if="effectiveCanToggle"
                role="radiogroup"
                :aria-label="translate(schema, plugin.t, 'fx.label')"
            >
                <button
                    v-for="opt in currencyOptions"
                    :key="opt.value"
                    type="button"
                    role="radio"
                    :data-tabula-currency-option="opt.value"
                    :aria-checked="effectiveCurrency === opt.value"
                    class="flex w-full items-center justify-between gap-2 px-3 py-1.5 text-start text-xs text-tabula-text hover:bg-tabula-surface-subtle focus-visible:outline-2 focus-visible:outline-tabula-accent"
                    :class="effectiveCurrency === opt.value ? 'bg-tabula-surface-subtle font-semibold' : ''"
                    @click="onSelectCurrency(opt.value)"
                >
                    <span :class="opt.value !== 'native' ? 'font-mono tabular-nums' : ''">
                        {{ opt.label }}
                    </span>
                    <component
                        :is="checkIcon"
                        v-if="effectiveCurrency === opt.value"
                        class="h-3.5 w-3.5 shrink-0 text-tabula-accent"
                        aria-hidden="true"
                    />
                </button>
            </div>

            <section
                v-if="effectiveFxMeta"
                data-tabula-currency-details
                :aria-label="translate(schema, plugin.t, 'fx.rate_info')"
                class="space-y-1.5 px-3 py-2 text-[11px] text-tabula-muted"
                :class="effectiveCanToggle ? 'mt-1 border-t border-tabula-border' : ''"
            >
                <div class="flex items-center justify-between gap-2 font-medium text-tabula-text">
                    <span>{{ translate(schema, plugin.t, 'fx.rate_info') }}</span>
                    <div class="flex items-center gap-1">
                        <span class="rounded bg-tabula-surface-subtle px-1.5 py-0.5 text-[10px] text-tabula-muted">
                            {{ rateModeLabel }}
                        </span>
                        <button
                            v-if="!effectiveCanToggle"
                            type="button"
                            :aria-label="translate(schema, plugin.t, 'actions.close')"
                            class="inline-flex min-h-6 min-w-6 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                            @click="closeDialogAndFocusTrigger"
                        >
                            <component :is="closeIcon" class="h-3.5 w-3.5" aria-hidden="true" />
                        </button>
                    </div>
                </div>

                <div
                    v-if="hasStaleRates"
                    data-tabula-currency-stale
                    role="status"
                    class="flex items-center gap-1.5 rounded border border-amber-300 bg-amber-50 px-2 py-1 text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    <component :is="alertIcon" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    <span>{{ translate(schema, plugin.t, 'fx.stale_warning') }}</span>
                </div>

                <div
                    v-if="unconvertibleCount > 0"
                    data-tabula-currency-unconvertible
                    role="status"
                    class="rounded border border-amber-300 bg-amber-50 px-2 py-1 text-amber-900 dark:border-amber-700/70 dark:bg-amber-950/40 dark:text-amber-200"
                >
                    <p>
                        {{
                            translate(schema, plugin.t, 'fx.unconvertible_count', {
                                count: unconvertibleCount,
                                currency: effectiveFxMeta.reporting_currency ?? activeLabel,
                            })
                        }}
                    </p>
                    <p v-if="effectiveFxMeta.missing_rates.length > 0" class="mt-0.5 font-mono text-[10px]">
                        {{
                            translate(schema, plugin.t, 'fx.missing_rates', {
                                pairs: effectiveFxMeta.missing_rates.join(', '),
                            })
                        }}
                    </p>
                </div>

                <ul v-if="effectiveFxMeta.rates_used.length > 0" class="space-y-1">
                    <li
                        v-for="quote in effectiveFxMeta.rates_used"
                        :key="`${quote.from}-${quote.to}-${quote.as_of}`"
                        class="space-y-0.5 rounded bg-tabula-surface-subtle/60 px-2 py-1"
                    >
                        <div class="flex items-center justify-between gap-2 font-mono tabular-nums text-tabula-text">
                            <span>
                                {{
                                    translate(schema, plugin.t, 'fx.rate_line', {
                                        from: quote.from,
                                        rate: quote.rate,
                                        to: quote.to,
                                    })
                                }}
                            </span>
                            <span
                                v-if="quote.stale"
                                class="rounded bg-amber-100 px-1 py-0.5 font-sans text-[10px] font-medium text-amber-800 dark:bg-amber-950 dark:text-amber-200"
                            >
                                Stale
                            </span>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[10px] text-tabula-muted">
                            <span>{{ translate(schema, plugin.t, 'fx.source', { source: quote.source }) }}</span>
                            <span>
                                {{
                                    translate(schema, plugin.t, 'fx.as_of', {
                                        time: formatQuoteTimestamp(quote.as_of),
                                    })
                                }}
                            </span>
                        </div>
                    </li>
                </ul>

                <p v-if="effectiveFxMeta.rates_used_truncated" class="text-[10px] italic text-tabula-muted">
                    Additional exchange rates omitted.
                </p>
            </section>
        </div>

        <span class="sr-only" aria-live="polite" data-tabula-currency-announcement>
            {{ liveAnnouncement }}
        </span>
    </div>
</template>
