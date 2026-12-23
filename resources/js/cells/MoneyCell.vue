<script setup lang="ts">
import { computed, onScopeDispose, shallowRef, useId, useTemplateRef, watch } from 'vue'
import { formatDate, formatMoney, translate } from '../formatters'
import { resolveIcon } from '../icons'
import { useTabulaContext } from '../plugin'
import type { CellComponentProps } from '../types/components'
import type { CellFxMeta } from '../types/wire'
import { resolveMoneyCurrency } from '../utils/cellValues'
import { useTabulaCellEnv } from './cellEnv'

interface MoneyCellProps {
    currency?: string | undefined
    currency_column?: string | null | undefined
    in_cents?: boolean | undefined
    locale?: string | undefined
    empty_text?: string | undefined
}

const props = defineProps<CellComponentProps<number | string | null, MoneyCellProps>>()
const env = useTabulaCellEnv()
const plugin = useTabulaContext()

const alertIcon = computed(() => resolveIcon('alertCircle', env.icons))
const infoIcon = computed(() => resolveIcon('info', env.icons))

const wrapperEl = useTemplateRef<HTMLElement>('wrapperEl')
const tooltipId = useId()
const isTooltipOpen = shallowRef(false)
let isDismissedByEscape = false

function onDocumentEscape(event: KeyboardEvent): void {
    if (event.key === 'Escape' && isTooltipOpen.value) {
        event.preventDefault()
        event.stopPropagation()
        dismissTooltip()
    }
}

watch(isTooltipOpen, (open) => {
    if (typeof document === 'undefined') {
        return
    }
    if (open) {
        document.addEventListener('keydown', onDocumentEscape, true)
    } else {
        document.removeEventListener('keydown', onDocumentEscape, true)
    }
})

onScopeDispose(() => {
    if (typeof document !== 'undefined') {
        document.removeEventListener('keydown', onDocumentEscape, true)
    }
})

function openTooltip(): void {
    if (isDismissedByEscape || !fxTooltip.value) {
        return
    }
    isTooltipOpen.value = true
}

function toggleTooltip(): void {
    if (!fxTooltip.value) {
        return
    }
    isDismissedByEscape = false
    isTooltipOpen.value = !isTooltipOpen.value
}

function dismissTooltip(): void {
    isDismissedByEscape = true
    isTooltipOpen.value = false
}

function onPointerLeave(): void {
    isDismissedByEscape = false
    if (typeof document !== 'undefined' && wrapperEl.value?.contains(document.activeElement)) {
        return
    }
    isTooltipOpen.value = false
}

function onFocusOut(event: FocusEvent): void {
    const nextTarget = event.relatedTarget
    if (nextTarget instanceof Node && wrapperEl.value?.contains(nextTarget)) {
        return
    }
    isDismissedByEscape = false
    isTooltipOpen.value = false
}

const resolvedLocale = computed(() => props.componentProps.locale ?? env.locale.value)

const activeCurrency = computed(() =>
    resolveMoneyCurrency(props.row, props.column, props.componentProps as Record<string, unknown>),
)

const fxMeta = computed<CellFxMeta | null>(
    () => props.row._cell_meta?.[props.column.key]?.fx ?? null,
)

const isEmpty = computed(() => props.value === null || props.value === undefined || props.value === '')

const formattedNative = computed(() =>
    formatMoney(
        props.value,
        activeCurrency.value,
        {
            locale: resolvedLocale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            inCents: props.componentProps.in_cents ?? true,
            emptyText: props.componentProps.empty_text,
        },
        env.formatters,
    ),
)

const isFxConverted = computed<boolean>(
    () => fxMeta.value !== null && !fxMeta.value.unconvertible && fxMeta.value.converted !== null,
)

const isFxUnconvertible = computed<boolean>(() => fxMeta.value?.unconvertible === true)

const isSameCurrency = computed<boolean>(() => {
    const fx = fxMeta.value
    if (!fx) {
        return true
    }
    return fx.native_currency.trim().toUpperCase() === fx.currency.trim().toUpperCase()
})

const formattedConverted = computed<string>(() => {
    const fx = fxMeta.value
    if (!fx || fx.converted === null) {
        return formattedNative.value
    }
    return formatMoney(
        fx.converted,
        fx.currency,
        {
            locale: resolvedLocale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            inCents: fx.in_cents,
            emptyText: props.componentProps.empty_text,
        },
        env.formatters,
    )
})

const nativeSubtitleText = computed<string>(() => {
    const fx = fxMeta.value
    if (!fx) {
        return ''
    }
    const rawNative = fx.native_amount !== null && fx.native_amount !== undefined ? fx.native_amount : props.value
    return formatMoney(
        rawNative,
        fx.native_currency || activeCurrency.value,
        {
            locale: resolvedLocale.value,
            timezone: env.timezone.value,
            column: props.column,
            row: props.row,
            inCents: props.componentProps.in_cents ?? true,
            emptyText: props.componentProps.empty_text,
        },
        env.formatters,
    )
})

const showNativeSubtitle = computed<boolean>(
    () =>
        isFxConverted.value &&
        !isSameCurrency.value &&
        !isEmpty.value &&
        env.schema?.value.fx?.show_native_subtitle !== false,
)

const currencyPairSuffix = computed<string>(() => {
    const fx = fxMeta.value
    if (
        !fx ||
        !fx.native_currency ||
        !fx.currency ||
        fx.native_currency.toUpperCase() === fx.currency.toUpperCase()
    ) {
        return ''
    }
    return ` (${fx.native_currency.toUpperCase()} → ${fx.currency.toUpperCase()})`
})

const fxTooltip = computed<string | undefined>(() => {
    const fx = fxMeta.value
    if (!fx) {
        return undefined
    }
    const schema = env.schema?.value ?? null
    if (fx.unconvertible) {
        return `${translate(schema, plugin.t, 'fx.unconvertible')}${currencyPairSuffix.value}`
    }
    if (!isFxConverted.value || isSameCurrency.value) {
        return fx.stale ? `${translate(schema, plugin.t, 'fx.stale_warning')}${currencyPairSuffix.value}` : undefined
    }
    const parts: string[] = [
        translate(schema, plugin.t, 'fx.native_value', { value: nativeSubtitleText.value }),
    ]
    if (fx.rate !== null && fx.rate !== '') {
        parts.push(
            translate(schema, plugin.t, 'fx.rate_line', {
                from: fx.native_currency.toUpperCase(),
                rate: fx.rate,
                to: fx.currency.toUpperCase(),
            }),
        )
    }
    if (fx.source) {
        parts.push(translate(schema, plugin.t, 'fx.source', { source: fx.source }))
    }
    if (fx.as_of) {
        const formattedAsOf = formatDate(
            fx.as_of,
            {
                locale: resolvedLocale.value,
                timezone: env.timezone.value,
                format: 'datetime',
            },
            env.formatters,
        )
        parts.push(translate(schema, plugin.t, 'fx.as_of', { time: formattedAsOf }))
    }
    if (fx.stale) {
        parts.push(translate(schema, plugin.t, 'fx.stale_warning'))
    }
    return parts.join(' · ')
})

const fxWarningLabel = computed<string>(() => {
    const schema = env.schema?.value ?? null
    if (isFxUnconvertible.value) {
        return `${translate(schema, plugin.t, 'fx.unconvertible')}${currencyPairSuffix.value}`
    }
    return `${translate(schema, plugin.t, 'fx.stale_warning')}${currencyPairSuffix.value}`
})

const fxDetailsAriaLabel = computed<string>(() =>
    translate(env.schema?.value ?? null, plugin.t, 'fx.rate_info'),
)
</script>

<template>
    <span
        v-if="fxMeta === null || (!isFxConverted && !isFxUnconvertible)"
        class="font-mono text-sm font-medium tabular-nums"
        :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
    >
        {{ formattedNative }}
    </span>

    <span
        v-else
        ref="wrapperEl"
        class="relative inline-flex flex-col items-end leading-tight"
        data-tabula-fx-cell
        @mouseenter="openTooltip"
        @mouseleave="onPointerLeave"
        @focusout="onFocusOut"
    >
        <span class="inline-flex items-center gap-0.5 font-mono text-sm font-medium tabular-nums">
            <span
                :class="isEmpty ? 'text-tabula-muted' : 'text-tabula-text'"
                data-tabula-fx-primary
            >
                {{ isFxConverted ? formattedConverted : formattedNative }}
            </span>

            <button
                v-if="isFxUnconvertible"
                type="button"
                data-tabula-fx-unconvertible
                :aria-label="fxWarningLabel"
                :aria-expanded="fxTooltip ? isTooltipOpen : undefined"
                :aria-describedby="isTooltipOpen && fxTooltip ? tooltipId : undefined"
                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded text-amber-700 hover:bg-amber-100/70 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:text-amber-400 dark:hover:bg-amber-950/60"
                @click.stop="toggleTooltip"
                @focus="openTooltip"
                @keydown.escape.stop="dismissTooltip"
            >
                <component :is="alertIcon" class="h-3.5 w-3.5" aria-hidden="true" />
            </button>

            <button
                v-else-if="fxMeta.stale"
                type="button"
                data-tabula-fx-stale
                :aria-label="fxWarningLabel"
                :aria-expanded="fxTooltip ? isTooltipOpen : undefined"
                :aria-describedby="isTooltipOpen && fxTooltip ? tooltipId : undefined"
                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded text-amber-700 hover:bg-amber-100/70 focus-visible:outline-2 focus-visible:outline-tabula-accent dark:text-amber-400 dark:hover:bg-amber-950/60"
                @click.stop="toggleTooltip"
                @focus="openTooltip"
                @keydown.escape.stop="dismissTooltip"
            >
                <component :is="alertIcon" class="h-3.5 w-3.5" aria-hidden="true" />
            </button>

            <button
                v-else-if="fxTooltip"
                type="button"
                data-tabula-fx-info
                :aria-label="fxDetailsAriaLabel"
                :aria-expanded="isTooltipOpen"
                :aria-describedby="isTooltipOpen ? tooltipId : undefined"
                class="inline-flex min-h-6 min-w-6 shrink-0 items-center justify-center rounded text-tabula-muted hover:bg-tabula-surface-subtle hover:text-tabula-text focus-visible:outline-2 focus-visible:outline-tabula-accent"
                @click.stop="toggleTooltip"
                @focus="openTooltip"
                @keydown.escape.stop="dismissTooltip"
            >
                <component :is="infoIcon" class="h-3 w-3" aria-hidden="true" />
            </button>
        </span>

        <span
            v-if="showNativeSubtitle"
            class="font-mono text-[11px] font-normal tabular-nums text-tabula-muted"
        >
            <span class="sr-only">{{ translate(env.schema?.value ?? null, plugin.t, 'fx.native') }}: </span>
            <span data-tabula-fx-native>{{ nativeSubtitleText }}</span>
        </span>

        <span
            v-if="isTooltipOpen && fxTooltip"
            class="absolute end-0 top-full z-50 pt-1"
            @mouseenter="openTooltip"
        >
            <span
                :id="tooltipId"
                role="tooltip"
                data-tabula-fx-tooltip
                class="block w-max max-w-64 rounded-md border border-tabula-border bg-tabula-surface px-2.5 py-1.5 text-start font-sans text-[11px] font-normal leading-snug text-tabula-text shadow-lg"
            >
                {{ fxTooltip }}
            </span>
        </span>
    </span>
</template>
