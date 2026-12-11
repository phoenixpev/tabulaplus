<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { computed, defineComponent, h, onScopeDispose, shallowRef } from 'vue'
import {
    DataTable,
    getCurrencyExponent,
    type TableIconName,
    type TableInitialPayload,
    type TableRow,
    type TableTransport,
    type TabulaFormatters,
    type TabulaIconEntry,
    type TabulaTranslator,
} from '@tabula'
import DemoFeatureChecklist from '@/components/DemoFeatureChecklist.vue'
import ScopedPluginThemeProvider from '@/components/tabula/ScopedPluginThemeProvider.vue'
import { DEMO_PAGE_FEATURES } from '@/data/demoFeatures'
import DemoLayout from '@/Layouts/DemoLayout.vue'
import type { TabulaCellRecord } from '@/types/demo'
import type { ThemingShowcaseTableCells } from '@/types/tabula'

defineOptions({
    layout: DemoLayout,
})

type ThemingCells = TabulaCellRecord<ThemingShowcaseTableCells>
type MoneyFormatterPreset = 'standard' | 'iso-suffix' | 'compact'
type I18nPackKey = 'standard' | 'ops' | 'fr'

function makeCustomIcon(name: string, pathD: string): TabulaIconEntry {
    return defineComponent({
        name: `CustomPluginIcon-${name}`,
        setup() {
            return () =>
                h(
                    'svg',
                    {
                        viewBox: '0 0 20 20',
                        fill: 'none',
                        stroke: 'currentColor',
                        'stroke-width': '1.75',
                        'data-tabula-custom-icon': name,
                        'aria-hidden': 'true',
                    },
                    [h('path', { d: pathD })],
                )
        },
    })
}

const CUSTOM_PLUGIN_ICONS: Partial<Record<TableIconName, TabulaIconEntry>> = {
    search: makeCustomIcon('search', 'M4 4h7v7H4zM12 12l4 4'),
    sortAsc: makeCustomIcon('sortAsc', 'M10 4l5 6H5l5-6zM10 10v6'),
    sortDesc: makeCustomIcon('sortDesc', 'M10 16l5-6H5l5 6zM10 4v6'),
    sortNeutral: makeCustomIcon('sortNeutral', 'M10 4l4 4H6l4-4zM10 16l4-4H6l4 4z'),
    chevronLeft: makeCustomIcon('chevronLeft', 'M13 4l-6 6 6 6M9 4v12'),
    chevronRight: makeCustomIcon('chevronRight', 'M7 4l6 6-6 6M11 4v12'),
    columns: makeCustomIcon('columns', 'M3 4h14v12H3zM8 4v12M12 4v12'),
    filter: makeCustomIcon('filter', 'M3 5h14M6 10h8M8 15h4'),
    copy: makeCustomIcon('copy', 'M6 6h9v10H6zM4 4h9v2'),
    check: makeCustomIcon('check', 'M4 10l4 4 8-8'),
}

const I18N_PACKS: Record<Exclude<I18nPackKey, 'standard'>, Record<string, string>> = {
    ops: {
        'search.placeholder': 'Find orders by #, customer, or category...',
        'pagination.showing': 'Showing :from–:to of :total records',
        'pagination.showing_simple': 'Showing :from–:to records',
        'pagination.page_of': 'Page :page / :last_page',
        'filters.any': 'Any value',
        'filters.yes': 'VIP only',
        'filters.no': 'Standard only',
        'columns.label': 'Fields',
        'empty.clear_filters': 'Reset filters',
    },
    fr: {
        'search.placeholder': 'Rechercher commandes, clients...',
        'pagination.showing': 'Affichage :from–:to sur :total résultats',
        'pagination.showing_simple': 'Affichage :from–:to résultats',
        'pagination.page_of': 'Page :page sur :last_page',
        'pagination.rows_per_page': 'Lignes / page',
        'pagination.previous': 'Précédent',
        'pagination.next': 'Suivant',
        'pagination.first': 'Premier',
        'pagination.last': 'Dernier',
        'pagination.no_results': '0 résultat',
        'filters.all': 'Tous',
    },
}

const props = defineProps<{
    themingTable: TableInitialPayload<ThemingCells>
    transport?: TableTransport<TableRow<ThemingCells>> | undefined
}>()

const useCustomIcons = shallowRef(false)
const moneyPreset = shallowRef<MoneyFormatterPreset>('standard')
const i18nPack = shallowRef<I18nPackKey>('standard')
const copiedSnippet = shallowRef(false)

let copyTimer: ReturnType<typeof setTimeout> | undefined
onScopeDispose(() => {
    if (copyTimer !== undefined) {
        clearTimeout(copyTimer)
        copyTimer = undefined
    }
})

const activePluginIcons = computed<Partial<Record<TableIconName, TabulaIconEntry>> | undefined>(
    () => (useCustomIcons.value ? CUSTOM_PLUGIN_ICONS : undefined),
)

const activePluginFormatters = computed<TabulaFormatters | undefined>(() => {
    if (moneyPreset.value === 'standard') {
        return undefined
    }

    if (moneyPreset.value === 'iso-suffix') {
        return {
            money(amount, currency, ctx) {
                if (amount === null || amount === undefined || amount === '') {
                    return '—'
                }
                const numeric = typeof amount === 'number' ? amount : Number(amount)
                if (!Number.isFinite(numeric)) {
                    return String(amount)
                }
                const exp = getCurrencyExponent(currency)
                const major = (ctx.inCents ?? true) ? numeric / 10 ** exp : numeric
                const formatted = new Intl.NumberFormat(ctx.locale || 'en', {
                    minimumFractionDigits: exp,
                    maximumFractionDigits: exp,
                }).format(major)
                return `${formatted} ${currency}`
            },
        }
    }

    return {
        money(amount, currency, ctx) {
            if (amount === null || amount === undefined || amount === '') {
                return '—'
            }
            const numeric = typeof amount === 'number' ? amount : Number(amount)
            if (!Number.isFinite(numeric)) {
                return String(amount)
            }
            const exp = getCurrencyExponent(currency)
            const major = (ctx.inCents ?? true) ? numeric / 10 ** exp : numeric
            return new Intl.NumberFormat(ctx.locale || 'en', {
                style: 'currency',
                currency,
                notation: 'compact',
                maximumFractionDigits: 1,
            }).format(major)
        },
    }
})

const activePluginTranslator = computed<TabulaTranslator | undefined>(() => {
    if (i18nPack.value === 'standard') {
        return undefined
    }
    const messages = I18N_PACKS[i18nPack.value]
    return (key, params) => {
        const template = messages[key]
        if (!template) {
            return key
        }
        if (!params) {
            return template
        }
        return template.replace(/:([a-zA-Z0-9_]+)/g, (match, paramKey: string) =>
            paramKey in params ? String(params[paramKey]) : match,
        )
    }
})

const pluginTablePayload = computed<TableInitialPayload<ThemingCells>>(() => {
    const baseSearch = props.themingTable.schema.search
    const translatedSearchPlaceholder =
        activePluginTranslator.value !== undefined
            ? activePluginTranslator.value('search.placeholder')
            : undefined

    return {
        ...props.themingTable,
        schema: {
            ...props.themingTable.schema,
            name: 'theming_plugin_preview',
            search:
                baseSearch !== null
                    ? {
                          ...baseSearch,
                          placeholder:
                              translatedSearchPlaceholder &&
                              translatedSearchPlaceholder !== 'search.placeholder'
                                  ? translatedSearchPlaceholder
                                  : baseSearch.placeholder,
                      }
                    : null,
        },
    }
})

const pluginConfigSnippet = computed(() => {
    const iconsLine = useCustomIcons.value
        ? `    icons: { search: CustomSearchIcon, sortAsc: CustomSortAscIcon, chevronRight: CustomNextIcon },`
        : `    // icons: { search: CustomSearchIcon, ... },`
    const formatterLine =
        moneyPreset.value === 'standard'
            ? `    // formatters: { money: (amount, currency, ctx) => ... },`
            : moneyPreset.value === 'iso-suffix'
              ? `    formatters: {\n        money: (amount, currency, ctx) => \`\${formatMajor(amount, currency, ctx)} \${currency}\`,\n    },`
              : `    formatters: {\n        money: (amount, currency, ctx) => compactCurrency(amount, currency, ctx),\n    },`
    const translatorLine =
        i18nPack.value === 'standard'
            ? `    // t: (key, params) => translateMessage(key, params),`
            : `    t: (key, params) => translatePack('${i18nPack.value}', key, params),`

    return `import { TabulaPlugin } from '@tabula'
import { DEMO_THEME_PRESETS } from '@/types/demo'

app.use(TabulaPlugin, {
${iconsLine}
${formatterLine}
${translatorLine}
    themes: DEMO_THEME_PRESETS,
})`
})

async function copyPluginSnippet(): Promise<void> {
    if (typeof navigator === 'undefined' || !navigator.clipboard?.writeText) {
        return
    }
    try {
        await navigator.clipboard.writeText(pluginConfigSnippet.value)
        copiedSnippet.value = true
        if (copyTimer !== undefined) {
            clearTimeout(copyTimer)
        }
        copyTimer = setTimeout(() => {
            copiedSnippet.value = false
            copyTimer = undefined
        }, 1800)
    } catch {
        // Ignore gracefully.
    }
}

function getSwitcherClasses(active: boolean): string {
    const base =
        'inline-flex min-h-8 items-center justify-center rounded-md px-2.5 py-1 text-xs font-medium transition-colors'
    return active
        ? `${base} bg-indigo-600 text-white shadow-2xs`
        : `${base} bg-transparent text-slate-700 hover:bg-white hover:text-slate-950`
}
</script>

<template>
    <Head title="Plugin Customization — Tabula Showcase" />

    <section data-testid="plugin-customization-section" class="space-y-5">
        <header class="space-y-1">
            <h1 class="text-xl font-semibold tracking-tight text-slate-900">
                Plugin Customization (Scoped Overrides)
            </h1>
            <p class="max-w-3xl text-sm text-slate-600">
                Override SVG icons, money formatters, and translation packs cleanly per Vue subtree via <code class="rounded bg-slate-100 px-1 py-0.5 font-mono text-xs text-slate-800">ScopedPluginThemeProvider</code> without mutating sibling tables.
            </p>
        </header>

        <DemoFeatureChecklist :groups="DEMO_PAGE_FEATURES.pluginCustomization" />

        <div class="flex flex-wrap items-center gap-4 rounded-xl border border-slate-200 bg-white px-4 py-2.5 shadow-2xs">
            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Icons:</span>
                <div role="group" aria-label="Plugin icon pack" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5">
                    <button
                        type="button"
                        data-plugin-icons="default"
                        :aria-pressed="!useCustomIcons"
                        :class="getSwitcherClasses(!useCustomIcons)"
                        @click="useCustomIcons = false"
                    >
                        Default Icons
                    </button>
                    <button
                        type="button"
                        data-plugin-icons="custom"
                        :aria-pressed="useCustomIcons"
                        :class="getSwitcherClasses(useCustomIcons)"
                        @click="useCustomIcons = true"
                    >
                        Custom SVG Set
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">Money:</span>
                <div role="group" aria-label="Money formatter preset" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5">
                    <button
                        type="button"
                        data-plugin-money="standard"
                        :aria-pressed="moneyPreset === 'standard'"
                        :class="getSwitcherClasses(moneyPreset === 'standard')"
                        @click="moneyPreset = 'standard'"
                    >
                        Standard
                    </button>
                    <button
                        type="button"
                        data-plugin-money="iso-suffix"
                        :aria-pressed="moneyPreset === 'iso-suffix'"
                        :class="getSwitcherClasses(moneyPreset === 'iso-suffix')"
                        @click="moneyPreset = 'iso-suffix'"
                    >
                        ISO Suffix
                    </button>
                    <button
                        type="button"
                        data-plugin-money="compact"
                        :aria-pressed="moneyPreset === 'compact'"
                        :class="getSwitcherClasses(moneyPreset === 'compact')"
                        @click="moneyPreset = 'compact'"
                    >
                        Compact
                    </button>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <span class="text-xs font-medium text-slate-600">i18n:</span>
                <div role="group" aria-label="Translation pack" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-slate-100/80 p-0.5">
                    <button
                        type="button"
                        data-plugin-i18n="standard"
                        :aria-pressed="i18nPack === 'standard'"
                        :class="getSwitcherClasses(i18nPack === 'standard')"
                        @click="i18nPack = 'standard'"
                    >
                        English (Default)
                    </button>
                    <button
                        type="button"
                        data-plugin-i18n="ops"
                        :aria-pressed="i18nPack === 'ops'"
                        :class="getSwitcherClasses(i18nPack === 'ops')"
                        @click="i18nPack = 'ops'"
                    >
                        Ops Console
                    </button>
                    <button
                        type="button"
                        data-plugin-i18n="fr"
                        :aria-pressed="i18nPack === 'fr'"
                        :class="getSwitcherClasses(i18nPack === 'fr')"
                        @click="i18nPack = 'fr'"
                    >
                        Français
                    </button>
                </div>
            </div>
        </div>

        <div data-testid="plugin-preview-container">
            <ScopedPluginThemeProvider
                :icons="activePluginIcons"
                :formatters="activePluginFormatters"
                :t="activePluginTranslator"
            >
                <DataTable
                    :key="`${moneyPreset}:${i18nPack}:${useCustomIcons ? 1 : 0}`"
                    :initial="pluginTablePayload"
                    :transport="props.transport"
                />
            </ScopedPluginThemeProvider>
        </div>

        <details class="rounded-xl border border-slate-200 bg-white shadow-2xs">
            <summary class="cursor-pointer select-none px-4 py-3 text-sm font-semibold text-slate-900 hover:bg-slate-50/80 sm:px-5">
                Generated TabulaPlugin Setup Snippet
            </summary>
            <div class="space-y-2 border-t border-slate-200 p-4 sm:p-5">
                <div class="flex justify-end">
                    <button
                        type="button"
                        data-testid="copy-plugin-snippet-btn"
                        class="rounded border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                        @click="copyPluginSnippet"
                    >
                        {{ copiedSnippet ? 'Copied' : 'Copy Snippet' }}
                    </button>
                </div>
                <pre
                    data-testid="plugin-config-snippet"
                    class="overflow-x-auto rounded-lg bg-slate-950 p-3.5 font-mono text-xs leading-relaxed text-slate-100"
                ><code>{{ pluginConfigSnippet }}</code></pre>
            </div>
        </details>
    </section>
</template>
